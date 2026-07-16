<?php
if (!defined('ABSPATH')) exit;

class WPSFC_Admin {

    const OPT_FILES = 'wpsfc_admin_files';

    public static function get_monitored_dir(): string {
        if (defined('WPSFC_MONITORED_DIR') && WPSFC_MONITORED_DIR) {
            return rtrim(WPSFC_MONITORED_DIR, '/');
        }

        $wp_content = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
        $dir = rtrim($wp_content, '/') . '/uploads/wpsfc/files';
        $dir = apply_filters('wpsfc_monitored_dir', $dir);

        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        return rtrim($dir, '/');
    }

    public static function register_menu(): void {
        add_management_page(
            __('WP Screaming Frog Spider Cleaner', 'wpsfc'),
            __('WP Screaming Frog Spider Cleaner', 'wpsfc'),
            'manage_options',
            'wpsfc',
            [__CLASS__, 'render_page']
        );
    }

    private static function list_csv_files(string $dir): array {
        $files = glob($dir . '/*.csv');
        if (!$files) return [];
        usort($files, function ($a, $b) {
            return filemtime($b) <=> filemtime($a);
        });
        return $files;
    }

    private static function save_last_selection(array $sel): void {
        update_option(self::OPT_FILES, $sel, false);
    }

    private static function get_last_selection(): array {
        $v = get_option(self::OPT_FILES, []);
        return is_array($v) ? $v : [];
    }

    private static function get_log_dir(): string {
        $base = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
        $logDir = rtrim($base, '/') . '/uploads/wpsfc/logs';
        if (!file_exists($logDir)) {
            wp_mkdir_p($logDir);
        }
        return $logDir;
    }

    private static function get_latest_log_path(string $task): string {
        $files = glob(self::get_log_dir() . '/' . $task . '-*.log');
        if (!$files) return '';
        usort($files, function ($a, $b) {
            return filemtime($b) <=> filemtime($a);
        });
        return $files[0];
    }

    private static function build_command(string $task, array $sel): string {
        if ($task === 'status-code') {
            if (empty($sel['status_csv']) || empty($sel['inlinks_csv'])) return '';
            return "wp wpsfc status-code"
                . " --status-csv=" . escapeshellarg($sel['status_csv'])
                . " --inlinks-csv=" . escapeshellarg($sel['inlinks_csv'])
                . " --batch=2000 --dry-run";
        }

        if ($task === 'multi-h1') {
            if (empty($sel['multi_h1_csv'])) return '';
            return "wp wpsfc multi-h1"
                . " --csv=" . escapeshellarg($sel['multi_h1_csv'])
                . " --batch=2000 --dry-run";
        }

        if ($task === 'missing-alt') {
            if (empty($sel['missing_alt_csv'])) return '';
            return "wp wpsfc missing-alt"
                . " --csv=" . escapeshellarg($sel['missing_alt_csv'])
                . " --batch=3000 --dry-run";
        }

        if ($task === 'missing-sizes') {
            if (empty($sel['missing_sizes_csv'])) return '';
            return "wp wpsfc missing-sizes"
                . " --csv=" . escapeshellarg($sel['missing_sizes_csv'])
                . " --batch=3000 --dry-run";
        }

        return '';
    }

