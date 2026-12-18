<?php
define('ABSPATH', __DIR__); // phpcs:ignore PublishPressStandards.Security.RequireDirectAccessGuard.Missing -- Standalone regression test.
require dirname(__DIR__, 2) . '/revisionary_main.php';

function check($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function get_post($id) {
    return $GLOBALS['workflowRevision'];
}

function get_post_field($field, $id) {
    return get_post($id)->$field;
}

function rvy_is_revision_status($status) {
    return in_array($status, ['draft-revision', 'pending-revision', 'future-revision'], true);
}

function rvy_in_revision_workflow($post) {
    $post = is_numeric($post) ? get_post($post) : $post;
    return $post && rvy_is_revision_status($post->post_mime_type) ? $post->post_mime_type : false;
}

function rvy_get_option($name) {
    return $name === 'scheduled_publish_cron' || ($name === 'permissions_compat_mode' && $GLOBALS['compatMode']);
}

function rvy_status_revisions_active($post_type) {
    return $GLOBALS['compatMode'];
}

function add_action(...$args) {}

function wp_clear_scheduled_hook($hook, $args) {
    $GLOBALS['publicationEvents'][] = ['clear', $hook, $args];
}

function wp_schedule_single_event($timestamp, $hook, $args) {
    $GLOBALS['publicationEvents'][] = ['schedule', $hook, $args, $timestamp];
    return true;
}

$revisionary = (new ReflectionClass(Revisionary::class))->newInstanceWithoutConstructor();
$postId = 12;
$oldDate = '2030-01-01 12:00:00';
$newDate = '2030-01-02 12:00:00';
$publicationEvents = [];

foreach ([false, true] as $compatMode) {
    $workflowRevision = (object) [
        'ID' => $postId,
        'post_status' => $compatMode ? 'draft-revision' : 'draft',
        'post_mime_type' => 'draft-revision',
        'post_date_gmt' => $oldDate,
    ];

    $statusPairs = [
        ['future-revision', 'draft-revision'],
        [$workflowRevision->post_status, 'future-revision'],
        ['future-revision', 'future-revision'],
    ];

    foreach ($statusPairs as [$revisionStatus, $mime]) {
        $data = [
            'post_status' => $revisionStatus,
            'post_mime_type' => $mime,
            'post_content' => 'An ordinary revision edit',
            'post_date_gmt' => $newDate,
        ];
        $postArgs = ['ID' => $postId] + $data;

        $result = $revisionary->flt_regulate_revision_status($revisionary->flt_insert_post_data($data, $postArgs), $postArgs);
        check($result['post_mime_type'] === $workflowRevision->post_mime_type, 'An ordinary save scheduled a draft revision.');
        check($result['post_status'] === $workflowRevision->post_status, 'An ordinary save changed the stored post status.');
        check($result['post_content'] === $data['post_content'], 'The guard discarded the content edit.');
        check($publicationEvents === [], 'The pre-save hooks changed the publication queue.');
    }

    $result = $revisionary->flt_regulate_revision_status([
        'post_status' => 'pending-revision',
        'post_mime_type' => 'draft-revision',
    ], ['ID' => $postId]);
    check($result['post_mime_type'] === 'pending-revision', 'The scheduling guard interfered with submission.');
    check($result['post_status'] === ($compatMode ? 'pending-revision' : 'pending'), 'The submission storage status changed.');
}

$before = clone $workflowRevision;
$after = clone $workflowRevision;
$after->post_mime_type = 'future-revision';
$after->post_status = 'pending';
$after->post_date_gmt = $newDate;
$revisionary->actRescheduleRevisionPublication($postId, $after, $before);
check($publicationEvents === [], 'The post-save hook scheduled a previously unscheduled revision.');

$before->post_mime_type = 'future-revision';
$before->post_status = 'pending';
$revisionary->actRescheduleRevisionPublication($postId, $before, $before);
check($publicationEvents === [], 'An unchanged date changed the publication job.');

$trashed = clone $after;
$trashed->post_status = 'trash';
$revisionary->actRescheduleRevisionPublication($postId, $trashed, $before);
check($publicationEvents === [], 'A trashed revision was re-queued.');

$revisionary->actRescheduleRevisionPublication($postId, $after, $before);
check($publicationEvents === [
    ['clear', 'publish_revision_rvy', [$postId]],
    ['clear', 'publish_revision_rvy', ['revision_id' => $postId]],
    ['schedule', 'publish_revision_rvy', [$postId], strtotime($newDate . ' UTC')],
], 'A saved date change did not replace the existing publication trigger.');

echo "Scheduled revision save checks passed.\n";
