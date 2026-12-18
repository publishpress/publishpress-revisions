<?php
// Run with: php tests/security/archive-deletion-policy.php
define('ABSPATH', __DIR__); // phpcs:ignore PublishPressStandards.Security.RequireDirectAccessGuard.Missing -- Standalone regression harness.
require __DIR__ . '/regression-support.php';

$root = dirname(__DIR__, 2);
load_function($root . '/admin/revision-action_rvy.php', 'rvy_revision_delete');
load_function($root . '/admin/revision-action_rvy.php', 'rvy_revision_bulk_delete');
load_function($root . '/admin/revision-ui_rvy.php', 'rvy_list_post_revisions');

class ArchiveDeletionRedirect extends RuntimeException {}
class ArchiveDeletionNonceError extends RuntimeException {}

function rvy_get_option($name) { return $name === 'revision_archive_deletion' && $GLOBALS['archive_deletion']; }
function get_post($id) { return is_object($id) ? $id : ($GLOBALS['archive_posts'][$id] ?? null); }
function wp_get_post_revision($id) {
    $post = get_post($id);
    return $post && $post->post_type === 'revision' ? $post : false;
}
function get_post_type_object($type) { return (object) ['cap' => (object) ['delete_post' => 'delete_post']]; }
function is_content_administrator_rvy() { return $GLOBALS['content_admin']; }
function current_user_can($capability, $id) {
    return $capability === 'edit_post' ? in_array($id, $GLOBALS['editable'], true)
        : ($capability === 'delete_post' && in_array($id, $GLOBALS['deletable'], true));
}
function rvy_in_revision_workflow($post) { return get_post($post)?->post_mime_type === 'future-revision'; }
function rvy_post_id($id = 0) { return get_post($id)?->post_parent ?: $id; }
function check_admin_referer($action) {
    $GLOBALS['checks'][] = $action;
    if ($action !== $GLOBALS['nonce_action']) throw new ArchiveDeletionNonceError($action);
}
function clean_post_cache($id) {}
function wp_delete_post_revision($id) { $GLOBALS['deleted'][] = $id; }
function wp_delete_post($id, $force) { $GLOBALS['deleted'][] = $id; }
function rvy_delete_past_revisions($id) { $GLOBALS['cleaned_up'][] = $id; }
function do_action(...$args) {}
function wp_safe_redirect($url) { throw new ArchiveDeletionRedirect($url); } // phpcs:ignore WordPressVIPMinimum.Security.ExitAfterRedirect.NoExitInConditional -- The test stub throws to stop execution and capture the redirect.

function wp_parse_args($args, $defaults) { return $args + $defaults; }
function rvy_get_post_revisions($id, $status, $args) {
    return array_filter($GLOBALS['archive_posts'], static fn($post) => $post->post_parent === $id && $post->post_status === $status);
}
function wp_is_post_autosave($post) { return false; }
function rvy_is_post_author($post) { return false; }
function rvy_revision_has_public_preview($post) { return true; }
function rvy_post_revision_title(...$args) { return 'Fixture revision date'; }
function rvy_preview_url($post, $args) { return '/?p=' . $post->ID; }
function get_option($name) { return 'Y-m-d'; }
function get_the_author_meta($field, $user_id) { return 'Fixture author'; }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES); }
function esc_attr($value) { return esc_html((string) $value); }
function esc_url($value) { return $value; }
function esc_html__($value, $domain) { return esc_html($value); }
function esc_html_e($value, $domain) { echo esc_html__($value, $domain); }
function esc_html_x($value, $context, $domain) { return esc_html__($value, $domain); }
function esc_attr__($value, $domain) { return esc_attr($value); }
function get_post_permalink($id) { return '/?p=' . $id; }
function add_query_arg($key, $value, $url) { return $url . '&' . $key . '=' . $value; }
function site_url($path) { return $path; }
function wp_nonce_url($url, $action) { return $url . '&_wpnonce=' . $action; }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="' . esc_attr($action) . '" />'; }

