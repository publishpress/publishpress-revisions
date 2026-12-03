<?php
defined('ABSPATH') || exit;

/*
 * Post Edit: UI modifications for Classic Editor
 */
class RvyPostEdit {
    function __construct() {
        add_action('admin_head', array($this, 'act_admin_head') );

        // deal with case where another plugin replaced publish metabox
        add_filter('presspermit_preview_post_label', [$this, 'fltPreviewLabel']);
        add_filter('presspermit_preview_post_title', [$this, 'fltPreviewTitle']);

        add_action('post_submitbox_misc_actions', [$this, 'act_post_submit_revisions_links'], 5);
        add_action('post_submitbox_misc_actions', [$this, 'actPostSubmitboxActions'], 20);

        add_filter('user_has_cap', [$this, 'fltAllowBrowseRevisionsLink'], 50, 3);

        add_filter('revisionary_apply_revision_allowance', [$this, 'fltRevisionAllowance'], 5, 2);
    }

    function act_admin_head() {
        // An early Classic prediction can be superseded by a builder's filter.
        $screen = get_current_screen();
        if ($screen && $screen->is_block_editor()) { return; }
        global $post;
        ?>
        <script type="text/javascript">
        /* <![CDATA[ */
        jQuery(document).ready( function($) {
            var rvyNowCaption = "<?php esc_html_e( 'Current Time', 'revisionary' );?>";
            $('#publishing-action #publish').show();

            <?php
            if (rvy_use_visual_compare() && !empty($post->ID)) {
                $browse_revisions = wp_get_post_revisions(
                    $post->ID,
                    [
                        'posts_per_page' => 1,
                        'orderby' => 'date ID',
                        'order' => 'DESC',
                    ]
                );
                $browse_revision = $browse_revisions ? reset($browse_revisions) : null;
                if ($browse_revision) {
                    ?>
                    $('#revisions .misc-pub-revisions a, .misc-pub-revisions a').filter(function() {
                        return /(?:^|\/)revision\.php(?:\?|$)/.test(this.href) && String(<?php echo (int) $browse_revision->ID; ?>) === (new URL(this.href, window.location.href)).searchParams.get('revision');
                    }).attr('href', <?php echo wp_json_encode(rvy_compare_url($browse_revision->ID)); ?>);
                    <?php
                }
            }
            ?>

            <?php if (rvy_get_option('revision_archive_deletion') && (is_content_administrator_rvy() || (current_user_can('delete_post', $post->ID) && current_user_can('restore_revisions')))):
                $revisions = wp_get_post_revisions( $post->ID );
                ?>
                var rvyDeleteURL = {};
                <?php
                foreach ($revisions as $revision) {
                    if (!rvy_can_read_post($revision->ID) || wp_is_post_autosave($revision)) {
                        continue;
                    }

                    ?>
                    rvyDeleteURL[<?php echo esc_attr($revision->ID);?>] = '<?php echo esc_url(wp_nonce_url(admin_url("admin.php?page=rvy-revisions&amp;action=delete&amp;revision={$revision->ID}"), 'delete-revision_' . $revision->ID ));?>'; 
                    <?php
                }
            ?>
                $('ul.post-revisions li').each(function(i, e) {
                    var revisionURL = $(this).find('a').attr('href');
                    var revPos = revisionURL.indexOf('revision=');

                    if (!revPos) {
                        return;
                    }

                    revisionURL = revisionURL.substring(revPos);

                    var urlParams = new URLSearchParams(revisionURL);
                    var revisionID = urlParams.get('revision');

                    if (typeof rvyDeleteURL[revisionID] != 'undefined') {
                        $(this).append(' <a href="' + rvyDeleteURL[revisionID] + '" class="rvy-delete" aria-label="<?php echo esc_attr( esc_html__( 'Delete revision', 'revisionary' ) ); ?>"><?php esc_html_e('Delete', 'revisionary');?></a>');
                    }
                });
            <?php endif;?>
        });
        /* ]]> */
        </script>

        <style>
        ul.post-revisions a.rvy-delete {text-decoration: none; color:#b32d2e}
        </style>

        <?php
        if (!empty($post) && !rvy_is_supported_post_type($post->post_type)) {
            return;
        }

        wp_enqueue_script( 'rvy_post', RVY_URLPATH . "/admin/post-edit.js", array('jquery'), PUBLISHPRESS_REVISIONS_VERSION, true );

        $suffix = defined('SCRIPT_DEBUG') && SCRIPT_DEBUG ? '.dev' : '';

        $do_pending_revisions = rvy_get_option('pending_revisions');
        $do_scheduled_revisions = rvy_get_option('scheduled_revisions');

        $wp_timezone = wp_timezone();
        $utc_time = new DateTime("now", new DateTimeZone('UTC'));

        $args = [];
        $args['timezoneOffset'] = 0 - $wp_timezone->getOffset($utc_time);

        if (('revision' == $post->post_type) || rvy_in_revision_workflow($post)) {
            wp_enqueue_script('rvy_editor_save', RVY_URLPATH . '/admin/revision-editor-save.js', [], PUBLISHPRESS_REVISIONS_VERSION, true);
            wp_enqueue_script('rvy_object_edit', RVY_URLPATH . "/admin/rvy_revision-classic-edit{$suffix}.js", ['jquery', 'jquery-form', 'rvy_editor_save'], PUBLISHPRESS_REVISIONS_VERSION, true);

            $args = array_merge($args, \PublishPress\Revisions\PostEditorWorkflowUI::revisionLinkParams(compact('post', 'do_pending_revisions', 'do_scheduled_revisions')));

            wp_enqueue_script('rvy_revision_delete', RVY_URLPATH . '/admin/revision-delete-confirm.js', ['jquery'], PUBLISHPRESS_REVISIONS_VERSION, true);
            wp_localize_script('rvy_revision_delete', 'rvyDeleteConfirm', [
                'title' => __('Delete Revision', 'revisionary'),
                'message' => __('Delete this revision and leave the editor? Any unsaved changes to this revision will be discarded.', 'revisionary'),
                'confirm' => __('Delete revision', 'revisionary'),
                'cancel' => __('Continue editing revision', 'revisionary'),
            ]);

            $args['deleteCaption'] = (defined('RVY_DISCARD_CAPTION')) ? esc_html__( 'Discard Revision', 'revisionary' ) : esc_html__('Delete Revision', 'revisionary');

            $args['submissionDelay'] = (defined('PUBLISHPRESS_VERSION')) ? 2000 : 200;

            $args['isStatusesPro'] = rvy_status_revisions_active($post->post_type);


            $args['revisionCaption'] = esc_html__('Revision', 'revisionary');

            wp_localize_script( 'rvy_object_edit', 'rvyObjEdit', $args );

            if (defined('PUBLISHPRESS_VERSION')) {
                wp_dequeue_script('publishpress-custom_status');
                wp_dequeue_style('publishpress-custom_status');
            }

            $type_obj = get_post_type_object($post->post_type);

            if ($type_obj && !empty($type_obj->cap->edit_others_posts) && current_user_can($type_obj->cap->edit_others_posts)) {
                add_action('admin_print_footer_scripts', ['RvyPostEdit', 'author_ui'], 20);
            }

        } elseif (current_user_can('edit_post', $post->ID)) {
            if (rvy_post_revision_supported($post)) {
	            $status_obj = get_post_status_object($post->post_status);

                if (('future' != $post->post_status) && (!empty($status_obj->public) || !empty($status_obj->private) || ('attachment' === $post->post_type && 'inherit' === $post->post_status) || rvy_get_option('pending_revision_unpublished'))) {
                    wp_enqueue_script('rvy_object_edit', RVY_URLPATH . "/admin/rvy_post-classic-edit{$suffix}.js", ['jquery', 'jquery-form'], PUBLISHPRESS_REVISIONS_VERSION, true);

                    $args = array_merge($args, \PublishPress\Revisions\PostEditorWorkflowUI::postLinkParams(compact('post', 'do_pending_revisions', 'do_scheduled_revisions')));

                    $args['createRevisionNonce'] = wp_create_nonce('create_revision');

                    $args['createScheduledRevisionNonce'] = wp_create_nonce('create_scheduled_revision');

                    $args['newRevisionDirectLink'] = (rvy_get_option('create_revision_direct_link')) 
                    ? rvy_creation_action_url($post->ID, 'revise')
                    : false;

                    wp_localize_script( 'rvy_object_edit', 'rvyObjEdit', $args );
                }
            } else {
                return;
            }
        }

        $_args = array(
            'nowCaption' => esc_html__( 'Current Time', 'revisionary' ),
            'timezoneOffset' => $args['timezoneOffset']
        );
        wp_localize_script( 'rvy_post', 'rvyPostEdit', $_args );
	}

    public function fltPreviewLabel($preview_caption) {
        global $post;

        $type_obj = get_post_type_object($post->post_type);

        if ($type_obj && empty($type_obj->public)) {
            return $preview_caption;
        }

        $preview_caption = esc_html_x( 'Preview', 'verb', 'revisionary' );

        return $preview_caption;
    }

    public function fltPreviewTitle($preview_title) {
        global $post;

        if (!empty($post) && !empty($post->ID) && rvy_in_revision_workflow($post->ID)) {
            $type_obj = get_post_type_object($post->post_type);

            if ($type_obj && !empty($type_obj->public)) {
                $preview_title = esc_html__('View revision in progress', 'revisionary');
            }
        }

        return $preview_title;
    }

    function actPostSubmitboxActions($post) {
        global $revisionary;

        if (
        !empty($_REQUEST['rvy_new'])                                                        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        || (!rvy_in_revision_workflow($post) && !wp_is_post_revision($post))
        || (rvy_in_revision_workflow($post) && empty($revisionary->enabled_post_types[$post->post_type]))
        || (wp_is_post_revision($post) && empty($revisionary->enabled_post_types_archive[$post->post_type]))
        ) {
            return;
        }
        ?>
        <div id="preview-action" class="rvy-misc-actions" style="float: left; padding: 5px 10px 10px 10px">

        <?php
        $compare_link = rvy_compare_url($post->ID);
        $compare_button = esc_html_x('Compare', 'revisions', 'revisionary');
        $compare_title = esc_html__('Compare this revision to published copy, or to other revisions', 'revisionary');
        ?>

        <?php self::revision_preview_button($post); ?>

        <a id="rvy_compare_button" class="preview button" href="<?php echo esc_url($compare_link); ?>" target="_blank" id="revision-compare"
        title="<?php echo esc_attr($compare_title);?>" style="float:right"><?php echo esc_html($compare_button); ?></a>

        </div>

        <?php
    }

    public static function revision_preview_button($post)
    {
        if (empty($post) || !is_object($post) || empty($post->ID)) {
            return;
        }

        if (!empty($_REQUEST['rvy_new']) || !rvy_in_revision_workflow($post->ID)) {         // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return;
        }

        if ($type_obj = get_post_type_object($post->post_type)) {
            if (empty($type_obj->public) && empty($type_obj->publicly_queryable)) {
                return;
            }
        }

        ?>
        <?php
        $preview_link = rvy_preview_url($post->ID);
        $preview_button = esc_html__('View Saved Revision', 'revisionary');

        if (current_user_can('approve_revision', $post->ID)) {
            $preview_title = esc_html__('View / moderate saved revision', 'revisionary');

        } elseif ($type_obj && !empty($type_obj->public)) {
            $preview_title = esc_html__('View saved revision', 'revisionary');
        }

        ?>
        <a class="preview button" href="<?php echo esc_url($preview_link); ?>" target="revision-preview" id="revision-preview"
           title="<?php echo esc_attr($preview_title);?>"><?php echo esc_html($preview_button); ?></a>
        <?php
    }

    function act_post_submit_revisions_links() {
        global $post;

        // These links do not apply when editing a revision
        if (rvy_in_revision_workflow($post) || !current_user_can('edit_post', $post->ID) || !rvy_is_supported_post_type($post->post_type)) {
            return;
        }

        if (rvy_get_option('scheduled_revisions')) {
	        if ($_revisions = rvy_get_post_revisions($post->ID, 'future-revision', ['orderby' => 'ID', 'order' => 'ASC'])) {
	            ?>
	            <div class="misc-pub-section">
	            <?php
	            printf('%s' . esc_html(pp_revisions_status_label('future-revision', 'plural')) . ': %s', '<span class="dashicons dashicons-clock"></span>&nbsp;', '<b>' . esc_html(count($_revisions)) . '</b>');
	            ?>
	            <a class="hide-if-no-js"
                    href="<?php echo esc_url(rvy_compare_url('future-revision', ['post_id' => $post->ID]));?>" target="_revision_diff"><?php echo esc_html_x('Compare', 'revisions', 'revisionary'); ?></a>
	            </div>
	            <?php
	        }
        }

        if (rvy_get_option('pending_revisions')) {
	        if ($_revisions = rvy_get_post_revisions($post->ID, 'pending-revision', ['orderby' => 'ID', 'order' => 'ASC'])) {
	            ?>
	            <div class="misc-pub-section">
	            <?php
	            printf('%s' . esc_html(pp_revisions_status_label('pending-revision', 'plural')) . ': %s', '<span class="dashicons dashicons-edit"></span>&nbsp;', '<b>' . esc_html(count($_revisions)) . '</b>');
	            ?>
	            <a class="hide-if-no-js"
                    href="<?php echo esc_url(rvy_compare_url('pending-revision', ['post_id' => $post->ID]));?>" target="_revision_diff"><?php echo esc_html_x('Compare', 'revisions', 'revisionary'); ?></a>
	            </div>
	            <?php
	        }
	    }
    }

    function fltAllowBrowseRevisionsLink($wp_blogcaps, $reqd_caps, $args) {
        if (!empty($args[0]) && ('edit_post' == $args[0]) && !empty($args[2])) {
            if ($_post = get_post((int) $args[2])) {
                if ('revision' == $_post->post_type && current_user_can('edit_post', $_post->post_parent)) {
                    if (did_action('post_submitbox_minor_actions')) {
                        if (!did_action('post_submitbox_misc_actions')) {
                            $wp_blogcaps = array_merge($wp_blogcaps, array_fill_keys($reqd_caps, true));
                        } else {
                            remove_filter('user_has_cap', [$this, 'fltAllowBrowseRevisionsLink'], 50, 3);
                        }
                    }
                }
            }

        }

        return $wp_blogcaps;
    }

    function fltRevisionAllowance($allowance, $post_id) {
        // Ensure that revision "edit" link is not suppressed for the Revisions > Browse link
        if (did_action('post_submitbox_minor_actions') && !did_action('post_submitbox_misc_actions')) {
            $allowance = true;
        }

        return $allowance;
    }

    // @todo: merge with RVY_PostBlockEditUI::author_ui()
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

        $select_html = str_replace(["\n", "\r"], '', $select_html);
        ?>
		<script type="text/javascript">
        /* <![CDATA[ */
		jQuery(document).ready( function($) {
            //$(document).on('loaded-ui', 'div.rvy-submission-div', function() {
                $('div.misc-pub-section:first').after(
                    "<div class='misc-pub-section'><div class='rvy-author-selection'>"
                    + '<label for="rvy_post_author">' + '<?php esc_html_e("Author", 'revisionary');?>&nbsp;</label>'
                    + '</div>'
                    + "<div class='rvy-author-selection'>"
                    + "<?php echo $select_html;     // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"
                    + '</div></div>'
                );
            //});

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
}
