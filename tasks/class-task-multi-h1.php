<?php
if (!defined('ABSPATH')) exit;

class WPSFC_Task_Multi_H1 {
    private $csvPath;
    private $runtime = [
        'dry_run' => false,
        'verbose' => false,
        'log' => null,
        'batch' => 500,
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

        $addrKey = WPSFC_Utils::norm_header('Address');
        if (!isset($h[$addrKey])) throw new RuntimeException("CSV missing column: {$addrKey}");

        $rows = 0;
        $posts_updated = 0;
        $h1_converted = 0;
        $skipped_no_post = 0;
        $errors = 0;
        $lastByte = $startByte;

        while (true) {
            $batchCount = 0;
            $targets = [];

            while ($batchCount < $batchSize) {
                $row = $csv->readAssoc();
                if ($row === null) break;

                $rows++;
                $batchCount++;
                $lastByte = (int)($row['_byte'] ?? $lastByte);

                $addr = trim($row[$addrKey] ?? '');
                if ($addr === '') continue;
                $targets[$addr] = true;
            }

            $addrToPostId = [];
            $postIds = [];
            foreach (array_keys($targets) as $addr) {
                $postId = WPSFC_Utils::resolve_post_id_from_url($addr);
                if ($postId <= 0) {
                    $skipped_no_post++;
                    continue;
                }
                $addrToPostId[$addr] = $postId;
                $postIds[$postId] = true;
            }
            $contentMap = WPSFC_Utils::fetch_post_contents_map(array_keys($postIds));

            foreach (array_keys($targets) as $addr) {
                try {
                    if (!isset($addrToPostId[$addr])) continue;
                    $postId = $addrToPostId[$addr];
                    $old = $contentMap[$postId] ?? '';
                    if ($old === '') continue;

                    $new = preg_replace('~<\s*h1(\s[^>]*)?>~i', '<h2$1>', $old);
                    $new = preg_replace('~</\s*h1\s*>~i', '</h2>', $new);

                    if ($new !== $old) {
                        // count conversions roughly
                        $h1_converted += preg_match_all('~<\s*h1\b~i', $old, $m);

                        if (!empty($this->runtime['dry_run'])) {
                            if (!empty($this->runtime['verbose'])) {
                                $this->log("DRY-RUN would update post_id={$postId} url={$addr}");
                            }
                            $posts_updated++;
                        } else {
                            if ($this->update_post_content_fast($postId, $new)) {
                                $posts_updated++;
                                $contentMap[$postId] = $new;
                                if (!empty($this->runtime['verbose'])) {
                                    $this->log("Updated post_id={$postId} url={$addr} converted_h1=1+");
                                }
                            } else {
                                $errors++;
                                $this->log("ERROR updating post_id={$postId} (direct-db)");
                            }
                        }
                    }
                } catch (Throwable $e) {
                    $errors++;
                    $this->log("ERROR url={$addr}: " . $e->getMessage());
                }
            }

            $onBatchDone([
                'rows' => $rows,
                'posts_updated' => $posts_updated,
                'h1_converted_est' => $h1_converted,
                'skipped_no_post' => $skipped_no_post,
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
}