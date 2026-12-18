<?php
// Run with: php tests/security/editor-preview.php
// Native authorization: php tests/security/editor-preview.php --native-authorization
define('ABSPATH', __DIR__); // phpcs:ignore PublishPressStandards.Security.RequireDirectAccessGuard.Missing -- Standalone regression harness or test helper does not use a normal WordPress bootstrap.
$root = dirname(__DIR__, 2);
require $root . '/revisionary_main.php';
function check($value, $message) { if (!$value) throw new RuntimeException($message); }
function load_function($path, $name) {
    $tokens = token_get_all(file_get_contents($path)); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Read local repository PHP source for the standalone regression test.
    for ($i = 0; $i < count($tokens); $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
        $j = $i + 1;
        while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
        if (!is_array($tokens[$j]) || $tokens[$j][1] !== $name) continue;
        $code = ''; $depth = 0; $started = false;
        for (; $i < count($tokens); $i++) {
            $token = $tokens[$i]; $code .= is_array($token) ? $token[1] : $token;
            if ($token === '{') { $depth++; $started = true; }
            if ($token === '}') $depth--;
            if ($started && !$depth) { eval($code); return; } // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Load code extracted from local repository source for the isolated regression harness.
        }
    }
    throw new RuntimeException('Missing function ' . $name);
}
load_function($root . '/rvy_init-functions.php', '_rvy_rest_prepare');
$logged_in = true; $admin = false; $queried_ids = [];
$revision = (object) ['ID' => 271311, 'post_type' => 'page', 'post_status' => 'draft', 'post_mime_type' => 'draft-revision'];
$live = (object) ['ID' => 1, 'post_type' => 'page', 'post_status' => 'publish', 'post_mime_type' => ''];
function is_admin() { return $GLOBALS['admin']; }
function is_user_logged_in() { return $GLOBALS['logged_in']; }
function sanitize_text_field($value) { return trim($value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower($value)); }
function wp_unslash($value) { return stripslashes($value); }
function get_post($id) {
    if (is_object($id)) return $id;
    $GLOBALS['queried_ids'][] = $id;
    return $id === 271311 ? $GLOBALS['revision'] : ($id === 1 ? $GLOBALS['live'] : ($GLOBALS['native_posts'][$id] ?? null));
}
function rvy_in_revision_workflow($post) { return $post->post_mime_type === 'draft-revision'; }
function current_user_can($capability, $post_id = 0) {
    if (!isset($GLOBALS['preview_caps'])) {
        throw new RuntimeException('Request classification must not query capabilities');
    }
    $key = $post_id ? $capability . ':' . $post_id : $capability;
    return in_array($key, $GLOBALS['preview_caps'], true);
}
function get_post_type_object($type) { return (object) ['name' => $type, 'rest_base' => 'pages', 'rest_namespace' => 'wp/v2']; }
function rest_url($path) { return 'https://example.test/wp-json/' . $path; }
function trailingslashit($path) { return rtrim($path, '/') . '/'; }
function rvy_preview_url($post) { return 'https://example.test/?page_id=' . $post->ID . '&rv_preview=1'; }
class Response {
    public $data; public $links = [];
    function __construct($data) { $this->data = $data; }
    function add_link($rel, $href) { $this->links[$rel] = $href; }
}
class Request {
    private $context;
    function __construct($context) { $this->context = $context; }
    function get_param($key) { return $key === 'context' ? $this->context : null; }
}
if (in_array('--native-authorization', $argv ?? [], true)) {
    require $root . '/front_rvy.php';
    // Exercise the shared authorization and front-end query gate with isolated WordPress fixtures.
    $functions = $root . '/functions.php';
    foreach (['rvy_can_view_workflow_revision', 'rvy_revision_parent_password_allows_read',
        'rvy_can_read_post', 'rvy_can_read_revision_and_parent'] as $function) {
        load_function($functions, $function);
    }
    load_function($functions, 'rvy_can_read_native_revision');

    function wp_is_post_autosave($post) {
        return str_contains($post->post_name, $post->post_parent . '-autosave') ? $post->post_parent : false;
    }
    function post_password_required($post) { return !empty($post->post_password) && !$GLOBALS['password_verified']; }
    function rvy_post_id($id) { return 1; }
    function rvy_get_option($name) { return $name === 'revisor_hide_others_revisions'; }
    function rvy_is_post_author($post) { return false; }
    function rvy_is_full_editor($id) { return false; }
    function is_content_administrator_rvy() { return false; }
    function apply_filters($hook, $can_read, $id, $parent) {
        return $GLOBALS['preview_override'][$id] ?? $can_read;
    }
    class NativePreviewQuery {
        private $vars;
        function __construct($id) { $this->vars = ['p' => $id]; }
        function is_main_query() { return true; }
        function get($key) { return $this->vars[$key] ?? null; }
        function set($key, $value) { $this->vars[$key] = $value; }
    }

    $front = (new ReflectionClass(RevisionaryFront::class))->newInstanceWithoutConstructor();
    $admin = false;
    $native_posts = [
        2 => (object) ['ID' => 2, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => 1, 'post_name' => '1-revision-v1'],
        3 => (object) ['ID' => 3, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => 1, 'post_name' => '1-autosave-v1'],
        4 => (object) ['ID' => 4, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => 2, 'post_name' => '2-revision-v1'],
        5 => (object) ['ID' => 5, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => 5, 'post_name' => '5-revision-v1'],
    ];
    $revisionary = (object) ['enabled_post_types_archive' => ['page' => true]]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone test fixture.
    $password_verified = false;
    $preview_override = [];
    $subscriber_caps = ['read_post:1', 'read_post:2', 'read_post:3', 'read_post:4', 'read_post:5'];
    $preview_caps = $subscriber_caps;
    $_GET = ['rv_preview' => '1']; $_REQUEST = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Inject synthetic request data for the isolated regression test.

    function check_native_preview($front, $id, $allowed, $message) {
        $query = new NativePreviewQuery($id);
        check(rvy_can_read_revision_and_parent($id) === $allowed, $message . ' (render permission)');
        $front->configureNativeRevisionPreview($query);
        if ($allowed) {
            check($query->get('p') === $id && $query->get('post_type') === 'revision'
                && $query->get('post_status') === 'inherit', $message . ' (query permission)');
        } else {
            check($query->get('p') === 0 && $query->get('post__in') === [0], $message . ' (query denied)');
        }
    }

    check_native_preview($front, 2, false, 'A public parent read must not authorize history');
    check_native_preview($front, 3, false, 'A public parent read must not authorize autosaves');
    check(!rvy_can_read_post(2), 'Direct native reads enforce the same permission');
    check(rvy_can_read_post(1), 'Ordinary published reads remain available');

    $preview_override = [2 => true, 271311 => true];
    check_native_preview($front, 2, false, 'An integration grant cannot authorize native history');
    check(rvy_can_read_revision_and_parent(271311), 'A verified workflow preview grant still applies');
    $preview_override = [];

    foreach (['view_revision_archive', 'restore_revisions'] as $archive_cap) {
        $preview_caps = [...$subscriber_caps, $archive_cap];
        check_native_preview($front, 2, true, 'Delegated archive permission can view history');
        check_native_preview($front, 3, false, 'Archive permission does not grant autosave access');
    }
    check_native_preview($front, 4, true, 'Legacy nested archive reads are preserved');
    $preview_caps = ['view_revision_archive', 'read_post:2'];
    check_native_preview($front, 2, false, 'Delegated archive access still requires parent read permission');
    $preview_caps = [...$subscriber_caps, 'view_revision_archive'];
    $revisionary->enabled_post_types_archive = [];
    check_native_preview($front, 2, false, 'Archive permissions are scoped to enabled post types');
    $revisionary->enabled_post_types_archive = ['page' => true];
    $live->post_password = 'protected';
    check_native_preview($front, 2, false, 'Archive access still requires the parent password');
    $password_verified = true;
    check_native_preview($front, 2, true, 'A verified password preserves delegated archive access');
    $password_verified = false;

    $preview_caps = [...$subscriber_caps, 'edit_post:1'];
    check_native_preview($front, 2, true, 'Parent editors can view protected history');
    check_native_preview($front, 3, true, 'Parent editors can view autosaves');
    check_native_preview($front, 5, false, 'An invalid native parent chain is denied');
    $preview_override = [2 => false];
    check_native_preview($front, 2, false, 'An integration can still restrict native reads');
    $preview_override = [];
    $logged_in = false;
    check_native_preview($front, 2, false, 'An unauthenticated native preview is denied');

    echo "PASS\n";
    return;
}

