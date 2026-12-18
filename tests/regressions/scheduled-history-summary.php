<?php
// Standalone CLI regression fixture for scheduling history summaries.
if ('cli' !== PHP_SAPI) exit;
defined('ABSPATH') || define('ABSPATH', dirname(__DIR__, 2) . '/');
defined('ABSPATH') || exit;

function add_action(...$args) {}
function absint($value) { return abs((int) $value); }
function wp_json_encode($value) { return json_encode($value); } // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone WordPress shim.
function get_post($revision_id) { return $GLOBALS['summary_fixture_posts'][(int) $revision_id] ?? null; }
function rvy_post_id($revision_id) { return (int) get_post($revision_id)->post_parent; }
function rvy_can_read_post($revision_id) { return 9999 !== $revision_id; }
function rvy_get_option($option) { return false; }
function rvy_in_revision_workflow($revision) { return in_array($revision->post_mime_type, ['future-revision', 'pending-revision'], true); }

class ActionScheduler_DBStore {
    public function get_status_labels() { return ['pending' => 'Pending', 'complete' => 'Complete', 'failed' => 'Failed', 'canceled' => 'Canceled']; }
    public function fetch_action($action_id) { throw new RuntimeException('List preparation must not hydrate actions.'); }
    public function query_actions($query) { throw new RuntimeException('List preparation must use compact summaries.'); }
}
class ActionScheduler {
    public static function store() { return new ActionScheduler_DBStore(); }
}

class RevisionaryHistorySummaryFixture {
    public $actionscheduler_actions = 'fixture_actions';
    public $records = [];
    public $history_queries = 0;
    public $future_queries = 0;

    public function esc_like($search) { return $search; }
    public function prepare($sql, ...$args) {
        return [$sql, count($args) === 1 && is_array($args[0]) ? $args[0] : $args];
    }
    public function get_results($query) {
        [$sql, $args] = $query;
        if (false !== strpos($sql, 'args IN (')) {
            $this->future_queries++;
            $allowed = array_slice($args, 2);
            return array_values(array_filter($this->records, static function($record) use ($allowed) {
                return in_array($record->args, $allowed, true);
            }));
        }
        $this->history_queries++;
        $records = array_values(array_filter($this->records, static function($record) use ($args) {
            return $record->status === $args[2] && strcmp($record->args, $args[3]) > 0;
        }));
        usort($records, static function($a, $b) { return strcmp($a->args, $b->args); });
        return array_slice($records, 0, 200);
    }

    public function add($revision_id, $state, $action_id, $date) {
        $this->records[] = (object) [
            'args' => wp_json_encode([$revision_id]),
            'status' => $state,
            'latest_id' => $action_id,
            'scheduled_date_gmt' => $date,
            'search_match' => 0,
        ];
    }
}

function history_summary_check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

$GLOBALS['wpdb'] = new RevisionaryHistorySummaryFixture(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone database fixture.
$GLOBALS['summary_fixture_posts'] = [
    1 => (object) ['ID' => 1, 'post_type' => 'post', 'post_status' => 'publish', 'post_mime_type' => '', 'post_parent' => 0],
];
$fixture = $GLOBALS['wpdb'];
$future_ids = range(1000, 1129);
foreach ($future_ids as $revision_id) {
    $GLOBALS['summary_fixture_posts'][$revision_id] = (object) ['ID' => $revision_id, 'post_type' => 'post', 'post_status' => 'draft', 'post_mime_type' => 'future-revision', 'post_parent' => 1];
    $fixture->add($revision_id, 'pending', $revision_id, '2030-01-02 12:00:00');
}
$history_ids = range(2000, 2229);
foreach ($history_ids as $revision_id) {
    $GLOBALS['summary_fixture_posts'][$revision_id] = (object) ['ID' => $revision_id, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_mime_type' => '', 'post_parent' => 1];
    $fixture->add($revision_id, 'complete', $revision_id, '2029-12-31 12:00:00');
}
$fixture->add(1129, 'failed', 4000, '2029-12-30 12:00:00');
$GLOBALS['summary_fixture_posts'][9999] = (object) ['ID' => 9999, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_mime_type' => '', 'post_parent' => 1];
$fixture->add(9999, 'complete', 9999, '2029-12-31 12:00:00');

require_once dirname(__DIR__, 2) . '/admin/action-scheduler_rvy.php';

$rows = rvy_scheduled_revision_action_rows($future_ids);
history_summary_check(count($rows) === count($future_ids) + count($history_ids), 'All authorized scheduled and historical revisions remain available.');
history_summary_check(isset($rows[1129], $rows[2229]) && !isset($rows[9999]), 'Later history pages remain available and denied rows remain excluded.');
history_summary_check(array_column($rows[1129], 'status_name') === ['pending', 'failed'], 'Older failure remains represented with the current pending action.');
history_summary_check($fixture->future_queries === 2 && $fixture->history_queries > 3, 'Summary queries are batched without a fixed total limit.');
echo "Scheduled history summary checks passed.\n";
