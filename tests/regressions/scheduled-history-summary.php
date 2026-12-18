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
function rvy_get_option($option) { return 'scheduled_revisions' === $option; }
function rvy_get_manageable_types() { return ['post' => 'post']; }
function rvy_revision_statuses() { return ['draft-revision', 'pending-revision', 'future-revision']; }
function sanitize_key($key) { return strtolower($key); }
function rvy_in_revision_workflow($revision) { return in_array($revision->post_mime_type, ['future-revision', 'pending-revision'], true); }

class ActionScheduler_DBStore {
    public function get_status_labels() { return ['pending' => 'Pending', 'complete' => 'Complete', 'failed' => 'Failed', 'canceled' => 'Canceled']; }
    public function fetch_action($action_id) { throw new RuntimeException('List preparation must not hydrate actions.'); }
    public function query_actions($query) { throw new RuntimeException('List preparation must use compact summaries.'); }
}
class ActionScheduler {
    public static $fixture_store;
    public static function store() { return self::$fixture_store ?: new ActionScheduler_DBStore(); }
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

    public $posts = 'fixture_posts';
    public function get_col($query) {
        [, $args] = $query;
        $ids = [];
        foreach ($GLOBALS['summary_fixture_posts'] as $revision_id => $record) {
            if ($revision_id > $args[0] && ('revision' === $record->post_type || in_array($record->post_mime_type, ['draft-revision','pending-revision'], true))) {
                $ids[] = $revision_id;
            }
        }
        sort($ids, SORT_NUMERIC);
        return array_slice($ids, 0, 200);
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
// Exercise the same portable store API with a non-DBStore implementation.
class RevisionaryHistoryActionFixture {
    public function __construct(private $record) {}
    public function get_hook() { return 'publish_revision_rvy_action_scheduler'; }
    public function get_args() { return json_decode($this->record->args, true); }
    public function get_schedule() { return $this; }
    public function get_date() { return new DateTimeImmutable($this->record->scheduled_date_gmt . ' UTC'); }
}
class RevisionaryPortableHistoryStoreFixture {
    public $fetch_count = 0;
    public $denied_queries = 0;
    public function get_status_labels() { return ['pending' => 'Pending', 'complete' => 'Complete', 'failed' => 'Failed', 'canceled' => 'Canceled']; }
    public function query_actions($query, $format = 'select') {
        if (9999 === rvy_scheduling_log_revision_id(['args' => $query['args']])) $this->denied_queries++;
        $matches = array_values(array_filter($GLOBALS['wpdb']->records, static function($record) use ($query) {
            return $record->args === wp_json_encode($query['args'])
                && (!isset($query['status']) || $record->status === $query['status']);
        }));
        if ('count' === $format) return count($matches);
        usort($matches, static function($a, $b) {
            return [$b->scheduled_date_gmt, $b->latest_id] <=> [$a->scheduled_date_gmt, $a->latest_id];
        });
        return array_map(static function($record) { return $record->latest_id; }, array_slice($matches, $query['offset'] ?? 0, $query['per_page'] ?? 20));
    }
    public function fetch_action($action_id) {
        $this->fetch_count++;
        foreach ($GLOBALS['wpdb']->records as $record) {
            if ($record->latest_id === $action_id) return new RevisionaryHistoryActionFixture($record);
        }
        throw new RuntimeException('Unknown test action.');
    }
}
$portable_store = new RevisionaryPortableHistoryStoreFixture();
ActionScheduler::$fixture_store = $portable_store;
$portable_rows = rvy_scheduled_revision_action_rows($future_ids);
history_summary_check(count($portable_rows) === count($future_ids) + count($history_ids), 'Alternate stores include all authorized summary pages.');
history_summary_check($portable_store->denied_queries === 0, 'Only authorized revision histories reach the alternate store.');
for ($n = 0; $n < 41; $n++) $fixture->add(1129, 'complete', 5000 + $n, '2030-01-01 12:00:00');
for ($n = 0; $n < 4; $n++) {
    $fixture->add(1129, 'canceled', 6000 + $n, '2029-01-01 12:00:00');
    $fixture->records[count($fixture->records) - 1]->args = wp_json_encode(['revision_id' => 1129]);
}
$fetch_count = $portable_store->fetch_count;
$attempt_ids = [];
foreach ([1, 2, 3] as $page_number) {
    $result = rvy_scheduled_revision_attempt_page($portable_store, 1129, $page_number);
    history_summary_check($result['total'] === 47 && $result['pages'] === 3, 'Complete history count includes legacy arguments.');
    history_summary_check(count($result['ids']) <= 20, 'Each attempt page is bounded.');
    $attempt_ids = array_merge($attempt_ids, $result['ids']);
}
history_summary_check(count(array_unique($attempt_ids)) === 47, 'Every attempt is reachable without duplicate pages.');
history_summary_check($portable_store->fetch_count === $fetch_count, 'Attempt pagination does not hydrate action objects.');
echo "Scheduled history summary and attempt pagination checks passed.\n";
