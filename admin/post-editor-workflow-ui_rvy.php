<?php
namespace PublishPress\Revisions;

\defined('ABSPATH') || exit;

class PostEditorWorkflowUI {
    public static function revisionLinkParams($args = []) {
        $defaults = ['post' => false, 'do_pending_revisions' => true, 'do_scheduled_revisions' => true];
        $args = array_merge( $defaults, $args );
        foreach( array_keys($defaults) as $var ) { $$var = $args[$var]; }

        global $wp_version, $revisionary;

        if (empty($post)) {
            return [];
        }

        if (!$type_obj = get_post_type_object($post->post_type)) {
            return [];
        }

        $published_post_id = rvy_post_id($post->ID);

        $block_editor = \PublishPress\Revisions\Utils::isBlockEditorActive($post->post_type);

        $can_publish = current_user_can('approve_revision', $post->ID);

        $vars = [
            'postID' => $post->ID,
            // Workflow status lives in post_mime_type. The content save must
            // retain the stored WordPress status before Submit/Approve runs.
            'revisionSaveStatus' => rvy_in_revision_workflow($post) && in_array($post->post_status, ['draft', 'pending'], true) ? $post->post_status : '',
            'saveRevision' => pp_revisions_label('update_revision'),
            'scheduledRevisionsEnabled' => $do_scheduled_revisions,
            'multiPreviewActive' => version_compare($wp_version, '5.5-beta', '>='),
            'statusLabel' => esc_html__('Status', 'revisionary'),
            'ajaxurl' => rvy_admin_url(''),
            'currentPostAuthor' => get_post_field('post_author', $published_post_id),
            'onApprovalCaption' => esc_html__('(on approval)', 'revisionary'),
            'fullSaveNonce' => wp_create_nonce('rvy-editor-transition:' . $post->ID),
            'saveError' => esc_html__('The revision could not be updated. Resolve any save or validation errors and try again.', 'revisionary'),
            'canPublish' => $can_publish
        ];

        // @todo: adapt Submit button to custom statuses?
        switch ($post->post_mime_type) {
            case 'future-revision' :
                $vars['currentStatus'] = 'future';
                break;

            case 'draft-revision' :
                $vars['currentStatus'] = 'draft';
                break;

            default :
                $vars['currentStatus'] = 'pending';
        }

        $vars['currentRevisionStatusLabel'] = rvy_editor_revision_status_label($post->ID);
        $vars['revisionStatusRestRoute'] = $block_editor ? rest_get_route_for_post($post) : '';

        $vars['pendingStatus'] = 'pending';

        $vars['disableRecaption'] = version_compare($wp_version, '5.9-beta', '>=') || is_plugin_active('gutenberg/gutenberg.php');
        $vars['viewTitle'] = '';

        if (!rvy_revision_has_public_preview($post)) {
            $vars['viewURL'] = rvy_compare_url($post);
            $vars['viewCaption'] = esc_html__('Compare Changes', 'revisionary');
            $vars['viewTitle'] = $vars['viewCaption'];
        } elseif (rvy_get_option('revision_preview_links') || is_content_administrator_rvy()) {
            $vars['viewURL'] = rvy_preview_url($post);

            if ($can_publish) {
                if (version_compare($wp_version, '5.5-beta', '>=')) {
                    $vars['viewCaption'] = ($block_editor) ? esc_html__('Preview Revision', 'revisionary') : esc_html__('Preview', 'revisionary');
                } else {
                    $vars['viewCaption'] = ('future-revision' == $post->post_mime_type) ? esc_html__('View / Publish', 'revisionary') : esc_html__('View / Approve', 'revisionary');
                }

                $vars['viewTitle'] =  esc_html__('View / Moderate saved revision', 'revisionary');
            } else {
                $vars['viewCaption'] = version_compare($wp_version, '5.5-beta', '>=') ? esc_html__('Preview / Submit', 'revisionary') :  esc_html__('View / Submit', 'revisionary');
                $vars['viewTitle'] =  esc_html__('View / Submit saved revision', 'revisionary');
            }

        } else {
            $vars['viewURL']  = '';
            $vars['viewCaption'] = '';
            $vars['viewTitle'] =  '';
        }

        $vars['previewTitle'] = esc_html__('View unsaved changes', 'revisionary');

        $_revisions = wp_get_post_revisions($post->ID);
        if ($_revisions && count($_revisions) > 1) {
            $vars['revisionEdits'] = sprintf(esc_html(_n('%s%s Revision Edit', '%s%s Revision Edits', count($_revisions), 'revisionary')), '<span class="dashicons dashicons-backup"></span>&nbsp;', count($_revisions));
        } else {
            $vars['revisionEdits'] = '';
        }
                                                                                                        //phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $redirect_arg = ( ! empty($_REQUEST['rvy_redirect']) ) ? "&rvy_redirect=" . rawurlencode(esc_url_raw(wp_unslash($_REQUEST['rvy_redirect']))) : '';

        $draft_obj = get_post_status_object('draft-revision');
        $vars['draftStatusCaption'] = $draft_obj->label;

        $vars['draftAjaxField'] = !rvy_hide_submit_button($post->ID)
            && (is_content_administrator_rvy() || current_user_can('set_revision_pending-revision', $post->ID)) ? 'submit_revision' : '';
        $vars['draftErrorCaption'] = esc_html__('Revision Submission Error', 'revisionary');
        $vars['draftDeletionURL'] = get_delete_post_link($post->ID, '', '');

        if ($vars['draftAjaxField']) {
            $vars['draftActionCaption'] = pp_revisions_status_label('pending-revision', 'submit');
            $vars['draftActionURL'] = '';
            $vars['draftInProcessCaption'] = pp_revisions_status_label('pending-revision', 'submitting');
            $vars['draftCompletedCaption'] = pp_revisions_status_label('pending-revision', 'submitted');

            $preview_caption = ($block_editor) ? esc_html__('Preview this Revision', 'revisionary') : esc_html__('Preview', 'revisionary');

            $vars['draftCompletedURL'] = rvy_preview_url($post);
            $vars['draftCompletedLinkCaption'] = $vars['draftCompletedURL'] ? $preview_caption : __('Compare Changes', 'revisionary');
            if (!$vars['draftCompletedURL']) {
                $vars['draftCompletedURL'] = rvy_compare_url($post);
            }

            $vars['draftCompletedEditCaption'] = esc_html__('Edit', 'revisionary');
            $vars['draftCompletedEditURL'] = admin_url("post.php?post={$post->ID}&action=edit");
        } else {
            $vars['draftActionCaption'] = '';
        }

        $vars['revisionActionNonce'] = wp_create_nonce($vars['draftAjaxField']);

        if ($can_publish) {
            $vars['approveCaption'] = rvy_get_option('approve_button_verbose') ? esc_html__('Approve and Publish', 'revisionary') : pp_revisions_status_label('pending-revision', 'approve');
        } else {
            $vars['approveCaption'] = '';
        }

        $vars['approvingCaption'] = esc_html__('Update in progress...', 'revisionary');

        if ($block_editor) {
            if ($can_publish) {
                $vars['scheduleCaption'] = rvy_get_option('approve_button_verbose') ? esc_html__('Approve and Schedule', 'revisionary') : pp_revisions_status_label('future-revision', 'submit');
            } else {
                $vars['scheduleCaption'] = '';
            }
        } else {
            $vars['scheduleCaption'] = ($can_publish) ? pp_revisions_status_label('future-revision', 'submit') : '';
        }

        $pending_obj = get_post_status_object('pending-revision');
        $vars['pendingStatusCaption'] = $pending_obj->label;

        $future_obj = get_post_status_object('future-revision');
        $vars['futureStatusCaption'] = $future_obj->label;

        if ($can_publish) {
            $vars['pendingActionCaption'] = pp_revisions_status_label('pending-revision', 'approve');
            $vars['pendingActionURL'] = wp_nonce_url( rvy_admin_url("admin.php?page=rvy-revisions&amp;revision={$post->ID}&amp;action=approve$redirect_arg&amp;editor=1"), "approve-post_$published_post_id|{$post->ID}" );

            $vars['pendingInProcessCaption'] = pp_revisions_status_label('pending-revision', 'approving');

            $vars['futureActionCaption'] = pp_revisions_status_label('future-revision', 'publish');
            $vars['futureActionURL'] = wp_nonce_url( rvy_admin_url("admin.php?page=rvy-revisions&amp;revision={$post->ID}&amp;action=publish$redirect_arg&amp;editor=1"), "publish-post_$published_post_id|{$post->ID}" );

            $vars['pendingDeletionURL'] = get_delete_post_link($post->ID, '', '');
            $vars['futureDeletionURL'] = $vars['pendingDeletionURL'];
        } else {
            $vars['pendingActionURL'] = '';
            $vars['futureActionURL'] = '';
            $vars['pendingDeletionURL'] = '';
            $vars['futureDeletionURL'] = '';
        }

        $vars['declineCaption'] = esc_html__('Decline Revision', 'revisionary');
        $vars['declineURL'] = wp_nonce_url( rvy_admin_url("admin.php?page=rvy-revisions&amp;revision={$post->ID}&amp;action=decline$redirect_arg&amp;editor=1"), "decline-revision_{$post->ID}" );

        if ($block_editor) {
            $vars['updateCaption'] =  esc_html__('Update Revision', 'revisionary');
        } else {
            if (!rvy_status_revisions_active($post->post_type)) {
            	if (!$vars['updateCaption'] = pp_revisions_status_label($post->post_mime_type, 'update')) {
                	$vars['updateCaption'] = pp_revisions_label('update_revision');
                }
            }
        }

        $vars['approvalLocked'] = false;

        return $vars;
    }

