<?php
if (!defined('ABSPATH')) exit;

class WPSFC_Task_Status_Code {
    private $statusCsv;
    private $inlinksCsv;
    private $runtime = [
        'dry_run' => false,
        'verbose' => false,
        'log' => null,
        'batch' => 500,
    ];

    // action constants
    const ACT_REPLACE = 'replace_url';
    const ACT_REMOVE_IMG = 'remove_img';
    const ACT_DEHREF = 'dehref';

    public function __construct(string $statusCsv, string $inlinksCsv) {
        $this->statusCsv = $statusCsv;
        $this->inlinksCsv = $inlinksCsv;
    }

    public function set_runtime(array $runtime): void {
        $this->runtime = array_merge($this->runtime, $runtime);
    }

    private function log(string $m): void {
        if (is_callable($this->runtime['log'])) ($this->runtime['log'])($m);
    }

    public function process_streaming(int $startByte, int $batchSize, callable $onBatchDone): void {
        $statusMap = $this->load_status_actions(); // keyed by normalized destination url
        $this->log("Loaded status actions: " . count($statusMap));

        // Also apply the same fixes to term descriptions (all public taxonomies).
        // Term descriptions live in wp_term_taxonomy.description and are much fewer than posts,
        // so we can scan them in small DB batches safely.
        $this->process_term_descriptions($statusMap);

        $csv = new WPSFC_CSV($this->inlinksCsv);
        $csv->init($startByte);
        $h = $csv->getHeaderMap();

        $sourceKey = WPSFC_Utils::norm_header('Source');
        $destKey   = WPSFC_Utils::norm_header('Destination');

        if (!isset($h[$sourceKey]) || !isset($h[$destKey])) {
            throw new RuntimeException("Inlinks CSV missing Source/Destination headers.");
        }

        $processed_rows = 0;
        $posts_touched = 0;
        $posts_updated = 0;
        $replace_count = 0;
        $img_removed = 0;
        $dehref_count = 0;
        $skipped_no_post = 0;
        $skipped_no_action = 0;
        $errors = 0;

        $lastByte = $startByte;

        while (true) {
            $batchCount = 0;
            $bySource = []; // source_url => set(dest_url)

            while ($batchCount < $batchSize) {
                $row = $csv->readAssoc();
                if ($row === null) break;

                $processed_rows++;
                $batchCount++;
                $lastByte = (int)($row['_byte'] ?? $lastByte);

                $source = trim($row[$sourceKey] ?? '');
                $dest   = trim($row[$destKey] ?? '');
                if ($source === '' || $dest === '') continue;

                $destKeyNorm = WPSFC_Utils::normalize_url_key($dest);
                if (!isset($statusMap[$destKeyNorm])) {
                    // try with opposite trailing slash normalization
                    $alt = rtrim($destKeyNorm, '/');
                    if (isset($statusMap[$alt])) $destKeyNorm = $alt;
                    else {
                        $alt2 = $destKeyNorm . '/';
                        if (isset($statusMap[$alt2])) $destKeyNorm = $alt2;
                        else {
                            $skipped_no_action++;
                            continue;
                        }
                    }
                }

                if (!isset($bySource[$source])) $bySource[$source] = [];
                $bySource[$source][$destKeyNorm] = true;
            }

            // Process each source once
            $sourceToPostId = [];
            $postIds = [];
            foreach (array_keys($bySource) as $sourceUrl) {
                $postId = WPSFC_Utils::resolve_post_id_from_url($sourceUrl);
                if ($postId <= 0) {
                    $skipped_no_post++;
                    continue;
                }
                $sourceToPostId[$sourceUrl] = $postId;
                $postIds[$postId] = true;
            }
            $contentMap = WPSFC_Utils::fetch_post_contents_map(array_keys($postIds));

            foreach ($bySource as $sourceUrl => $destSet) {
                try {
                    if (!isset($sourceToPostId[$sourceUrl])) {
                        continue;
                    }
                    $postId = $sourceToPostId[$sourceUrl];
                    $old = $contentMap[$postId] ?? '';
                    if ($old === '') continue;

                    $posts_touched++;
                    $new = $old;

                    foreach (array_keys($destSet) as $destNormKey) {
                        $action = $statusMap[$destNormKey];
                        $destVariants = $action['address_variants'] ?? WPSFC_Utils::url_variants((string)$action['address_original']);

                        if ($action['action'] === self::ACT_REPLACE) {
                            $toVariants = $action['redirect_variants'] ?? [];
                            if (!empty($toVariants)) {
                                $new2 = $this->replace_url_in_html($new, $destVariants, $toVariants);
                                if ($new2 !== $new) {
                                    $new = $new2;
                                    $replace_count++;
                                }
                            }
                        } elseif ($action['action'] === self::ACT_REMOVE_IMG) {
                            $new2 = $this->remove_img_and_figure($new, $destVariants);
                            if ($new2 !== $new) {
                                $new = $new2;
                                $img_removed++;
                            }
                        } elseif ($action['action'] === self::ACT_DEHREF) {
                            $new2 = $this->dehref_links($new, $destVariants);
                            if ($new2 !== $new) {
                                $new = $new2;
                                $dehref_count++;
                            }
                        }
                    }

                    if ($new !== $old) {
                        if (!empty($this->runtime['dry_run'])) {
                            if (!empty($this->runtime['verbose'])) {
                                $this->log("DRY-RUN would update post_id={$postId} url={$sourceUrl}");
                            }
                            $posts_updated++;
                        } else {
                            if ($this->update_post_content_fast($postId, $new)) {
                                $posts_updated++;
                                $contentMap[$postId] = $new;
                                if (!empty($this->runtime['verbose'])) {
                                    $this->log("Updated post_id={$postId} url={$sourceUrl}");
                                }
                            } else {
                                $errors++;
                                $this->log("ERROR updating post_id={$postId} (direct-db)");
                            }
                        }
                    }
                } catch (Throwable $e) {
                    $errors++;
                    $this->log("ERROR processing source={$sourceUrl}: " . $e->getMessage());
                }
            }

            $onBatchDone([
                'rows' => $processed_rows,
                'posts_touched' => $posts_touched,
                'posts_updated' => $posts_updated,
                'replaced' => $replace_count,
                'img_removed' => $img_removed,
                'dehref' => $dehref_count,
                'skipped_no_post' => $skipped_no_post,
                'skipped_no_action' => $skipped_no_action,
                'errors' => $errors,
            ], $lastByte);

            if ($batchCount < $batchSize) break; // EOF
        }
    }

