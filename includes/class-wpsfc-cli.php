<?php
if (!defined('ABSPATH')) exit;

class WPSFC_CLI {

    public static function register(): void {
        $common_flags = [
            [
                'type' => 'assoc',
                'name' => 'batch',
                'optional' => true,
            ],
            [
                'type' => 'flag',
                'name' => 'resume',
                'optional' => true,
            ],
            [
                'type' => 'flag',
                'name' => 'force',
                'optional' => true,
            ],
            [
                'type' => 'flag',
                'name' => 'dry-run',
                'optional' => true,
            ],
            [
                'type' => 'flag',
                'name' => 'verbose',
                'optional' => true,
            ],
        ];

        WP_CLI::add_command('wpsfc status-code', [__CLASS__, 'cmd_status_code'], [
            'synopsis' => array_merge([
                [ 'type' => 'assoc', 'name' => 'status-csv', 'optional' => false ],
                [ 'type' => 'assoc', 'name' => 'inlinks-csv', 'optional' => false ],
            ], $common_flags),
        ]);

        $multiSynopsis = array_merge([
            [ 'type' => 'assoc', 'name' => 'csv', 'optional' => false ],
        ], $common_flags);

        WP_CLI::add_command('wpsfc multi-h1', [__CLASS__, 'cmd_multi_h1'], [
            'synopsis' => $multiSynopsis,
        ]);

        WP_CLI::add_command('wpsfc missing-alt', [__CLASS__, 'cmd_missing_alt'], [
            'synopsis' => array_merge([
                [ 'type' => 'assoc', 'name' => 'csv', 'optional' => false ],
            ], $common_flags),
        ]);

        WP_CLI::add_command('wpsfc missing-sizes', [__CLASS__, 'cmd_missing_sizes'], [
            'synopsis' => array_merge([
                [ 'type' => 'assoc', 'name' => 'csv', 'optional' => false ],
            ], $common_flags),
        ]);
    }

    public static function cmd_status_code(array $args, array $assoc): void {
        $status = $assoc['status-csv'] ?? '';
        $inlinks = $assoc['inlinks-csv'] ?? '';
        if (!$status || !file_exists($status)) WP_CLI::error('Missing --status-csv');
        if (!$inlinks || !file_exists($inlinks)) WP_CLI::error('Missing --inlinks-csv');

        $runner = new WPSFC_Runner([
            'task_key' => 'status-code',
            'batch' => (int)($assoc['batch'] ?? 500),
            'dry_run' => isset($assoc['dry-run']),
            'resume' => isset($assoc['resume']),
            'force' => isset($assoc['force']),
            'verbose' => isset($assoc['verbose']),
        ]);

        $task = new WPSFC_Task_Status_Code($status, $inlinks);
        $runner->run($task);
    }

    public static function cmd_multi_h1(array $args, array $assoc): void {
        $csv = $assoc['csv'] ?? '';
        if (!$csv || !file_exists($csv)) WP_CLI::error('Missing --csv');

        $runner = new WPSFC_Runner([
            'task_key' => 'multi-h1',
            'batch' => (int)($assoc['batch'] ?? 500),
            'dry_run' => isset($assoc['dry-run']),
            'resume' => isset($assoc['resume']),
            'force' => isset($assoc['force']),
            'verbose' => isset($assoc['verbose']),
        ]);

        $task = new WPSFC_Task_Multi_H1($csv);
        $runner->run($task);
    }

    public static function cmd_missing_alt(array $args, array $assoc): void {
        $csv = $assoc['csv'] ?? '';
        if (!$csv || !file_exists($csv)) WP_CLI::error('Missing --csv');

        $runner = new WPSFC_Runner([
            'task_key' => 'missing-alt',
            'batch' => (int)($assoc['batch'] ?? 1000),
            'dry_run' => isset($assoc['dry-run']),
            'resume' => isset($assoc['resume']),
            'force' => isset($assoc['force']),
            'verbose' => isset($assoc['verbose']),
        ]);

        $task = new WPSFC_Task_Missing_Alt($csv);
        $runner->run($task);
    }

    public static function cmd_missing_sizes(array $args, array $assoc): void {
        $csv = $assoc['csv'] ?? '';
        if (!$csv || !file_exists($csv)) WP_CLI::error('Missing --csv');

        $runner = new WPSFC_Runner([
            'task_key' => 'missing-sizes',
            'batch' => (int)($assoc['batch'] ?? 1000),
            'dry_run' => isset($assoc['dry-run']),
            'resume' => isset($assoc['resume']),
            'force' => isset($assoc['force']),
            'verbose' => isset($assoc['verbose']),
        ]);

        $task = new WPSFC_Task_Missing_Sizes($csv);
        $runner->run($task);
    }
}