    public static function postLinkParams($args = []) {
        $defaults = ['post' => false, 'do_pending_revisions' => true, 'do_scheduled_revisions' => true];
        $args = array_merge( $defaults, $args );
        foreach( array_keys($defaults) as $var ) { $$var = $args[$var]; }

        global $wp_version;

        if (empty($post) || rvy_builder_schema_blocked($post)) {
            return [];
        }

        if (!$type_obj = get_post_type_object($post->post_type)) {
            return [];
        }

        $type_obj = get_post_type_object($post->post_type);

        $vars = ['postID' => $post->ID, 'currentStatus' => $post->post_status];

        if ($do_pending_revisions && $_revisions = rvy_get_post_revisions($post->ID, 'pending-revision', ['orderby' => 'ID', 'order' => 'ASC'])) {
            $status_obj = get_post_status_object('pending-revision');

            $status_label = (count($_revisions) <= 1) ? pp_revisions_status_label('pending-revision', 'name') : pp_revisions_status_label('pending-revision', 'plural');
            $vars['pendingRevisionsCaption'] = sprintf('<span class="dashicons dashicons-edit"></span>&nbsp;%s %s', count($_revisions), $status_label);

            $vars['pendingRevisionsURL'] = rvy_compare_url('pending-revision', ['post_id' => $post->ID]);
        } else {
            $vars['pendingRevisionsURL'] = '';
        }

        if ($do_scheduled_revisions && $_revisions = rvy_get_post_revisions($post->ID, 'future-revision', ['orderby' => 'ID', 'order' => 'ASC'])) {
            $status_obj = get_post_status_object('future-revision');

            $status_label = (count($_revisions) <= 1) ? pp_revisions_status_label('future-revision', 'name') : pp_revisions_status_label('future-revision', 'plural');
            $vars['scheduledRevisionsCaption'] = sprintf('<span class="dashicons dashicons-clock"></span>&nbsp;%s %s', count($_revisions), $status_label);

            $vars['scheduledRevisionsURL'] = rvy_compare_url('future-revision', ['post_id' => $post->ID]);
        } else {
            $vars['scheduledRevisionsURL'] = '';
        }
                                                                                                //phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $redirect_arg = ( ! empty($_REQUEST['rvy_redirect']) ) ? "&rvy_redirect=" . rawurlencode(esc_url_raw(wp_unslash($_REQUEST['rvy_redirect']))) : '';
        $published_post_id = rvy_post_id($post->ID);

        $is_block_editor = \PublishPress\Revisions\Utils::isBlockEditorActive($post->post_type);
        $preview_caption = $is_block_editor ? esc_html__('Preview Revision', 'revisionary') : esc_html__('Preview', 'revisionary');
        $edit_caption = $is_block_editor ? esc_html__('Edit Revision', 'revisionary') : esc_html__('Edit', 'revisionary');

        if (rvy_get_option('pending_revisions') && current_user_can('copy_post', $post->ID)) {
            $vars = array_merge($vars, array(
                'actionCaption' => pp_revisions_status_label('draft-revision', 'submit'),
                'actionTitle' => '',
                'actionDisabledTitle' => esc_attr(sprintf(esc_html__('Update post before creating %s.', 'revisionary'), strtolower(pp_revisions_status_label('draft-revision', 'basic')))),
                'creatingCaption' => pp_revisions_status_label('draft-revision', 'submitting'),
                'completedCaption' => pp_revisions_status_label('draft-revision', 'submitted'),
                'completedLinkCaption' => (!empty($type_obj->public)) ? $preview_caption : '',
                'completedURL' => (!empty($type_obj->public)) ? rvy_nc_url( wp_nonce_url(add_query_arg('get_new_revision', $post->ID, admin_url('')), 'new-revision') ) : '',
                'completedEditLinkCaption' => $edit_caption,
                'completedEditURL' => rvy_nc_url( wp_nonce_url(add_query_arg(['edit_new_revision' => $post->ID, 'published_post' => $post->ID], admin_url('admin.php?page=revisionary-q')), 'edit-new-revision') ),
                'errorCaption' => esc_html__('Error Creating Revision', 'revisionary'),
                'ajaxurl' => rvy_admin_url(''),
                'update' => esc_html__('Update', 'revisionary'),
                'postID' => $post->ID
            ));
        } else {
            $vars['actionCaption'] = '';
        }

        if (rvy_get_option('scheduled_revisions') && current_user_can($type_obj->cap->publish_posts)) {
            $published_statuses = array_merge(get_post_stati(['public' => true]), get_post_stati(['private' => true]));

            $vars = array_merge($vars, array(
                'publishedStatuses' => $published_statuses,
                'createScheduledRevisionNonce' => wp_create_nonce('create_scheduled_revision_' . $post->ID),
                'scheduleCaption' => pp_revisions_status_label('future-revision', 'submit'),
                'scheduleTitle' => '',
                'scheduleDisabledTitle' => esc_attr(sprintf(esc_html__('For custom field changes, edit a scheduled %s.', 'revisionary'), strtolower(pp_revisions_status_label('draft-revision', 'basic')))),
                'scheduledCaption' => pp_revisions_status_label('future-revision', 'submitted'),
                'scheduledLinkCaption' => (!empty($type_obj->public)) ? $preview_caption : '',
                'scheduledURL' => (!empty($type_obj->public)) ? rvy_nc_url( wp_nonce_url(add_query_arg('get_new_revision', $post->ID, admin_url('')), 'new-revision') ) : '',
                'scheduledEditLinkCaption' => $edit_caption,
                'scheduledEditURL' => rvy_nc_url( wp_nonce_url(add_query_arg(['edit_new_revision' => $post->ID, 'published_post' => $post->ID], admin_url('admin.php?page=revisionary-q')), 'edit-new-revision') ),
                'update' => esc_html__('Update', 'revisionary'),
            ));

            if (empty($vars['actionCaption'])) {
                $vars = array_merge($vars, array(
                    'actionCaption' => '',
                    'ajaxurl' => rvy_admin_url(''),
                ));
            }
        }

        return $vars;
    }
}