    private function load_status_actions(): array {
        $csv = new WPSFC_CSV($this->statusCsv);
        $csv->init(0);
        $h = $csv->getHeaderMap();

        $addrKey = WPSFC_Utils::norm_header('Address');
        $codeKey = WPSFC_Utils::norm_header('Status Code');
        $redirKey = WPSFC_Utils::norm_header('Redirect URL');

        foreach ([$addrKey, $codeKey] as $k) {
            if (!isset($h[$k])) throw new RuntimeException("Status CSV missing required column: {$k}");
        }

        $map = [];

        while (true) {
            $row = $csv->readAssoc();
            if ($row === null) break;

            $address = trim($row[$addrKey] ?? '');
            if ($address === '') continue;

            $code = (int) trim($row[$codeKey] ?? '0');
            $redir = isset($h[$redirKey]) ? trim($row[$redirKey] ?? '') : '';

            $isImage = WPSFC_Utils::is_image_url($address);
            $action = null;

            // 30x: replace
            if (in_array($code, [301,302,307,308], true)) {
                if ($redir !== '') $action = self::ACT_REPLACE;
            } elseif ($code === 404) {
                $action = $isImage ? self::ACT_REMOVE_IMG : self::ACT_DEHREF;
            } elseif ($code >= 500 && $code <= 599) {
                $action = $isImage ? self::ACT_REMOVE_IMG : self::ACT_DEHREF;
            } else {
                continue;
            }

            if ($action === null) continue;

            $key = WPSFC_Utils::normalize_url_key($address);
            $map[$key] = [
                'action' => $action,
                'status_code' => $code,
                'redirect_url' => $redir,
                'is_image' => $isImage,
                'address_original' => $address,
                'address_variants' => WPSFC_Utils::url_variants($address),
                'redirect_variants' => ($action === self::ACT_REPLACE && $redir !== '') ? WPSFC_Utils::url_variants($redir) : [],
            ];

            // Add trailing slash alternate key too
            $alt = (substr($key, -1) === '/') ? rtrim($key, '/') : ($key . '/');
            $map[$alt] = $map[$key];
        }

        return $map;
    }

