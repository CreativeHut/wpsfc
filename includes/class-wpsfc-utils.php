<?php
if (!defined('ABSPATH')) exit;

class WPSFC_Utils {
    private const URL_POSTID_CACHE_MAX = 50000;
    private static array $urlPostIdCache = [];

    public static function norm_header(string $h): string {
        $h = trim($h);
        // Remove BOM / zero-width chars that often come from CSV exports.
        $h = preg_replace('/^\xEF\xBB\xBF/u', '', $h);
        $h = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $h);

        if (function_exists('mb_strtolower')) {
            $h = mb_strtolower($h, 'UTF-8');
        } else {
            $h = strtolower($h);
        }

        // Ignore separators so "Status Code", "status_code", "STATUS-CODE" all match.
        $h = preg_replace('/[^\p{L}\p{N}]+/u', '', $h);
        return $h ?: '';
    }

    public static function strip_fragment(string $url): string {
        return preg_replace('~#.*$~', '', $url);
    }

    public static function strip_query(string $url): string {
        return preg_replace('~\?.*$~', '', $url);
    }

    public static function normalize_url_key(string $url): string {
        $url = trim($url);
        $url = self::strip_fragment($url);
        // do NOT strip query for matching in HTML generally; but for keys we strip query to improve joins
        $url_no_q = self::strip_query($url);

        // normalize scheme + host casing
        $parts = wp_parse_url($url_no_q);
        if (!$parts || empty($parts['host'])) {
            return rtrim($url_no_q);
        }
        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : 'https';
        $host   = strtolower($parts['host']);
        $path   = $parts['path'] ?? '';
        $path   = $path ?: '/';

        // keep trailing slash as-is here; we'll create variants elsewhere
        return $scheme . '://' . $host . $path;
    }

    public static function url_variants(string $url): array {
        $url = trim($url);
        if ($url === '') return [];

        $variants = [];

        $url = self::strip_fragment($url);
        $variants[] = $url;

        // html-escaped
        $variants[] = str_replace('&', '&amp;', $url);

        // protocol-relative
        $parts = wp_parse_url($url);
        if ($parts && !empty($parts['host'])) {
            $host = $parts['host'];
            $path = $parts['path'] ?? '';
            $query = isset($parts['query']) ? ('?' . $parts['query']) : '';
            $variants[] = 'http://' . $host . $path . $query;
            $variants[] = 'https://' . $host . $path . $query;
            $variants[] = '//' . $host . $path . $query;
        }

        // trailing slash variants (for paths)
        $u_no_frag = $url;
        $u_no_frag = self::strip_query($u_no_frag);
        if (preg_match('~^https?://~i', $u_no_frag)) {
            if (substr($u_no_frag, -1) === '/') {
                $variants[] = rtrim($u_no_frag, '/');
            } else {
                $variants[] = $u_no_frag . '/';
            }
        }

        // Try decoded variant if it changes (helps %20 etc.)
        $decoded = urldecode($url);
        if ($decoded !== $url) {
            $variants[] = $decoded;
            $variants[] = str_replace('&', '&amp;', $decoded);
        }

        // Dedup & drop empties
        $variants = array_values(array_unique(array_filter($variants, fn($v) => is_string($v) && $v !== '')));
        return $variants;
    }

    public static function is_image_url(string $url): bool {
        $u = strtolower(trim($url));
        $u = self::strip_fragment($u);
        $u = self::strip_query($u);
        $ext = pathinfo($u, PATHINFO_EXTENSION);
        if (!$ext) return false;
        $exts = ['jpg','jpeg','png','gif','webp','avif','svg','bmp','tif','tiff','ico','heic','heif','jxl'];
        return in_array(strtolower($ext), $exts, true);
    }

    public static function filename_alt_from_url(string $url): string {
        $url = trim($url);
        $url = self::strip_fragment($url);
        $url = self::strip_query($url);

        $parts = wp_parse_url($url);
        $path = $parts['path'] ?? $url;
        $base = basename($path);

        // decode common encodings but keep original case
        $base_dec = urldecode($base);

        // remove extension
        $base_dec = preg_replace('~\.[a-z0-9]{2,6}$~i', '', $base_dec);

        // remove WP size suffixes: -300x250, -1024x768, -scaled, -rotated, -e123, etc.
        $base_dec = preg_replace('~-\d{2,5}x\d{2,5}$~', '', $base_dec);
        $base_dec = preg_replace('~-(scaled|rotated)$~i', '', $base_dec);

        // replace separators with spaces
        $base_dec = str_replace(['_', '-', '+'], ' ', $base_dec);

        // collapse spaces
        $base_dec = preg_replace('~\s+~', ' ', trim($base_dec));

        return $base_dec;
    }

    public static function resolve_post_id_from_url(string $url): int {
        $url = trim($url);
        if ($url === '') return 0;

        $cacheKey = self::normalize_url_key($url);
        if ($cacheKey === '') $cacheKey = $url;
        if (array_key_exists($cacheKey, self::$urlPostIdCache)) {
            return (int) self::$urlPostIdCache[$cacheKey];
        }

        // try direct
        $pid = (int) url_to_postid($url);
        if ($pid > 0) {
            self::set_postid_cache($cacheKey, $pid);
            return $pid;
        }

        // try without trailing slash
        $pid = (int) url_to_postid(rtrim($url, '/'));
        if ($pid > 0) {
            self::set_postid_cache($cacheKey, $pid);
            return $pid;
        }

        // try adding trailing slash
        $pid = (int) url_to_postid($url . '/');
        if ($pid > 0) {
            self::set_postid_cache($cacheKey, $pid);
            return $pid;
        }

        self::set_postid_cache($cacheKey, 0);
        return 0;
    }

    private static function set_postid_cache(string $key, int $value): void {
        if (count(self::$urlPostIdCache) >= self::URL_POSTID_CACHE_MAX) {
            self::$urlPostIdCache = [];
        }
        self::$urlPostIdCache[$key] = $value;
    }

    public static function fetch_post_contents_map(array $postIds): array {
        global $wpdb;

        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds), fn($v) => $v > 0)));
        if (empty($ids)) return [];

        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $sql = $wpdb->prepare(
                "SELECT ID, post_content
                 FROM {$wpdb->posts}
                 WHERE ID IN ({$placeholders}) AND post_content <> ''",
                $chunk
            );
            $rows = $wpdb->get_results($sql, ARRAY_A);
            if (empty($rows)) continue;
            foreach ($rows as $r) {
                $out[(int)$r['ID']] = (string)$r['post_content'];
            }
        }

        return $out;
    }

    public static function tail_file(string $path, int $maxLines = 200): string {
        if (!file_exists($path) || !is_readable($path)) return '';
        $lines = @file($path, FILE_IGNORE_NEW_LINES);
        if (!$lines) return '';
        $tail = array_slice($lines, -$maxLines);
        return implode("\n", $tail);
    }
}