$response = new Response(['link' => 'https://example.test/?page_id=271311', 'status' => 'draft']);
check(_rvy_rest_prepare($response, $revision, new Request('edit')) === $response, 'Preserve response object');
check($response->data['link'] === rvy_preview_url($revision), 'Post-save link uses revision preview URL');
check($response->data['status'] === 'draft' && isset($response->links['https://api.w.org/action-publish']), 'Preserve status and existing action link');
foreach (['view', null] as $context) {
    $response = new Response(['link' => 'original']);
    _rvy_rest_prepare($response, $revision, new Request($context));
    check($response->data['link'] === 'original', 'Do not change public/view-context links');
}
$logged_in = false; $response = new Response(['link' => 'original']);
_rvy_rest_prepare($response, $revision, new Request('edit'));
check($response->data['link'] === 'original', 'Guest links unchanged');
$logged_in = true; $response = new Response(['link' => 'published']);
_rvy_rest_prepare($response, $live, new Request('edit'));
check($response->data['link'] === 'published' && !$response->links, 'Published post response unchanged');
$response = new Response(['id' => 271311]);
_rvy_rest_prepare($response, $revision, new Request('edit'));
check(!isset($response->data['link']), 'Do not add fields excluded from response');
$handler = new Revisionary(); $_SERVER['REQUEST_METHOD'] = 'GET';
foreach (['page_id', 'p', 'preview_id'] as $key) {
    $_GET = [$key => '271311']; $_REQUEST = $_GET; $queried_ids = []; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Inject synthetic request data for the isolated regression test.
    check($handler->fltIsPreview(false), 'Recognize revision ID from ' . $key);
    check($queried_ids === [271311], 'Look up exact revision ID rather than boolean true');
}
foreach ([[], ['page_id' => '0'], ['page_id' => '-1'], ['page_id' => '271311junk'], ['page_id' => ['271311']], ['page_id' => '1']] as $params) {
    $_GET = $params; $_REQUEST = $params;
    check(!$handler->fltIsPreview(false), 'Reject missing, malformed and ordinary published targets');
}
$_GET = ['page_id' => '271311']; $_REQUEST = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Inject synthetic request data for the isolated regression test.
$logged_in = false; check(!$handler->fltIsPreview(false), 'No guest fallback');
$logged_in = true; $_SERVER['REQUEST_METHOD'] = 'POST'; check(!$handler->fltIsPreview(false), 'No write-request fallback');
$_SERVER['REQUEST_METHOD'] = 'GET'; $admin = true; check(!$handler->fltIsPreview(false), 'No admin fallback');
echo "PASS\n";
