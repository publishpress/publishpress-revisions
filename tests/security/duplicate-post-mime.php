<?php
// Standalone regression test for the MIME value passed from the native copy handler to WordPress.
define('ABSPATH', __DIR__); // phpcs:ignore PublishPressStandards.Security.RequireDirectAccessGuard.Missing -- Standalone regression harness.
require __DIR__ . '/regression-support.php';
require dirname(__DIR__, 2) . '/revision-creation_rvy.php';

use PublishPress\Revisions\RevisionCreation;

function wp_generate_uuid4() {
    return 'fixture-insert-token';
}

function wp_slash($data) {
    return $data;
}

function wp_insert_post($data, $wp_error = false) {
    $GLOBALS['insert_args'] = $data;
    $GLOBALS['insert_status'] = RevisionCreation::getWorkflowInsertStatus($data);
    return 99;
}

$creation = (new ReflectionClass(RevisionCreation::class))->newInstanceWithoutConstructor();
$insert = new ReflectionMethod($creation, 'insertWorkflowPost');
$ordinary_draft = ['post_type' => 'post', 'post_status' => 'draft'];

check($insert->invoke($creation, $ordinary_draft) === 99, 'Ordinary copy reaches WordPress insertion');
check($insert_status === $ordinary_draft + ['post_mime_type' => ''], 'Ordinary copy uses an empty MIME type');
check(RevisionCreation::getWorkflowInsertStatus($insert_args) === null, 'Insert status is cleared after the copy');

$workflow_draft = $ordinary_draft + ['post_mime_type' => 'draft-revision'];
check($insert->invoke($creation, $workflow_draft) === 99, 'Workflow copy reaches WordPress insertion');
check($insert_status === $workflow_draft, 'Workflow copy preserves its explicit revision MIME type');

echo "PASS Duplicate post MIME handling\n";
