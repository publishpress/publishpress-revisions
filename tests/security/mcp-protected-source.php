<?php
// Run with: php tests/security/mcp-protected-source.php
define('ABSPATH', __DIR__); // phpcs:ignore PublishPressStandards.Security.RequireDirectAccessGuard.Missing -- Standalone regression harness.
require __DIR__ . '/regression-support.php';

use PublishPress\Revisions\Mcp\Registry;
use PublishPress\Revisions\Mcp\Revisions;

$root = dirname(__DIR__, 2);
require $root . '/includes/Mcp/Registry.php';
require $root . '/includes/Mcp/Revisions.php';
foreach (['rvy_can_view_workflow_revision', 'rvy_revision_parent_password_allows_read', 'rvy_can_read_post',
    'rvy_can_read_revision_and_parent', 'rvy_limit_password_protected_revision_write_caps'] as $function) {
    load_function($root . '/functions.php', $function);
}

// The native-preview hardening can land independently of this change.
if (str_contains(file_get_contents($root . '/functions.php'), 'function rvy_can_read_native_revision(')) { // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Read local repository PHP source for the standalone test.
    load_function($root . '/functions.php', 'rvy_can_read_native_revision');
}

class WP_Error {
    public function __construct(public string $code, public string $message, public array $data) {}
}

class WP_Query {
    public array $posts;

    public function __construct(array $args) {
        $this->posts = array_values(array_filter($GLOBALS['fixtures'], static function ($post) use ($args) {
            return $post->post_type === $args['post_type']
                && (!isset($args['post_parent']) || $post->post_parent === $args['post_parent']);
        }));
    }
}

function __($message, $domain) { return $message; }
function is_wp_error($value) { return $value instanceof WP_Error; }
// This fixture uses valid ability inputs and isolates authorization from WordPress schema validation.
function rest_validate_value_from_schema($value, $schema, $path) { return true; }
function wp_is_post_autosave($post) { return false; }
function is_content_administrator_rvy() { return false; }
function is_user_logged_in() { return $GLOBALS['actor'] > 0; }
function get_current_user_id() { return $GLOBALS['actor']; }
function get_post($id) { return is_object($id) ? $id : ($GLOBALS['fixtures'][$id] ?? null); }
function get_post_type($id) { return get_post($id)->post_type; }
function get_object_taxonomies($post_type, $output) { return []; }
function get_post_meta($id, $key = '', $single = false) { return $single ? '' : []; }
function get_post_thumbnail_id($id) { return 0; }
function metadata_exists($type, $id, $key) { return false; }
function wp_json_encode($value) { return json_encode($value); } // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone WordPress stub; calling wp_json_encode() here would recurse.
function wp_salt($scheme) { return 'synthetic-fixture'; }
function wp_register_ability($name, $args) { $GLOBALS['registered_abilities'][$name] = $args; }
function add_filter(...$args) {}
function remove_filter(...$args) {}
function apply_filters($name, $value, ...$args) { return $value; }
function rvy_get_option($option) { return false; }
function rvy_revision_statuses() { return ['draft-revision', 'pending-revision', 'future-revision']; }
function rvy_in_revision_workflow($post) { return get_post($post)->post_mime_type === 'pending-revision'; }
function rvy_post_id($id) {
    $post = get_post($id);
    return $post->post_type === 'revision' ? $post->post_parent : $post->comment_count;
}
function rvy_is_post_author($post) { return get_post($post)->post_author === get_current_user_id(); }
function rvy_is_full_editor($id) { return current_user_can('edit_post', $id); }
function post_password_required($post) { return $post->post_password !== '' && !$GLOBALS['password_verified']; }

function user_can($user_id, $capability, $post_id) {
    return $user_id === 10 && $capability === 'edit_post' && in_array((int) $post_id, [1, 3], true);
}
function current_user_can($capability, $post_id = 0) {
    $actor = get_current_user_id();
    if ($capability === 'read_post') {
        return $actor > 0 && (bool) get_post($post_id);
    }
    if ($capability === 'duplicate_post') {
        return $actor > 0 && ['read'] === rvy_limit_password_protected_revision_write_caps(
            ['read'], $capability, $actor, [$post_id]
        );
    }
    return $capability === 'view_revision_archive' ? $actor === 20 : user_can($actor, $capability, $post_id);
}

