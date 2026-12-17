<?php
defined('ABSPATH') || exit; // Exit if accessed directly

// Gutenberg Block Editor support
//
// This script executes on the 'init' action if is_admin() and $pagenow is 'post-new.php' or 'post.php' and the block editor is active.
//

if ($_post_id = rvy_detect_post_id()) {
    // PublishPress Custom Status module is not relevant to Edit Revision screen, conflicts with Revisions scripts
    if (rvy_in_revision_workflow($_post_id)) {
        add_filter(
            'pp_module_dirs', 
            function($pp_modules) {
                unset($pp_modules['custom-status']);
                return $pp_modules;
            }
        );

        if ($_post = get_post($_post_id)) {
            // For scheduled revisions, modified date was set equal to post date for queue sorting purposes. But this causes editor to display "Immediately" as the stored publish date.
            if ($_post->post_modified_gmt == $_post->post_date_gmt) {
                global $wpdb;

                $_post->post_modified_gmt = gmdate('Y/m/d H:i:s', strtotime($_post->post_modified_gmt) - 1);
                $_post->post_modified = gmdate('Y/m/d H:i:s', strtotime($_post->post_modified) - 1);

                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->update($wpdb->posts, ['post_modified_gmt' => $_post->post_modified_gmt, 'post_modified' => $_post->post_modified], ['ID' => $_post->ID]);

                if (!empty($_SERVER['REQUEST_URI'])) {
                    if (!get_transient("revisionary-post-edit-redirect-{$_post_id}")) {
                        set_transient("revisionary-post-edit-redirect-{$_post_id}", true, 30);
                        wp_safe_redirect(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])));
                        exit;
                    }
                }
            }
        }
    }
}

if (rvy_post_revision_supported($_post_id)) {
	add_action( 'enqueue_block_editor_assets', ['RVY_PostBlockEditUI', 'disablePublishPressStatusesScripts'], 1);
	add_action( 'enqueue_block_editor_assets', array( 'RVY_PostBlockEditUI', 'act_object_guten_scripts' ) );

    add_action('admin_print_scripts', ['RVY_PostBlockEditUI', 'actPrintScripts']);
}

class RVY_PostBlockEditUI {
    // If the user is editing in a different time zone that the server's, hide the Now button because it erroneously inserts user's local time instead of server time.
    public static function actPrintScripts() {
        global $current_user;

        $userTimezoneOffset = get_user_meta($current_user->ID, 'timezone_offset', true);

        if (false === $userTimezoneOffset) {
            return;
        }

        $wp_timezone = wp_timezone();
        $utc_time = new DateTime("now", new DateTimeZone('UTC'));
        $serverTimezoneOffset = 0 - $wp_timezone->getOffset($utc_time);

        if ($userTimezoneOffset != $serverTimezoneOffset) :
        ?>
            <style type="text/css">
            .block-editor-publish-date-time-picker .components-button[aria-label="<?php esc_attr('Now');?>"] {
                display: none !important;
            }
            </style>
        <?php endif;
    }

	public static function disablePublishPressStatusesScripts() {
        global $publishpress;

        if ($post_id = rvy_detect_post_id()) {
            if (rvy_in_revision_workflow($post_id)) {
		        if (!empty($publishpress) && !empty($publishpress->custom_status->module->options)) {
		            $publishpress->custom_status->module->options->post_types = [];
		        }

                // Permalink Manager plugin
                add_filter('permalink_manager_show_uri_editor_post', 
                    function($enable, $post_obj, $post_type) {
                        return false;
                    },
                    10, 3
                );
		    }
        }
    }

