<?php
if (!defined('ABSPATH')) exit;

class WPSFC_Task_Missing_Sizes {
    private const CACHE_MAX = 50000;

    private $csvPath;
    private $runtime = [
        'dry_run' => false,
        'verbose' => false,
        'log' => null,
        'batch' => 1000,
        'remote_dims' => true,
        'remote_timeout' => 10,
    ];

    private $dimensionsCache = [];
    private $variantsCache = [];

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

        $fromKey = $this->pick_header_key($h, ['From', 'Source', 'Address']);
        $toKey = $this->pick_header_key($h, ['To', 'Destination', 'Target']);
        $pathTypeKey = $this->pick_header_key($h, ['Path Type']);
        $typeKey = $this->pick_header_key($h, ['Type']);

        if ($fromKey === '') throw new RuntimeException('CSV missing required column: From');
        if ($toKey === '') throw new RuntimeException('CSV missing required column: To');

        $rows = 0;
        $posts_touched = 0;
        $posts_updated = 0;
        $imgs_sized = 0;
        $skipped_no_post = 0;
        $skipped_no_dims = 0;
        $skipped_not_image = 0;
        $errors = 0;
        $lastByte = $startByte;

        while (true) {
            $batchCount = 0;
            $bySource = [];

            while ($batchCount < $batchSize) {
                $row = $csv->readAssoc();
                if ($row === null) break;

                $rows++;
                $batchCount++;
                $lastByte = (int)($row['_byte'] ?? $lastByte);

                $source = trim($row[$fromKey] ?? '');
                $dest = trim($row[$toKey] ?? '');
                $pathType = ($pathTypeKey !== '') ? trim($row[$pathTypeKey] ?? '') : '';
                $type = ($typeKey !== '') ? strtolower(trim($row[$typeKey] ?? '')) : '';

                if ($source === '' || $dest === '') continue;
                // Accept by file extension OR when the crawler explicitly typed the
                // row as an image (covers extensionless CDN URLs like Google's docsz).
                if (!WPSFC_Utils::is_image_url($dest) && $type !== 'image') {
                    $skipped_not_image++;
                    continue;
                }

                if (!isset($bySource[$source])) $bySource[$source] = [];
                if (!isset($bySource[$source][$dest])) {
                    $bySource[$source][$dest] = ['path_type' => $pathType];
                }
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

            foreach ($bySource as $srcUrl => $destMap) {
                try {
                    if (!isset($srcToPostId[$srcUrl])) continue;
                    $postId = $srcToPostId[$srcUrl];
                    $old = $contentMap[$postId] ?? '';
                    if ($old === '') continue;

                    $posts_touched++;
                    $new = $old;

                    foreach ($destMap as $dstUrl => $meta) {
                        $dims = $this->resolve_dimensions($dstUrl);
                        if (!$dims) {
                            $skipped_no_dims++;
                            continue;
                        }

                        $variants = $this->get_url_variants_cached($dstUrl);
                        $pathType = (string)($meta['path_type'] ?? '');
                        $new = $this->ensure_img_size_attrs($new, $variants, $dims['width'], $dims['height'], $pathType, $imgs_sized);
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
                'imgs_sized' => $imgs_sized,
                'skipped_no_post' => $skipped_no_post,
                'skipped_no_dims' => $skipped_no_dims,
                'skipped_not_image' => $skipped_not_image,
                'errors' => $errors,
            ], $lastByte);

            if ($batchCount < $batchSize) break;
        }
    }

    private function pick_header_key(array $headerMap, array $candidates): string {
        foreach ($candidates as $name) {
            $k = WPSFC_Utils::norm_header($name);
            if (isset($headerMap[$k])) return $k;
        }
        return '';
    }

    private function get_url_variants_cached(string $url): array {
        $key = WPSFC_Utils::normalize_url_key($url);
        if ($key === '') $key = $url;

        if (isset($this->variantsCache[$key])) {
            return $this->variantsCache[$key];
        }

        if (count($this->variantsCache) >= self::CACHE_MAX) {
            $this->variantsCache = [];
        }

        $this->variantsCache[$key] = WPSFC_Utils::url_variants($url);
        return $this->variantsCache[$key];
    }

    private function resolve_dimensions(string $url): ?array {
        $key = WPSFC_Utils::normalize_url_key($url);
        if ($key === '') $key = trim($url);

        if (array_key_exists($key, $this->dimensionsCache)) {
            return $this->dimensionsCache[$key];
        }

        $dims = $this->extract_dims_from_filename($url);
        if (!$dims) {
            $dims = $this->resolve_attachment_or_file_dims($url);
        }
        if (!$dims) {
            $dims = $this->resolve_remote_dims($url);
        }

        if (count($this->dimensionsCache) >= self::CACHE_MAX) {
            $this->dimensionsCache = [];
        }

        $this->dimensionsCache[$key] = $dims;
        return $dims;
    }

    private function extract_dims_from_filename(string $url): ?array {
        $clean = WPSFC_Utils::strip_query(WPSFC_Utils::strip_fragment($url));
        $path = (string)(wp_parse_url($clean, PHP_URL_PATH) ?? '');
        if ($path === '') return null;

        if (preg_match('~-(\d{2,5})x(\d{2,5})(?=\.[a-z0-9]{2,6}$)~i', basename($path), $m)) {
            $w = (int)$m[1];
            $h = (int)$m[2];
            if ($w > 0 && $h > 0) {
                return ['width' => $w, 'height' => $h];
            }
        }

        return null;
    }

    private function resolve_attachment_or_file_dims(string $url): ?array {
        $clean = WPSFC_Utils::strip_query(WPSFC_Utils::strip_fragment($url));

        $attachmentId = $this->resolve_attachment_id($clean);
        if ($attachmentId > 0) {
            $meta = wp_get_attachment_metadata($attachmentId);
            if (is_array($meta)) {
                $w = isset($meta['width']) ? (int)$meta['width'] : 0;
                $h = isset($meta['height']) ? (int)$meta['height'] : 0;
                if ($w > 0 && $h > 0) {
                    return ['width' => $w, 'height' => $h];
                }
            }
        }

        $localPath = $this->resolve_local_path($clean);
        if ($localPath !== '' && file_exists($localPath)) {
            $info = @getimagesize($localPath);
            if (is_array($info) && isset($info[0], $info[1])) {
                $w = (int)$info[0];
                $h = (int)$info[1];
                if ($w > 0 && $h > 0) {
                    return ['width' => $w, 'height' => $h];
                }
            }
        }

        return null;
    }

    private function resolve_remote_dims(string $url): ?array {
        if (empty($this->runtime['remote_dims'])) return null;
        if (!function_exists('getimagesizefromstring')) return null;

        $clean = WPSFC_Utils::strip_fragment($url);
        // Normalize protocol-relative URLs (//host/img.jpg) so they can be fetched.
        if (strpos($clean, '//') === 0) {
            $clean = 'https:' . $clean;
        }
        if (!preg_match('~^https?://~i', $clean)) return null;

        // First try a cheap ranged request (image header only). If the host does
        // not honor Range, rejects it (403/416/501), or the partial body cannot
        // be decoded, fall back to a full GET before giving up.
        $dims = $this->remote_dims_request($clean, true);
        if ($dims === null) {
            $dims = $this->remote_dims_request($clean, false);
        }

        if ($dims !== null && !empty($this->runtime['verbose'])) {
            $this->log("Remote dims resolved url={$clean} {$dims['width']}x{$dims['height']}");
        }

        return $dims;
    }

    private function remote_dims_request(string $url, bool $useRange): ?array {
        $timeout = (int)($this->runtime['remote_timeout'] ?? 10);
        if ($timeout <= 0) $timeout = 10;

        $headers = [
            // Browser-like identity avoids 403s from hosts with hotlink protection.
            'User-Agent' => 'Mozilla/5.0 (compatible; WPSFC/1.0; +' . home_url('/') . ')',
            'Referer'    => home_url('/'),
            'Accept'     => 'image/avif,image/webp,image/*,*/*;q=0.8',
        ];
        if ($useRange) {
            // Fetch only the first chunk; enough to read the image header of
            // common raster formats without downloading the whole file.
            $headers['Range'] = 'bytes=0-131071';
        }

        $args = [
            'timeout'     => $timeout,
            'redirection' => 3,
            'sslverify'   => true,
            'headers'     => $headers,
        ];

        $response = wp_safe_remote_get($url, $args);
        if (is_wp_error($response)) {
            if (!empty($this->runtime['verbose'])) {
                $mode = $useRange ? 'ranged' : 'full';
                $this->log("Remote dims fetch failed ({$mode}) url={$url}: " . $response->get_error_message());
            }
            return null;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        // 200 OK (full body) or 206 Partial Content (Range honored).
        if ($code !== 200 && $code !== 206) {
            if (!empty($this->runtime['verbose'])) {
                $mode = $useRange ? 'ranged' : 'full';
                $this->log("Remote dims fetch non-2xx ({$mode}) url={$url}: HTTP {$code}");
            }
            return null;
        }

        $body = (string) wp_remote_retrieve_body($response);
        if ($body === '') return null;

        $info = @getimagesizefromstring($body);
        if (is_array($info) && isset($info[0], $info[1])) {
            $w = (int)$info[0];
            $h = (int)$info[1];
            if ($w > 0 && $h > 0) {
                return ['width' => $w, 'height' => $h];
            }
        }

        return null;
    }

    private function resolve_attachment_id(string $url): int {
        $id = (int) attachment_url_to_postid($url);
        if ($id > 0) return $id;

        $parts = wp_parse_url($url);
        if (!$parts || empty($parts['host'])) return 0;

        $host = strtolower((string)$parts['host']);
        $path = (string)($parts['path'] ?? '');
        $query = isset($parts['query']) ? ('?' . $parts['query']) : '';

        $id = (int) attachment_url_to_postid('http://' . $host . $path . $query);
        if ($id > 0) return $id;

        $id = (int) attachment_url_to_postid('https://' . $host . $path . $query);
        if ($id > 0) return $id;

        return 0;
    }

    private function resolve_local_path(string $url): string {
        $path = (string)(wp_parse_url($url, PHP_URL_PATH) ?? '');
        if ($path === '') return '';

        $uploads = wp_get_upload_dir();
        if (!empty($uploads['baseurl']) && !empty($uploads['basedir'])) {
            $baseurl = (string)$uploads['baseurl'];
            if (strpos($url, $baseurl) === 0) {
                $rel = ltrim(substr($url, strlen($baseurl)), '/');
                if ($rel !== '') {
                    return rtrim((string)$uploads['basedir'], '/\\') . '/' . $rel;
                }
            }
        }

        return rtrim(ABSPATH, '/\\') . '/' . ltrim($path, '/');
    }

    private function ensure_img_size_attrs(string $html, array $urlVariants, int $width, int $height, string $pathType, int &$imgsUpdatedCounter): string {
        if ($width <= 0 || $height <= 0) return $html;

        $hasUrlHit = false;
        foreach ($urlVariants as $u) {
            if ($u !== '' && stripos($html, $u) !== false) {
                $hasUrlHit = true;
                break;
            }
        }
        if (!$hasUrlHit) return $html;

        $targetOccurrence = $this->extract_target_occurrence($pathType);
        $matchCounter = 0;

        return preg_replace_callback('~<img\b[^>]*>~is', function($m) use ($urlVariants, $width, $height, $targetOccurrence, &$matchCounter, &$imgsUpdatedCounter) {
            $tag = $m[0];

            $hit = false;
            foreach ($urlVariants as $u) {
                if ($u && stripos($tag, $u) !== false) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) return $tag;

            $matchCounter++;
            if ($targetOccurrence > 0 && $matchCounter !== $targetOccurrence) {
                return $tag;
            }

            $currentW = $this->extract_numeric_attr($tag, 'width');
            $currentH = $this->extract_numeric_attr($tag, 'height');
            if ($currentW > 0 && $currentH > 0) {
                return $tag;
            }

            $tag2 = preg_replace('~\s+\b(?:width|height)\s*=\s*(?:(["\"]).*?\1|[^\s>]+)~is', '', $tag);
            if (!is_string($tag2) || $tag2 === '') return $tag;

            $tag2 = rtrim($tag2);
            if (preg_match('~/\s*>$~', $tag2)) {
                $tag2 = preg_replace('~/\s*>$~', ' width="' . $width . '" height="' . $height . '" />', $tag2, 1);
            } else {
                $tag2 = preg_replace('~>$~', ' width="' . $width . '" height="' . $height . '">', $tag2, 1);
            }

            if (!is_string($tag2) || $tag2 === '') return $tag;

            if ($tag2 !== $tag) {
                $imgsUpdatedCounter++;
            }

            return $tag2;
        }, $html);
    }

    private function extract_target_occurrence(string $pathType): int {
        $pathType = trim($pathType);
        if ($pathType === '') return 0;

        if (preg_match_all('~\[(\d+)\]~', $pathType, $m) && !empty($m[1])) {
            $n = (int)end($m[1]);
            return $n > 0 ? $n : 0;
        }

        return 0;
    }

    private function extract_numeric_attr(string $tag, string $attr): int {
        $attrQ = preg_quote($attr, '~');

        if (preg_match('~\b' . $attrQ . '\s*=\s*(["\'])(.*?)\1~is', $tag, $m)) {
            $n = (int)trim($m[2]);
            return $n > 0 ? $n : 0;
        }

        if (preg_match('~\b' . $attrQ . '\s*=\s*([^\s>]+)~is', $tag, $m)) {
            $n = (int)trim($m[1], '"\'');
            return $n > 0 ? $n : 0;
        }

        return 0;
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