function fixture($id, array $fields = []): object {
    return (object) ($fields + [
        'ID' => $id, 'post_type' => 'post', 'post_status' => 'publish', 'post_mime_type' => '',
        'post_title' => 'Fixture ' . $id, 'post_content' => 'Fixture content ' . $id, 'post_excerpt' => '',
        'post_name' => 'fixture-' . $id, 'post_author' => 10, 'post_parent' => 0, 'comment_count' => 0,
        'post_date' => '2026-01-01 12:00:00', 'post_date_gmt' => '2026-01-01 12:00:00', 'post_password' => '',
    ]);
}
function ability($name, array $input) {
    $ability = $GLOBALS['registered_abilities']['publishpress-revisions/' . $name];
    return $ability['execute_callback']($input);
}
function denied($result, $message) {
    check(is_wp_error($result) && $result->data['status'] === 403, $message);
}

$fixtures = [
    1 => fixture(1, ['post_password' => 'synthetic-password']),
    2 => fixture(2, ['post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => 1]),
    3 => fixture(3),
    4 => fixture(4, ['post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => 3]),
    5 => fixture(5, ['post_status' => 'pending', 'post_mime_type' => 'pending-revision', 'comment_count' => 1]),
];
$revisionary = (object) [ // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone plugin fixture.
    'enabled_post_types' => ['post' => true],
    'enabled_post_types_archive' => ['post' => true],
    'enabled_post_types_copy' => ['post' => true],
];
$registered_abilities = [];
$actor = 30;
$password_verified = false;
Revisions::register();

denied(ability('get-source-post', ['id' => 1]), 'Published protected source must require authorization.');
denied(ability('get-revision', ['id' => 5]), 'Workflow revisions must respect the parent password.');
check(ability('get-source-post', ['id' => 3])['id'] === 3, 'Unprotected sources still support delegated duplication.');
check(!current_user_can('duplicate_post', 1), 'Delegated duplicate permission must respect protected sources.');
check(current_user_can('duplicate_post', 3), 'Ordinary duplicate permissions must remain intact.');
check(rvy_limit_password_protected_revision_write_caps(['read'], 'duplicate_post', 30, [5]) === ['do_not_allow'],
    'Duplication from a workflow revision must respect its protected parent.');

$actor = 20;
denied(ability('get-revision', ['id' => 2]), 'Archive permission must respect the parent password.');
denied(ability('compare-revision', ['id' => 2]), 'Comparison must respect the parent password.');
check(ability('list-revisions', ['status' => 'archive', 'post_id' => 1])['items'] === [],
    'A filtered listing must not include protected revisions.');
check(array_column(ability('list-revisions', ['status' => 'archive'])['items'], 'id') === [4],
    'An archive listing must omit protected titles and keep public history.');
$password_verified = true;
check(ability('get-revision', ['id' => 2])['id'] === 2, 'A verified password preserves delegated archive reads.');
check(ability('compare-revision', ['id' => 2])['id'] === 2, 'A verified password preserves delegated comparison.');
check(!current_user_can('duplicate_post', 1), 'A password permits reads but cannot grant protected duplication.');

$actor = 10;
$password_verified = false;
check(ability('get-source-post', ['id' => 1])['id'] === 1, 'Source editors can still read protected content.');
$hash = Registry::hash(Revisions::snapshot(get_post(1)));
check(ability('duplicate-post', ['post_id' => 1, 'expected_hash' => $hash, 'dry_run' => true])['dry_run'] === true,
    'Source editors retain protected duplication.');
check(ability('get-revision', ['id' => 5])['id'] === 5, 'Source editors retain workflow revision reads.');

$actor = 0;
denied(ability('get-source-post', ['id' => 3]), 'The ability still requires an authenticated account.');

echo "PASS MCP protected source authorization\n";