	public static function act_object_guten_scripts() {
        global $current_user, $revisionary, $post;

        // This hook runs on existing post editor screens, not post-new.php.
        $is_new_post = false;

        if ('post-new.php' === ($pagenow ?? '')) {
            return;
        }
        
        if (empty($post)) {
            return;
        }

        // The Add New screen already has an auto-draft ID when assets are enqueued.
        // Pass its configuration now and let the editor wait for the first save.
        $is_new_post = 'auto-draft' === $post->post_status;

		if (!$type_obj = get_post_type_object($post->post_type)) {
            return;
        }

        if (empty($revisionary->enabled_post_types[$post->post_type]) || !$revisionary->config_loaded) {
            return;
        }

        $suffix = defined('SCRIPT_DEBUG') && SCRIPT_DEBUG ? '.dev' : '';
        
        $do_pending_revisions = rvy_get_option('pending_revisions');
        $do_scheduled_revisions = rvy_get_option('scheduled_revisions');

        if (('revision' == $post->post_type) || rvy_in_revision_workflow($post)) {
            wp_enqueue_script('rvy_editor_save', RVY_URLPATH . '/admin/revision-editor-save.js', ['wp-data', 'wp-api-fetch', 'wp-editor'], PUBLISHPRESS_REVISIONS_VERSION, true);
            wp_enqueue_script( 'rvy_object_edit', RVY_URLPATH . "/admin/rvy_revision-block-edit{$suffix}.js", array('jquery', 'jquery-form', 'rvy_editor_save', 'wp-a11y', 'wp-i18n'), defined('PUBLISHPRESS_REVISIONS_PRO_VERSION') ? PUBLISHPRESS_REVISIONS_PRO_VERSION : PUBLISHPRESS_REVISIONS_VERSION, true );
            wp_set_script_translations('rvy_object_edit', 'revisionary', plugin_dir_path(REVISIONARY_FILE) . 'languages');

            $args = \PublishPress\Revisions\PostEditorWorkflowUI::revisionLinkParams(compact('post', 'do_pending_revisions', 'do_scheduled_revisions'));

            $args['deleteCaption'] = (defined('RVY_DISCARD_CAPTION')) ? esc_html__('Discard Revision', 'revisionary') : esc_html__('Delete Revision', 'revisionary');

            if (!empty($type_obj->cap->edit_others_posts) && current_user_can($type_obj->cap->edit_others_posts)) {
                add_action('admin_print_footer_scripts', ['RVY_PostBlockEditUI', 'author_ui'], 20);
            }


        } elseif (current_user_can('edit_post', $post->ID)) {
            $status_obj = get_post_status_object($post->post_status);

		    if (!$is_new_post && empty($status_obj->public) && empty($status_obj->private) && !rvy_get_option('pending_revision_unpublished')) {
                return;
            }

            wp_enqueue_script( 'rvy_object_edit', RVY_URLPATH . "/admin/rvy_post-block-edit{$suffix}.js", array('jquery', 'jquery-form', 'wp-editor'), defined('PUBLISHPRESS_REVISIONS_PRO_VERSION') ? PUBLISHPRESS_REVISIONS_PRO_VERSION : PUBLISHPRESS_REVISIONS_VERSION, true );

            $args = \PublishPress\Revisions\PostEditorWorkflowUI::postLinkParams(compact('post', 'do_pending_revisions', 'do_scheduled_revisions'));

            if ($is_new_post) {
                $args['waitForInitialSave'] = true;
                $args['allowUnpublished'] = (bool) rvy_get_option('pending_revision_unpublished');
                $args['eligibleSavedStatuses'] = array_values(array_merge(get_post_stati(['public' => true]), get_post_stati(['private' => true])));
            }

            $args['createRevisionNonce'] = wp_create_nonce('create_revision');
            $args['submitRevisionNonce'] = wp_create_nonce('submit_revision');
            $args['createScheduledRevisionNonce'] = wp_create_nonce('create_scheduled_revision');
            $args['authorSelectNonce'] = wp_create_nonce('author_select_' . $post->ID);
        }

        $wp_timezone = wp_timezone();
        $utc_timezone = new DateTimeZone('UTC');
        $wp_time = new DateTime("now", $wp_timezone);
        $utc_time = new DateTime("now", new DateTimeZone('UTC'));

        $args['timezoneOffset'] = 0 - $wp_timezone->getOffset($utc_time);

        $args['userTimezoneOffset'] = get_user_meta($current_user->ID, 'timezone_offset', true);
        
        $args['isStatusesPro'] = rvy_status_revisions_active($post->post_type);

        $args['newRevisionDirectLink'] = (rvy_get_option('create_revision_direct_link')) 
        ? rvy_creation_action_url($post->ID, 'revise')
        : false;

        $args['nowCaption'] = esc_html__('Now', 'revisionary');
        $args['revisionCaption'] = esc_html__('Revision', 'revisionary');

        $args['approveButtonReplacesSubmit'] = defined('PUBLISHPRESS_STATUSES_PRO_VERSION') && class_exists('PublishPress_Statuses') && method_exists('PublishPress_Statuses', 'getEnabledPostTypes') && in_array($post->post_type, \PublishPress_Statuses::getEnabledPostTypes(), true);   // @todo: possible setting

        wp_localize_script( 'rvy_object_edit', 'rvyObjEdit', $args );
    }

