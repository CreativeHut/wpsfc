<?php
if (!defined('ABSPATH')) exit;

class WPSFC_Task_Missing_Alt {
    private $csvPath;
    private $runtime = [
        'dry_run' => false,
        'verbose' => false,
        'log' => null,
        'batch' => 1000,
    ];

    public function __construct(string $csvPath) {
        $this->csvPath = $csvPath;
    }

    public function set_runtime(array $runtime): void {
        $this->runtime = array_merge($this->runtime, $runtime);
    }

    private function log(string $m): void {
        if (is_callable($this->runtime['log'])) ($this->runtime['log'])($m);
    }

    public function process_streaming(int $startByte, int $batchSize, callable $onBatchDone): void {
        $csv = new WPSFC_CSV($this->csvPath);
        $csv->init($startByte);
        $h = $csv->getHeaderMap();

        $srcKey = WPSFC_Utils::norm_header('Source');
        $dstKey = WPSFC_Utils::norm_header('Destination');
        $altKey = WPSFC_Utils::norm_header('Alt Text');

        foreach ([$srcKey, $dstKey] as $k) {
            if (!isset($h[$k])) throw new RuntimeException("CSV missing column: {$k}");
        }
        // altKey may be missing in some exports; treat as empty
        $hasAlt = isset($h[$altKey]);

        $rows = 0;
        $posts_touched = 0;
        $posts_updated = 0;
        $imgs_updated = 0;
        $skipped_no_post = 0;
        $skipped_has_alt = 0;
        $errors = 0;
        $lastByte = $startByte;
        $dstVariantsCache = [];

        while (true) {
            $batchCount = 0;
            $bySource = []; // source => [dest1, dest2...]

            while ($batchCount < $batchSize) {
                $row = $csv->readAssoc();
                if ($row === null) break;

                $rows++;
                $batchCount++;
                $lastByte = (int)($row['_byte'] ?? $lastByte);

                $src = trim($row[$srcKey] ?? '');
                $dst = trim($row[$dstKey] ?? '');
                $alt = $hasAlt ? trim($row[$altKey] ?? '') : '';

                if ($src === '' || $dst === '') continue;

                // Only missing/empty alt
                if ($alt !== '') {
                    $skipped_has_alt++;
                    continue;
                }

                if (!isset($bySource[$src])) $bySource[$src] = [];
                $bySource[$src][$dst] = true;
            }

            $srcToPostId = [];
            $postIds = [];
            foreach (array_keys($bySource) as $srcUrl) {
                $postId = WPSFC_Utils::resolve_post_id_from_url($srcUrl);
                if ($postId <= 0) {
                    $skipped_no_post++;
                    continue;
                }
                $srcToPostId[$srcUrl] = $postId;
                $postIds[$postId] = true;
            }
            $contentMap = WPSFC_Utils::fetch_post_contents_map(array_keys($postIds));

            foreach ($bySource as $srcUrl => $destSet) {
                try {
                    if (!isset($srcToPostId[$srcUrl])) continue;
                    $postId = $srcToPostId[$srcUrl];
                    $old = $contentMap[$postId] ?? '';
                    if ($old === '') continue;

                    $posts_touched++;
                    $new = $old;

                    foreach (array_keys($destSet) as $dstUrl) {
                        $altText = WPSFC_Utils::filename_alt_from_url($dstUrl);
                        if ($altText === '') continue;

                        if (!isset($dstVariantsCache[$dstUrl])) {
                            $dstVariantsCache[$dstUrl] = WPSFC_Utils::url_variants($dstUrl);
                        }
                        $variants = $dstVariantsCache[$dstUrl];
                        $new2 = $this->ensure_img_alt($new, $variants, $altText, $imgs_updated);
                        $new = $new2;
                    }

                    if ($new !== $old) {
                        if (!empty($this->runtime['dry_run'])) {
                            if (!empty($this->runtime['verbose'])) {
                                $this->log("DRY-RUN would update post_id={$postId} url={$srcUrl}");
                            }
                            $posts_updated++;
                        } else {
                            if ($this->update_post_content_fast($postId, $new)) {
                                $posts_updated++;
                                $contentMap[$postId] = $new;
                                if (!empty($this->runtime['verbose'])) {
                                    $this->log("Updated post_id={$postId} url={$srcUrl}");
                                }
                            } else {
                                $errors++;
                                $this->log("ERROR updating post_id={$postId} (direct-db)");
                            }
                        }
                    }
                } catch (Throwable $e) {
                    $errors++;
                    $this->log("ERROR source={$srcUrl}: " . $e->getMessage());
                }
            }

            $onBatchDone([
                'rows' => $rows,
                'posts_touched' => $posts_touched,
                'posts_updated' => $posts_updated,
                'imgs_alt_set' => $imgs_updated,
                'skipped_no_post' => $skipped_no_post,
                'skipped_has_alt' => $skipped_has_alt,
                'errors' => $errors,
            ], $lastByte);

            if ($batchCount < $batchSize) break;
        }
    }

    private function update_post_content_fast(int $postId, string $content): bool {
        global $wpdb;
        $res = $wpdb->update(
            $wpdb->posts,
            [
                'post_content' => $content,
                'post_modified' => current_time('mysql'),
                'post_modified_gmt' => current_time('mysql', 1),
            ],
            ['ID' => $postId],
            ['%s', '%s', '%s'],
            ['%d']
        );
        if ($res === false) return false;
        clean_post_cache($postId);
        return true;
    }

    private function ensure_img_alt(string $html, array $urlVariants, string $altText, int &$imgsUpdatedCounter): string {
        // Find <img ...> tags and modify if they reference the URL and alt is missing/empty
        $pattern = '~<img\b[^>]*>~is';

        return preg_replace_callback($pattern, function($m) use ($urlVariants, $altText, &$imgsUpdatedCounter) {
            $tag = $m[0];

            $hit = false;
            foreach ($urlVariants as $u) {
                if ($u && stripos($tag, $u) !== false) { $hit = true; break; }
            }
            if (!$hit) return $tag;

            // Check alt attribute
            if (preg_match('~\balt\s*=\s*(["\'])(.*?)\1~is', $tag, $am)) {
                $current = $am[2];
                if (trim($current) !== '') {
                    // already has alt
                    return $tag;
                }
                // replace empty alt
                $safeAlt = esc_attr($altText);
                $tag2 = preg_replace('~\balt\s*=\s*(["\']).*?\1~is', 'alt="'.$safeAlt.'"', $tag, 1);
                $imgsUpdatedCounter++;
                return $tag2;
            }

            // Add alt attribute before closing >
            $safeAlt = esc_attr($altText);
            $tag2 = rtrim($tag, '>');
            $tag2 .= ' alt="'.$safeAlt.'">';
            $imgsUpdatedCounter++;
            return $tag2;
        }, $html);
    }
}
