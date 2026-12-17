<?php
// Standalone regression check for malformed custom rewrite tags.
define('ABSPATH', __DIR__); // phpcs:ignore PublishPressStandards.Security.RequireDirectAccessGuard.Missing -- Standalone regression test bootstraps its own ABSPATH without WordPress.
function check($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
function get_post($id) { return (object) ['ID' => $id, 'post_type' => 'product', 'post_parent' => 0]; }
function get_post_type_object($type) { return (object) ['public' => true]; }
function get_post_field($field, $id) { return $field === 'post_type' ? 'product' : 'publish'; }
function get_post_status_object($status) { return (object) ['public' => true]; }
function rvy_post_id($id) { return 10; }
function rvy_get_option($key) { return 'published_slug'; }
function get_option($key) { return ''; }
function sanitize_key($key) { return $key; }
function rvy_revision_has_public_preview($revision) { return true; }
function home_url($path) { return 'https://example.test/subsite/fr' . $path; }
function wp_parse_url($url, $part) { return parse_url($url, $part); } // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone stub implements wp_parse_url() using native PHP.
function get_permalink($id) { return $GLOBALS['permalink']; }
function get_post_permalink($revision) { return home_url('/?post_type=product&p=' . $revision->ID); }
function apply_filters($tag, $value, ...$args) { return $value; }
function add_query_arg($key, $value, $url) {
    $parts = explode('?', $url, 2);
    parse_str($parts[1] ?? '', $query);
    if ($value === false) { unset($query[$key]); } else { $query[$key] = $value; }
    return $parts[0] . ($query ? '?' . http_build_query($query) : '');
}
function remove_query_arg($key, $url) { return add_query_arg($key, false, $url); }
function rvy_nc_url($url) { return add_query_arg('nc', 1, $url); }

$source = file_get_contents(__DIR__ . '/../rvy_init-functions.php');
$start = strpos($source, 'function rvy_preview_url(');
$end = strpos($source, "\nfunction rvy_set_ma_post_authors(", $start);
check($start !== false && $end !== false, 'Preview function located');
eval(substr($source, $start, $end - $start)); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Standalone regression loads only the isolated preview function from trusted local plugin source.
function preview_link($id) { return rvy_preview_url($id); }

foreach ([
    '/products/%products_category%/item/' => true,
    '/products/%25products_category%25/item/' => true,
    '/products/%category%/item/' => true,
    '/products/widgets/item/' => false,
    '/products/%E2%82%AC/item/' => false,
] as $path => $fallback) { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone test fixture; no WordPress globals are loaded.
    $GLOBALS['permalink'] = home_url($path);
    $url = preview_link(20);
    $query = [];
    parse_str(parse_url($url, PHP_URL_QUERY), $query); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native PHP URL parsing is intentional for independent test assertions.
    check((int) $query['rv_preview'] === 1 && $query['post_type'] === 'product' && (int) $query['nc'] === 1, 'Preview arguments retained');
    check(parse_url($url, PHP_URL_HOST) === 'example.test', 'Host retained'); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native PHP URL parsing is intentional for independent test assertions.
    if ($fallback) {
        check(parse_url($url, PHP_URL_PATH) === '/subsite/fr/', 'Fallback retains site base'); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native PHP URL parsing is intentional for independent test assertions.
        check((int) $query['p'] === 20 && !isset($query['page_id']), 'Route to the revision ID');
    } else {
        check(parse_url($url, PHP_URL_PATH) === '/subsite/fr' . $path, 'Valid permalink untouched'); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Native PHP URL parsing is intentional for independent test assertions.
        check((int) $query['page_id'] === 20, 'Original routing ID retained');
    }
}
echo "CPT preview permalink checks passed\n";