    private function replace_url_in_html(string $html, array $fromVariants, array $toVariants): string {
        // First: replace in href/src/srcset attributes conservatively
        foreach ($fromVariants as $from) {
            foreach ($toVariants as $to) {
                if ($from === $to) continue;
                $html = str_replace($from, $to, $html);
            }
        }

        return $html;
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

    private function dehref_links(string $html, array $urlVariants): string {
        // Process <a ...> tags and remove href if it contains any variant
        $pattern = '~<a\b[^>]*>~is';
        return preg_replace_callback($pattern, function($m) use ($urlVariants) {
            $tag = $m[0];
            $hit = false;
            foreach ($urlVariants as $u) {
                if ($u === '') continue;
                if (stripos($tag, $u) !== false) { $hit = true; break; }
                // also check html escaped variant quickly
                $u2 = str_replace('&', '&amp;', $u);
                if ($u2 !== $u && stripos($tag, $u2) !== false) { $hit = true; break; }
            }
            if (!$hit) return $tag;

            // Remove href=... (quoted or unquoted)
            $tag2 = preg_replace('~\s+href\s*=\s*(["\']).*?\1~is', '', $tag);
            $tag2 = preg_replace('~\s+href\s*=\s*[^\s>]+~is', '', $tag2);
            return $tag2;
        }, $html);
    }

    private function remove_img_and_figure(string $html, array $urlVariants): string {
        foreach ($urlVariants as $u) {
            $uQuoted = preg_quote($u, '~');

            // Remove <figure> that contains an img referencing u in src/srcset
            $patternFigure = '~<figure\b[^>]*>.*?<img\b[^>]*(?:\bsrc\s*=\s*(["\'])[^"\']*' . $uQuoted . '[^"\']*\1|\bsrc\s*=\s*[^>\s]*' . $uQuoted . '[^>\s]*|\bsrcset\s*=\s*(["\']).*?' . $uQuoted . '.*?\2)[^>]*>.*?</figure>~is';
            $html = preg_replace($patternFigure, '', $html);

            // Remove remaining <img> tags referencing u
            $patternImg = '~<img\b[^>]*(?:\bsrc\s*=\s*(["\'])[^"\']*' . $uQuoted . '[^"\']*\1|\bsrc\s*=\s*[^>\s]*' . $uQuoted . '[^>\s]*|\bsrcset\s*=\s*(["\']).*?' . $uQuoted . '.*?\2)[^>]*>~is';
            $html = preg_replace($patternImg, '', $html);
        }

        // cleanup empty figures
        $html = preg_replace('~<figure\b[^>]*>\s*</figure>~is', '', $html);
        return $html;
    }

    private function process_term_descriptions(array $statusMap): void {
        global $wpdb;

        // Deduplicate actions by original address (statusMap can include trailing-slash aliases).
        $actions = [];
        foreach ($statusMap as $a) {
            $addr = $a['address_original'] ?? '';
            if (!$addr) continue;
            $actions[$addr] = $a;
        }
        if (empty($actions)) return;

        $taxonomies = get_taxonomies(['public' => true], 'names');
        if (empty($taxonomies)) return;

        $tax_in = implode("','", array_map('esc_sql', $taxonomies));

        $limit = 300;
        $lastTermTaxonomyId = 0;

        $terms_touched = 0;
        $terms_updated = 0;
        $replace_hits = 0;
        $remove_img_hits = 0;
        $dehref_hits = 0;

        while (true) {
            $rows = $wpdb->get_results(
                "SELECT tt.term_taxonomy_id, tt.taxonomy, tt.description
                 FROM {$wpdb->term_taxonomy} tt
                 WHERE tt.term_taxonomy_id > " . (int)$lastTermTaxonomyId . "
                   AND tt.description <> ''
                   AND tt.taxonomy IN ('{$tax_in}')
                 ORDER BY tt.term_taxonomy_id ASC
                 LIMIT " . (int)$limit,
                ARRAY_A
            );

            if (empty($rows)) break;

            foreach ($rows as $r) {
                $tt_id = (int)$r['term_taxonomy_id'];
                $lastTermTaxonomyId = $tt_id;
                $desc_old = (string)$r['description'];
                $desc_new = $desc_old;

                foreach ($actions as $a) {
                    $from = (string)($a['address_original'] ?? '');
                    if ($from === '') continue;

                    // Quick precheck to avoid work
                    if (stripos($desc_new, $from) === false && stripos($desc_new, str_replace('&', '&amp;', $from)) === false) {
                        // also check without scheme quickly
                        $from_no_scheme = preg_replace('~^https?://~i', '', $from);
                        if ($from_no_scheme && stripos($desc_new, $from_no_scheme) === false) {
                            continue;
                        }
                    }

                    $variants = $a['address_variants'] ?? WPSFC_Utils::url_variants($from);
                    $before = $desc_new;

                    if (($a['action'] ?? '') === self::ACT_REPLACE) {
                        $toVariants = $a['redirect_variants'] ?? [];
                        if (!empty($toVariants)) {
                            $desc_new = $this->replace_url_in_html($desc_new, $variants, $toVariants);
                            if ($desc_new !== $before) $replace_hits++;
                        }
                    } elseif (($a['action'] ?? '') === self::ACT_REMOVE_IMG) {
                        $desc_new = $this->remove_img_and_figure($desc_new, $variants);
                        if ($desc_new !== $before) $remove_img_hits++;
                    } elseif (($a['action'] ?? '') === self::ACT_DEHREF) {
                        $desc_new = $this->dehref_links($desc_new, $variants);
                        if ($desc_new !== $before) $dehref_hits++;
                    }
                }

                if ($desc_new !== $desc_old) {
                    $terms_touched++;
                    if (!empty($this->runtime['dry_run'])) {
                        if (!empty($this->runtime['verbose'])) {
                            $this->log("DRY-RUN would update term_taxonomy_id={$tt_id} taxonomy={$r['taxonomy']}");
                        }
                        $terms_updated++;
                    } else {
                        $res = $wpdb->update(
                            $wpdb->term_taxonomy,
                            ['description' => $desc_new],
                            ['term_taxonomy_id' => $tt_id],
                            ['%s'],
                            ['%d']
                        );
                        if ($res !== false && $res > 0) {
                            $terms_updated++;
                            if (!empty($this->runtime['verbose'])) {
                                $this->log("Updated term_taxonomy_id={$tt_id} taxonomy={$r['taxonomy']}");
                            }
                        }
                    }
                }
            }

            if (count($rows) < $limit) break;
        }

        $this->log(
            "Term descriptions scan done. terms_touched={$terms_touched} terms_updated={$terms_updated} " .
            "replace_hits={$replace_hits} remove_img_hits={$remove_img_hits} dehref_hits={$dehref_hits}"
        );
    }
}
