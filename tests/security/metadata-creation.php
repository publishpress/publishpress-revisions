<?php
require __DIR__ . '/metadata-copy.php'; // phpcs:ignore PublishPressStandards.Security.RequireDirectAccessGuard.Missing -- Standalone regression harness.
require dirname(__DIR__, 2) . '/revision-creation_rvy.php';

use PublishPress\Revisions\RevisionCreation;

// Model the insertion and metadata APIs used by revision creation.
class MetadataCreationDB extends DB {
    public $posts = 'posts';

    public function update($table, $data, $where) {
        $post = $GLOBALS['post_objects'][$where['ID']];
        foreach ($data as $field => $value) {
            $post->$field = $value;
        }
        return 1;
    }
}

function rvy_in_revision_workflow($post) {
    return rvy_is_revision_status(get_post($post instanceof stdClass ? $post->ID : $post)->post_mime_type ?? '');
}

function rvy_is_revision_status($status) {
    return in_array($status, ['draft-revision', 'pending-revision', 'future-revision'], true);
}

function wp_unique_post_slug(...$args) {
    return 'slug';
}

function current_time(...$args) {
    return '2026-11-16 12:00:00';
}

function agp_time_gmt() {
    return strtotime('2026-11-16 12:00:00 UTC');
}

function wp_slash($value) {
    return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value);
}

function wp_insert_post($data, $wp_error = false) {
    $id = 99 + count($GLOBALS['inserted']);
    $data = unslash_deep($data);
    $data['ID'] = $id;
    $data['guid'] = 'https://example.test/?p=' . $id;
    $GLOBALS['post_objects'][$id] = (object) $data;
    $GLOBALS['inserted'][] = $id;
    return $id;
}

function wp_is_post_autosave($id) {
    return $id === 86 ? 83 : false;
}

function get_post_meta($id, $key, $single = false) {
    $values = get_post_custom_values($key, $id);
    return $single ? ($values[0] ?? '') : $values;
}

function get_post_field($field, $id) {
    return get_post($id)->$field ?? '';
}

function revisionary_copy_terms($source, $target, $args = []) {
    // Taxonomy storage is outside this metadata fixture.
}

function rvy_update_post_meta($id, $key, $value) {
    update_metadata('post', $id, $key, $value);
}

// The fixture checks the base ID written by the insert, without comment recounting.
define('REVISONARY_CREATE_REVISION_NO_COMMENT_COUNT_UPDATE', true);
$wpdb = new MetadataCreationDB(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone database fixture.
$revisionary = (object) ['enabled_fields_copy' => []]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone plugin fixture.
$current_user = (object) ['ID' => 7]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone user fixture.
$inserted = [];
$GLOBALS['woke'] = false;

$post_objects[83] = (object) ['ID' => 83, 'post_type' => 'post', 'post_status' => 'publish', 'post_parent' => 0, 'post_name' => 'source'];
$post_objects[86] = (object) ['ID' => 86, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => 83];
$meta[83]['parent_only'] = ['parent value'];
$meta[86] = [
    '_rvy_base_post_id' => [83],
    'safe' => ['autosave value'],
    'unsafe_autosave' => [serialize(new Dangerous())], // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled unsupported metadata fixture.
];

$creation = new RevisionCreation();
$data = ['post_type' => 'post', 'post_name' => 'slug', 'post_status' => 'draft', 'post_mime_type' => '',
    'post_date' => '2026-11-17 12:00:00', 'post_date_gmt' => '2026-11-17 12:00:00'];

$duplicate = new ReflectionMethod($creation, 'insert_post');
check(is_wp_error($duplicate->invoke($creation, $data, 83, 'draft', [])), 'Duplicate rejects unsupported selected metadata');
check($inserted === [], 'Duplicate rejection happens before inserting a post');

$revision = new ReflectionMethod($creation, 'insert_revision');
$scheduled_id = $revision->invoke($creation, $data, 83, 'future-revision');
check($inserted === [$scheduled_id] && get_post_field('post_mime_type', $scheduled_id) === 'future-revision', 'Scheduled creation inserts one scheduled revision');
check(get_post_field('comment_count', $scheduled_id) === 83, 'Scheduled revision retains its source post ID');
check(get_post_meta($scheduled_id, 'safe', true) === 'yes' && !isset($meta[$scheduled_id]['unsafe']), 'Scheduled revision keeps safe metadata and omits unsupported metadata');

$draft_id = $revision->invoke($creation, $data, 83, 'draft-revision', ['meta_post_id' => 86]);
check($inserted === [$scheduled_id, $draft_id] && get_post_field('post_mime_type', $draft_id) === 'draft-revision', 'Autosave creation inserts one working revision');
check(get_post_meta($draft_id, 'safe', true) === 'autosave value', 'Working revision prefers autosave metadata');
check(get_post_meta($draft_id, 'parent_only', true) === 'parent value', 'Working revision fills missing keys from the source');
check(!array_key_exists('unsafe', $meta[$draft_id]) && !array_key_exists('unsafe_autosave', $meta[$draft_id]), 'Working revision omits unsupported source and autosave metadata');
check(!$GLOBALS['woke'], 'Creation never wakes unsupported metadata objects');

echo "PASS Metadata creation and duplication preflight\n";
