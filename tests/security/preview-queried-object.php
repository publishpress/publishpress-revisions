<?php
// Run with: php tests/security/preview-queried-object.php
define('ABSPATH', __DIR__); // phpcs:ignore PublishPressStandards.Security.RequireDirectAccessGuard.Missing -- Standalone regression harness.
require __DIR__ . '/regression-support.php';

$root = dirname(__DIR__, 2);
require $root . '/front_rvy.php';
load_function($root . '/rvy_init-functions.php', 'rvy_detect_post_id');

class PreviewQuery {
    public $queried_object;
    public $queried_object_id;
    public $is_page = false;
    public $is_single = false;
    public $is_singular = false;

    public function __construct(private array $vars, $object, private bool $main = true) {
        $this->queried_object = $object;
        $this->queried_object_id = $object->ID;
    }

    public function get($name) { return $this->vars[$name] ?? 0; }
    public function is_main_query() { return $this->main; }
}

function preview_post($id, $type, $status, $mime = '') {
    return (object) [
        'ID' => $id,
        'post_type' => $type,
        'post_status' => $status,
        'post_mime_type' => $mime,
        'post_title' => 'Fixture ' . $id,
        'post_name' => 'fixture-' . $id,
    ];
}

function get_post($post) { return is_object($post) ? $post : ($GLOBALS['preview_posts'][$post] ?? null); }
function wp_is_post_revision($post) { return get_post($post)?->post_type === 'revision' ? 1 : false; }
function rvy_in_revision_workflow($post) { return get_post($post)?->post_mime_type === 'pending-revision'; }
function get_post_status_object($status) { return (object) ['public' => $status === 'publish']; }
function is_post_type_viewable($type) { return in_array($type, ['post', 'page'], true); }
function add_filter(...$args) {}

function rvy_can_read_revision_and_parent($id) {
    $GLOBALS['authorization_checks'][] = $id;
    return $GLOBALS['preview_front']->fltPublicPostPreviewAccess(in_array($id, $GLOBALS['readable_revisions'], true), $id, 1);
}

function preview_query(array $vars, array $request, bool $main = true): PreviewQuery {
    $_GET = $request; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Synthetic request for the standalone test.
    $_REQUEST = $request; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Synthetic request for the standalone test.
    $query = new PreviewQuery($vars, get_post(1), $main);
    $GLOBALS['authorization_checks'] = [];
    $GLOBALS['preview_front']->actSetQueriedObject($query);
    return $query;
}

$preview_posts = [
    1 => preview_post(1, 'page', 'publish'),
    2 => preview_post(2, 'page', 'pending', 'pending-revision'),
    3 => preview_post(3, 'revision', 'inherit'),
    4 => preview_post(4, 'page', 'pending', 'pending-revision'),
];
$preview_front = (new ReflectionClass(RevisionaryFront::class))->newInstanceWithoutConstructor();
$readable_revisions = [];

foreach ([2, 3] as $revision_id) {
    $query = preview_query(['p' => 1], ['p' => 1, 'post' => $revision_id, 'rv_preview' => 1]);
    check($query->queried_object === get_post(1) && $query->queried_object_id === 1, 'A different request ID must not replace the main query object.');
    check($authorization_checks === [], 'A mismatched ID must be rejected before authorization.');
}

$query = preview_query(['page_id' => 2], ['page_id' => 2, 'rv_preview' => 1]);
check($query->queried_object === get_post(1) && $authorization_checks === [2], 'Matching workflow previews still require authorization.');
$query = preview_query(['p' => 3], ['p' => 3, 'rv_preview' => 1]);
check($query->queried_object === get_post(1) && $authorization_checks === [3], 'Matching native previews still require authorization.');

$readable_revisions = [2, 3];
$query = preview_query(['p' => 1, 'page_id' => 2], ['p' => 1, 'page_id' => 2, 'post' => 2, 'rv_preview' => 1]);
check($query->queried_object === get_post(1) && $authorization_checks === [], 'Conflicting query IDs must not override the queried object.');

foreach (['p' => 3, 'page_id' => 2] as $field => $revision_id) {
    $query = preview_query([$field => $revision_id], [$field => $revision_id, 'rv_preview' => 1]);
    check($query->queried_object === get_post($revision_id) && $query->queried_object_id === $revision_id, 'Authorized native and workflow previews keep the revision object.');
    $query = preview_query([$field => $revision_id], [$field => $revision_id, 'rv_preview' => 1], false);
    check($query->queried_object === get_post(1) && $authorization_checks === [], 'Secondary queries must keep their own objects.');
}

$query = preview_query(['page_id' => 2], ['page_id' => 2, 'page__id' => 2, 'rv_preview' => 1]);
check($query->queried_object === get_post(2), 'Authorized home-page preview links retain their object.');
$query = preview_query(['p' => 1], ['p' => 1, 'rv_preview' => 1]);
check($query->queried_object === get_post(1) && $authorization_checks === [], 'Ordinary post metadata remains untouched.');

$readable_revisions = [];
$query = preview_query(['page_id' => 2], ['page_id' => 2, '_ppp' => 'fixture-token']);
check($query->queried_object === get_post(1), 'A preview token awaiting verification does not populate metadata.');
$preview_front->actPublicPostPreview(2);
$wp_query = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone main-query fixture.
$preview_front->setPreviewTemplateContext(2, 1);
check($query->queried_object_id === 2 && $query->queried_object->post_name === get_post(1)->post_name && $query->is_page,
    'A verified Public Post Preview can still initialize the authorized template context.');
$query = preview_query(['page_id' => 4], ['page_id' => 4, '_ppp' => 'fixture-token']);
check($query->queried_object === get_post(1), 'A verified grant does not authorize a different revision.');

echo "PASS preview queried-object authorization\n";