    public static function author_ui() {
        global $post;

        if (defined('PUBLISHPRESS_MULTIPLE_AUTHORS_VERSION')) {
            return;
        }

        if (!$type_obj = get_post_type_object($post->post_type)) {
            return;
        }

        if (!rvy_get_option('allow_post_author_revision')) {
            return;
        }

        if (!rvy_can_change_revision_author($post->ID)) {
            return;
        }

        $published_post_id = rvy_post_id($post->ID);
        $published_author = get_post_field('post_author', $published_post_id);

        $author_selection = get_post_meta($post->ID, '_rvy_author_selection', true);

        $select_html = wp_dropdown_users(
            array(
                'capability'       => [$type_obj->cap->edit_posts],
                'name'             => 'rvy_post_author',
                'selected'         => ($author_selection) ? $author_selection : $published_author,
                'include_selected' => true,
                'show'             => 'display_name_with_login',
                'echo'             => false,
            )
        );

        ?>
		<script type="text/javascript">
        /* <![CDATA[ */
		jQuery(document).ready( function($) {
            $(document).on('loaded-ui', 'div.rvy-submission-div', function() {
                if (!$('div.rvy-author-selection').length) {
                    $(this).prepend(
                        "<div class='rvy-author-selection'>"
                        + '<label for="rvy_post_author">' + '<?php esc_html_e("Author", 'revisionary');?>&nbsp;</label>'
                        + '</div>'
                        + "<div class='rvy-author-selection'>"
                        + <?php echo wp_json_encode($select_html, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
                        + '</div>'
                    );
                }
            });

            $(document).on('change', 'div.rvy-author-selection select', function(e) {
                var data = {'rvy_ajax_field': 'author_select', 'rvy_ajax_value': <?php echo esc_attr($post->ID);?>, 'rvy_selection': $('div.rvy-author-selection select').val(), '_rvynonce': '<?php echo esc_attr(wp_create_nonce('author_select_' . $post->ID));?>'};

                // Keep focus on the select while saving (WCAG 2.4.3); announce the result (WCAG 4.1.3)
                $('div.rvy-author-selection select').attr('aria-busy', 'true');

                $.ajax({
                    url: rvyObjEdit.ajaxurl,
                    data: data,
                    dataType: "html",
                    success: revisionarySelectAuthorDone,
                    error: revisionarySelectAuthorError
                });
            });

            function revisionarySelectAuthorDone() {
                $('div.rvy-author-selection select').removeAttr('aria-busy');
                rvyAuthorSpeak('<?php echo esc_js(__('Author saved.', 'revisionary'));?>');
            }

            function revisionarySelectAuthorError() {
                $('div.rvy-author-selection select').removeAttr('aria-busy');
                rvyAuthorSpeak('<?php echo esc_js(__('The author could not be saved.', 'revisionary'));?>');
            }

            function rvyAuthorSpeak(msg) {
                if (window.wp && wp.a11y && wp.a11y.speak) {
                    wp.a11y.speak(msg);
                }
            }
        });
		/* ]]> */
		</script>
		<?php
    }
} // end class
