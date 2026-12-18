<?php
// Run with: php tests/security/reviewer-preview-cap-scope.php
define('ABSPATH', __DIR__); // phpcs:ignore PublishPressStandards.Security.RequireDirectAccessGuard.Missing -- Standalone regression harness.
require __DIR__ . '/regression-support.php';

$root = dirname(__DIR__, 2);
require $root . '/revisionary_main.php';
load_function($root . '/functions.php', 'rvy_in_revision_workflow');
load_function($root . '/functions.php', 'rvy_is_revision_status');

class ReviewerPreviewQuery {
    public array $posts;

    public function __construct(private array $vars, private bool $singular = true, array $posts = []) {
        $this->posts = $posts;
    }

    public function get($name) { return $this->vars[$name] ?? 0; }
    public function is_singular() { return $this->singular; }
}

function get_post($id) { return $GLOBALS['preview_fixtures'][$id] ?? null; }
function rvy_revision_statuses() { return ['draft-revision', 'pending-revision', 'future-revision']; }
function rvy_post_id($id) { return get_post($id)->comment_count; }
function did_action($tag) { return $tag === 'posts_selection' && $GLOBALS['selection_started']; }
function get_post_type_object($type) {
    $private_cap = ['post' => 'read_private_posts', 'page' => 'read_private_pages', 'book' => 'read_private_books'][$type] ?? '';
    return (object) ['cap' => (object) ['read_private_posts' => $private_cap]];
}

function fixture($id, $type, $status, $mime = '', $parent = 0) {
    return (object) ['ID' => $id, 'post_type' => $type, 'post_status' => $status,
        'post_mime_type' => $mime, 'comment_count' => $parent];
}

function preview_caps(array $query_vars, array $request, array $caps, $post, $cap = 'read_post', $user_id = 7, $singular = true, $selected = []) {
    $_GET = $request; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Synthetic request data.
    $_REQUEST = $request; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Synthetic request data.
    $GLOBALS['wp_the_query'] = new ReviewerPreviewQuery($query_vars, $singular, $selected); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Synthetic main query.
    return $GLOBALS['revisionary']->fltFixReadPreviewMetaCaps($caps, $cap, $user_id, [$post]);
}

$preview_fixtures = [
    1 => fixture(1, 'post', 'private', 'pending-revision'),
    2 => fixture(2, 'post', 'pending', 'pending-revision', 1),
    3 => fixture(3, 'page', 'pending', 'future-revision', 4),
    4 => fixture(4, 'page', 'publish'),
    5 => fixture(5, 'revision', 'inherit', 'pending-revision', 1),
    6 => fixture(6, 'book', 'pending', 'pending-revision', 7),
    7 => fixture(7, 'book', 'publish'),
    8 => fixture(8, 'page', 'private'),
];
$revisionary = (new ReflectionClass(Revisionary::class))->newInstanceWithoutConstructor(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone plugin fixture.
$revisionary->config_loaded = true;
$revisionary->enabled_post_types = ['post' => true, 'page' => true, 'book' => true];
$current_user = (object) ['ID' => 7, 'allcaps' => ['preview_others_revisions' => true]]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone reviewer fixture.
$selection_started = true;
$post_caps = ['read_private_posts'];
$page_caps = ['read_private_pages'];
$book_caps = ['read_private_books'];

check(preview_caps(['p' => 1], ['rv_preview' => '1'], $post_caps, 1) === $post_caps, 'A private source with a stale revision MIME tag remains private.');
check(preview_caps(['page_id' => 8], ['preview' => 'true'], $page_caps, 8, 'read_page') === $page_caps, 'An ordinary private page remains private.');
check(preview_caps(['p' => 2], ['rv_preview' => '1'], $post_caps, 5) === $post_caps, 'Native archive rows keep their original requirements.');
check(preview_caps(['p' => 4], ['rv_preview' => '1', 'post' => 2], $post_caps, 2) === $post_caps, 'An unrelated request ID cannot replace the main preview target.');
check(preview_caps(['p' => 2], ['rv_preview' => '1'], $post_caps, 2, 'read_post', 8) === $post_caps, 'Do not apply the current reviewer grant to another user.');
check(preview_caps(['p' => 2], ['rv_preview' => '1'], $post_caps, 2, 'edit_post') === $post_caps, 'Preview reads cannot modify write capabilities.');
check(preview_caps(['p' => 2], ['rv_preview' => '1'], $post_caps, 2, 'read_post', 7, false) === $post_caps, 'A nonsingular query cannot grant a revision preview.');
check(preview_caps(['p' => 2], [], $post_caps, 2) === $post_caps, 'An unmarked request cannot grant a revision preview.');
check(preview_caps(['p' => 2], ['rv_preview' => '1'], $post_caps, 999) === $post_caps, 'Missing objects keep their original requirements.');

check(array_values(preview_caps(['p' => 2], ['rv_preview' => '1'], [...$post_caps, 'do_not_allow'], get_post(2)))
    === ['do_not_allow', 'read'], 'Targeted workflow previews preserve unrelated denials.');
check(array_values(preview_caps(['page_id' => 3], ['preview' => 'true'], $page_caps, 3, 'read_page')) === ['read'], 'Scheduled page previews remain available to reviewers.');
check(array_values(preview_caps(['name' => 'revision'], ['preview' => 'true'], $post_caps, 2, 'read_post', 7, true, [get_post(2)]))
    === ['read'], 'A pretty preview can use the actual selected revision.');
check(array_values(preview_caps(['p' => 4], ['rv_preview' => '1', 'page__id' => '3'], $page_caps, 3, 'read_page')) === ['read'], 'Legacy home previews still work for the correct parent.');
check(preview_caps(['p' => 1], ['rv_preview' => '1', 'page__id' => '3'], $page_caps, 3, 'read_page') === $page_caps, 'The home preview ID must belong to the queried parent.');
check(array_values(preview_caps(['p' => 6], ['rv_preview' => '1'], $book_caps, 6)) === ['read'], 'Custom post type previews use their mapped capabilities.');

$revisionary->enabled_post_types['book'] = false;
check(preview_caps(['p' => 6], ['rv_preview' => '1'], $book_caps, 6) === $book_caps, 'Disabled post types remain excluded.');
$selection_started = false;
check(preview_caps(['p' => 2], ['rv_preview' => '1'], $post_caps, 2) === $post_caps, 'The grant remains inactive before post selection.');
$selection_started = true;
$current_user->allcaps = [];
check(preview_caps(['p' => 2], ['rv_preview' => '1'], $post_caps, 2) === $post_caps, 'Users without reviewer permission receive no grant.');

echo "PASS reviewer preview capability scope\n";
