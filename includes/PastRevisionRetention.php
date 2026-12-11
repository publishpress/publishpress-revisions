<?php

namespace PublishPress\Revisions;

\defined('ABSPATH') || exit;

final class PastRevisionRetention {
    const OPTION = 'rvy_max_revision_days';
    const DAILY = 'rvy_past_revision_retention_daily';
    const BATCH = 'rvy_past_revision_retention_batch';
    const GROUP = 'revisionary-past-revision-retention';
    const BATCH_SIZE = 50;

    public static function init() {
        add_filter('sanitize_option_' . self::OPTION, [__CLASS__, 'sanitizeDays']);
        add_action('add_option_' . self::OPTION, [__CLASS__, 'settingChanged'], 10, 0);
        add_action('update_option_' . self::OPTION, [__CLASS__, 'settingChanged'], 10, 0);
        add_action('delete_option_' . self::OPTION, [__CLASS__, 'settingChanged'], 10, 0);
        add_action('action_scheduler_ensure_recurring_actions', [__CLASS__, 'syncSchedule']);
        add_action(self::DAILY, [__CLASS__, 'start']);
        add_action(self::BATCH, [__CLASS__, 'processBatch'], 10, 3);
        add_action('admin_post_rvy_process_past_revision_retention', [__CLASS__, 'processNow']);
    }

    public static function sanitizeDays($value) {
        if (!is_scalar($value) || !preg_match('/^[0-9]+$/D', trim((string) $value))) {
            return 0;
        }

        // WordPress stores dates with a four-digit year.
        return min(365000, (int) $value);
    }

    public static function days() {
        return self::sanitizeDays(get_option(self::OPTION, 0));
    }

    public static function settingChanged() {
        if (did_action('action_scheduler_init')) {
            self::syncSchedule();
        } else {
            add_action('action_scheduler_init', [__CLASS__, 'syncSchedule']);
        }
    }

    public static function syncSchedule() {
        if (!function_exists('as_schedule_recurring_action')) {
            return;
        }

        if (!self::days()) {
            // A dedicated group also covers in-progress sweeps' pending batches.
            if (as_has_scheduled_action(self::DAILY, null, self::GROUP)
                || as_has_scheduled_action(self::BATCH, null, self::GROUP)) {
                as_unschedule_all_actions('', [], self::GROUP);
            }
        } elseif (!as_has_scheduled_action(self::DAILY, [], self::GROUP)) {
            as_schedule_recurring_action(time() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::DAILY, [], self::GROUP, true);
        }
    }

    public static function processNow() {
        if ('POST' !== sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) || !current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to process past revisions.', 'revisionary'), '', ['response' => 403]);
        }

        check_admin_referer('rvy-process-past-revision-retention');

        $queued = self::start();
        $url = add_query_arg([
            'page' => 'revisionary-settings',
            'ppr_tab' => 'archive',
            'rvy_retention_queued' => $queued ? '1' : '0',
        ], admin_url('admin.php'));
        wp_safe_redirect($url);
        exit;
    }

    private static function cutoff() {
        $days = self::days();
        return $days ? current_datetime()->modify("-{$days} days")->format('Y-m-d H:i:s') : '';
    }

    public static function start() {
        $cutoff = self::cutoff();
        if (!$cutoff || !function_exists('as_schedule_single_action')) {
            return false;
        }

        if (as_has_scheduled_action(self::BATCH, null, self::GROUP)) {
            return true;
        }

        return (bool) as_schedule_single_action(time(), self::BATCH, [$cutoff, '0000-00-00 00:00:00', 0], self::GROUP, true);
    }

    public static function processBatch($cutoff, $last_date, $last_id) {
        global $wpdb;

        // A non-zero date cursor came from the earlier post_date-based
        // traversal. Restart that one pending sweep by ID to avoid skipping
        // revisions when switching the cursor to post_modified.
        if (!empty($last_date) && '0000-00-00 00:00:00' !== $last_date) {
            $last_id = 0;
        }

        $current_cutoff = self::cutoff();
        if (!$current_cutoff) {
            return;
        }

        // A longer retention period takes effect even during a queued sweep.
        $cutoff = min($cutoff, $current_cutoff);

        // Walk the posts table by primary key so the cleanup uses the same
        // modification date shown in the Past Revisions list without sorting
        // the full revisions set by an unindexed post_modified column. Each
        // action handles at most one batch and resumes after the last ID.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_modified FROM {$wpdb->posts} FORCE INDEX (PRIMARY)
             WHERE ID > %d AND post_type = 'revision' AND post_status = 'inherit'
             AND post_modified < %s
             ORDER BY ID LIMIT %d",
            $last_id,
            $cutoff,
            self::BATCH_SIZE
        ));

        if (!$rows) {
            return;
        }

        $workflow_statuses = rvy_revision_statuses();
        foreach ($rows as $row) {
            $revision = get_post((int) $row->ID);
            if ($revision && 'revision' === $revision->post_type && 'inherit' === $revision->post_status
                && $revision->post_modified < $cutoff && !wp_is_post_autosave($revision)
                && !in_array($revision->post_mime_type, $workflow_statuses, true)) {
                wp_delete_post_revision($revision->ID);
            }
        }

        if (count($rows) === self::BATCH_SIZE && self::days()) {
            $last = end($rows);
            as_schedule_single_action(time() + 30, self::BATCH, [$cutoff, '', (int) $last->ID], self::GROUP, true);
        }
    }
}
