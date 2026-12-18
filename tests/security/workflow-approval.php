<?php
function load_function($path, $name) { // phpcs:ignore PublishPressStandards.Security.RequireDirectAccessGuard.Missing -- Standalone regression harness or test helper does not use a normal WordPress bootstrap.
    $tokens = token_get_all(file_get_contents($path)); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Read local repository PHP source for the standalone regression test.
    for ($i=0;$i<count($tokens);$i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
        $j=$i+1;while (is_array($tokens[$j]) && $tokens[$j][0]===T_WHITESPACE) $j++;
        if (!is_array($tokens[$j]) || $tokens[$j][1] !== $name) continue;
        $code='';$depth=0;$started=false;
        for (;$i<count($tokens);$i++) {
            $t=$tokens[$i];$code.=is_array($t)?$t[1]:$t;
            if ($t==='{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {$depth++;$started=true;}
            if ($t==='}') $depth--;
            if ($started && $depth===0) {eval($code);return;} // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Load code extracted from local repository source for the isolated regression harness.
        }
    }
    throw new RuntimeException('Missing function '.$name);
}
function check($value,$message) {if (!$value) throw new RuntimeException($message);}
$root = dirname(__DIR__, 2);

// Exercise the actual REST pre-insert callback with WordPress shims.
class WP_Error {function __construct(...$a){}}
function is_wp_error($v){return $v instanceof WP_Error;}
function __($s,$d){return $s;}
function absint($n){return abs((int)$n);}
function add_action($hook,$fn){$fn();}
function add_filter($hook,$fn,...$args){if ('rest_pre_insert_attachment' === $hook) {$GLOBALS['attachment_guard']=$fn;} else {$GLOBALS['guard']=$fn;}}
function register_rest_field(...$args) {}
function get_post_types(...$a){return [(object)['name'=>'post','cap'=>(object)['publish_posts'=>'publish_posts']], (object)['name'=>'attachment','cap'=>(object)['publish_posts'=>'upload_files']]];}
function rvy_in_revision_workflow($p){$p=get_post($p);return $p && in_array($p->post_mime_type,['draft-revision','pending-revision','future-revision'],true);}
$GLOBALS['posts'] = [ // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone test fixture or WordPress shim, not a production global assignment.
 10 => (object)['ID'=>10,'post_type'=>'post','post_parent'=>0,'post_status'=>'draft','post_mime_type'=>'draft-revision'],
 20 => (object)['ID'=>20,'post_type'=>'post','post_parent'=>0,'post_status'=>'publish','post_mime_type'=>''],
 30 => (object)['ID'=>30,'post_type'=>'revision','post_parent'=>10,'post_status'=>'inherit','post_mime_type'=>''],
];
function get_post($id){return is_object($id)?$id:($GLOBALS['posts'][$id]??null);}
function rvy_post_id($id){return $GLOBALS['parent_id']??20;}
function user_can($user_id,$cap,$id){
 $GLOBALS['parent_checks'][]=[$user_id,$cap,$id];
 return $user_id===7 && $cap==='edit_post' && $id===20;
}
function get_post_status_object($s){return (object)['public'=>false,'private'=>false];}
function current_user_can($c,...$args){
    return !empty($GLOBALS['revision_media_permissions'][$c]) && ('edit_post' !== $c || 10 === ($args[0] ?? 0));
}
class Request {function __construct(public $status, public $item_id = 10, public $parent_id = 0){} function get_param($k){return $k==='id'?$this->item_id:($k==='status'?$this->status:($k==='post'?$this->parent_id:0));}}
$s=file_get_contents($root.'/functions.php');$a=strpos($s,"add_action('rest_api_init'");$b=strpos($s,'/**',$a);eval(substr($s,$a,$b-$a)); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown, Squiz.PHP.Eval.Discouraged -- Standalone test fixture or WordPress shim, not a production global assignment. Read local repository PHP source for the standalone regression test. Load code extracted from local repository source for the isolated regression harness.
foreach(['pending-revision','future-revision','draft-revision','publish','future'] as $status) check(is_wp_error(($GLOBALS['guard'])((object)['post_status'=>$status],new Request($status))),'REST transition must fail: '.$status); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone test fixture or WordPress shim, not a production global assignment.
check(!is_wp_error(($GLOBALS['guard'])((object)['post_title'=>'new'],new Request(null))),'Ordinary content save');

// A normal block-editor media upload must be able to attach a file to an editable revision.
$GLOBALS['revision_media_permissions'] = ['upload_files' => true, 'edit_post' => true];
$prepared_media = (object) ['post_title' => 'Revision image'];
$media_request = new Request(null, 0, 10);
check($prepared_media === ($GLOBALS['attachment_guard'])($prepared_media, $media_request), 'Authorized revision media uploads preserve the prepared attachment');
foreach (['upload_files', 'edit_post'] as $missing_cap) {
    $GLOBALS['revision_media_permissions'] = ['upload_files' => true, 'edit_post' => true];
    $GLOBALS['revision_media_permissions'][$missing_cap] = false;
    check(is_wp_error(($GLOBALS['attachment_guard'])($prepared_media, $media_request)), 'Revision media requires both upload and parent edit permissions');
}
unset($GLOBALS['revision_media_permissions']);

// Exercise the scheduled-edit guard independently of current-user role or request context.
load_function($root.'/functions.php','rvy_limit_scheduled_revision_edit_caps');
$original=['edit_posts'];
$scheduled=$GLOBALS['posts'][10];
foreach (['draft-revision','pending-revision'] as $status) { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone test fixture or WordPress shim, not a production global assignment.
 $scheduled->post_mime_type=$status;
 check($original===rvy_limit_scheduled_revision_edit_caps($original,'edit_post',8,[10]),'Unscheduled revisions retain editing policy');
}
$scheduled->post_mime_type='future-revision';
foreach (['edit_post','edit_page'] as $cap) {
 check(['do_not_allow']===rvy_limit_scheduled_revision_edit_caps($original,$cap,8,[10]),'Deny scheduled edits without live-post access');
 check($original===rvy_limit_scheduled_revision_edit_caps($original,$cap,7,[10]),'Allow parent editor without relaxing revision caps');
}
check(['do_not_allow']===rvy_limit_scheduled_revision_edit_caps($original,'edit_post',8,[30]),'Autosaves inherit scheduled lock');
check(['do_not_allow']===rvy_limit_scheduled_revision_edit_caps($original,'edit_post',8,[$scheduled]),'Post object arguments remain protected');
foreach (['read_post','delete_post','approve_revision'] as $cap) {
 check($original===rvy_limit_scheduled_revision_edit_caps($original,$cap,8,[10]),'Leave reading and workflow actions unchanged');
}
check(['do_not_allow']===rvy_limit_scheduled_revision_edit_caps(['do_not_allow'],'edit_post',7,[10]),'Do not override existing denials');
foreach ([0,10,30,999] as $parent_id) {
 $GLOBALS['parent_id']=$parent_id;
 check(['do_not_allow']===rvy_limit_scheduled_revision_edit_caps($original,'edit_post',7,[10]),'Invalid parents fail closed');
}
unset($GLOBALS['parent_id']);
$GLOBALS['posts'][20]->post_type='page';
check(['do_not_allow']===rvy_limit_scheduled_revision_edit_caps($original,'edit_post',7,[10]),'Mismatched parent type fails closed');
$GLOBALS['posts'][20]->post_type='post';
$GLOBALS['posts'][20]->post_mime_type='pending-revision';
check(['do_not_allow']===rvy_limit_scheduled_revision_edit_caps($original,'edit_post',7,[10]),'Workflow parent fails closed');
$GLOBALS['posts'][20]->post_mime_type='';
check(in_array([8,'edit_post',20],$GLOBALS['parent_checks'],true),'Check the supplied user against the exact live parent');
$scheduled->post_mime_type='';
check($original===rvy_limit_scheduled_revision_edit_caps($original,'edit_post',8,[10]),'Live posts retain ordinary permissions');

echo "PASS\n";