function archive_fixture($id, $type, $status, $parent = 0, $mime = '') {
    return (object) [
        'ID' => $id, 'post_type' => $type, 'post_status' => $status, 'post_parent' => $parent,
        'post_mime_type' => $mime, 'post_author' => 7, 'post_title' => 'Fixture ' . $id,
    ];
}
function render_archive($status = 'inherit') {
    ob_start();
    rvy_list_post_revisions(1, $status, ['format' => 'form-table', 'parent' => true]);
    return ob_get_clean();
}

$archive_posts = [
    1 => archive_fixture(1, 'post', 'publish'),
    2 => archive_fixture(2, 'revision', 'inherit', 1),
    3 => archive_fixture(3, 'post', 'publish'),
    4 => archive_fixture(4, 'revision', 'inherit', 3),
    5 => archive_fixture(5, 'post', 'future-revision', 1, 'future-revision'),
];
$current_user = (object) ['allcaps' => []]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone user fixture.
$editable = $deletable = [1];
$archive_deletion = false;
$content_admin = false;
$checks = $deleted = $cleaned_up = [];
$_GET = ['revision' => 2]; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Synthetic standalone request.
$_POST = ['delete_revisions' => [2, 4]]; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Synthetic standalone request.
unset($_SERVER['HTTP_REFERER']);

foreach ([false, true] as $content_admin) {
    $nonce_action = 'delete-revision_2';
    check(rvy_revision_delete() === false, 'Single deletion must respect the archive setting.');
    $nonce_action = 'rvy-revisions';
    check(rvy_revision_bulk_delete() === false, 'Bulk deletion must respect the archive setting.');
}
check(!$checks && !$deleted && !$cleaned_up, 'Disabled deletion must stop before any nonce, delete, or cleanup operations.');

$html = render_archive();
check(str_contains($html, '<table') && str_contains($html, 'Preview'), 'The archive table and preview remain visible.');
foreach (['rvy-delete', 'delete_revisions[]', 'rvy-rev-checkall', '<form', 'bulk-delete', 'name="_wpnonce"'] as $control) {
    check(!str_contains($html, $control), 'Disabled deletion exposed a control: ' . $control);
}
check(str_contains(render_archive('future-revision'), 'rvy-unschedule'), 'The archive policy must not hide unscheduling.');

$archive_deletion = true;
$content_admin = false;
$html = render_archive();
foreach (['rvy-delete', 'delete_revisions[]', 'rvy-rev-checkall', '<form', 'bulk-delete', 'name="_wpnonce"'] as $control) {
    check(str_contains($html, $control), 'Enabled deletion lost a control: ' . $control);
}
$editable = [];
$html = render_archive();
check(str_contains($html, '<table') && !str_contains($html, '<form') && !str_contains($html, 'rvy-delete'), 'Read-only history must remain visible without delete controls.');

$nonce_action = 'wrong-action';
try {
    rvy_revision_delete();
    throw new RuntimeException('Single deletion failed to reject an invalid nonce.');
} catch (ArchiveDeletionNonceError $error) {
    check($error->getMessage() === 'delete-revision_2' && !$deleted, 'The single-revision nonce remains required.');
}
$nonce_action = 'delete-revision_2';
try {
    rvy_revision_delete();
    throw new RuntimeException('Authorized single deletion did not redirect.');
} catch (ArchiveDeletionRedirect $redirect) {
    check($deleted === [2] && $cleaned_up === [2] && str_contains($redirect->getMessage(), 'deleted=1'),
        'Authorized single deletion and its redirect must still work.');
}
$deleted = $cleaned_up = [];
$nonce_action = 'rvy-revisions';
try {
    rvy_revision_bulk_delete();
    throw new RuntimeException('Authorized bulk deletion did not redirect.');
} catch (ArchiveDeletionRedirect $redirect) {
    check($deleted === [2] && $cleaned_up === [2] && str_contains($redirect->getMessage(), 'bulk_deleted=1'),
        'Bulk deletion must skip revisions whose parents the user cannot delete.');
}

echo "PASS archive deletion policy\n";
