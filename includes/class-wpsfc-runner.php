<?php
if (!defined('ABSPATH')) exit;

class WPSFC_Runner {
    private const AUTO_CHECKPOINT_EVERY = 10; // batches
    private const AUTO_LOCK_REFRESH_EVERY = 30; // seconds

    private $task_key;
    private $batch;
    private $dry_run;
    private $resume;
    private $force;
    private $verbose;
    private $log_path;
    private $lock_ttl;

    private $lock_option;
    private $checkpoint_option;
    private $lock_token;
    private $lock_acquired = false;

    public function __construct(array $cfg) {
        $this->task_key = (string)($cfg['task_key'] ?? 'task');
        $this->batch    = max(1, (int)($cfg['batch'] ?? 200));
        $this->dry_run  = !empty($cfg['dry_run']);
        $this->resume   = !empty($cfg['resume']);
        $this->force    = !empty($cfg['force']);
        $this->verbose = !empty($cfg['verbose']);
        $this->log_path = (string)($cfg['log_path'] ?? '');
        $this->lock_ttl = max(60, (int)($cfg['lock_ttl'] ?? 3600));
        $this->lock_token = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('wpsfc_', true);

        $this->lock_option       = 'wpsfc_lock_' . $this->task_key;
        $this->checkpoint_option = 'wpsfc_checkpoint_' . $this->task_key;
    }

    public function run($task): void {
        if (!$this->acquire_lock($this->force)) {
            WP_CLI::error('Task is locked (already running). Use --force to override stale lock.');
        }
        $this->lock_acquired = true;

        register_shutdown_function(function () {
            $err = error_get_last();
            if (!$this->lock_acquired) {
                return;
            }
            if ($err && in_array((int)$err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                $this->release_lock();
            }
        });

        if (!$this->log_path) {
            $this->log_path = $this->build_default_log_path();
        }

        $start = microtime(true);
        try {
            $checkpoint = 0;
            if ($this->resume) {
                $checkpoint = (int) get_option($this->checkpoint_option, 0);
                $this->log("Resume enabled. Starting from byte offset: {$checkpoint}");
            } else {
                update_option($this->checkpoint_option, 0, false);
            }

            $task->set_runtime([
                'dry_run' => $this->dry_run,
                'verbose' => $this->verbose,
                'log'     => fn(string $m) => $this->log($m),
                'batch'   => $this->batch,
            ]);

            $batchCounter = 0;
            $latestCheckpoint = $checkpoint;
            $lastLockRefreshAt = time();

            $task->process_streaming($checkpoint, $this->batch, function(array $progress, int $newCheckpoint) use (&$batchCounter, &$latestCheckpoint, &$lastLockRefreshAt) {
                $batchCounter++;
                $latestCheckpoint = $newCheckpoint;

                if (($batchCounter % self::AUTO_CHECKPOINT_EVERY) === 0) {
                    update_option($this->checkpoint_option, $newCheckpoint, false);
                }

                $msg = "Batch done | checkpoint={$newCheckpoint}";
                foreach ($progress as $k => $v) {
                    $msg .= " {$k}={$v}";
                }
                $this->log($msg);

                if ((time() - $lastLockRefreshAt) >= self::AUTO_LOCK_REFRESH_EVERY) {
                    $this->refresh_lock();
                    $lastLockRefreshAt = time();
                }
            });

            update_option($this->checkpoint_option, $latestCheckpoint, false);

            $elapsed = round(microtime(true) - $start, 2);
            $this->log("Finished in {$elapsed}s");
            WP_CLI::success("Done in {$elapsed}s. See logs for details.");
        } catch (Throwable $e) {
            $this->log("FATAL: " . $e->getMessage());
            WP_CLI::error($e->getMessage());
        } finally {
            $this->release_lock();
        }
    }

    private function acquire_lock(bool $force = false): bool {
        $now = time();
        $lock = get_option($this->lock_option, []);
        if (!$force && is_array($lock) && !empty($lock['expires']) && (int)$lock['expires'] > $now) {
            return false;
        }
        update_option($this->lock_option, [
            'expires' => $now + $this->lock_ttl,
            'pid'     => function_exists('getmypid') ? getmypid() : 0,
            'at'      => $now,
            'token'   => $this->lock_token,
        ], false);
        return true;
    }

    private function refresh_lock(): void {
        $lock = get_option($this->lock_option, []);
        if (is_array($lock) && isset($lock['token']) && $lock['token'] !== $this->lock_token) {
            return;
        }
        if (!is_array($lock)) $lock = [];
        $lock['expires'] = time() + $this->lock_ttl;
        $lock['token'] = $this->lock_token;
        update_option($this->lock_option, $lock, false);
    }

    private function release_lock(): void {
        $lock = get_option($this->lock_option, []);
        if (is_array($lock) && !empty($lock['token']) && $lock['token'] !== $this->lock_token) {
            return;
        }
        delete_option($this->lock_option);
        $this->lock_acquired = false;
    }

    private function build_default_log_path(): string {
        $base = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
        $dir = rtrim($base, '/') . '/uploads/wpsfc/logs';
        if (!file_exists($dir)) {
            wp_mkdir_p($dir);
        }
        $stamp = date('Ymd_His');
        $task = preg_replace('/[^a-z0-9\\-]+/i', '-', strtolower($this->task_key));
        $task = trim($task, '-');
        if ($task === '') {
            $task = 'task';
        }
        return $dir . '/' . $task . '-' . $stamp . '.log';
    }

    private function log(string $msg): void {
        $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg;
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::log($line);
        }
        if ($this->log_path) {
            @file_put_contents($this->log_path, $line . PHP_EOL, FILE_APPEND);
        }
    }
}