// Native Classic form save completion; all edit_post() hooks have run here.
add_filter('redirect_post_location', static function ($location, $post_id) {
    if ((empty($_POST['_rvy_editor_transition']) && empty($_POST['_rvy_editor_save_verify'])) || !isset($_POST['action']) || 'editpost' !== (sanitize_key(wp_unslash($_POST['action'])) ?? '')
        || (int) $post_id !== absint($_POST['post_ID'] ?? 0)
        || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_rvy_editor_transition_nonce'] ?? '')), 'rvy-editor-transition:' . $post_id)
        || !current_user_can('edit_post', $post_id)) { return $location; }
    $revision = get_post($post_id);
    if (!$revision || !rvy_in_revision_workflow($revision)) { return $location; }
    $operation = sanitize_key(wp_unslash($_POST['_rvy_editor_transition'] ?? 'verify'));
    if (!in_array($operation, ['submit', 'approve', 'publish', 'verify'], true)) { return $location; }
    if ('submit' === $operation) {
        if ('draft-revision' !== $revision->post_mime_type
            || (!is_content_administrator_rvy() && !current_user_can('set_revision_pending-revision', $post_id))) { return $location; }
    } elseif ('verify' !== $operation && !current_user_can('approve_revision', $post_id)) { return $location; }
    $verified = apply_filters('revisionary_editor_save_verified', true, $post_id, $operation);
    if (is_wp_error($verified) || !$verified) {
        wp_die(esc_html(is_wp_error($verified) ? $verified->get_error_message() : __('The revision could not be verified as saved.', 'revisionary')), '', ['response' => 400]);
    }
    if ('verify' === $operation) { return $location; }
    $parent_id = rvy_post_id($post_id);
    if (!$parent_id || $parent_id === (int) $post_id) { return $location; }
    $url = add_query_arg(['page' => 'rvy-revisions', 'revision' => $post_id, 'action' => $operation, 'rvy_redirect' => 'edit'], admin_url('admin.php'));
    // No editor=1 flag: this was a full save, so a stale autosave must not
    // overwrite it in the transition endpoint. That endpoint rechecks access.
    return html_entity_decode(wp_nonce_url($url, $operation . '-post_' . $parent_id . '|' . $post_id), ENT_QUOTES, 'UTF-8');
}, PHP_INT_MAX, 2);