    private static function handle_csv_upload(): array {
        if (empty($_FILES['wpsfc_csv']['name'])) {
            return [];
        }
        if (!current_user_can('manage_options')) {
            return ['type' => 'error', 'msg' => __('Permission denied.', 'wpsfc')];
        }
        check_admin_referer('wpsfc_upload', 'wpsfc_upload_nonce');

        $file = $_FILES['wpsfc_csv'];

        if (!empty($file['error']) && (int) $file['error'] !== UPLOAD_ERR_OK) {
            return ['type' => 'error', 'msg' => sprintf(__('Upload failed (code %d).', 'wpsfc'), (int) $file['error'])];
        }

        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if ($ext !== 'csv') {
            return ['type' => 'error', 'msg' => __('Only .csv files are allowed.', 'wpsfc')];
        }

        if (!function_exists('wp_handle_upload')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        $dir = self::get_monitored_dir();

        // Redireciona o destino do wp_handle_upload para a pasta monitorada,
        // sem subpastas por ano/mes e sem associar a biblioteca de midia.
        $override_dir = function (array $dirs) use ($dir): array {
            $dirs['path']   = $dir;
            $dirs['url']    = '';
            $dirs['subdir'] = '';
            return $dirs;
        };

        add_filter('upload_dir', $override_dir);
        $result = wp_handle_upload($file, [
            'test_form' => false,
            'test_type' => false,
        ]);
        remove_filter('upload_dir', $override_dir);

        if (!is_array($result) || isset($result['error'])) {
            $err = (is_array($result) && isset($result['error'])) ? $result['error'] : __('Unknown upload error.', 'wpsfc');
            return ['type' => 'error', 'msg' => (string) $err];
        }

        return ['type' => 'success', 'msg' => sprintf(__('File uploaded: %s', 'wpsfc'), basename((string) $result['file']))];
    }

    public static function render_page(): void {
        if (!current_user_can('manage_options')) return;

        $dir = self::get_monitored_dir();
        $uploadNotice = self::handle_csv_upload();
        $files = self::list_csv_files($dir);
        $last = self::get_last_selection();

        $msg = '';
        $task = $last['task'] ?? 'status-code';

        if (!empty($_POST['wpsfc_generate']) && check_admin_referer('wpsfc_generate', 'wpsfc_nonce')) {
            $task = sanitize_text_field($_POST['task'] ?? 'status-code');

            $sel = [
                'task' => $task,
                'status_csv' => sanitize_text_field($_POST['status_csv'] ?? ''),
                'inlinks_csv' => sanitize_text_field($_POST['inlinks_csv'] ?? ''),
                'multi_h1_csv' => sanitize_text_field($_POST['multi_h1_csv'] ?? ''),
                'missing_alt_csv' => sanitize_text_field($_POST['missing_alt_csv'] ?? ''),
                'missing_sizes_csv' => sanitize_text_field($_POST['missing_sizes_csv'] ?? ''),
            ];

            foreach ($sel as $k => $v) {
                if ($k === 'task') continue;
                if ($v === '__none__') $sel[$k] = '';
            }

            self::save_last_selection($sel);
            $last = $sel;
            $msg = __('Selection saved. Copy the generated command below.', 'wpsfc');
        }

        $command = self::build_command($task, $last);
?>
        <div class="wrap">
            <h1><?php esc_html_e('WP SF Spider Cleaner', 'wpsfc'); ?></h1>
            <p>
                <?php echo wp_kses(
                    __('This plugin runs cleanup routines based on the tasks available in the selector below, using CSV files exported from Screaming Frog SEO Spider. The routines run <strong>exclusively via WP-CLI</strong> (no HTTP requests) to ensure the performance needed on sites of any size. Here you only select the files and generate the command.', 'wpsfc'),
                    ['strong' => []]
                ); ?>
            </p>

            <?php if ($msg): ?>
                <div class="notice notice-success">
                    <p><?php echo esc_html($msg); ?></p>
                </div>
            <?php endif; ?>

            <hr />
            <h2><?php esc_html_e('Import CSV files', 'wpsfc'); ?></h2>
            <p> <?php esc_html_e('Monitored folder (upload files via FTP or use the field below to send them):', 'wpsfc'); ?> <code><?php echo esc_html($dir); ?></code> </p>

            <?php if (!empty($uploadNotice['type'])): ?>
                <div class="notice notice-<?php echo $uploadNotice['type'] === 'success' ? 'success' : 'error'; ?>">
                    <p><?php echo esc_html($uploadNotice['msg']); ?></p>
                </div>
            <?php endif; ?>

            <form method="post" enctype="multipart/form-data" style="margin-bottom:16px;">
                <?php wp_nonce_field('wpsfc_upload', 'wpsfc_upload_nonce'); ?>
                <input type="file" name="wpsfc_csv" accept=".csv" required />
                <button type="submit" class="button button-secondary" name="wpsfc_upload" value="1">
                    <?php esc_html_e('Upload CSV', 'wpsfc'); ?>
                </button>
                <p class="description"><?php echo wp_kses(__('Only <code>.csv</code> files. The file will be saved in the monitored folder above.', 'wpsfc'), ['code' => []]); ?></p>
            </form>

            <h2><?php esc_html_e('Generate WP-CLI command', 'wpsfc'); ?></h2>

            <?php if (empty($files)): ?>
                <div class="notice notice-warning">
                    <p><?php echo wp_kses(sprintf(__('No <code>.csv</code> file found in %s.', 'wpsfc'), '<code>' . esc_html($dir) . '</code>'), ['code' => []]); ?></p>
                </div>
            <?php endif; ?>

            <form method="post">
                <?php wp_nonce_field('wpsfc_generate', 'wpsfc_nonce'); ?>

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="task"><?php esc_html_e('Choose the task', 'wpsfc'); ?></label></th>
                        <td>
                            <select name="task" id="task">
                                <option value="status-code" <?php selected($task, 'status-code'); ?>>
                                    <?php esc_html_e('Status Code (30x replace, 404/5xx remove img/dehref)', 'wpsfc'); ?>
                                </option>
                                <option value="multi-h1" <?php selected($task, 'multi-h1'); ?>>
                                    <?php esc_html_e('Multiple H1 (convert content H1 to H2)', 'wpsfc'); ?>
                                </option>
                                <option value="missing-alt" <?php selected($task, 'missing-alt'); ?>>
                                    <?php esc_html_e('Images without ALT (fill ALT with file name)', 'wpsfc'); ?>
                                </option>
                                <option value="missing-sizes" <?php selected($task, 'missing-sizes'); ?>>
                                    <?php esc_html_e('Images without width/height (fill size)', 'wpsfc'); ?>
                                </option>
                            </select>
                        </td>
                    </tr>
                </table>

                <div id="task-status-code" class="wpsfc-task-box" style="margin-top:12px;">
                    <h3><?php esc_html_e('Status Code', 'wpsfc'); ?></h3>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="status_csv"><?php esc_html_e('Status CSV', 'wpsfc'); ?></label></th>
                            <td>
                                <select name="status_csv" id="status_csv">
                                    <option value="__none__"><?php esc_html_e('Select...', 'wpsfc'); ?></option>
                                    <?php foreach ($files as $f): ?>
                                        <option value="<?php echo esc_attr($f); ?>" <?php selected($last['status_csv'] ?? '', $f); ?>>
                                            <?php echo esc_html(basename($f)); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description"><?php esc_html_e('CSV with columns such as: Address, Status Code, Redirect URL...', 'wpsfc'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="inlinks_csv"><?php esc_html_e('Inlinks CSV', 'wpsfc'); ?></label></th>
                            <td>
                                <select name="inlinks_csv" id="inlinks_csv">
                                    <option value="__none__"><?php esc_html_e('Select...', 'wpsfc'); ?></option>
                                    <?php foreach ($files as $f): ?>
                                        <option value="<?php echo esc_attr($f); ?>" <?php selected($last['inlinks_csv'] ?? '', $f); ?>>
                                            <?php echo esc_html(basename($f)); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description"><?php esc_html_e('CSV with columns such as: Source, Destination...', 'wpsfc'); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <div id="task-multi-h1" class="wpsfc-task-box" style="margin-top:12px;">
                    <h3><?php esc_html_e('Multiple H1', 'wpsfc'); ?></h3>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="multi_h1_csv"><?php esc_html_e('CSV', 'wpsfc'); ?></label></th>
                            <td>
                                <select name="multi_h1_csv" id="multi_h1_csv">
                                    <option value="__none__"><?php esc_html_e('Select...', 'wpsfc'); ?></option>
                                    <?php foreach ($files as $f): ?>
                                        <option value="<?php echo esc_attr($f); ?>" <?php selected($last['multi_h1_csv'] ?? '', $f); ?>>
                                            <?php echo esc_html(basename($f)); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description"><?php esc_html_e('CSV with main column: Address...', 'wpsfc'); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <div id="task-missing-alt" class="wpsfc-task-box" style="margin-top:12px;">
                    <h3><?php esc_html_e('Images without ALT', 'wpsfc'); ?></h3>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="missing_alt_csv"><?php esc_html_e('CSV', 'wpsfc'); ?></label></th>
                            <td>
                                <select name="missing_alt_csv" id="missing_alt_csv">
                                    <option value="__none__"><?php esc_html_e('Select...', 'wpsfc'); ?></option>
                                    <?php foreach ($files as $f): ?>
                                        <option value="<?php echo esc_attr($f); ?>" <?php selected($last['missing_alt_csv'] ?? '', $f); ?>>
                                            <?php echo esc_html(basename($f)); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description"><?php esc_html_e('CSV with columns: Source, Destination, Alt Text', 'wpsfc'); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <div id="task-missing-sizes" class="wpsfc-task-box" style="margin-top:12px;">
                    <h3><?php esc_html_e('Images without width/height', 'wpsfc'); ?></h3>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="missing_sizes_csv"><?php esc_html_e('CSV', 'wpsfc'); ?></label></th>
                            <td>
                                <select name="missing_sizes_csv" id="missing_sizes_csv">
                                    <option value="__none__"><?php esc_html_e('Select...', 'wpsfc'); ?></option>
                                    <?php foreach ($files as $f): ?>
                                        <option value="<?php echo esc_attr($f); ?>" <?php selected($last['missing_sizes_csv'] ?? '', $f); ?>>
                                            <?php echo esc_html(basename($f)); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description"><?php esc_html_e('CSV with columns: From, To, Path Type (optional)', 'wpsfc'); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <p>
                    <button type="submit" class="button button-primary" name="wpsfc_generate" value="1">
                        <?php esc_html_e('Generate command', 'wpsfc'); ?>
                    </button>
                </p>
            </form>

            <h3><?php esc_html_e('Generated command (dry-run)', 'wpsfc'); ?></h3>
            <p class="description"><?php echo wp_kses(__('Remove <code>--dry-run</code> once you are satisfied with the log.', 'wpsfc'), ['code' => []]); ?></p>
            <code style="display:block;white-space:pre-wrap;padding:10px;border:1px solid #ccd0d4;background:#fff;"><?php echo esc_html(trim($command) ?: __('Select the task and the CSVs and click "Generate command".', 'wpsfc')); ?></code>

            <h3 style="margin-top:16px;"><?php esc_html_e('Command parameters', 'wpsfc'); ?></h3>
            <p class="description"><?php esc_html_e('Quick summary to tune performance and safety before running in production.', 'wpsfc'); ?></p>
            <ul style="list-style:disc;margin-left:20px;">
                <li><?php echo wp_kses(__('<code>--dry-run</code>: simulates execution without writing to the database.', 'wpsfc'), ['code' => []]); ?></li>
                <li><?php echo wp_kses(__('<code>--resume</code>: resumes from the last saved checkpoint.', 'wpsfc'), ['code' => []]); ?></li>
                <li><?php echo wp_kses(__('<code>--force</code>: ignores an existing lock and restarts the task.', 'wpsfc'), ['code' => []]); ?></li>
                <li><?php echo wp_kses(__('<code>--batch=&lt;n&gt;</code>: number of CSV rows per batch (higher = more throughput and more memory).', 'wpsfc'), ['code' => []]); ?></li>
                <li><?php echo wp_kses(__('<code>--verbose</code>: detailed log per updated item (more log IO).', 'wpsfc'), ['code' => []]); ?></li>
            </ul>
            <p class="description"><?php esc_html_e('Checkpoint and lock refresh are automatic internally (no command parameters required).', 'wpsfc'); ?></p>

            <p><strong><?php esc_html_e('Parameters per task', 'wpsfc'); ?></strong></p>
            <ul style="list-style:disc;margin-left:20px;">
                <li><?php echo wp_kses(__('<code>status-code</code>: <code>--status-csv</code> and <code>--inlinks-csv</code> required.', 'wpsfc'), ['code' => []]); ?></li>
                <li><?php echo wp_kses(__('<code>multi-h1</code>: <code>--csv</code> required (processes all CSV rows).', 'wpsfc'), ['code' => []]); ?></li>
                <li><?php echo wp_kses(__('<code>missing-alt</code>: <code>--csv</code> required.', 'wpsfc'), ['code' => []]); ?></li>
                <li><?php echo wp_kses(__('<code>missing-sizes</code>: <code>--csv</code> required.', 'wpsfc'), ['code' => []]); ?></li>
            </ul>

            <hr />

            <h2><?php esc_html_e('Logs (quick view)', 'wpsfc'); ?></h2>
            <p><?php echo wp_kses(__('Shows the tail of the most recent log for each task in <code>wp-content/uploads/wpsfc/logs/</code>.', 'wpsfc'), ['code' => []]); ?></p>

            <?php
            $logs = [
                'status-code' => self::get_latest_log_path('status-code'),
                'multi-h1' => self::get_latest_log_path('multi-h1'),
                'missing-alt' => self::get_latest_log_path('missing-alt'),
                'missing-sizes' => self::get_latest_log_path('missing-sizes'),
            ];

            foreach ($logs as $k => $p) {
                echo '<h3>' . esc_html($k) . '</h3>';
                if (!empty($p)) echo '<p><code>' . esc_html($p) . '</code></p>';
                $tail = WPSFC_Utils::tail_file($p, 120);
                if ($tail) {
                    echo '<pre style="background:#111;color:#ddd;padding:12px;max-height:320px;overflow:auto;">' . esc_html($tail) . '</pre>';
                } else {
                    echo '<p><em>' . esc_html__('No log yet.', 'wpsfc') . '</em></p>';
                }
            }
            ?>

        </div>

        <script>
            (function() {
                function toggleBoxes() {
                    var taskSel = document.getElementById('task');
                    if (!taskSel) return;
                    var task = taskSel.value;
                    ['status-code', 'multi-h1', 'missing-alt', 'missing-sizes'].forEach(function(k) {
                        var el = document.getElementById('task-' + k);
                        if (!el) return;
                        el.style.display = (k === task) ? 'block' : 'none';
                    });
                }
                document.addEventListener('DOMContentLoaded', function() {
                    var t = document.getElementById('task');
                    if (t) t.addEventListener('change', toggleBoxes);
                    toggleBoxes();
                });
            })();
        </script>
<?php
    }
}
