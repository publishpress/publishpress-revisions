<?php
defined('ABSPATH') || exit;

do_action('revisionary_load_options_ui');

class RvyOptionUI {
	private static $instance = null;

	private const UPGRADE_PRO_URL = 'https://publishpress.com/revisions/';

	private $sitewide;
	private $customize_defaults;
	var $form_options;
	private $tab_captions;
	var $section_captions;
	var $option_captions;
	private $all_options;
	private $all_otype_options;
	private $def_otype_options;
	private $display_hints = true;

	var $defined_integrations = [];
	var $available_integrations = [];

	var $section_name = '';
	var $subsection_name = '';
	var $section_options = false;
	var $subsection_options = false;

	public static function instance($args = [])
    {
        if (is_null(self::$instance)) {
            self::$instance = new RvyOptionUI($args);
        }

        return self::$instance;
	}

    private function __construct($args = [])
    {
		$defaults = ['sitewide' => false, 'customize_defaults' => false];
		$args = array_merge($defaults, (array)$args);

		$this->sitewide = $args['sitewide'];
		$this->customize_defaults = $args['customize_defaults'];
		$this->display_hints = rvy_get_option( 'display_hints' );

		$this->loadIntegrations();
    }

	private function capabilities_settings_link( $option_name ) {
		$caption = esc_html__( 'PublishPress Capabilities', 'revisionary' );

		if ( defined( 'PUBLISHPRESS_CAPS_VERSION' ) ) {
			// Disabled restrictions are not listed in the Capabilities role editor.
			if ( ! rvy_get_option( $option_name ) ) {
				return $caption;
			}

			return '<a href="' . esc_url( admin_url( 'admin.php?page=pp-capabilities&pp_caps_tab=publishpress-revisions' ) ) . '">' . $caption . '</a>';
		}

		// WordPress requires install_plugins even to open plugin information.
		if ( current_user_can( 'install_plugins' ) && current_user_can( 'activate_plugins' ) ) {
			add_thickbox();
			wp_enqueue_script( 'plugin-install' );
			$url = self_admin_url( 'plugin-install.php?tab=plugin-information&plugin=capability-manager-enhanced&TB_iframe=true&width=640&height=678' );
			return '<a href="' . esc_url( $url ) . '" class="thickbox">' . $caption . '</a>';
		}

		return '<a href="https://wordpress.org/plugins/capability-manager-enhanced/" target="_blank" rel="noopener noreferrer">' . $caption . '</a>';
	}

	function setSection($section_name) {
		$this->section_name = $section_name;
		$this->section_options = false;
	}

	function setSubsection($subsection_name) {
		$this->subsection_name = $subsection_name;
		$this->subsection_options = false;
	}


    /** Native setting captions and groups, shared with non-browser clients. */
    /** Native field identifiers and captions shared by the form and typed clients. */
    public function getNativeFieldChoices(bool $copy = false): array
    {
        $fields = [
            'post_content' => __('Content', 'revisionary'), 'post_title' => __('Title', 'revisionary'),
            'post_date' => __('Date', 'revisionary'), 'post_status' => __('Status', 'revisionary'),
            'post_parent' => __('Parent', 'revisionary'), 'post_name' => __('Slug', 'revisionary'),
            'post_excerpt' => __('Excerpt', 'revisionary'), 'post_author' => __('Author', 'revisionary'),
            '_thumbnail_id' => __('Thumbnail', 'revisionary'), '_wp_page_template' => __('Template', 'revisionary'),
            'category' => __('Categories', 'revisionary'), 'post_tag' => __('Tags', 'revisionary'),
            'taxonomies' => __('Taxonomies', 'revisionary'),
        ];
        if (!$copy) { return $fields; }
        $choices = [];
        foreach ($fields as $key => $label) {
            $key = match ($key) { '_thumbnail_id' => 'post_thumbnail', '_wp_page_template' => 'post_template', default => $key };
            $choices[$key] = $label;
        }
        return $choices;
    }

    /**
     * Settings that require a particular workflow, integration or editor.
     * Keep this independent of rendering so API clients can validate without
     * running settings screen hooks that perform maintenance or emit markup.
     */
    public function nativeSettingAvailability(): array
    {
        global $wp_version;

        $pending = (bool) rvy_get_option('pending_revisions');
        $scheduled = (bool) rvy_get_option('scheduled_revisions');
        $preview = (bool) rvy_get_option('revision_preview_links');
        $pro = defined('PUBLISHPRESS_REVISIONS_PRO_VERSION');
        $planner = defined('PUBLISHPRESS_VERSION');
        $modernPlanner = $planner && version_compare(PUBLISHPRESS_VERSION, '4.6-beta', '>=');
        $plannerNotifications = (bool) rvy_get_option('use_publishpress_notifications');
        $legacyControls = $modernPlanner || !$pro || !$planner || !$plannerNotifications;
        $legacyEmail = $legacyControls && rvy_get_option('legacy_notifications');
        $wp7 = version_compare($wp_version, '7.0', '>=');
        $available = [
            'async_scheduled_publish' => $scheduled && rvy_get_option('legacy_scheduled_publication') && !function_exists('relevanssi_query'),
            'revision_limit_compat_mode' => (bool) rvy_get_option('revision_limit_per_post'),
            'rev_publication_delete_ed_comments' => $planner,
            'use_publishpress_notifications' => $pro && $modernPlanner,
            'planner_notifications_access_limited' => $pro && $legacyControls && $plannerNotifications
                && defined('PRESSPERMIT_VERSION') && defined('RVY_CONTENT_ROLES'),
            'legacy_notifications' => $legacyControls,
            'revision_update_notifications' => $legacyEmail && $pending
                && (rvy_get_option('pending_rev_notify_admin') || rvy_get_option('pending_rev_notify_author')),
            'use_notification_buffer' => (bool) $legacyEmail,
            'visual_compare' => $wp7 && !rvy_visual_compare_disabled(),
            'visual_compare_javascript' => $wp7,
            'rvy_compare_other_internal_fields' => $wp7 && rvy_use_visual_compare(),
            'preview_link_type' => $preview,
            'preview_link_alternate_preview_arg' => $preview && !(defined('RVY_PREVIEW_ARG_LOCKED') && defined('RVY_PREVIEW_ARG')),
            'home_preview_set_home_flag' => $preview,
            'apply_post_exceptions' => defined('PRESSPERMIT_VERSION') && version_compare(PRESSPERMIT_VERSION, '4.4.3-beta2', '>='),
            'revision_edit_disable_rank_math' => class_exists('RankMath'),
            'enable_classic_metaboxes' => $wp7,
            'archive_postmeta_on_edit' => $pro,
            'revision_restore_require_cap' => $pro,
            'past_revisions_order_by' => $pro,
            'pending_revision_unpublished' => $pro && $pending,
            'publish_by_revision' => $pro && $pending && rvy_get_option('pending_revision_unpublished'),
            'unfiltered_preview_links' => $pro && $preview,
        ];
        $available += array_fill_keys([
            'revise_posts_capability', 'revision_editor_bg_color', 'pending_revision_update_post_date',
            'pending_revision_update_modified_date', 'auto_submit_revisions_any_user',
            'auto_submit_revisions', 'hide_submit_if_can_approve', 'compare_revisions_direct_approval',
        ], $pending);
        $available += array_fill_keys([
            'scheduled_revision_update_post_date', 'scheduled_revision_update_modified_date', 'scheduled_publish_cron',
        ], $scheduled);
        $available += array_fill_keys([
            'revision_queue_capability', 'manage_unsubmitted_capability', 'revisor_lock_others_revisions',
            'revisor_hide_others_revisions', 'admin_revisions_to_own_posts', 'view_filters_include_unsubmitted_revisions',
            'admin_menu_pending_count_icon', 'front_end_indicator',
        ], $pending || $scheduled);
        $available['deletion_queue'] = $pro && ($pending || $scheduled);
        $available += array_fill_keys([
            'pending_rev_notify_admin', 'pending_rev_notify_author', 'pending_rev_notify_revisor',
            'rev_approval_notify_admin', 'rev_approval_notify_author', 'rev_approval_notify_revisor',
        ], $legacyEmail && $pending);
        $available += array_fill_keys([
            'publish_scheduled_notify_admin', 'publish_scheduled_notify_author', 'publish_scheduled_notify_revisor',
        ], $legacyEmail && $scheduled);

        return $available;
    }

    public function nativeSettingChoices(): array
    {
        $notification = [
            0 => __('Never', 'revisionary'),
            1 => __('By default', 'revisionary'),
            'always' => __('Always', 'revisionary'),
        ];
        return [
            'pending_rev_notify_admin' => $notification,
            'pending_rev_notify_author' => $notification,
            'preview_link_type' => [
                '' => __('Published Post Slug', 'revisionary'),
                'revision_slug' => __('Revision Slug', 'revisionary'),
                'id_only' => __('Revision ID only', 'revisionary'),
            ],
            'past_revisions_order_by' => ['' => __('Post Date', 'revisionary'), 'modified' => __('Modification Date', 'revisionary')],
            'revision_limit_per_post' => [
                0 => __('Allow any number of Revisions per post.', 'revisionary'),
                1 => __('Prevent Revision creation if another was already created.', 'revisionary'),
                'submitted' => __('Prevent Revision creation if another was already submitted.', 'revisionary'),
            ],
        ];
    }

    public function getNativeSettingsDefinition() {
$pending_revision_singular = pp_revisions_status_label('pending-revision', 'name');
$pending_revision_plural = rvy_get_option('revision_statuses_noun_labels') ? pp_revisions_status_label('pending-revision', 'plural') : esc_html__('Revision Submission', 'revisionary');
$pending_revision_basic = pp_revisions_status_label('pending-revision', 'basic');
$future_revision_singular = pp_revisions_status_label('future-revision', 'name');

$pp_notif_url = admin_url('edit.php?post_type=psppnotif_workflow');

$this->option_captions = apply_filters('revisionary_option_captions',
	[
	'revision_statuses_noun_labels' =>			esc_html__('Use alternate labeling: "Working Copy" > "Change Request" > "Scheduled Change"', 'revisionary'),
	'revision_queue_capability' =>				esc_html__("New Revisions access requires role capability", 'revisionary'),
	'manage_unsubmitted_capability' =>			sprintf(esc_html__('Managing %s requires role capability', 'revisionary'), pp_revisions_status_label('draft-revision', 'plural')),
	'duplicate_posts_capability' =>             esc_html__('Post Duplication requires role capability', 'revisionary'),
	'copy_posts_capability' =>					rvy_get_option('revision_statuses_noun_labels') ? esc_html__("Working Copy creation requires role capability", 'revisionary') : esc_html__("Revision creation requires role capability", 'revisionary'),
	'caption_copy_as_edit' =>					sprintf(esc_html__('Posts / Pages list: Use "Edit" caption for %s link', 'revisionary'), pp_revisions_status_label('draft-revision', 'submit_short')),
	'pending_revisions' => 						sprintf(esc_html__('Enable %s', 'revisionary'), $pending_revision_plural),
	'revision_limit_per_post' =>				esc_html__('Revision Limit', 'revisionary'),
	'create_revision_reuse_unsubmitted' => esc_html__("Create Revision redirects to user's existing Unsubmitted Revision", 'revisionary'),
	'revision_limit_compat_mode' =>				esc_html__('Refresh "Has Revision" flag before suppressing Create Revision', 'revisionary'),
	'revision_unfiltered_html_check' =>			esc_html__("If post contains custom html, require unfiltered_html capability", 'revisionary'),
	'auto_submit_revisions' =>					esc_html__("Auto-submit revisions created by a user with publishing capability", 'revisionary'),
	'auto_submit_revisions_any_user' =>			esc_html__("Auto-submit revisions", 'revisionary'),
	'scheduled_revisions' => 					sprintf(esc_html__('Enable %s', 'revisionary'), pp_revisions_status_label('future-revision', 'plural')),
	'revise_posts_capability' =>				rvy_get_option('revision_statuses_noun_labels') ? esc_html__("Change Request submission require role capability", 'revisionary') : esc_html__("Revision submission requires role capability", 'revisionary'),
	'revisor_lock_others_revisions' =>			esc_html__("Editing others' Revisions requires role capability", 'revisionary'),
	'revisor_hide_others_revisions' => 			esc_html__("Listing others' Revisions requires role capability", 'revisionary'),
    'visual_compare_javascript' => 				esc_html__('Enable javascript in visual compare', 'revisionary'),
	'visual_compare' =>							esc_html__('Use visual compare for Revisions', 'revisionary'),
	'rvy_compare_other_internal_fields' =>		esc_html__('Include unidentified internal fields on Compare screen', 'revisionary'),
	'admin_menu_pending_count_icon' =>			esc_html__('Show Submitted Revisions count in Admin menu', 'revisionary'),
	'front_end_indicator' =>					esc_html__('Show indicator on front end if page has Revisions', 'revisionary'),
	'admin_revisions_to_own_posts' =>			esc_html__("Users can always administer revisions to their own editable posts", 'revisionary'),
	'revision_update_notifications' =>			esc_html__('Also notify on Revision Update', 'revisionary'),
	'trigger_post_update_actions' => 			esc_html__('Apply API actions to mimic Post Update', 'revisionary'),
	'diff_display_strip_tags' => 				esc_html__('Hide html tags on Compare screen', 'revisionary'),
	'compare_revisions_hide_copy_buttons' => 	esc_html__('Hide copy buttons on Compare screen', 'revisionary'),
	'scheduled_publish_cron' =>					esc_html__('Legacy: Schedule Revisions with WP-Cron', 'revisionary'),
	'wp_cron_usage_detected' =>					esc_html__('Site uses a custom trigger for WP-Cron tasks', 'revisionary'),
	'async_scheduled_publish' => 				esc_html__('Asynchronous Publishing', 'revisionary'),
	'revision_editor_bg_color' =>				esc_html__('Editor background color', 'revisionary'),
	'scheduled_revision_update_post_date' => 	esc_html__('Update Publish Date', 'revisionary'),
	'pending_revision_update_post_date' => 		esc_html__('Update Publish Date', 'revisionary'),
	'scheduled_revision_update_modified_date' => esc_html__('Update Modified Date', 'revisionary'),
	'pending_revision_update_modified_date' => 	esc_html__('Update Modified Date', 'revisionary'),

	'use_publishpress_notifications' =>			(defined('PUBLISHPRESS_VERSION'))
												? sprintf(__('Use %1$sPlanner Notifications%2$s', 'revisionary'), "<strong><a class='planner-notif-link' href='$pp_notif_url'>", '</a></strong>')
												: sprintf(__('Use %1$sPlanner Notifications%2$s', 'revisionary'), '', ''),

	'pending_rev_notify_author' => 				sprintf(esc_html__('Email original Author when a %s is submitted', 'revisionary'), $pending_revision_basic),
	'rev_approval_notify_author' => 			sprintf(esc_html__('Email the original Author when a %s is approved', 'revisionary'), $pending_revision_singular),
	'rev_approval_notify_revisor' => 			sprintf(esc_html__('Email the Revisor when a %s is approved', 'revisionary'), $pending_revision_singular),
	'publish_scheduled_notify_author' => 		sprintf(esc_html__('Email the original Author when a %s is published', 'revisionary'), $future_revision_singular),
	'publish_scheduled_notify_revisor' => 		sprintf(esc_html__('Email the Revisor when a %s is published', 'revisionary'), $future_revision_singular),
	'use_notification_buffer' => 				esc_html__('Enable notification buffer', 'revisionary'),
	'revisor_role_add_custom_rolecaps' => 		esc_html__('Revisors can create a new revision for any custom post type', 'revisionary' ),
	'require_edit_others_drafts' => 			esc_html__("Prevent Revisors from editing others' unpublished Posts", 'revisionary' ),
	'add_revisions_index' =>					esc_html__('Add database index to posts table for Revision queries', 'revisionary'),
	'display_hints' => 							esc_html__('Display Hints', 'revisionary'),
	'delete_settings_on_uninstall' => 			esc_html__('Delete settings and Revisions if plugin is deleted', 'revisionary'),
	'revision_preview_links' => 				esc_html__('Show Preview Links', 'revisionary'),
	'preview_link_type' => 						esc_html__('Preview Link Type', 'revisionary'),
	'preview_link_alternate_preview_arg' =>		esc_html__('Modify preview link for better theme compatibility', 'revisionary'),
	'home_preview_set_home_flag' =>				esc_html__('Theme Compat: For front page revision preview, set home flag', 'revisionary'),
	'hide_submit_if_can_approve' => esc_html__('Hide submit button if user can approve revisions directly', 'revisionary'),
	'compare_revisions_direct_approval' => 		esc_html__('Approve Button on Compare screen', 'revisionary'),
	'copy_revision_comments_to_post' => 		esc_html__('Copy revision comments to published post', 'revisionary'),
	'past_revisions_order_by' =>				esc_html__('Compare Past Revisions ordering:', 'revisionary'),
	'view_filters_include_unsubmitted_revisions' => sprintf(esc_html__('List %s for "My Activity" or "Revisions to My Posts" view', 'revisionary'), pp_revisions_status_label('draft-revision', 'plural')),
	'archive_postmeta' =>						esc_html__('Archive a copy of custom fields when a submitted or scheduled revision is published', 'revisionary'),
	'archive_postmeta_on_edit' =>				esc_html__('Archive a copy of custom fields with each Past Revision', 'revisionary'),
	'extended_archive' =>						esc_html__('Keep an archive of revision edits, even after the revision is published', 'revisionary'),
	'rev_publication_delete_ed_comments' =>		esc_html__('On Revision publication, delete Editorial Comments', 'revisionary'),
	'deletion_queue' => 						esc_html__('Enable deletion queue', 'revisionary'),
	'revision_archive_deletion' => 				esc_html__('Allow Past Revisions to be deleted', 'revisionary'),
	'revision_restore_require_cap' =>			esc_html__('Restoring a Revision requires role capability', 'revisionary'),
	'permissions_compat_mode' => 				esc_html__('Compatibility Mode', 'revisionary'),
	'planner_notifications_access_limited' =>	esc_html__('Planner Notifications Access-Limited', 'revisionary'),
	'max_revision_days' =>                     esc_html__('Maximum days to keep a revision', 'revisionary'),
	'num_revisions' =>							esc_html__('Maximum Revisions per post', 'revisionary'),
	'apply_post_exceptions' =>					esc_html__('Apply Post Permissions to Revisions', 'revisionary'),
	'legacy_notifications' =>					esc_html__('Enable legacy email notifications', 'revisionary'),
	'approve_capability' =>						esc_html__('Revision Approval requires role capability', 'revisionary'),
	'approve_button_verbose' =>					esc_html__('Use extended captions for Approve button in Post Editor', 'revisionary'),
	'allow_post_author_revision' =>				esc_html__('Allow the Author field to be modified by Revision', 'revisionary'),
	'create_revision_direct_link' =>			esc_html__('Create Revision button in editor opens new tab', 'revisionary'),
	'query_loop_revision_editor_allowance' =>	esc_html__('Synced Patterns: Allow Revisors and Contributors to preview reusable content they can view but cannot edit.', 'revisionary'),
	'revision_edit_disable_rank_math' => 		esc_html__('Disable Rank Math SEO panel for Revision edit', 'revisionary'),
	'enable_postmeta_revision' =>				esc_html__('Allow custom fields (post meta) to be revisioned', 'revisionary'),
	'submit_permission_enables_creation' =>		esc_html__('Permission for Submit Revision also enables Revision creation', 'revisionary'),
	'enable_classic_metaboxes' =>				esc_html__('Enable Revisions metaboxes in Classic Editor', 'revisionary'),
	]
);

if ( defined('RVY_CONTENT_ROLES') ) {
	$this->option_captions['pending_rev_notify_admin'] = 		sprintf(esc_html__('Email designated Publishers when a %s is submitted', 'revisionary'), $pending_revision_basic);
	$this->option_captions['publish_scheduled_notify_admin'] = 	sprintf(esc_html__('Email designated Publishers when a %s is published', 'revisionary'), $future_revision_singular);
	$this->option_captions['rev_approval_notify_admin'] = 		sprintf(esc_html__('Email designated Publishers when a %s is approved', 'revisionary'), $pending_revision_singular);
} else {
	$this->option_captions['pending_rev_notify_admin'] = 		sprintf(esc_html__('Email Editors and Administrators when a %s is submitted', 'revisionary'), $pending_revision_basic);
	$this->option_captions['publish_scheduled_notify_admin'] = 	sprintf(esc_html__('Email Editors and Administrators when a %s is published', 'revisionary'), $future_revision_singular);
	$this->option_captions['rev_approval_notify_admin'] = 		sprintf(esc_html__('Email Editors and Administrators when a %s is approved', 'revisionary'), $pending_revision_singular);
}


$this->form_options = apply_filters('revisionary_option_sections', [
'features' => [
	'post_types' =>			 ['enabled_post_types', 'enabled_fields', 'enabled_post_types_archive', 'enabled_post_types_copy', 'enabled_fields_copy'],
	'statuses' => 			 [true],
	'archive' =>			 ['num_revisions', 'max_revision_days', 'archive_postmeta', 'archive_postmeta_on_edit', 'extended_archive', 'revision_archive_deletion', 'revision_restore_require_cap', 'past_revisions_order_by'],
	'working_copy' =>	 ['revision_excluded_terms', 'duplicate_posts_capability', 'copy_posts_capability', 'revisor_role_add_custom_rolecaps', 'revision_limit_per_post', 'create_revision_reuse_unsubmitted', 'revision_limit_compat_mode', 'submit_permission_enables_creation', 'allow_post_author_revision', 'create_revision_direct_link', 'query_loop_revision_editor_allowance', 'revision_unfiltered_html_check', 'auto_submit_revisions', 'auto_submit_revisions_any_user', 'revision_editor_bg_color', 'caption_copy_as_edit', 'permissions_compat_mode', 'pending_revisions', 'revise_posts_capability', 'pending_revision_update_post_date', 'pending_revision_update_modified_date', 'scheduled_revisions', 'scheduled_publish_cron', 'async_scheduled_publish', 'wp_cron_usage_detected', 'scheduled_revision_update_post_date', 'scheduled_revision_update_modified_date', 'approve_capability', 'approve_button_verbose', 'trigger_post_update_actions', 'copy_revision_comments_to_post', 'rev_publication_delete_ed_comments', 'revision_statuses_noun_labels', 'revision_queue_capability', 'manage_unsubmitted_capability', 'revisor_lock_others_revisions', 'revisor_hide_others_revisions', 'admin_menu_pending_count_icon', 'front_end_indicator', 'admin_revisions_to_own_posts', 'view_filters_include_unsubmitted_revisions', 'deletion_queue', 'hide_submit_if_can_approve', 'compare_revisions_direct_approval', 'use_publishpress_notifications', 'planner_notifications_access_limited', 'legacy_notifications', 'pending_rev_notify_admin', 'pending_rev_notify_author', 'revision_update_notifications', 'rev_approval_notify_admin', 'rev_approval_notify_author', 'rev_approval_notify_revisor', 'publish_scheduled_notify_admin', 'publish_scheduled_notify_author', 'publish_scheduled_notify_revisor', 'use_notification_buffer'],
	'notifications' =>		 [true],
	'integrations' =>		 [true],
	'revisions'		=>		 ['visual_compare', 'visual_compare_javascript', 'rvy_compare_other_internal_fields', 'revision_preview_links', 'preview_link_type', 'preview_link_alternate_preview_arg', 'home_preview_set_home_flag', 'require_edit_others_drafts', 'apply_post_exceptions', 'enable_postmeta_revision', 'diff_display_strip_tags', 'compare_revisions_hide_copy_buttons', 'revision_edit_disable_rank_math', 'add_revisions_index', 'enable_classic_metaboxes', 'display_hints', 'delete_settings_on_uninstall'],
	'license' =>			 ['edd_key'],
]
]);


        return ['captions' => $this->option_captions, 'sections' => $this->form_options];
    }

	function option_checkbox( $option_name, $tab_name, $section_name, $hint_text, $unused_arg = '', $args = '') {
		$return = array( 'in_scope' => false, 'val' => '', 'subcaption' => '', 'style' => '', 'hide' => false, 'no_escape' => false, 'disabled' => false );

		if ( ! is_array($args) )
			$args = array();

		if (!empty($this->form_options[$tab_name][$section_name]) && in_array($option_name, $this->form_options[$tab_name][$section_name], true)) {
			$this->all_options []= $option_name;


			$return['val'] = (isset($args['val'])) ? $args['val'] : rvy_get_option($option_name, $this->sitewide, $this->customize_defaults, ['bypass_condition_check' => true]);


			echo "<div class='agp-vspaced_input'";

			if (!empty($args['style'])) {
				echo " style='" . esc_attr($args['style']) . "'";
			} elseif (!empty($args['hide'])) {
				echo " style='display:none'";
			}
			
			echo ">";

			echo "<label for='" . esc_attr($option_name) . "'><input name='" . esc_attr($option_name) . "' type='checkbox' id='" . esc_attr($option_name) . "' value='1' " . checked('1', $return['val'], false) . disabled('1', !empty($args['disabled']), false) . " autocomplete='off' " . " /> ";

			if (!empty($args['no_escape'])) {
				echo $this->option_captions[$option_name];	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			} else {
				echo esc_html($this->option_captions[$option_name]);
			}

			echo "</label>";

			if ( ! empty( $args['after_label'] ) ) {
				echo wp_kses_post( $args['after_label'] );
			}

			if ( $hint_text && $this->display_hints ) {
				echo '<div class="' . esc_attr($args['hint_class'] ?? 'rvy-subtext') . '">';
				
				if (!empty($args['no_escape'])) {
					echo $hint_text;			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				} else {
					echo esc_html($hint_text);
				}
				
				echo "</div>";
			}

			if ( ! empty($args['subcaption']) )
				echo $args['subcaption'];		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

			echo "</div>";

			$return['in_scope'] = true;
			$this->section_options = true;
			$this->subsection_options = true;
		}

		return $return;
	}

	function closeSubsection() {
		if (!$this->subsection_options) :?>
			<h4>
			<?php esc_html_e('All settings on this tab are assigned network-wide.', 'revisionary'); ?>
			</h4>
		<?php endif;
	}

	function register_option($option_name) {
		if (!in_array($option_name, $this->all_options, true)) {
			$this->all_options []= $option_name;
		}
	}

function options_ui( $sitewide = false, $customize_defaults = false ) {

global $revisionary, $wpdb, $wp_version;
global $rvy_options_sitewide, $rvy_default_options;

if ( ! current_user_can( 'manage_options' ) || ( $sitewide && ! is_super_admin() ) )
	wp_die('');

?>
<div class="wrap pressshack-admin-wrapper">
<?php

if ( $sitewide )
	$customize_defaults = false;	// this is intended only for storing custom default values for site-specific options

rvy_refresh_default_options();

$this->all_options = array();

$this->tab_captions = array( 'features' => esc_html__( 'Settings', 'revisionary' ), 'optscope' => esc_html__( 'Setting Scope', 'revisionary' ) );

$this->section_captions = array(
	'features' => array(
		'post_types'			=> esc_html__('Features', 'revisionary'),
		'archive'				=> esc_html__('Past Revisions', 'revisionary'),
		'working_copy'			=> esc_html__('New Revisions', 'revisionary'),
		'scheduling'			=> esc_html__('Scheduling', 'revisionary'),
		'revisions'				=> esc_html__('Options', 'revisionary'),
		'integrations'			=> esc_html__('Integrations', 'revisionary'),
		'statuses'				=> esc_html__('Statuses', 'revisionary'),
		'notifications'			=> esc_html__('Notifications', 'revisionary'),
	)
);

// TODO: replace individual _e calls with these (and section, tab captions)
$pending_revision_singular = pp_revisions_status_label('pending-revision', 'name');
$pending_revision_plural = rvy_get_option('revision_statuses_noun_labels') ? pp_revisions_status_label('pending-revision', 'plural') : esc_html__('Revision Submission', 'revisionary');
$pending_revision_basic = pp_revisions_status_label('pending-revision', 'basic');
$future_revision_singular = pp_revisions_status_label('future-revision', 'name');

$pp_notif_url = admin_url('edit.php?post_type=psppnotif_workflow');

$this->getNativeSettingsDefinition();

if (defined('PUBLISHPRESS_STATUSES_PRO_VERSION') || $sitewide || $customize_defaults) {
	unset($this->section_captions['features']['statuses']);
	unset($this->form_options['features']['statuses']);
}

if (defined('PUBLISHPRESS_REVISIONS_PRO_VERSION') || $sitewide || $customize_defaults) {
	unset($this->section_captions['features']['notifications']);
	unset($this->form_options['features']['notifications']);
}

if ($sitewide || $customize_defaults) {
	unset($this->section_captions['features']['integrations']);
	unset($this->form_options['features']['integrations']);
}

if ( RVY_NETWORK ) {
	if ( $sitewide )
		$available_form_options = $this->form_options;

	foreach ( $this->form_options as $tab_name => $sections ) {
		foreach ( $sections as $section_name => $option_names ) {
			if ($sitewide) {
				$this->form_options[$tab_name][$section_name] = array_intersect( $this->form_options[$tab_name][$section_name], array_keys($rvy_options_sitewide) );
			} elseif ('license' != $section_name) {
				$this->form_options[$tab_name][$section_name] = array_diff( $this->form_options[$tab_name][$section_name], array_keys($rvy_options_sitewide) );
			}
		}
	}

	foreach ( $this->form_options as $tab_name => $sections )
		foreach ( array_keys($sections) as $section_name )
			if ( empty( $this->form_options[$tab_name][$section_name] ) )
				unset( $this->form_options[$tab_name][$section_name] );

	if (!$sitewide) {
		unset($this->form_options['features']['license']);
	}
}

do_action('revisionary_settings_ui', $this, $sitewide, $customize_defaults);
?>
<header>

<?php
echo '<form id="rvy-settings-form" action="" method="post" autocomplete="off">';
wp_nonce_field( 'rvy-update-options' );

if ( $sitewide )
	echo "<input type='hidden' name='rvy_options_doing_sitewide' value='1' />";

if ( $customize_defaults )
	echo "<input type='hidden' name='rvy_options_customize_defaults' value='1' />";
?>

<input type='hidden' name='ppr_tab' value='<?php echo !empty($_REQUEST['ppr_tab']) ? esc_attr(sanitize_key(str_replace('#', '', wp_unslash($_REQUEST['ppr_tab'])))) : ""; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized ?>' />
<input type='hidden' name='ppr_subtab' value='<?php echo !empty($_REQUEST['ppr_subtab']) ? esc_attr(sanitize_key(wp_unslash($_REQUEST['ppr_subtab']))) : ""; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized ?>' />

<table role="presentation"><tr>
<td>
<h1 class="wp-heading-inline"><?php
if ( $sitewide )
	esc_html_e('PublishPress Revisions Network Settings', 'revisionary');
elseif ( $customize_defaults )
	esc_html_e('PublishPress Revisions Network Defaults', 'revisionary');
elseif ( RVY_NETWORK )
	esc_html_e('PublishPress Revisions Site Settings', 'revisionary');
else
	esc_html_e('PublishPress Revisions Settings', 'revisionary');
?>
</h1>
</td>
<td>
</td>
</tr></table>

</header>

<?php
$div_class = apply_filters('publishpress_revisions_settings_sidebar_class', '');
?>

<div id="poststuff">

	<div id="post-body" class="metabox-holder <?php echo esc_attr($div_class);?>">	

	<div class="pp-group-wrapper" style="display:flex;width: 100%;flex-wrap:wrap;">
	<div id="post-body-content" style="flex-basis: <?php if (defined('PUBLISHPRESS_REVISIONS_PRO_VERSION')) echo '100%'; else echo 'calc(99% - 270px)';?>" class="ppseries-settings-body-content">

<?php
if ( $sitewide ) {
	$color_class = 'rs-backgray';

} elseif ( $customize_defaults ) {
	$color_class = 'rs-backgreen';
	echo '<p style="margin-top:0">';
	esc_html_e( 'These are the default settings for options which can be adjusted per-site.', 'revisionary' );
	echo '</p>';

} else
	$color_class = 'rs-settings';

if ( $sitewide || $customize_defaults ) {
	$class_selected = "agp-selected_agent agp-agent $color_class";
	$class_unselected = "agp-unselected_agent agp-agent";

	// todo: prevent line breaks in these links
	echo "<ul class='rs-list_horiz' style='margin-bottom:-0.1em'>"
		. "<li class='" . esc_attr($class_selected) . "'>"
		. "<a id='rvy_show_features' href='javascript:void(0)' onclick=\""
		. "agp_swap_display('rvy-features', 'rvy-optscope', 'rvy_show_features', 'rvy_show_optscope', '" . esc_attr($class_selected) . "', '" . esc_attr($class_unselected) . "');"
		. "\">" . esc_html($this->tab_captions['features']) . '</a>'
		. '</li>';

	if ( $sitewide ) {
		echo "<li class='" . esc_attr($class_unselected) . "'>"
			. "<a id='rvy_show_optscope' href='javascript:void(0)' onclick=\""
			. "agp_swap_display('rvy-optscope', 'rvy-features', 'rvy_show_optscope', 'rvy_show_features', '" . esc_attr($class_selected) . "', '" . esc_attr($class_unselected) . "');"
			. "\">" . esc_html($this->tab_captions['optscope']) . '</a>'
			. '</li>';
	}

	echo '</ul>';
}

// ------------------------- BEGIN Features tab ---------------------------------

$tab = 'features';
echo "<div id='rvy-features' style='clear:both;margin:0' class='" . esc_attr($color_class) . "'>";

if ( rvy_get_option('display_hints', $sitewide, $customize_defaults) ) {
	echo '<div class="rs-optionhint publishpress-headline"><span>';

	if ( $sitewide ) {
		printf( esc_html__('Use this tab to make NETWORK-WIDE changes to PublishPress Revisions settings. %s', 'revisionary'), '' );
		
		if ( count( $rvy_options_sitewide ) < count( $rvy_default_options ) ) {
			printf( esc_html__( 'You can also specify %1$sdefaults for site-specific settings%2$s.', 'revisionary' ), '<a href="admin.php?page=rvy-default_options">', '</a>' );
		}
	} elseif ( $customize_defaults ) {
		esc_html_e('Here you can change the default value for settings which are controlled separately on each site.', 'revisionary');
	}

	if ( RVY_NETWORK && is_super_admin() ) {
		if ( ! $sitewide ) {
			global $blog_id;

			echo ' ';

			if ( is_main_site($blog_id) ) {
				printf( esc_html__('Note that %1$s network-wide settings%2$s may also be available.', 'revisionary'), "<a href='admin.php?page=rvy-net_options'>", '</a>');
			} else {
				printf( esc_html__('Note that %1$s network-wide settings%2$s may also be available.', 'revisionary'), '', '' );
			}
		}
	}
	?>
	</span>

	</div>
	<?php
}

if (empty(array_filter($revisionary->enabled_post_types_archive))) {
	unset($this->section_captions['features']['archive']);
}

if (empty(array_filter($revisionary->enabled_post_types))) {
	unset($this->section_captions['features']['working_copy']);
}
?>

<?php
$show_notifications_promo = !empty($this->section_captions['features']['notifications'])
	&& !empty($this->form_options[$tab]['notifications'])
	&& !empty($this->section_captions['features']['working_copy'])
	&& !empty($this->form_options[$tab]['working_copy']);
?>
<ul id="publishpress-revisions-settings-tabs" class="nav-tab-wrapper">
	<?php
	if (!empty($_REQUEST['ppr_tab'])) {															//phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$setActiveTab = str_replace('ppr-tab-', '', sanitize_key(str_replace('#', '', wp_unslash($_REQUEST['ppr_tab']))));		//phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	} else {
		// Set first tab and content as active
		$setActiveTab = '';
	}

	if (empty($setActiveTab)) {
		$setActiveTab = 'post_types';
	}

	$requested_subtab = isset($_REQUEST['ppr_subtab']) ? sanitize_key(wp_unslash($_REQUEST['ppr_subtab'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	if (('working_copy' === $setActiveTab) && ('revision-scheduling' === $requested_subtab)) {
		$setActiveTab = 'scheduling';
	}
	if ('notifications' === $setActiveTab) {
		$setActiveTab = 'working_copy';
		$requested_subtab = 'notifications';
	}

	foreach ($this->section_captions['features'] as $section_name => $label) {
		$option_section = ('scheduling' === $section_name) ? 'working_copy' : $section_name;
		if (('notifications' === $section_name) ? $show_notifications_promo : !empty($this->form_options[$tab][$option_section])) {
			$promo_link = ('notifications' === $section_name);
			$panel = $promo_link ? 'working_copy' : $section_name;
		?>
		<li class="nav-tab<?php if ($promo_link) echo ' rvy-notifications-promo-tab'; ?><?php echo (empty($setActiveTab) || ($setActiveTab == $section_name)) ? ' nav-tab-active' : '' ?>">
			<a href="#ppr-tab-<?php echo esc_attr($panel) ?>"<?php if ($promo_link) echo ' data-rvy-subtab="notifications"'; ?><?php if ($setActiveTab == $section_name) echo ' aria-current="true"';?>>
				<?php echo esc_html($label) ?>
			</a>

			<?php
			if (in_array($section_name, ['statuses', 'notifications'], true)) {
				$badge =
				[
					'text' => 'PRO',
					'bg_color' => '#6950bd',
					'class' => 'pp-pro-badge'
				];
				$badge_text = isset($badge['text']) ? esc_html($badge['text']) : 'PRO';
				$badge_color = isset($badge['color']) ? esc_attr($badge['color']) : '#6950bd';
				$badge_bg_color = isset($badge['bg_color']) ? esc_attr($badge['bg_color']) : '#6950bd';
				$badge_class = isset($badge['class']) ? esc_attr($badge['class']) : '';
				
				printf(
					'<span class="pp-tab-badge %s" style="background: %s; color: white; font-size: 10px; font-weight: 600; padding: 2px 6px; border-radius: 10px; margin-left: 0; text-transform: uppercase; letter-spacing: 0.5px; box-shadow: 0 1px 3px rgba(0,0,0,0.2);">%s</span>',
					esc_html($badge_class),
					esc_html($badge_bg_color),
					esc_html($badge_text)
				);
			}
			?>

			<?php if (('integrations' == $section_name) && !empty($this->available_integrations)) :?>
				<span class="pp-integrations <?php echo (defined('PUBLISHPRESS_REVISIONS_PRO_VERSION')) ? 'pp-integrations-active' : 'pp-integrations-missing';?> count-<?php echo intval(count($this->available_integrations));?>"><span class="plugin-count"><?php echo intval(count($this->available_integrations));?></span></span>
			<?php endif;?>
		</li>
		<?php
			if (empty($setActiveTab)) {
				$setActiveTab = $section_name;
			}
		}
	}

	if (defined('PUBLISHPRESS_REVISIONS_PRO_VERSION') && !empty($this->form_options['features']['license'])) {
		?>
		<li class="nav-tab nav-tab-license <?php if ('license' == $setActiveTab) echo 'nav-tab-active';?>">
			<a href="#ppr-tab-license" aria-label="<?php echo esc_attr__( 'License settings', 'revisionary' ); ?>">
				<?php esc_html_e('License', 'revisionary') ?>
			</a>
		</li>
		<?php
	}
	?>
</ul>

<div>

<?php
// possible TODO: replace redundant hardcoded IDs with $id

	if (defined('PUBLISHPRESS_REVISIONS_PRO_VERSION') && !empty($this->form_options['features']['license'])) {
		require_once(REVISIONARY_PRO_ABSPATH . '/includes-pro/SettingsLicense.php');
		$license_ui = new RevisionaryLicenseSettings();
		?>
		<table class="form-table rs-form-table" id="ppr-tab-license"<?php echo ('license' != $setActiveTab) ? ' style="display:none;"' : '' ?>>
			<?php $license_ui->display($sitewide, $customize_defaults); ?>
		</table>
		<?php
	}


	$section = 'post_types';				// --- POST TYPES SECTION ---

	if ( ! empty( $this->form_options[$tab][$section] ) ) :?>
		<table class="form-table rs-form-table" role="presentation" id="<?php echo esc_attr("ppr-tab-$section");?>"<?php echo ($setActiveTab != $section) ? ' style="display:none;"' : '' ?>>
		<tr><td>
		<div class="rvy-opt-wrap">

		<table id="rvy_post_types_frame" role="presentation">
		<tr>

		<?php
        $option_name = 'enabled_post_types_archive';

		$this->register_option($option_name);

		?>
		<td style="padding-right: 70px">
		<h2 style="margin-top:0;"><?php esc_html_e('Past Revisions', 'revisionary');?>
        <?php 
		echo $revisionary->admin->tooltipText(												// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			'',
			esc_html__('Past Revisions are earlier versions of a post.', 'revisionary'),
			true
		);
		?>
        </h2>
		<?php
		$locked_types = [];
		$no_revision_types = [];

		$types = get_post_types(['public' => true, 'show_ui' => true], 'object', 'or');
		$type_names = get_post_types(['public' => true, 'show_ui' => true], 'name', 'or');

		$_ordered_types = rvy_order_types($type_names);

		$ordered_types['page'] = $types['page'];
		$ordered_types['post'] = $types['post'];
		
		$ordered_types = array_merge(
			$ordered_types,
			array_diff_key(
				$_ordered_types,
				array_fill_keys(['page', 'post'], true)
			)
			);

		foreach (array_keys($ordered_types) as $key) {
			if (!$key) {
				continue;
			}

			if (!isset($types[$key])) {
				continue;
			}

			$obj = $types[$key];

			if (!post_type_supports($key, 'revisions') && (('product' != $key) || !defined('PUBLISHPRESS_REVISIONS_PRO_VERSION'))) {
			    unset($revisionary->enabled_post_types_archive[$key]);
			    $locked_types[$key] = true;
			    $no_revision_types[$key] = true;
			}

			$id = $option_name . '-' . $key;
			$name = $option_name . "[$key]";
			?>

			<?php if (!isset($revisionary->hidden_post_types_archive[$key])) :
				$locked = (!empty($locked_types[$key])) ? ' disabled ' : '';
			?>
			<div class="agp-vtight_input">
				<input name="<?php echo esc_attr($name); ?>" type="hidden" value="0" aria-label="<?php echo esc_attr__( 'Past revisions post type fallback', 'revisionary' ); ?>"/>
				<label for="<?php echo esc_attr($id); ?>">

				<?php 
				if (!empty($locked_types[$key])):
					echo $revisionary->admin->tooltipText(							// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						'<input name="' . esc_attr($name) . '" type="checkbox" id="' . esc_attr($id) . '" value="0" disabled />',
						esc_html__('This post type does not support Past Revisions.', 'revisionary')
					);
				
				else: ?>
					<input name="<?php echo esc_attr($name); ?>" type="checkbox" id="<?php echo esc_attr($id); ?>"
						value="1" title="<?php echo esc_attr($key); ?>" <?php checked('1', !empty($revisionary->enabled_post_types_archive[$key])); ?> />
					<?php endif;?>

					<?php
					if (isset($obj->labels_pp)) {
						echo esc_html($obj->labels_pp->name);
					} elseif (isset($obj->labels->name)) {
						echo esc_html($obj->labels->name);
					} else {
						echo esc_html($key);
					}

					echo '</label>';
				endif;
				
				if (('product' == $key) && !defined('PUBLISHPRESS_REVISIONS_PRO_VERSION')) :
				    echo '<a href="https://publishpress.com/links/revisions-tooltip" target="_blank" aria-label="' . esc_attr__('PRO: Revisions Pro is required for this post type (opens in a new tab)', 'revisionary') . '">'
				    . '<span class="pp-tab-badge pp-pro-badge" style="background: #8B5CF6; color: white; font-size: 10px; font-weight: 600; padding: 2px 6px; border-radius: 10px; margin-left: 5px; vertical-align:text-bottom; text-transform: uppercase; letter-spacing: 0.5px; box-shadow: 0 1px 3px rgba(0,0,0,0.2);">' . esc_html__('PRO', 'revisionary') . '</span>'
				    . '</a>';
				endif;
				?>
			</div>
		<?php
		} // end foreach src_otype
		?>
		</td>

		<?php
		$option_name = 'enabled_post_types';

		$this->all_options []= $option_name;
		?>
		<td style="padding-right: 70px">
		<h2 style="margin-top:0;"><?php esc_html_e('New Revisions', 'revisionary');?>
		<?php 
		echo $revisionary->admin->tooltipText(												// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			'',
			esc_html__('New Revisions are changes which are not yet published.', 'revisionary'),
			true
		);
		?>
		</h2>
		<?php
		$hidden_types = $revisionary->getHiddenPostTypes();
		$locked_types = [];

		$types = array_merge(
			get_post_types(['public' => true, 'show_ui' => true], 'object', 'or'),
			$revisionary->getAvailablePrivatePostTypes()
		);

		unset($types['wp_block']);

		$type_names = [];

		foreach ($types as $key => $obj) {
			$type_names[$key] = $obj->label;
		}

		$_ordered_types = rvy_order_types($type_names);

		$ordered_types['page'] = $types['page'];
		$ordered_types['post'] = $types['post'];
		
		$ordered_types = array_merge(
			$ordered_types,
			array_diff_key(
				$_ordered_types,
				array_fill_keys(['page', 'post'], true)
			)
		);

		foreach (array_keys($ordered_types) as $key) {
			if (!$key) {
				continue;
			}

			if (!isset($types[$key])) {
				continue;
			}

			$obj = $types[$key];

			$id = $option_name . '-' . $key;
			$name = $option_name . "[$key]";
			?>

			<?php if ('nav_menu' == $key) : ?>
				<input name="<?php echo esc_attr($name); ?>" type="hidden" id="<?php echo esc_attr($id); ?>" value="1" aria-label="<?php echo esc_attr__( 'Navigation menu revision setting', 'revisionary' ); ?>"/>
			<?php else : ?>
			
			<?php if (isset($hidden_types[$key])) : ?>
				<input name="<?php echo esc_attr($name); ?>" type="hidden" value="<?php echo esc_attr($hidden_types[$key]); ?>" aria-label="<?php echo esc_attr__( 'Hidden post type revision setting', 'revisionary' ); ?>"/>
			<?php else : 
					$locked = (!empty($locked_types[$key])) ? ' disabled ' : '';
				?>
				<div class="agp-vtight_input">
				
				<input name="<?php echo esc_attr($name); ?>" type="hidden" value="<?php echo (empty($locked_types[$key])) ? '0' : '1';?>" aria-label="<?php echo esc_attr__( 'New revisions post type fallback', 'revisionary' ); ?>"/>
				<label for="<?php echo esc_attr($id); ?>" title="<?php echo esc_attr($key); ?>">
				<input name="<?php if (empty($locked_types[$key])) echo esc_attr($name); ?>" type="checkbox" id="<?php echo esc_attr($id); ?>"
					value="1" <?php checked('1', !empty($revisionary->enabled_post_types[$key])); echo esc_attr($locked); ?> />

				<?php
				if (isset($obj->labels_pp)) {
					echo esc_html($obj->labels_pp->name);
				} elseif (isset($obj->labels->name)) {
					echo esc_html($obj->labels->name);
				} else {
					echo esc_html($key);
				}
				?>

				</label>
					
				<?php
				if (!empty($revisionary->enabled_post_types[$key]) && isset($obj->capability_type) && !in_array($obj->capability_type, [$obj->name, 'post', 'page'], true)) {
					if ($cap_type_obj = get_post_type_object($obj->capability_type)) {
							echo '&nbsp;(' . esc_html(sprintf(__('%s capabilities', 'revisionary'), $cap_type_obj->labels->singular_name)) . ')';
					}
				}
				?>

				</div>

				<?php
				endif;
			endif; // displaying checkbox UI

		} // end foreach src_otype
		?>

		<?php
		$option_name = 'enabled_fields';

		$this->all_options []= $option_name;
		?>
		<br />
		<h2 style="margin-top:0;"><?php esc_html_e('Revision Fields', 'revisionary');?>
		<?php 
		echo $revisionary->admin->tooltipText(												// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			'',
			esc_html__('Specify fields which can be modified by New Revisions.', 'revisionary'),
			true
		);
		?>
		</h2>

		<?php
		$available_fields = $this->getNativeFieldChoices(false);
		
		$hidden_fields = [];
		$locked_fields = [];

		foreach ($available_fields as $key => $field_title) {
			$id = $option_name . '-' . $key;
			$name = $option_name . "[$key]";
			?>

			<?php if (isset($hidden_fields[$key])) : ?>
				<input name="<?php echo esc_attr($name); ?>" type="hidden" value="<?php echo esc_attr($hidden_fields[$key]); ?>" aria-label="<?php echo esc_attr__( 'Hidden revision field setting', 'revisionary' ); ?>"/>
			<?php else : 
				$locked = (!empty($locked_fields[$key])) ? ' disabled ' : '';
			?>
				<div class="agp-vtight_input">
				
				<input name="<?php echo esc_attr($name); ?>" type="hidden" value="<?php echo (empty($locked_fields[$key])) ? '0' : '1';?>" aria-label="<?php echo esc_attr__( 'Revision field fallback', 'revisionary' ); ?>"/>
				
				<label for="<?php echo esc_attr($id); ?>" title="<?php echo esc_attr($key); ?>">

				<input name="<?php if (empty($locked_fields[$key])) echo esc_attr($name); ?>" type="checkbox" id="<?php echo esc_attr($id); ?>"
					value="1" <?php checked('1', (true === $revisionary->enabled_fields )|| !empty($revisionary->enabled_fields[$key])); echo esc_attr($locked); ?> />

				<?php
				echo esc_html($field_title);
				?>

				</label>

				</div>
				<?php
			endif;
		}
		?>
		</td>

		<?php
		$option_name = 'enabled_post_types_copy';

		$this->all_options []= $option_name;
		?>
		<td>
		<h2 style="margin-top:0;"><?php esc_html_e('Duplicate Posts', 'revisionary');?>
		<?php 
		echo $revisionary->admin->tooltipText(												// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			'',
			esc_html__('Copy post directly without using the revision process.', 'revisionary'),
			true
		);
		?>
		</h2>
		<?php
		$hidden_types = $revisionary->getHiddenPostTypesCopy();
		$locked_types = [];

		$types = array_merge(
			get_post_types(['public' => true, 'show_ui' => true], 'object', 'or'),
			$revisionary->getAvailablePrivatePostTypes()
		);

		$type_names = [];

		foreach ($types as $key => $obj) {
			$type_names[$key] = $obj->label;
		}

		$_ordered_types = rvy_order_types($type_names);

		$ordered_types['post'] = $types['post'];
		$ordered_types['page'] = $types['page'];
		
		$ordered_types = array_merge(
			$ordered_types,
			array_diff_key(
				$_ordered_types,
				array_fill_keys(['page', 'post'], true)
			)
		);

		foreach (array_keys($ordered_types) as $key) {
			if (!$key) {
				continue;
			}

			if (!isset($types[$key])) {
				continue;
			}

			$obj = $types[$key];

			$id = $option_name . '-' . $key;
			$name = $option_name . "[$key]";
			?>

			<?php if ('nav_menu' == $key) : ?>
				<input name="<?php echo esc_attr($name); ?>" type="hidden" id="<?php echo esc_attr($id); ?>" value="1" aria-label="<?php echo esc_attr__( 'Navigation menu copy setting', 'revisionary' ); ?>"/>
			<?php else : ?>
			<?php if (isset($hidden_types[$key])) : ?>
				<input name="<?php echo esc_attr($name); ?>" type="hidden" value="<?php echo esc_attr($hidden_types[$key]); ?>" aria-label="<?php echo esc_attr__( 'Hidden copied post type setting', 'revisionary' ); ?>"/>
			<?php else : 
					$locked = (!empty($locked_types[$key])) ? ' disabled ' : '';
				?>
				<div class="agp-vtight_input">

				<input name="<?php echo esc_attr($name); ?>" type="hidden" value="<?php echo (empty($locked_types[$key])) ? '0' : '1';?>" aria-label="<?php echo esc_attr__( 'Copied post type fallback', 'revisionary' ); ?>"/>

				<label for="<?php echo esc_attr($id); ?>" title="<?php echo esc_attr($key); ?>">
					
				<input name="<?php if (empty($locked_types[$key])) echo esc_attr($name); ?>" type="checkbox" id="<?php echo esc_attr($id); ?>"
					value="1" <?php checked('1', !empty($revisionary->enabled_post_types_copy[$key])); echo esc_attr($locked); ?> />

				<?php
				if (isset($obj->labels_pp)) {
					echo esc_html($obj->labels_pp->name);
				} elseif (isset($obj->labels->name)) {
					echo esc_html($obj->labels->name);
				} else {
					echo esc_html($key);
				}
				?>

				</label>

				</div>

				<?php
				endif;
			endif; // displaying checkbox UI

		} // end foreach src_otype


		$option_name = 'enabled_fields_copy';

		$this->all_options []= $option_name;
		?>
		<br />
		<h2 style="margin-top:0;"><?php esc_html_e('Duplicate Fields', 'revisionary');?>
		<?php 
		echo $revisionary->admin->tooltipText(												// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			'',
			esc_html__('Specify fields to include when Posts are duplicated.', 'revisionary'),
			true
		);
		?>
		</h2>

		<?php
		$available_fields = $this->getNativeFieldChoices(true);
		
		$hidden_fields = [];
		$locked_fields = [];

		foreach ($available_fields as $key => $field_title) {
			$id = $option_name . '-' . $key;
			$name = $option_name . "[$key]";
			?>

			<?php if (isset($hidden_fields[$key])) : ?>
				<input name="<?php echo esc_attr($name); ?>" type="hidden" value="<?php echo esc_attr($hidden_fields[$key]); ?>" aria-label="<?php echo esc_attr__( 'Hidden copied field setting', 'revisionary' ); ?>"/>
			<?php else : 
				$locked = (!empty($locked_fields[$key])) ? ' disabled ' : '';
			?>
				<div class="agp-vtight_input">
				
				<input name="<?php echo esc_attr($name); ?>" type="hidden" value="<?php echo (empty($locked_fields[$key])) ? '0' : '1';?>" aria-label="<?php echo esc_attr__( 'Copied field fallback', 'revisionary' ); ?>"/>
				
				<label for="<?php echo esc_attr($id); ?>" title="<?php echo esc_attr($key); ?>">

				<input name="<?php if (empty($locked_fields[$key])) echo esc_attr($name); ?>" type="checkbox" id="<?php echo esc_attr($id); ?>"
					value="1" <?php checked('1', (true === $revisionary->enabled_fields_copy )|| !empty($revisionary->enabled_fields_copy[$key])); echo esc_attr($locked); ?> />

				<?php
				echo esc_html($field_title);
				?>

				</label>

				</div>
				<?php
			endif;
		}
		?>
		</td>
	
	</tr></table>

	<div class="rvy-subtext">
	<?php
	esc_html_e('Note: Third party code may cause some post types to be incompatible with PublishPress Revisions.', 'revisionary');
	?>
	</div>

	<?php
		if (defined('PUBLISHPRESS_PRO_VERSION') && version_compare(PUBLISHPRESS_PRO_VERSION, '4.6.0-rc', '<')) :
			?>
			<div id="planner-pro-notice" class="activating rvy-plugin-notice" style="margin-top: 20px;">
			<?php
			printf(
				esc_html__('For Revisions integration on the Content Calendar, Overview and Content Board, please update %sPublishPress Planner Pro%s.', 'revisionary'),
				'<a href="' . esc_url(self_admin_url('plugins.php')) . '" target="_blank">',
				'</a>'
			);
			?>
			</div>
		<?php endif;
	?>

		</div></td></tr></table>
	<?php endif; // any options accessable in this section


$section = 'statuses';				// --- STATUSES SECTION ---

if (!defined('PUBLISHPRESS_STATUSES_PRO_VERSION') && ! empty( $this->form_options[$tab][$section] ) ) :?>
	<table class="form-table rs-form-table" role="presentation" id="<?php echo esc_attr("ppr-tab-$section");?>"<?php echo ($setActiveTab != $section) ? ' style="display:none;"' : '' ?>><tr><td><div class="rvy-opt-wrap">

	<!-- CTA Section -->
	<div class="pp-cta-section">
		<h4>
			<?php esc_html_e('Ready to enhance your revision workflow?', 'revisionary'); ?>
		</h4>
		<p>
			<?php esc_html_e('Get PublishPress Statuses Pro and optimize your revision process with custom revision statuses.', 'revisionary'); ?>
		</p>

		<div class="pp-revisions-pro-features">
			<ul>
				<li>
					&nbsp;<?php esc_html_e('Define your own statuses before or after Revision Submitted', 'revisionary');?>
				</li>
				<li>
					&nbsp;<?php esc_html_e('New predefined statuses: Deferred, Needs Work, Rejected', 'revisionary');?>
				</li>
				<li>
					&nbsp;<?php esc_html_e('Statuses can be specific to a post type', 'revisionary');?>
				</li>
				<li>
					&nbsp;<?php esc_html_e('Control access to statuses per-role', 'revisionary');?>
				</li>
				<li>
					&nbsp;<?php esc_html_e('Status workflow can be nested with sub-statuses', 'revisionary');?>
				</li>
			</ul>
		</div>

		<div class="pp-cta-buttons">
			<a href="https://publishpress.com/statuses/" 
				aria-label="<?php echo esc_attr__( 'Get PublishPress Statuses Pro', 'revisionary' ); ?>"
				class="button-primary button-large pp-upgrade-btn" 
				target="_blank">
				<?php esc_html_e('Get PublishPress Statuses Pro', 'revisionary'); ?>
			</a>
			<a href="https://publishpress.com/knowledge-base/revisions-statuses/" 
				aria-label="<?php echo esc_attr__( 'Learn more about revision statuses', 'revisionary' ); ?>"
				target="_blank"
				class="pp-learn-more-link">
				<?php esc_html_e('Learn More', 'revisionary'); ?>
			</a>
		</div>
	</div>

	<?php if (!empty($_REQUEST['rvy_promo_img'])):  // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
	<br>
	<div class="pp-integration-card">
	<div style="border: 1px solid #ccc; border-radius: 8px">
	<img src="<?php echo esc_url(plugins_url('', REVISIONARY_FILE) . '/admin/revision-statuses.png');?>" alt="<?php esc_attr_e('Revision statuses settings preview', 'revisionary'); ?>" style="width: 100%" />
	</div>

	<div class="pp-upgrade-overlay">
		<h4><?php esc_html_e('Pro Plugin', 'revisionary'); ?></h4>
		<p><?php esc_html_e('Install Statuses Pro to unlock custom revision statuses.', 'revisionary');?></p>
		<p><?php esc_html_e('Configure for any post type and role to match your editing workflow.', 'revisionary');?></p>
		<div class="pp-upgrade-buttons">
			<a href="<?php echo esc_url('https://publishpress.com/knowledge-base/revisions-statuses/'); ?>" target="_blank" class="pp-upgrade-btn-secondary" aria-label="<?php echo esc_attr__( 'Learn more about revision statuses', 'revisionary' ); ?>">
				<?php esc_html_e('Learn More', 'revisionary'); ?>
			</a>

			<a href="https://publishpress.com/statuses/" target="_blank" class="pp-upgrade-btn-primary" aria-label="<?php echo esc_attr__( 'Get Statuses Pro', 'revisionary' ); ?>">
			<?php esc_html_e('Get Statuses Pro', 'revisionary');?>
			</a>
		</div>
	</div>
	</div>
	<?php endif;?>

	</div></td></tr></table>
<?php endif; // any options accessable in this section


$section = 'archive';				// --- ARCHIVE SECTION ---

if ( ! empty( $this->form_options[$tab][$section] ) ) :?>
	<table class="form-table rs-form-table" role="presentation" id="<?php echo esc_attr("ppr-tab-$section");?>"<?php echo ($setActiveTab != $section) ? ' style="display:none;"' : '' ?>><tr><td><div class="rvy-opt-wrap">

	<?php
	$option_name = 'num_revisions';
	$wp_num_revisions = (defined('WP_POST_REVISIONS')) ? WP_POST_REVISIONS : 0;

	$opt_val = get_option('rvy_num_revisions', $wp_num_revisions);

	$class_name = '';
	$this->register_option($option_name);
	?>
	<div class=agp-vspaced_input style="vertical-align: middle;">
	<label for="<?php echo esc_attr($option_name);?>">
	<?php esc_html_e('Maximum revisions per post:', 'revisionary');?></label>
	<input class="<?php echo esc_attr($class_name); ?>" name="<?php echo esc_attr($option_name); ?>" type="text" id="<?php echo esc_attr($option_name); ?>" size="10" 
	value="<?php echo (in_array($opt_val, [true, ''], true)) ? '' : intval($opt_val);?>" placeholder="<?php echo (true === $wp_num_revisions) ? esc_html__('(unlimited)', 'revisionary') : '';  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>" 
	style="vertical-align:middle" autocomplete="off" />

	<?php
	if (rvy_get_option('display_hints')) :?>
		<div class="rvy-subtext">
		<?php
		printf(
			esc_html__('Note that archiving can also be disabled by %1$sPost Type%2$s.', 'revisionary'),
			'<a class="rvyTabPostTypes" href="javascript:void(0)">',
			'</a>'
		);
		?>
		</div>

		<script>
		/* <![CDATA[ */
		jQuery(document).ready( function($) {
			$('a.rvyTabPostTypes').on('click', function() {
				$('#publishpress-revisions-settings-tabs li a[href="#ppr-tab-post_types"]').trigger('click');
			});
		});
		/* ]]> */
		</script>
	<?php endif;

	?>
	</div>
	<?php

	if (!$sitewide && !$customize_defaults) :
		$show_retention_form = true;
		$option_name = 'max_revision_days';
		$days = \PublishPress\Revisions\PastRevisionRetention::days();
		$this->register_option($option_name);
		?>
		<div class="agp-vspaced_input" style="vertical-align: middle;">
			<label for="<?php echo esc_attr($option_name); ?>"><?php esc_html_e('Maximum days to keep a revision', 'revisionary'); ?></label>
			<input name="<?php echo esc_attr($option_name); ?>" type="text" id="<?php echo esc_attr($option_name); ?>" size="10"
				value="<?php echo esc_attr($days ?: ''); ?>" placeholder="<?php esc_attr_e('(unlimited)', 'revisionary'); ?>"
				inputmode="numeric" style="vertical-align:middle" autocomplete="off" />
			<button type="submit" class="button" form="rvy-retention-form" <?php disabled(!$days); ?>>
				<?php esc_html_e('Process Now', 'revisionary'); ?>
			</button>
			<div class="rvy-subtext"><?php esc_html_e('Leave blank or enter 0 to keep revisions indefinitely. Process Now uses the saved setting.', 'revisionary'); ?></div>
			<?php if (isset($_GET['rvy_retention_queued'])) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only. ?>
				<?php if ('1' === $_GET['rvy_retention_queued']) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
					<div class="notice notice-success" role="status">
						<p><?php esc_html_e('Past revision cleanup has been queued.', 'revisionary'); ?></p>
					</div>
				<?php else : ?>
					<div class="notice notice-error" role="status">
						<p><?php esc_html_e('Past revision cleanup could not be queued.', 'revisionary'); ?></p>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	endif;

	do_action('revisionary_option_ui_archive', $this, $sitewide, $customize_defaults);

	$this->option_checkbox( 'extended_archive', $tab, $section, '', '' );

	$this->option_checkbox( 'archive_postmeta', $tab, $section, '', '' );

	if (defined('PUBLISHPRESS_REVISIONS_PRO_VERSION')) {
		$this->option_checkbox( 'archive_postmeta_on_edit', $tab, $section, '', '' );
	}

	$hint = '';
	$this->option_checkbox( 'revision_archive_deletion', $tab, $section, $hint, '' );

	if (defined('PUBLISHPRESS_REVISIONS_PRO_VERSION')) {
		$checkbox_args = [];
		
		if (defined('PUBLISHPRESS_CAPS_VERSION')) {
			$url = admin_url('admin.php?page=pp-capabilities&pp_caps_tab=publishpress-revisions');
	
			$cap_caption = sprintf(__('%s capability', 'revisionary'), 'restore_revisions');

			if (rvy_get_option('revision_restore_require_cap')) {
				$link = $revisionary->admin->tooltipText(
					"<a href='$url'>" . $cap_caption . '</a>',
					__('Assign capability to roles', 'revisionary')
				);
			} else {
				$link = $cap_caption;
			}

			$hint = sprintf(
				__('Prevent non-Administrators from restoring a revision without the %s.', 'revisionary'),
				$link
			);

			$checkbox_args['no_escape'] = true;
		} else {
			$hint = esc_html__('Prevent non-Administrators from restoring a revision without the restore_revisions capability', 'revisionary');
		}

		echo '<br><br>';

		$id = 'past_revisions_order_by';
		if ( in_array( $id, $this->form_options[$tab][$section], true ) ) {
			echo esc_html($this->option_captions[$id]);
	
			$this->all_options []= $id;
			$current_setting = rvy_get_option($id, $sitewide, $customize_defaults);
	
			echo '<label class="screen-reader-text" for="' . esc_attr($id) . '">' . esc_html($this->option_captions[$id]) . '</label>';
			echo " <select name='" . esc_attr($id) . "' id='" . esc_attr($id) . "' autocomplete='off' style='vertical-align: baseline'>";
			$captions = $this->nativeSettingChoices()['past_revisions_order_by'];
			foreach ( $captions as $key => $value) {
				$selected = ( $current_setting == $key ) ? 'selected' : '';
				echo "\n\t<option value='" . esc_attr($key) . "' " . esc_attr($selected) . ">" . esc_html($captions[$key]) . "</option>";
			}
			echo '</select>&nbsp;';
	
			echo "<br /><br />";
		}

		$this->option_checkbox( 'revision_restore_require_cap', $tab, $section, $hint, '', $checkbox_args );
	}
	?>
	</div></td></tr></table>
<?php endif; // any options accessable in this section


$section = 'working_copy';			// --- NEW REVISIONS SECTION ---

if ( ! empty( $this->form_options[$tab][$section] ) ) :?>
	<table class="form-table rs-form-table" role="presentation" id="<?php echo esc_attr("ppr-tab-$section");?>"<?php echo ($setActiveTab != $section) ? ' style="display:none;"' : '' ?>><tr><td><div class="rvy-opt-wrap">

	<?php
	$native_availability = $this->nativeSettingAvailability();
	$pending_revisions_available = $native_availability['pending_revision_update_post_date'];
	$scheduled_revisions_available = $native_availability['scheduled_revision_update_post_date'];

	$_sections = [
		'revision-creation' => esc_html__('Revision Creation', 'revisionary'),
		'revision-submission' => esc_html__('Submission', 'revisionary'),
		'revision-publication' => esc_html__('Publication', 'revisionary'),
		'revision-queue' => esc_html__('Management', 'revisionary'),
		'notifications' => esc_html__('Notifications', 'revisionary'),
	];

	if (in_array('revision_excluded_terms', $this->form_options[$tab][$section], true)) {
		$_sections['revision-disable'] = esc_html__('Disable', 'revisionary');
	}

	if (!$pending_revisions_available && !$scheduled_revisions_available) {
		unset($_sections['revision-queue']);
	}

	$subtab = isset($_sections[$requested_subtab]) ? $requested_subtab : 'revision-creation';
	?>

	<ul class="rvy-option-section-tabs">
	<?php foreach ($_sections as $_section => $caption) :?>
	<?php if (!empty($first_done)) :?>
		<li aria-hidden="true"><?php echo "&nbsp;|&nbsp";?></li>
	<?php endif;?>
	<li class="<?php if ($_section == $subtab) echo 'active';?>"><a href="#" role="button" class="<?php echo esc_attr($_section);?>"<?php if ($_section == $subtab) echo ' aria-current="true"';?>><?php echo esc_html($caption);?></a></li>
	<?php 
		$first_done = true;
	endforeach;?>
	</ul>

	<script type="text/javascript">
	/* <![CDATA[ */
	jQuery(document).ready( function($) {
		<?php if (empty($_REQUEST['ppr_tab'])):						// phpcs:ignore WordPress.Security.NonceVerification.Recommended?>
		$('#publishpress-revisions-settings-tabs li:first').click();
		<?php endif;?>

		$('#ppr-tab-working_copy div.rvy-opt-wrap ul.rvy-option-section-tabs li a').on('click keydown', function(e) {
			if ('keydown' == e.type && ' ' != e.key) {
				return;
			}

			e.preventDefault();
			$('#ppr-tab-working_copy div.rvy-opt-wrap ul.rvy-option-section-tabs li').removeClass('active');
			$('#ppr-tab-working_copy div.rvy-opt-wrap ul.rvy-option-section-tabs li a').removeAttr('aria-current');
			$(this).parent().addClass('active');
			$(this).attr('aria-current', 'true');
			$('#ppr-tab-working_copy div.rvy-opt-wrap > div').hide();
			$('#ppr-tab-working_copy div.rvy-opt-wrap > div.' + $(this).attr('class')).show();

			var subpanel = $(this).attr('class');
			$('input[name="ppr_subtab"]').val(subpanel);

			$('input[name="ppr_tab"]').val('#ppr-tab-working_copy');
		});
	});
	/* ]]> */
	</script>

	<div class="revision-creation" <?php if ('revision-creation' != $subtab) echo 'style="display:none"';?>>
	<?php

	$this->setSubsection('revision-creation');

    $duplicate_checkbox_args = [];
    if (defined('PUBLISHPRESS_CAPS_VERSION')) {
        $duplicate_url = admin_url('admin.php?page=pp-capabilities&pp_caps_tab=duplicate');
        $duplicate_caption = esc_html__('Duplicate Post capabilities', 'revisionary');
        $duplicate_link = rvy_get_option('duplicate_posts_capability')
            ? '<a href="' . esc_url($duplicate_url) . '">' . $duplicate_caption . '</a>'
            : $duplicate_caption;
        $duplicate_hint = sprintf(esc_html__("If the user can't edit the published post, require %s", 'revisionary'), $duplicate_link);
        $duplicate_checkbox_args['no_escape'] = true;
    } else {
        $duplicate_hint = sprintf(esc_html__('If enabled, Post Duplication access can be controlled per-role using %s', 'revisionary'), $this->capabilities_settings_link('duplicate_posts_capability'));
        $duplicate_checkbox_args['no_escape'] = true;
    }
    $this->option_checkbox('duplicate_posts_capability', $tab, $section, $duplicate_hint, '', $duplicate_checkbox_args);

	$checkbox_args = [];

	if (defined('PUBLISHPRESS_CAPS_VERSION')) {
		$url = admin_url('admin.php?page=pp-capabilities&pp_caps_tab=copy');

		$cap_caption = esc_html__('Create Revision capabilities', 'revisionary');

		if (rvy_get_option('copy_posts_capability')) {
			$link = $revisionary->admin->tooltipText(
				"<a href='$url'>" . $cap_caption . '</a>',
				__('Assign capabilities to roles', 'revisionary')
			);
		} else {
			$link = $cap_caption;
		}

		$hint = sprintf(
			__('If the user can\'t edit the published post, require %s.', 'revisionary'),
			$link
		);

		$checkbox_args['no_escape'] = true;
	} else {
		$hint = sprintf(esc_html__('If enabled, Revision Creation access can be controlled per-role using %s', 'revisionary'), $this->capabilities_settings_link('copy_posts_capability'));
        $checkbox_args['no_escape'] = true;
	}

	if (defined('PRESSPERMIT_VERSION')) {
		if (defined('PUBLISHPRESS_CAPS_VERSION')) {
			$url = admin_url('admin.php?page=pp-capabilities&pp_caps_tab=list');
	
			$hint .= ' ' . sprintf(
				__('To expand the Pages list, assign %s.', 'revisionary'),
				
				$revisionary->admin->tooltipText(
					"<a href='$url'>" . esc_html__('Listing capabilities', 'revisionary') . '</a>',
					__('Assign capabilities to roles', 'revisionary')
				)
			);
	
			$checkbox_args['no_escape'] = true;
		} else {
			$hint .= ' ' . esc_html__('To expand the Pages list, assign Listing capabilities (list_others_pages, list_published_posts, etc.)', 'revisionary');
		}
	}
	
	do_action('revisionary_option_ui_revision_creation', $this, $tab, $section);
	$this->option_checkbox( 'copy_posts_capability', $tab, $section, $hint, '', $checkbox_args );

	$hint = esc_html__('This plugin introduces a new user role, "Revisor."', 'revisionary');
	$this->option_checkbox( 'revisor_role_add_custom_rolecaps', $tab, $section, $hint, '' );

	$checkbox_args = [];

	if (defined('PUBLISHPRESS_CAPS_VERSION')) {
		$url = admin_url('admin.php?page=pp-capabilities&pp_caps_tab=admin');

		$cap_caption = sprintf(__('%s capability', 'revisionary'), 'unfiltered_html');

		if (rvy_get_option('revision_unfiltered_html_check')) {
			$link = $revisionary->admin->tooltipText(
				"<a href='$url'>" . $cap_caption . '</a>',
				__('Assign capability to roles', 'revisionary')
			);
		} else {
			$link = $cap_caption;
		}

		$hint = sprintf(
			__('Revision by a user who does not have the %s will cause all custom html tags to be stripped out.', 'revisionary'),
			$link
		);

		$checkbox_args['no_escape'] = true;
	} else {
		$hint = esc_html__('Revision by a user who does not have the unfiltered_html capability will cause all custom html tags to be stripped out.', 'revisionary');
	}

	$this->option_checkbox( 'revision_unfiltered_html_check', $tab, $section, $hint, '', $checkbox_args );

	if (!empty($this->form_options[$tab]['working_copy']) && in_array('permissions_compat_mode', $this->form_options[$tab]['working_copy'], true)) {
		$this->subsection_options = true;
		
		$id = 'permissions_compat_mode';

		$this->register_option($id);
		$current_setting = rvy_get_option($id, $sitewide, $customize_defaults);

		echo '<label class="screen-reader-text" for="' . esc_attr($id) . '">' . esc_html($this->option_captions[$id]) . '</label>';
		echo " <select name='" . esc_attr($id) . "' id='" . esc_attr($id) . "' autocomplete='off' style='max-width:inherit'>";
		$captions = [
			'' => esc_html__('Standard storage schema for broadest 3rd party compat', 'revisionary'), 
			1 => esc_html__('Enhanced Revision access control with PublishPress plugins', 'revisionary'),
		];

		foreach ( $captions as $key => $value) {
			$selected = ( $current_setting == $key ) ? 'selected' : '';
			echo "\n\t<option value='" . esc_attr($key) . "' " . esc_attr($selected) . ">" . esc_html($captions[$key]) . "</option>";
		}
		echo '</select>&nbsp;';
        if (rvy_get_option('permissions_compat_mode')) {
            echo '<div class="notice notice-warning inline rvy-builder-schema-warning"><p>';
			rvy_print_builder_schema_message(false);
			echo '</p></div>';
        }

		if (revisionary()->getOption('display_hints')) :?>
			<div class="rvy-subtext">
			<?php esc_html_e('In enhanced mode, a Revision\'s status is stored by standard WordPress schema. Some plugins are incompatible.', 'revisionary');?>
			</div>
		<?php endif;
	}

	if (!empty($this->form_options[$tab]['working_copy']) && in_array('revision_limit_per_post', $this->form_options[$tab]['working_copy'], true)) {
		$this->subsection_options = true;
		
		$id = 'revision_limit_per_post';

		$this->register_option($id);
		$current_setting = rvy_get_option($id, $sitewide, $customize_defaults);

		echo '<label class="screen-reader-text" for="' . esc_attr($id) . '">' . esc_html($this->option_captions[$id]) . '</label>';
		echo " <select name='" . esc_attr($id) . "' id='" . esc_attr($id) . "' autocomplete='off' style='max-width:inherit'>";
		$captions = $this->nativeSettingChoices()['revision_limit_per_post'];

		foreach ( $captions as $key => $value) {
			$selected = ( $current_setting == $key ) ? 'selected' : '';
			echo "\n\t<option value='" . esc_attr($key) . "' " . esc_attr($selected) . ">" . esc_html($captions[$key]) . "</option>";
		}
		echo '</select>&nbsp;';
	}

	if (!empty($this->form_options[$tab]['working_copy']) && in_array('permissions_compat_mode', $this->form_options[$tab]['working_copy'], true)) {
		echo '<br><br>';
	}

	$this->option_checkbox( 'create_revision_direct_link', $tab, $section, __('The editor button creates a revision externally. Enable this setting to open it in a separate editor at creation.', 'revisionary'), '', ['hint_class' => 'pp-subtext']);
	$this->option_checkbox( 'create_revision_reuse_unsubmitted', $tab, $section, __('If a user asks to create a revision but already has an unsubmitted revision for the same page, open the existing revision for editing.', 'revisionary'), '', ['hint_class' => 'pp-subtext']);

	$hide = empty(rvy_get_option('revision_limit_per_post'));
	$hint = esc_html__('Work around cache plugin conflicts by requerying for revisions before suppressing the New Revision link.', 'revisionary');
	$this->option_checkbox( 'revision_limit_compat_mode', $tab, $section, $hint, '', compact('hide') );

	if (defined('PRESSPERMIT_VERSION')) {
		$this->option_checkbox( 'submit_permission_enables_creation', $tab, $section, __('If the Permissions plugin enables the user to Submit Revisions, also allow revision creation.', 'revisionary'), '', ['hint_class' => 'pp-subtext']);
	}

	$this->option_checkbox( 'allow_post_author_revision', $tab, $section, __('Normally, the revision author is tracked without modifying the original post author. Enable this setting to also allow the post author to be revised.', 'revisionary'), '', ['hint_class' => 'pp-subtext']);


	$hint = '';
	?>

	<?php
	$hint = sprintf(esc_html__('If the user does not have a regular Edit link, recaption the %s link as "Edit."', 'revisionary'), pp_revisions_status_label('draft-revision', 'submit_short'));
	$this->option_checkbox( 'caption_copy_as_edit', $tab, $section, $hint, '' );

	$hint = esc_html__('Default labels are "Not Submitted for Approval", "Submitted for Approval", "Scheduled Revision"', 'revisionary');
	$this->option_checkbox( 'revision_statuses_noun_labels', $tab, $section, $hint, '' );
	?>

	<?php
	do_action('revisionary_auto_submit_setting_ui', $this, $tab, $section);

	$this->closeSubsection();
	?>
	</div>


	<div class="revision-submission" <?php if ('revision-submission' != $subtab) echo 'style="display:none"';?>>
		<?php

		$this->setSubsection('revision-submission');

		$hint = sprintf(
			esc_html__( 'Enable published content to be copied, edited, submitted for approval and managed on the %sNew Revisions%s screen.', 'revisionary' ),
			"<a href='" . esc_url(rvy_admin_url('admin.php?page=revisionary-q')) . "'>",
			'</a>');

		$this->option_checkbox('pending_revisions', $tab, $section, $hint, '', ['no_escape' => true]);

		if ( 	// To avoid confusion, don't display any revision settings if pending revisions / scheduled revisions are unavailable
			$pending_revisions_available ) :

			$checkbox_args = [];

			if (defined('PUBLISHPRESS_CAPS_VERSION')) {
				$url = admin_url('admin.php?page=pp-capabilities&pp_caps_tab=revise');
		
				$cap_caption = esc_html__('Submit Revision capabilities', 'revisionary');

				if (rvy_get_option('revise_posts_capability')) {
					$link = $revisionary->admin->tooltipText(
						"<a href='$url'>" . $cap_caption . '</a>',
						__('Assign capabilities to roles', 'revisionary')
					);
				} else {
					$link = $cap_caption;
				}

				$hint = sprintf(
					__('If the user can\'t edit the published post, require %s.', 'revisionary'),
					$link
				);

				$checkbox_args['no_escape'] = true;
			} else {
				$hint = sprintf(esc_html__('If enabled, Revision Submission access can be controlled per-role using %s', 'revisionary'), $this->capabilities_settings_link('revise_posts_capability'));
                $checkbox_args['no_escape'] = true;
			}

			$this->option_checkbox( 'revise_posts_capability', $tab, $section, $hint, '', $checkbox_args );

			if (in_array('revision_editor_bg_color', $this->form_options[$tab][$section], true)) {
			$option = 'revision_editor_bg_color';
			$this->all_options []= $option;
			$color = rvy_get_option($option);

			?>
			<input type="hidden" name="revision_editor_bg_color" value="<?php echo esc_attr($color);?>" aria-label="<?php echo esc_attr__( 'Revision editor background color', 'revisionary' ); ?>">
			<?php
			$default = (\PublishPress\Revisions\Utils::isBlockEditorActive()) ? '#fff' : '#efe'; 

			if (!$color) {
				$color = (\PublishPress\Revisions\Utils::isBlockEditorActive()) ? '#f5deb3' : '#ffeecc';
			}

			$this->colorPicker(esc_attr($color), 'revision_editor_bg_color_', compact('default'));
			?>
			<div class='rvy-subtext'>
			<?php esc_html_e('Select a custom background color to show that a Revision is being edited.', 'revisionary');?>
			</div>

			<script>
			jQuery(document).ready(function($) {
				$(function () {
					setTimeout(function() {
						$('.revision-submission .wp-color-result-text').html('<?php echo esc_html($this->option_captions[$option]);?>');
					}, 1000);
				});

				$(document).on('click', 'input[name="rvy_submit"]', function(e) {
					function componentToHex(c) {
						let hex = parseInt(c, 10).toString(16);
						return hex.length == 1 ? "0" + hex : hex;
					}

					var bgcolor = $('.wp-color-result').css('background-color');
					var hexcolor = bgcolor.replace("rgb(", "").replace(")", "").split(", ");

					bgcolor = "#" + componentToHex(hexcolor[0]) + componentToHex(hexcolor[1]) + componentToHex(hexcolor[2]);

					$('input[name="revision_editor_bg_color"]').val(bgcolor);
				});
			});
			</script>

			<style>
			.revision-submission .wp-picker-container .wp-color-result.button {
				margin-bottom: 0 !important;
				font-size: 14px;
			}

			.revision-submission .wp-picker-container .wp-color-result-text {
				line-height: 2.0
			}
			</style>

			<?php
			}
			$hint = sprintf(esc_html__( 'When a %s is published, update post publish date to current time.', 'revisionary' ), pp_revisions_status_label('pending-revision', 'name'));
			$this->option_checkbox( 'pending_revision_update_post_date', $tab, $section, $hint, '' );

			$hint = sprintf(esc_html__( 'When a %s is published, update post modified date to current time.', 'revisionary' ), pp_revisions_status_label('pending-revision', 'name'));
			$this->option_checkbox( 'pending_revision_update_modified_date', $tab, $section, $hint, '' );

			$hint = esc_html__('When a new revision is created by any user who is allowed to submit revisions, automatically submit it.', 'revisionary');
			$this->option_checkbox( 'auto_submit_revisions_any_user', $tab, $section, $hint, '' );

			$hint = esc_html__('Auto-submit revisions if the user can directly edit the main post.', 'revisionary');
			$this->option_checkbox( 'auto_submit_revisions', $tab, $section, $hint, '' );

			$this->option_checkbox( 'hide_submit_if_can_approve', $tab, $section, '', '' );

			$hint = esc_html__('This allows immediate approval within the Compare screen. If disabled, a Preview link is provided instead.', 'revisionary');
			$this->option_checkbox( 'compare_revisions_direct_approval', $tab, $section, $hint, '' );

			do_action('revisionary_option_ui_pending_revisions', $this, $sitewide, $customize_defaults);

			$this->closeSubsection();
		?>
	<?php endif; // revision submission enabled
	?>

		</div>

		<div class="revision-publication" <?php if ('revision-publication' != $subtab) echo 'style="display:none"';?>>

		<?php
		$this->setSubsection('revision-publication');

		$checkbox_args = [];
		$hint = '';

		if (!$option_val = rvy_get_option('approve_capability')) {
			$hint = esc_html__('Currently, users who can edit the published post can also approve Revisions to it.', 'revisionary');
		}

		if (defined('PUBLISHPRESS_CAPS_VERSION')) {
			$url = admin_url('admin.php?page=pp-capabilities&pp_caps_tab=approve');
	
			$cap_caption = esc_html__('Approve Revision capabilities', 'revisionary');
	
			if ($option_val) {
				$link = $revisionary->admin->tooltipText(
					"<a href='$url'>" . $cap_caption . '</a>',
					__('Assign capabilities to roles', 'revisionary')
				);

				$hint = sprintf(
					__('Control access with %s.', 'revisionary'),
					$link
				);
			}
	
			$checkbox_args['no_escape'] = true;

		} else {
            $hint = sprintf(esc_html__('If enabled, Revision Approval access can be controlled per-role using %s', 'revisionary'), $this->capabilities_settings_link('approve_capability'));
            $checkbox_args['no_escape'] = true;
		}

		$this->option_checkbox('approve_capability', $tab, $section, $hint, '', $checkbox_args);

		$hint = esc_html__('Caption the button as either "Approve and Publish" or "Approve and Schedule."', 'revisionary');
		$this->option_checkbox( 'approve_button_verbose', $tab, $section, $hint, '' );

		if ($native_availability['rev_publication_delete_ed_comments']) {
			$this->option_checkbox( 'rev_publication_delete_ed_comments', $tab, $section, '', '' );
		}

		$this->option_checkbox( 'copy_revision_comments_to_post', $tab, $section, __('When Editorial Comments are applied during the revision process, carry those over to the main post when the revision is published.', 'revisionary'), '', ['hint_class' => 'pp-subtext']);

		$hint = esc_html__('This may improve compatibility with some plugins.', 'revisionary');
		$this->option_checkbox( 'trigger_post_update_actions', $tab, $section, $hint, '' );

		do_action('revisionary_option_ui_revision_options', $this, $sitewide, $customize_defaults);

		$this->closeSubsection();
		?>
		</div>
		

		<div class="revision-queue" <?php if ('revision-queue' != $subtab) echo 'style="display:none"';?>>

		<?php
		$this->setSubsection('revision-queue');

		if ( 	// To avoid confusion, don't display any revision settings if pending revisions / scheduled revisions are unavailable
			$pending_revisions_available || $scheduled_revisions_available ) :
		
			$checkbox_args = ['no_escape' => true];

			$hint = sprintf(
				/* translators: %s: PublishPress Capabilities plugin name or link. */
				esc_html__( 'If enabled, New Revisions screen access can be configured per-role using %s.', 'revisionary' ),
				$this->capabilities_settings_link( 'revision_queue_capability' )
			);
			$this->option_checkbox( 'revision_queue_capability', $tab, $section, $hint, '', $checkbox_args );

			$hint = sprintf(
				/* translators: %s: PublishPress Capabilities plugin name or link. */
				esc_html__( 'If enabled, access to Unsubmitted Revisions can be configured per-role using %s.', 'revisionary' ),
				$this->capabilities_settings_link( 'manage_unsubmitted_capability' )
			);
			$this->option_checkbox( 'manage_unsubmitted_capability', $tab, $section, $hint, '', $checkbox_args );

			$hint = sprintf(
				/* translators: %s: PublishPress Capabilities plugin name or link. */
				esc_html__( 'If a user cannot edit the published post, control their access to others’ Revisions using %s.', 'revisionary' ),
				$this->capabilities_settings_link( 'revisor_lock_others_revisions' )
			);
			$this->option_checkbox( 'revisor_lock_others_revisions', $tab, $section, $hint, '', $checkbox_args );

			$hint = sprintf(
				/* translators: %s: PublishPress Capabilities plugin name or link. */
				esc_html__( 'If a user cannot edit the published post, control their ability to list others’ Revisions using %s.', 'revisionary' ),
				$this->capabilities_settings_link( 'revisor_hide_others_revisions' )
			);
			$this->option_checkbox( 'revisor_hide_others_revisions', $tab, $section, $hint, '', $checkbox_args );

			$hint = esc_html__('Bypass the above restrictions for others\' revisions to logged in user\'s own posts.', 'revisionary');
			$this->option_checkbox( 'admin_revisions_to_own_posts', $tab, $section, $hint, '' );

			$this->option_checkbox( 'view_filters_include_unsubmitted_revisions', $tab, $section, __('If this setting is disabled, Unsubmitted Revisions can be listed by selecting the "Unsubmitted Revisions" view filter.', 'revisionary'), '', ['hint_class' => 'pp-subtext']);

			echo '<br>';

			$this->option_checkbox('admin_menu_pending_count_icon', $tab, $section, __('Display a revision count icon next to the "Revisions" admin menu caption.', 'revisionary'), '', ['hint_class' => 'pp-subtext']);

			$hint = esc_html__('If revisions were created for an editable page, include a floating Revisions button in front end views.', 'revisionary');
			$this->option_checkbox('front_end_indicator', $tab, $section, $hint, '');

			do_action('revisionary_option_ui_revision_queue_options', $this, $sitewide, $customize_defaults);
			?>
	
			<?php if (!empty($_SERVER['REQUEST_URI']) && !$customize_defaults && !$sitewide):?>
			<p style="margin-top:25px">
			<a href="<?php echo esc_url(wp_nonce_url(add_query_arg('rvy_flush_flags', 1, esc_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])))), 'flush-flags') )?>"><?php esc_html_e('Regenerate "post has revision" flags', 'revisionary');?></a>
			
			<?php if ($this->display_hints) :
				$hint = esc_html__('Apply this maintenance operation if Has Revision labels on Posts / Pages screens mismatch the New Revisions listing.', 'revisionary');
				echo "<div class='rvy-subtext'>" . esc_html($hint) . "</div>";
			endif;?>
		
			<?php endif;
		endif;

		$this->closeSubsection();
		?>
		</div>

		<div class="notifications" <?php if ('notifications' != $subtab) echo 'style="display:none"';?>>
		
		<?php
		$this->setSubsection('notifications');

		if (defined('PUBLISHPRESS_REVISIONS_PRO_VERSION') && !defined('PUBLISHPRESS_VERSION')) :
			if (!$customize_defaults):?>
			<div id="rvy-planner-notice" class="activating rvy-plugin-notice" style="margin-bottom: 15px">
			<?php
			$plugin_slug = 'publishpress';
			$info_url = self_admin_url("plugin-install.php?tab=plugin-information&plugin=$plugin_slug&TB_iframe=true&width=640&height=678");

			printf(
				esc_html__('For enhanced notifications, install %sPublishPress Planner%s.', 'revisionary'),
				'<a href="' . esc_url($info_url) . '" class="thickbox">',
				'</a>'
			);
			?>
			</div>
			<?php endif;?>
		<?php elseif (defined('PUBLISHPRESS_REVISIONS_PRO_VERSION') && !version_compare(PUBLISHPRESS_VERSION, '4.6-beta', '>=')) :
			?>
			<div id="rvy-planner-notice" class="activating rvy-plugin-notice" style="margin-bottom: 15px">
			<?php
			printf(
				esc_html__('For enhanced notifications, update %sPublishPress Planner%s.', 'revisionary'),
				'<a href="' . esc_url(admin_url('plugin-install.php?s=publishpress%2520planner&tab=search&type=term')) . '" target="_blank">',
				'</a>'
			);
			?>
			</div>
		<?php endif;

		if ((defined('PUBLISHPRESS_VERSION') && version_compare(PUBLISHPRESS_VERSION, '4.6-beta', '>=')) || !defined('PUBLISHPRESS_REVISIONS_PRO_VERSION') || !defined('PUBLISHPRESS_VERSION')
		|| empty($pp_notifications)
		) {
			$pp_notifications = rvy_get_option('use_publishpress_notifications');

			$chk_args = ['no_escape' => true];

			if (!defined('PUBLISHPRESS_REVISIONS_PRO_VERSION')) {
				$chk_args['disabled'] = true;
				$chk_args['val'] = 0;
			}

			$hint_text = (defined('PUBLISHPRESS_REVISIONS_PRO_VERSION'))
			? esc_html__('Send revision action notifications using the customizable %1$sPublishPress Planner Notifications system%2$s.', 'revisionary')
			: esc_html__('Upgrade to Revisions Pro to send revision action notifications using the customizable %1$sPublishPress Planner Notifications system%2$s.', 'revisionary');

			$hint = sprintf(
				$hint_text,
				'<a href="https://publishpress.com/knowledge-base/customize-email-notifications/" target="_blank">',
				'</a>'
			);

			if (defined('PUBLISHPRESS_VERSION')) {
                $this->option_checkbox( 'use_publishpress_notifications', $tab, $section, $show_notifications_promo ? '' : $hint, '', $chk_args);
            }

			if ($show_notifications_promo) :?>
	<!-- CTA Section -->
	<div class="pp-cta-section">
		<p>
			<?php esc_html_e('Upgrade to Revisions Pro for integration with our PublishPress Planner Notifications framework.', 'revisionary'); ?>
		</p>

		<div class="pp-revisions-pro-features">
			<ul>
				<li>
					&nbsp;<?php esc_html_e('Customize notification message and subject', 'revisionary');?>
				</li>
				<li>
					&nbsp;<?php esc_html_e('Notify for a specific post type, category or term', 'revisionary');?>
				</li>
				<li>
					&nbsp;<?php esc_html_e('Target specific roles, users, or user groups', 'revisionary');?>
				</li>
				<li>
					&nbsp;<?php esc_html_e('With PublishPress Planner Pro, send notifications to a Slack channel', 'revisionary');?>
				</li>
			</ul>
		</div>

		<div class="pp-cta-buttons">
			<a href="https://publishpress.com/revisions/" 
				aria-label="<?php echo esc_attr__( 'Upgrade to Revisions Pro', 'revisionary' ); ?>"
				class="button-primary button-large pp-upgrade-btn" 
				target="_blank">
				<?php esc_html_e('Upgrade to Pro', 'revisionary'); ?>
			</a>
			<a href="https://publishpress.com/knowledge-base/advanced-revisions-notifications/" 
				aria-label="<?php echo esc_attr__( 'Learn more about advanced revision notifications', 'revisionary' ); ?>"
				target="_blank"
				class="pp-learn-more-link">
				<?php esc_html_e('Learn More', 'revisionary'); ?>
			</a>
		</div>
	</div>

	<?php if (!empty($_REQUEST['rvy_promo_img'])):						// phpcs:ignore WordPress.Security.NonceVerification.Recommended?>
	<br>
	<div class="pp-integration-card">
	<div style="border: 1px solid #ccc; border-radius: 8px">
	<img src="<?php echo esc_url(plugins_url('', REVISIONARY_FILE) . '/admin/revision-notifications.png');?>" alt="<?php esc_attr_e('Revision notifications settings preview', 'revisionary'); ?>" style="width: 100%" />
	</div>

	<div class="pp-upgrade-overlay">
		<p><?php esc_html_e('Upgrade to Revisions Pro to unlock Planner Notifications integration.', 'revisionary');?></p>
		<p><?php esc_html_e('Customize notification content and recipients for each notification type.', 'revisionary');?></p>
		<div class="pp-upgrade-buttons">
			<a href="<?php echo esc_url('https://publishpress.com/knowledge-base/customize-email-notifications/'); ?>" target="_blank" class="pp-upgrade-btn-secondary" aria-label="<?php echo esc_attr__( 'Learn more about custom email notifications', 'revisionary' ); ?>">
				<?php esc_html_e('Learn More', 'revisionary'); ?>
			</a>

			<a href="https://publishpress.com/links/revisions-banner/" target="_blank" class="pp-upgrade-btn-primary" aria-label="<?php echo esc_attr__( 'Upgrade to Revisions Pro', 'revisionary' ); ?>">
			<?php esc_html_e('Upgrade to Pro', 'revisionary');?>
			</a>
		</div>
	</div>
	</div>
	<?php endif;?>

			<?php endif;

			if ($native_availability['planner_notifications_access_limited']) {
				echo '<br />';
				$hint = esc_html__('Users matching Planner > Notifications configuration get revision notifications only if they can edit the published post.', 'revisionary');
				$this->option_checkbox( 'planner_notifications_access_limited', $tab, $section, $hint, '', ['no_escape' => true] );
			}

			if (!empty($this->form_options[$tab]['notfications']) && in_array('legacy_notifications', $this->form_options[$tab]['notifications'], true)) {
				echo '<h3 style="margin-top:30px;';
				
				if ($pp_notifications) echo 'display:none;';

				echo '">';
					esc_html_e('Legacy Email Notifications:', 'revisionary');
				echo '</h3>';
			}

			$hint = '';
			$this->option_checkbox( 'legacy_notifications', $tab, $section, $hint, '' );

			$legacy_notifications = rvy_get_option('legacy_notifications');
		}

		?>

		<script type="text/javascript">
		/* <![CDATA[ */
		jQuery(document).ready( function($) {
			$('#legacy_notifications').on('click', function(e) {
				$('div.rvy_legacy_email').toggle($(e).prop('checked'));
			});
		});
		/* ]]> */
		</script>

		<div class="rvy_legacy_email" style="<?php if (empty($legacy_notifications)) echo 'display:none';?>">

		<?php
		if( $pending_revisions_available ) {
			$id = 'pending_rev_notify_admin';
			if ( in_array( $id, $this->form_options[$tab][$section], true ) ) {
				$this->all_options []= $id;
				$current_setting = rvy_get_option($id, $sitewide, $customize_defaults);

				echo '<label class="screen-reader-text" for="' . esc_attr($id) . '">' . esc_html($this->option_captions[$id]) . '</label>';
				echo "<select name='" . esc_attr($id) . "' id='" . esc_attr($id) . "' autocomplete='off'>";
				$captions = $this->nativeSettingChoices()[$id];
				foreach ( $captions as $key => $value) {
					$selected = ( $current_setting == $key ) ? 'selected' : '';
					echo "\n\t<option value='" . esc_attr($key) . "' " . esc_attr($selected) . ">" . esc_html($captions[$key]) . "</option>";
				}
				echo '</select>&nbsp;';

				echo esc_html($this->option_captions[$id]);

				// phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInTernaryCondition
				echo ( defined('RVY_CONTENT_ROLES') && $group_link = $revisionary->content_roles->get_metagroup_edit_link( 'Pending Revision Monitors' ) ) ?
				sprintf( " &bull;&nbsp;<a href='%s'>" . esc_html__('select recipients', 'revisionary') . "</a>", esc_url($group_link) ) : '';

				echo "<br />";
			}

			$id = 'pending_rev_notify_author';
			if ( in_array( $id, $this->form_options[$tab][$section], true ) ) {
				$this->all_options []= $id;
				$current_setting = rvy_get_option($id, $sitewide, $customize_defaults);

					echo '<label class="screen-reader-text" for="' . esc_attr($id) . '">' . esc_html($this->option_captions[$id]) . '</label>';
					echo "<select name='" . esc_attr($id) . "' id='" . esc_attr($id) . "' autocomplete='off'>";
				$captions = $this->nativeSettingChoices()[$id];
				foreach ( $captions as $key => $value) {
					$selected = ( $current_setting == $key ) ? 'selected' : '';
					echo "\n\t<option value='" . esc_attr($key) . "' " . esc_attr($selected) . ">" . esc_html($captions[$key]) . "</option>";
				}
				echo '</select>&nbsp;';

				echo esc_html($this->option_captions[$id]);
				echo "<br />";
			}

			if (rvy_get_option('pending_rev_notify_admin') || rvy_get_option('pending_rev_notify_author')) {
				$hint = '';
				$this->option_checkbox( 'revision_update_notifications', $tab, $section, $hint, '' );
			}

			$hint = '';
			$this->option_checkbox( 'pending_rev_notify_revisor', $tab, $section, $hint, '' );

			echo '<br />';

			$hint = '';
			$this->option_checkbox( 'rev_approval_notify_admin', $tab, $section, $hint, '' );

			$hint = '';
			$this->option_checkbox( 'rev_approval_notify_author', $tab, $section, $hint, '' );

			$hint = '';
			$this->option_checkbox( 'rev_approval_notify_revisor', $tab, $section, $hint, '' );
		}

		if( $scheduled_revisions_available ) {
			echo '<br />';

			// phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInTernaryCondition
			$subcaption = ( defined('RVY_CONTENT_ROLES') && $group_link = $revisionary->content_roles->get_metagroup_edit_link( 'Scheduled Revision Monitors' ) ) ?
				sprintf( " &bull;&nbsp;<a href='%s'>" . esc_html__('select recipients', 'revisionary') . "</a>", $group_link ) : '';

			$hint = '';
			$this->option_checkbox( 'publish_scheduled_notify_admin', $tab, $section, $hint, '', array( 'subcaption' => $subcaption ) );

			$hint = '';
			$this->option_checkbox( 'publish_scheduled_notify_author', $tab, $section, $hint, '' );

			$hint = '';
			$this->option_checkbox( 'publish_scheduled_notify_revisor', $tab, $section, $hint, '' );
		}

		echo '<br />';

		$hint = esc_html__('To avoid notification failures, buffer emails for delayed sending once minute, hour or day limits are exceeded', 'revisionary');
		$this->option_checkbox( 'use_notification_buffer', $tab, $section, $hint, '' );

		if (!empty($_REQUEST['truncate_mail_log'])) {										//phpcs:ignore WordPress.Security.NonceVerification.Recommended
			check_admin_referer('rvy_truncate_mail_log');
			delete_option('revisionary_sent_mail');
		}

		if (!empty($_REQUEST['clear_mail_buffer'])) {										//phpcs:ignore WordPress.Security.NonceVerification.Recommended
			check_admin_referer('rvy_clear_mail_buffer');
			delete_option('revisionary_mail_buffer');
		}

		if (!empty($_SERVER['REQUEST_URI'])) {
			$uri = esc_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])));
		} else {
			$uri = '';
		}

		if (!empty($_REQUEST['mailinfo'])) {												//phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$verbose = !empty($_REQUEST['verbose']);										//phpcs:ignore WordPress.Security.NonceVerification.Recommended

			if ($q = get_option('revisionary_mail_buffer')) {
				echo '<h2>' . esc_html__('Notification Buffer', 'revisionary') . '</h2>';
				foreach($q as $row) {
					if (!$verbose) {
						unset($row['message']);
					} elseif(!empty($row['message'])) {
						$row['message'] = '<br />' . str_replace("\r\n", '<br />', $row['message']);
					}

					$row['time_gmt'] = gmdate('Y-m-d, H:i:s', $row['time_gmt']);
					if (isset($row['time'])) {
						$row['time'] = gmdate('Y-m-d, g:i:s a', $row['time']);
					}

					foreach($row as $k => $val) {
						if ('message' != $k) {
							echo "<b>" . esc_html($k) . "</b> : " . esc_html($val) . "<br />";
						}
					}

					if ($verbose && !empty($row['message'])) {
						echo "<b>message</b> : " . esc_html($row['message']) . "<br />";
					}

					echo '<hr />';
				}
			}

			if ($log = get_option('revisionary_sent_mail')) {
				echo '<h2>' . esc_html__('Notification Log', 'revisionary') . '</h2>';
				foreach($log as $row) {
					if (!$verbose) {
						unset($row['message']);
					} elseif(!empty($row['message'])) {
						$row['message'] = '<br />' . str_replace("\r\n", '<br />', $row['message']);
					}

					$row['time_gmt'] = gmdate('Y-m-d, H:i:s', $row['time_gmt']);
					if (isset($row['time'])) {
						$row['time'] = gmdate('Y-m-d, g:i:s a', $row['time']);
					}

					foreach($row as $k => $val) {
						if ('message' != $k) {
							echo "<b>" . esc_html($k) . "</b> : " . esc_html($val) . "<br />";
						}
					}

					if ($verbose && !empty($row['message'])) {
						echo "<b>message</b> : " . esc_html($row['message']) . "<br />";
					}

					echo '<hr />';
				}
			}

			if (get_option('revisionary_mail_buffer')):
				$clear_buffer_url = wp_nonce_url(
					add_query_arg('clear_mail_buffer', '1', $uri),
					'rvy_clear_mail_buffer'
				);
			?>
				<br />
				<a href="<?php echo esc_url($clear_buffer_url);?>"><?php esc_html_e('Purge Notification Buffer', 'revisionary');?></a>
				<br />
			<?php endif;?>

			<?php if (get_option('revisionary_sent_mail')):
				$truncate_log_url = wp_nonce_url(
					add_query_arg('truncate_mail_log', '1', $uri),
					'rvy_truncate_mail_log'
				);
			?>
				<br />
				<a href="<?php echo esc_url(add_query_arg('truncate_mail_log', '1', $uri));?>"><?php esc_html_e('Truncate Notification Log', 'revisionary');?></a>
			<?php endif;

			$mail_info = rvy_mail_check_buffer([], ['log_only' => true]);
			?>
			<br /><br />
			<p><?php echo esc_html(sprintf(__('Sent in last minute: %d / %d', 'revisionary'), $mail_info->sent_counts['minute'], $mail_info->send_limits['minute']));?></p>
			<p><?php echo esc_html(sprintf(__('Sent in last hour: %d / %d', 'revisionary'), $mail_info->sent_counts['hour'], $mail_info->send_limits['hour']));?></p>
			<p><?php echo esc_html(sprintf(__('Sent in last day: %d / %d', 'revisionary'), $mail_info->sent_counts['day'], $mail_info->send_limits['day']));?></p>
			<?php
			if (!empty($q)) {
				if ($cron_timestamp = wp_next_scheduled('rvy_mail_buffer_hook')) {
					$wait_sec = $cron_timestamp - time();
					if ($wait_sec > 0) {
						echo '<br />';
						echo esc_html(sprintf(__('Seconds until next buffer processing time: %d', 'revisionary'), $wait_sec));
					}
				}
			}
		}

		if (empty($_REQUEST['mailinfo'])):							//phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
			<br />
			<div style="padding-left:22px">

			<a href="<?php echo esc_url(add_query_arg('ppr_tab', 'notification', add_query_arg('mailinfo', '1', $uri)));?>"><?php esc_html_e('Show Notification Log / Buffer', 'revisionary');?></a>
			<br /><br />
			<a href="<?php echo esc_url(add_query_arg('ppr_tab', 'notification', add_query_arg('verbose', '1', add_query_arg('mailinfo', '1', $uri))));?>"><?php esc_html_e('Show with message content', 'revisionary');?></a>
			</div>
		<?php endif;
		?>

		<?php
		echo '</div>';

		$this->closeSubsection();
		?>
		</div>

		<?php if (isset($_sections['revision-disable'])) : ?>
		<div class="revision-disable"<?php if ('revision-disable' !== $subtab) echo ' style="display:none"'; ?>>
		<?php
		wp_enqueue_style('rvy-select2', RVY_URLPATH . '/common/libs/select2/css/select2.min.css', [], '4.1.0-rc.0');
		wp_add_inline_style('rvy-select2', '#rvy-add-disabled-terms[hidden], #rvy-disabled-terms-save[hidden] { display: none; } #rvy-disabled-terms .select2-container { margin-bottom: 5px; } #rvy-disabled-terms .select2-selection--single { display: flex; align-items: center; height: 30px; } #rvy-disabled-terms .select2-selection--single .select2-selection__rendered { line-height: normal; } #rvy-disabled-terms .select2-selection--single .select2-selection__arrow { top: 1px; } #rvy-disabled-terms .select2-selection--multiple { display: flex; align-items: center; min-height: 30px; } #rvy-disabled-terms span.select2-selection--multiple { padding-top: 5px; } #rvy-disabled-terms button.select2-selection__choice__remove { padding-bottom: 8px; } #rvy-disabled-terms .select2-selection--multiple .select2-selection__rendered { display: flex; flex-wrap: wrap; align-items: center; min-height: 28px; margin: 0; padding: 0 6px; } #rvy-disabled-terms .select2-selection__choice { margin-top: 4px; margin-bottom: 4px; } #rvy-disabled-terms .select2-search--inline, #rvy-disabled-terms .select2-search__field { height: 26px; margin-top: 0; line-height: 26px; } #rvy-add-disabled-terms { float: right; margin-top: 4px; margin-bottom: 5px; } #rvy-disabled-terms .rvy-disabled-term-caption { clear: both; margin: 1em 0 0; padding-top: 5px; } #rvy-disabled-terms ul { padding-top: 4px; margin-top: 0; } #rvy-disabled-terms-save { clear: both; padding-top: 15px; margin-bottom: 5px; } #rvy-disabled-terms .rvy-disabled-term-group li { display: flex; align-items: center; gap: 6px; margin: 0; padding: 4px 0; } #rvy-disabled-terms .rvy-disabled-term-reset-row { padding-top: 8px !important; padding-left: 9px !important; } #rvy-disabled-terms button.rvy-remove-disabled-term, #rvy-disabled-terms button.rvy-reset-disabled-terms { display: inline-flex; flex: 0 0 18px; align-items: center; justify-content: center; box-sizing: border-box; width: 18px; height: 18px; min-width: 0; min-height: 0; padding: 0; font-size: 14px; line-height: 1; text-align: center; vertical-align: middle; }');
		wp_enqueue_script('rvy-select2', RVY_URLPATH . '/common/libs/select2/js/select2.full.min.js', ['jquery'], '4.1.0-rc.0', true);
		wp_enqueue_script('rvy-disabled-terms', RVY_URLPATH . '/common/libs/select2/disabled-terms.js', ['jquery', 'rvy-select2'], '1.10', true);
		?>
		<?php
		$option_name = 'revision_excluded_terms';

		$this->all_options []= $option_name;

		$excluded_terms = rvy_get_option($option_name, $sitewide, $customize_defaults);
		if (!is_array($excluded_terms)) {
			$excluded_terms = [];
		}

		$term_taxonomies = get_taxonomies(['public' => true, 'show_ui' => true], 'object');
		$term_taxonomy_names = [];

		foreach ($term_taxonomies as $taxonomy_key => $taxonomy_obj) {
			$term_taxonomy_names[$taxonomy_key] = $taxonomy_obj->labels->name;
		}

		$term_taxonomy_names = rvy_order_types($term_taxonomy_names, ['item_type' => 'taxonomy']);
		?>
		<div id="rvy-disabled-terms"
			data-nonce="<?php echo esc_attr(wp_create_nonce('rvy_disabled_term_choices')); ?>"
			data-loading="<?php esc_attr_e('Loading terms…', 'revisionary'); ?>"
			data-empty="<?php esc_attr_e('No available terms.', 'revisionary'); ?>"
			data-error="<?php esc_attr_e('Could not load terms.', 'revisionary'); ?>" data-remove-label="<?php esc_attr_e('Remove', 'revisionary'); ?>" data-reset-label="<?php esc_attr_e('Reset', 'revisionary'); ?>">
			<input type="hidden" form="rvy-settings-form" name="revision_excluded_terms[_rvy_clear][]" value="" />
			<h2><?php esc_html_e('Disable Revisions by Term', 'revisionary'); ?></h2>
			<p>
				<select id="rvy-term-taxonomy" aria-label="<?php esc_attr_e('Taxonomy', 'revisionary'); ?>" style="width: 250px">
					<option value=""><?php esc_html_e('Select a taxonomy', 'revisionary'); ?></option>
					<?php foreach ($term_taxonomy_names as $taxonomy_key => $taxonomy_label) : ?>
						<option value="<?php echo esc_attr($taxonomy_key); ?>"><?php echo esc_html($taxonomy_label . ' (' . $taxonomy_key . ')'); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<p id="rvy-term-picker-row" hidden>
				<select id="rvy-term-picker" data-placeholder="<?php esc_attr_e('Select terms...', 'revisionary'); ?>" aria-label="<?php esc_attr_e('Terms', 'revisionary'); ?>" multiple disabled style="width: 100%"></select>
			</p>
			<p id="rvy-term-picker-status" role="status" hidden></p>
			<button type="button" class="button-link" id="rvy-term-picker-retry" hidden><?php esc_html_e('Retry', 'revisionary'); ?></button>
			<button type="button" class="button" id="rvy-add-disabled-terms" hidden disabled><?php esc_html_e('Add selected terms', 'revisionary'); ?></button>
			<div id="rvy-disabled-terms-save" class="rvy-subtext" hidden><?php esc_html_e('Save Changes to apply the disabled terms.', 'revisionary'); ?></div>
			<p id="rvy-disabled-terms-empty"<?php echo !empty(array_filter($excluded_terms)) ? ' hidden' : ''; ?>><?php esc_html_e('No terms selected', 'revisionary'); ?></p>
			<div class="rvy-disabled-term-groups" aria-live="polite">
				<?php foreach ($term_taxonomy_names + array_combine(array_keys($excluded_terms), array_keys($excluded_terms)) as $taxonomy_key => $label) : ?>
					<?php
					$term_ids = array_unique(array_map('absint', (array) ($excluded_terms[$taxonomy_key] ?? [])));
					$paths = [];
					foreach ($term_ids as $term_id) {
						$ancestors = is_taxonomy_hierarchical($taxonomy_key) ? get_ancestors($term_id, $taxonomy_key, 'taxonomy') : [];
						$paths[$term_id] = array_reverse($ancestors);
						$paths[$term_id][] = $term_id;
					}
					// Use WordPress term name ordering for the selected terms and their ancestors.
					$rank = [];
					if ($paths && isset($term_taxonomies[$taxonomy_key])) {
						$ordered_ids = get_terms([
							'taxonomy' => $taxonomy_key,
							'include' => array_unique(array_merge(...array_values($paths))),
							'fields' => 'ids',
							'hide_empty' => false,
							'orderby' => 'name',
							'order' => 'ASC',
						]);
						if (!is_wp_error($ordered_ids)) {
							$rank = array_flip($ordered_ids);
						}
					}
					usort($term_ids, static function ($left, $right) use ($paths, $rank) {
						foreach ($paths[$left] as $level => $left_id) {
							if (!isset($paths[$right][$level])) {
								return 1;
							}
							$right_id = $paths[$right][$level];
							if ($left_id !== $right_id) {
								return (($rank[$left_id] ?? PHP_INT_MAX) <=> ($rank[$right_id] ?? PHP_INT_MAX))
									?: ($left_id <=> $right_id);
							}
						}
						return count($paths[$left]) <=> count($paths[$right]);
					});
					?>
					<div class="rvy-disabled-term-group" data-taxonomy="<?php echo esc_attr($taxonomy_key); ?>" <?php echo $term_ids ? '' : 'hidden'; ?>>
						<p class="rvy-disabled-term-caption"><?php echo esc_html(sprintf(_x('%s:', 'Disabled terms taxonomy caption', 'revisionary'), $label)); ?></p>
						<ul>
							<?php foreach ($term_ids as $term_id) : ?>
								<?php
								$term = isset($term_taxonomies[$taxonomy_key]) ? get_term($term_id, $taxonomy_key) : null;
								$term_label = $term instanceof WP_Term ? $term->name : (string) $term_id;
								$depth = count($paths[$term_id]) - 1;
								?>
								<li class="rvy-disabled-term-entry" data-taxonomy="<?php echo esc_attr($taxonomy_key); ?>" data-term="<?php echo esc_attr($term_id); ?>">
									<button type="button" class="button-link button-link-delete rvy-remove-disabled-term" aria-label="<?php esc_attr_e('Remove', 'revisionary'); ?>"><span aria-hidden="true">×</span></button>
									<span><?php if ($depth) : ?><span aria-hidden="true"><?php echo esc_html(str_repeat('—', $depth)); ?> </span><?php endif; ?><?php echo esc_html($term_label); ?></span>
									<input type="hidden" form="rvy-settings-form" name="revision_excluded_terms[<?php echo esc_attr($taxonomy_key); ?>][]" value="<?php echo esc_attr($term_id); ?>" />
								</li>
							<?php endforeach; ?>
						<?php if ($term_ids) : ?>
							<li class="rvy-disabled-term-reset-row">
								<button type="button" class="button-link button-link-delete rvy-reset-disabled-terms" aria-label="<?php esc_attr_e('Reset', 'revisionary'); ?>"><span aria-hidden="true">×</span></button>
								<span><?php esc_html_e('Reset', 'revisionary'); ?></span>
							</li>
						<?php endif; ?>
						</ul>
					</div>
				<?php endforeach; ?>
			</div>
		</div>

		</div>
		<?php endif; ?>
	</div></td></tr></table>
<?php endif; // any options accessable in this section


// Scheduling uses the existing New Revisions option group for saving and setting scope.
$section = 'working_copy';
if (!empty($this->form_options[$tab][$section])) :?>
	<table class="form-table rs-form-table" role="presentation" id="ppr-tab-scheduling"<?php echo ('scheduling' != $setActiveTab) ? ' style="display:none;"' : ''; ?>><tr><td><div class="rvy-opt-wrap">
		<?php
		$this->setSubsection('revision-scheduling');

		$hint = esc_html__( 'If a currently published post or page is edited and a future date set, the change will not be applied until the selected date.', 'revisionary' );
		$this->option_checkbox( 'scheduled_revisions', $tab, $section, $hint, '' );

		if ( 	// To avoid confusion, don't display any revision settings if pending revisions / scheduled revisions are unavailable
		$scheduled_revisions_available ) :

			$hint = sprintf(esc_html__( 'When a %s is published, update post publish date to current time.', 'revisionary' ), pp_revisions_status_label('future-revision', 'name'));
			$this->option_checkbox( 'scheduled_revision_update_post_date', $tab, $section, $hint, '' );

			$hint = sprintf(esc_html__( 'When a %s is published, update post modified date to current time.', 'revisionary' ), pp_revisions_status_label('future-revision', 'name'));
			$this->option_checkbox( 'scheduled_revision_update_modified_date', $tab, $section, $hint, '' );

			$hint = esc_html__( 'Leave this setting disabled to use Action Scheduler (recommended).', 'revisionary' );
			$this->option_checkbox( 'scheduled_publish_cron', $tab, $section, $hint, '' );
			rvy_scheduled_revision_migration_ui();

			if (rvy_get_option('legacy_scheduled_publication')) {
				$hint = esc_html__( 'Support publication of existing scheduled revisions asynchronously, via a secondary http request from the server.  This is usually best since it eliminates delay, but some servers may not support it.', 'revisionary' );
				$this->option_checkbox( 'async_scheduled_publish', $tab, $section, $hint, '' );
			}

			if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
				$hint = esc_html__( 'The WP-Cron trigger is disabled, but scheduled tasks are still excecuted using a custom trigger.', 'revisionary' );
				$this->option_checkbox( 'wp_cron_usage_detected', $tab, $section, $hint, '' );
			}
		endif; // scheduled revisions enabled

		$this->closeSubsection();
		?>
	</div></td></tr></table>
<?php endif;


	$section = 'revisions';			// --- REVISIONS SECTION ---

	if ( ! empty( $this->form_options[$tab][$section] ) ) :?>
		<table class="form-table rs-form-table" role="presentation" id="<?php echo esc_attr("ppr-tab-$section");?>"<?php echo ($setActiveTab != $section) ? ' style="display:none;"' : '' ?>><tr><td><div class="rvy-opt-wrap">

		<?php
		$options_subtabs = [
			'preview' => esc_html__('Preview', 'revisionary'),
			'comparison' => esc_html__('Comparison', 'revisionary'),
			'other' => esc_html__('Other', 'revisionary'),
		];
		$options_subtab = ('revisions' === $setActiveTab && isset($options_subtabs[$requested_subtab])) ? $requested_subtab : 'preview';
		?>
		<ul class="rvy-option-section-tabs">
			<?php foreach ($options_subtabs as $slug => $caption) : ?>
				<?php if ('preview' !== $slug) : ?>
					<li aria-hidden="true">&nbsp;|&nbsp;</li>
				<?php endif; ?>
				<li class="<?php echo ($slug === $options_subtab) ? 'active' : ''; ?>">
					<a href="#rvy-options-<?php echo esc_attr($slug); ?>" role="button" data-rvy-option-subtab="<?php echo esc_attr($slug); ?>"<?php if ($slug === $options_subtab) echo ' aria-current="true"'; ?>><?php echo esc_html($caption); ?></a>
				</li>
			<?php endforeach; ?>
		</ul>

		<div id="rvy-options-preview" class="rvy-options-subpanel"<?php if ('preview' !== $options_subtab) echo ' style="display:none;"'; ?>>
		<?php
		$hint = esc_html__('Some themes may block revision preview.', 'revisionary');
		$this->option_checkbox( 'revision_preview_links', $tab, $section, $hint, '' );

		$preview_links = rvy_get_option('revision_preview_links');

		$id = 'preview_link_type';
		if ( in_array( $id, $this->form_options[$tab][$section], true ) ) {
			$this->all_options []= $id;
			$current_setting = rvy_get_option($id, $sitewide, $customize_defaults);
			?>
			<div id="rvy_preview_options" <?php if (!$preview_links) echo 'style="display: none;"';?>>
			<label for="<?php echo esc_attr($id);?>"><?php echo esc_html($this->option_captions[$id]);?>: </label>

			<select name="<?php echo esc_attr($id);?>" id="<?php echo esc_attr($id);?>" autocomplete="off">

			<?php
			$captions = $this->nativeSettingChoices()['preview_link_type'];

			foreach ( $captions as $key => $value) {
				$selected = ( $current_setting == $key ) ? 'selected' : '';
				echo "\n\t<option value='" . esc_attr($key) . "' " . esc_attr($selected) . ">" . esc_html($captions[$key]) . "</option>";
			}
			?>
			</select>&nbsp;

			<?php
			if ( $this->display_hints ) : ?>
				<br />
				<div class="rvy-subtext">
				<?php
				esc_html_e('Some themes or plugins may require Revision Slug or Revision ID link type for proper template loading and field display.', 'revisionary');
				?>
				</div>
			<?php endif;

			do_action('revisionary_option_ui_preview_options', $this, $sitewide, $customize_defaults);

			if (defined('RVY_PREVIEW_ARG_LOCKED') && defined('RVY_PREVIEW_ARG')) {
				printf(
					esc_html__(
						'The revision preview argument is configured by constant definition: %s',
						'revisionary'
					),
					esc_html(RVY_PREVIEW_ARG)
				);
			} else {
				$hint = esc_html__('Adjust preview links to use "rv_preview" argument instead of "preview". Experiment to see which works best with your theme.', 'revisionary');
				$this->option_checkbox( 'preview_link_alternate_preview_arg', $tab, $section, $hint, '' );
			}

			$hint = esc_html__('Some themes may require this setting for correct revision preview display.', 'revisionary');
			$this->option_checkbox( 'home_preview_set_home_flag', $tab, $section, $hint, '' );
			?>
			</div>
			
			<script type="text/javascript">
			/* <![CDATA[ */
			jQuery(document).ready( function($) {
				$('#revision_preview_links').on('click', function(e) {
					$('#rvy_preview_options').toggle($(e).prop('checked'));
				});
			});
			/* ]]> */
			</script>
			<?php
		}
		?>
		</div>

		<div id="rvy-options-comparison" class="rvy-options-subpanel"<?php if ('comparison' !== $options_subtab) echo ' style="display:none;"'; ?>>
		<?php
		if (version_compare($wp_version, '7.0', '>=')) {
			$hint = esc_html__("Disable this setting if visual comparison shows your changes incorrectly. Some page-builders and themes don't support the new style of WordPress revisions.", 'revisionary');
			$check_args = [];
			$setting = rvy_use_visual_compare();
			if (!$setting && rvy_visual_compare_disabled()) {
				$check_args['disabled'] = true;
				$hint = esc_html__('This feature is incompatible with page builder plugins.', 'revisionary');
			}
			if ( ! defined( 'PUBLISHPRESS_REVISIONS_PRO_VERSION' ) ) {
				$builder_promos = [];
				foreach ( rvy_visual_compare_pro_builders() as $builder_name ) {
					$builder_promos[] = '<a class="rvy-visual-compare-upgrade" href="' . esc_url( self::UPGRADE_PRO_URL ) . '" target="_blank" rel="noopener noreferrer">'
						. sprintf(
							/* translators: %s: page builder plugin name. */
							esc_html__( 'Upgrade to Pro for visual comparison with %s.', 'revisionary' ),
							esc_html( $builder_name )
						) . '</a>';
				}
				$check_args['after_label'] = implode( ' ', $builder_promos );
				if ( $builder_promos ) {
					$hint = '';
				}
			}
			$check_args['val'] = (int) $setting;
			$this->option_checkbox('visual_compare', $tab, $section, $hint, '', $check_args);
            $this->option_checkbox('visual_compare_javascript', $tab, $section, esc_html__("This supports the page's normal javascript behavior inside the compare window.", 'revisionary'));
            do_action('revisionary_option_ui_builder_compare', $this, $tab, $section);

			$hint = esc_html__('If enabled, Editors and Administrators can see unidentified internal fields keys in comparisons. An attempt is still made to suppress sensitive and transient fields.', 'revisionary');
			echo '<div id="rvy-compare-other-internal-fields"' . (!$setting ? ' style="display:none"' : '') . '>';
			$this->option_checkbox('rvy_compare_other_internal_fields', $tab, $section, $hint, '');
			echo '</div>';
			do_action('revisionary_option_ui_visual_compare_options', $this, $sitewide, $customize_defaults);
			?>
			<script type="text/javascript">
			jQuery(function($) {
				$('#visual_compare').on('change', function() {
					$('#rvy-compare-other-internal-fields').toggle(this.checked);
				});
			});
			</script>
			<?php
		}

		$this->option_checkbox( 'diff_display_strip_tags', $tab, $section, __('On the legacy Compare Revisions screen, strip HTML tags out of the displayed post content.', 'revisionary'), '', ['hint_class' => 'pp-subtext']);

		$this->option_checkbox( 'compare_revisions_hide_copy_buttons', $tab, $section, __('On the legacy Compare Revisions screen, hide the copy buttons.', 'revisionary'), '', ['hint_class' => 'pp-subtext']);

		?>
		</div>

		<div id="rvy-options-other" class="rvy-options-subpanel"<?php if ('other' !== $options_subtab) echo ' style="display:none;"'; ?>>
		<?php
		$hint = esc_html__('This should usually be enabled, except to work around conflicts with other another plugin\'s postmeta data.', 'revisionary');
		$this->option_checkbox('enable_postmeta_revision', $tab, $section, $hint, '');
		?>

		<?php

		$checkbox_args = [];

		if (defined('PUBLISHPRESS_CAPS_VERSION')) {
			$url = admin_url('admin.php?page=pp-capabilities&pp_caps_tab=publishpress-revisions');
	
			$cap_caption = sprintf(__('%s capability', 'revisionary'), 'edit_others_drafts');

			if (rvy_get_option('require_edit_others_drafts')) {
				$link = $revisionary->admin->tooltipText(
					"<a href='$url'>" . $cap_caption . '</a>',
					__('Assign capability to roles', 'revisionary')
				);
			} else {
				$link = $cap_caption;
			}

			$hint = sprintf(
				__('If the user can\'t publish, require the %s to edit others\' unpublished Posts.', 'revisionary'),
				$link
			);

			$checkbox_args['no_escape'] = true;
		} else {
			$hint = esc_html__('If the user can\'t publish, require the edit_others_drafts capability to edit others\' unpublished Posts.', 'revisionary');
		}

		$this->option_checkbox( 'require_edit_others_drafts', $tab, $section, $hint, '', $checkbox_args );
		
		if (defined('PRESSPERMIT_VERSION') && version_compare(PRESSPERMIT_VERSION, '4.4.3-beta2', '>=')) {
			$hint = esc_html__('If editing limitations or blockages apply to a post, apply the same Permissions to each of its revisions.', 'revisionary');
			$this->option_checkbox('apply_post_exceptions', $tab, $section, $hint, '');
		}

		if (class_exists('RankMath')) {
			$hint = esc_html__('Rank Math SEO may prevent Revision update on some sites.', 'revisionary');
			$this->option_checkbox( 'revision_edit_disable_rank_math', $tab, $section, $hint, '' );
		}

		if ((defined('REVISIONARY_PRO_VERSION') || defined('PUBLISHPRESS_REVISIONS_PRO_VERSION')) && defined('ICL_SITEPRESS_VERSION') && defined('WPML_TM_VERSION')) :?>

		<div>
			<h2><?php esc_html_e('WPML Translation Management', 'revisionary') ?></h2>
			<p>
			<?php
			$url = wp_nonce_url(admin_url('admin.php?page=revisionary-settings&rvy_wpml_sync_needs_update=1'), 'wpml-sync-update');
			?>
			<a href="<?php echo esc_url($url);?>"><?php esc_html_e('Sync "Needs Update" flags', 'revisionary');?></a>

			<div class="rvy-subtext">
			<?php
			esc_html_e('Set "Needs Update" for any post with translations which was updated (possibly by revision approval) more recently than its translations.', 'revisionary');
			?>
			</div>

			</p>
		</div>

		<?php endif;?>

		<?php

		if (version_compare($wp_version, '7.0', '>=')) {
			echo '<br>';
			$this->option_checkbox( 'enable_classic_metaboxes', $tab, $section, __('Display Submitted Revisions and Scheduled Revisions metaboxes in Classic Editor.', 'revisionary'), '', ['hint_class' => 'pp-subtext']);
		}

		$hint = esc_html__( 'Show descriptive captions for PublishPress Revisions settings.', 'revisionary' );
		$this->option_checkbox( 'display_hints', $tab, $section, $hint, '' );

		$results = $wpdb->get_results("SHOW INDEXES FROM $wpdb->posts");			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		
		$have_pp_revisions_index = false;

		foreach ($results as $row) {
			if ('pp_revisions' == $row->Key_name) {
				$have_pp_revisions_index = true;
				break;
			}
		}

		if (empty($have_pp_revisions_index)) {
			$this->option_checkbox('add_revisions_index', $tab, $section, __('This plugin repurposes the post_mime_type and comment_count columns of the posts table. Enable this setting to apply an index to improve query performance.', 'revisionary'), '', ['hint_class' => 'pp-subtext']);
		}

		$hint = esc_html__('Plugin settings, New Revisions contents and related data will be deleted, but only after the last copy of Revisions / Revisions Pro is deleted.', 'revisionary');
		$this->option_checkbox('delete_settings_on_uninstall', $tab, $section, $hint);
		?>
		</div>


	</div></td></tr></table>
	<?php endif; // any options accessable in this section


	$section = 'integrations';			// --- INTEGRATIONS SECTION ---

	?>
		<table class="form-table rs-form-table" role="presentation" id="<?php echo esc_attr("ppr-tab-$section");?>"<?php echo ($setActiveTab != $section) ? ' style="display:none;"' : '' ?>><tr><td><div class="rvy-opt-wrap">

		<?php
			if (rvy_get_option('permissions_compat_mode')) { rvy_builder_schema_notice(false); }
			do_action('revisionary_integrations_ui', $this);
		?>

		<?php if (!defined('PUBLISHPRESS_REVISIONS_PRO_VERSION')): ?>
			<div class="pp-integrations-upgrade-cta">
				<div class="pp-pro-banner">
					<div>
						<h2><?php esc_html_e('Unlock Pro Integrations', 'revisionary');?></h2>
						<p><?php esc_html_e("Upgrade to the Pro version for optimal compatibility and prompt, professional support.", 'revisionary');?></p>
					</div>
					<div class="pp-pro-badge-banner">
						<a href="<?php echo esc_url(self::UPGRADE_PRO_URL); ?>" target="_blank" class="pp-upgrade-btn">
							<?php esc_html_e('Upgrade to Pro', 'revisionary'); ?>
						</a>
					</div>
				</div>
			</div>
		<?php endif; ?>

		<div class="pp-integrations-container">
			<!-- Category Filters -->
			<div class="pp-category-labels" role="group" aria-label="<?php esc_attr_e('Filter integrations by category', 'revisionary'); ?>">
				<button type="button" class="pp-category-label active" data-category="all" aria-pressed="true">
					<?php esc_html_e('All', 'revisionary'); ?>
				</button>
				<button type="button" class="pp-category-label" data-category="builder" aria-pressed="false">
					<?php esc_html_e('Builder', 'revisionary'); ?>
				</button>
				<button type="button" class="pp-category-label" data-category="blocks" aria-pressed="false">
					<?php esc_html_e('Blocks', 'revisionary'); ?>
				</button>
				<button type="button" class="pp-category-label" data-category="cache" aria-pressed="false">
					<?php esc_html_e('Cache', 'revisionary'); ?>
				</button>
				<button type="button" class="pp-category-label" data-category="ecommerce" aria-pressed="false">
					<?php esc_html_e('E-Commerce', 'revisionary'); ?>
				</button>
				<button type="button" class="pp-category-label" data-category="fields" aria-pressed="false">
					<?php esc_html_e('Fields', 'revisionary'); ?>
				</button>
				<button type="button" class="pp-category-label" data-category="themes" aria-pressed="false">
					<?php esc_html_e('Themes', 'revisionary'); ?>
				</button>
				<!--
				<button type="button" class="pp-category-label" data-category="multilingual" aria-pressed="false">
					<?php esc_html_e('Multilingual', 'revisionary'); ?>
				</button>
				-->
				<button type="button" class="pp-category-label" data-category="seo" aria-pressed="false">
					<?php esc_html_e('SEO', 'revisionary'); ?>
				</button>
				<button type="button" class="pp-category-label" data-category="workflow" aria-pressed="false">
					<?php esc_html_e('Workflow', 'revisionary'); ?>
				</button>
			</div>

			<div class="pp-integrations-grid">
				<?php
					// Fallback to hardcoded integrations if registry not available
					$this->renderIntegrations();
				?>
			</div>
		</div>

		<script type="text/javascript">
			jQuery(function ($) {
				const sortVisibleCards = function () {
					const cards = $(".pp-integration-card").filter(function () {
						return !$(this).hasClass("pp-hidden");
					}).get();
					cards.sort(function (left, right) {
						const leftPriority = $(left).hasClass("pp-available") ? 0 : 1;
						const rightPriority = $(right).hasClass("pp-available") ? 0 : 1;
						if (leftPriority !== rightPriority) return leftPriority - rightPriority;
						const leftTitle = $(left).find(".pp-integration-title").first().text().trim();
						const rightTitle = $(right).find(".pp-integration-title").first().text().trim();
						return leftTitle.localeCompare(rightTitle, undefined, { sensitivity: "base", numeric: true });
					});
					const grid = $(".pp-integrations-grid").first();
					cards.forEach(function (card) { grid.append(card); });
				};

				// Category filtering
				$(".pp-category-label").on("click", function () {
					$(".pp-category-label").removeClass("active").attr("aria-pressed", "false");
					$(this).addClass("active").attr("aria-pressed", "true");
					const category = $(this).data("category");
					$(".pp-integration-card").each(function () {
						const categories = ($(this).data("categories") || "all")
							.toString()
							.split(",");
						if (category === "all" || categories.includes(category)) {
							$(this).removeClass("pp-hidden");
						} else {
							$(this).addClass("pp-hidden");
						}
					});
					sortVisibleCards();
				});

				// Apply the same ordering to the initial All tab before any filter is used.
				sortVisibleCards();

				// Disabled checkbox upgrade message
				$('.pp-integration-card.pp-disabled input[type="checkbox"]').on(
					"click",
					function (e) {
						e.preventDefault();
						const card = $(this).closest(".pp-integration-card");
						card
							.find(".pp-upgrade-overlay")
							.css("opacity", "1")
							.delay(3000)
							.animate({ opacity: "0" }, 500);
						if (!card.find(".pp-temp-message").length) {
							$(
								'<div class="pp-temp-message" style="position:absolute;top:10px;right:10px;background:#c43c0c;color:white;padding:5px 10px;border-radius:3px;font-size:12px;z-index:999;">Pro Feature</div>'
							)
								.appendTo(card)
								.delay(2000)
								.fadeOut(500, function () {
									$(this).remove();
								});
						}
					}
				);
			});
		</script>

		</div></td></tr></table>
	<?php
	?>
</div>

</div>

<?php


// ------------------------- BEGIN Option Scope tab ---------------------------------
$tab = 'optscope';

if ( $sitewide ) : ?>
<?php
echo "<div id='rvy-optscope' style='clear:both;margin:0' class='rs-options agp_js_hide " . esc_attr($color_class) . "'>";

echo '<ul>';
$all_movable_options = array();

unset($available_form_options['features']['license']);

foreach ( $available_form_options as $tab_name => $sections ) {
	echo '<li>';

	$explanatory_caption = esc_html__( 'Specify which PublishPress Revisions Settings to control network-wide. Unselected settings are controlled separately on each site.', 'revisionary' );

	if ( isset( $this->tab_captions[$tab_name] ) )
		$tab_caption = $this->tab_captions[$tab_name];
	else
		$tab_caption = $tab_name;

	echo '<div style="margin:1em 0 1em 0">';
	if ( count( $available_form_options ) > 1 ) {
		if ( $this->display_hints )
			printf( esc_html(_x( '%1$s%2$s%3$s (%4$s)', 'opentag option_tabname closetag (explanatory note)', 'revisionary' )), '<span class="rs-h3text">', esc_html($tab_caption), '</span>', esc_html($explanatory_caption) );
		else
			echo esc_html($tab_caption);
	} elseif ( $this->display_hints ) {
		echo esc_html($explanatory_caption);
	}

	echo '</div>';

	echo '<ul style="margin-left:2em">';

	foreach ( $sections as $section_name => $option_names ) {
		if ( empty( $sections[$section_name] ) )
			continue;

		echo '<li><strong>';

		if ( isset( $this->section_captions[$tab_name][$section_name] ) )
			echo esc_html($this->section_captions[$tab_name][$section_name]);
		else
			echo esc_html(ucwords(str_replace('_', ' ', $section_name)));

		echo '</strong><ul style="margin-left:2em">';

		foreach ( $option_names as $option_name ) {
			if ( $option_name && !empty($this->option_captions[$option_name]) ) {
				$all_movable_options []= $option_name;
				echo '<li>';

				$disabled = ( in_array( $option_name, array( 'file_filtering', 'mu_sitewide_groups' ), true ) ) ? "disabled" : '';

				$id = "{$option_name}_sitewide";
				$val = isset( $rvy_options_sitewide[$option_name] );
				echo "<label for='" . esc_attr($id) . "'>";
				echo "<input name='rvy_options_sitewide[]' type='checkbox' id='" . esc_attr($id) . "' value='" . esc_attr($option_name) . "' " . esc_attr($disabled) . " " . checked('1', $val, false) . " />";

				printf( esc_html__( 'network-wide control of "%s"', 'revisionary' ), esc_html($this->option_captions[$option_name]) );

				echo '</label></li>';
			}
		}

		echo '</ul><br />';
	}
	echo '</ul><br /><hr />';
}
echo '</ul>';

echo '</div>';

$all_movable_options = implode(',', $all_movable_options);
echo "<input type='hidden' name='rvy_all_movable_options' value='" . esc_attr($all_movable_options) . "' />";

endif; // any options accessable in this tab
// ------------------------- END Option Scope tab ---------------------------------


$this->all_options = implode(',', $this->all_options);
echo "<input type='hidden' name='all_options' value='" . esc_attr($this->all_options) . "' />";

echo "<input type='hidden' name='rvy_submission_topic' value='options' />";
?>
<p class="submit">
<input type="submit" name="rvy_submit" class="button button-primary" value="<?php echo esc_attr__('Save Changes', 'revisionary');?>" />
<input type="submit" name="rvy_defaults" class="button button-secondary" value="<?php echo esc_attr__('Revert to Defaults', 'revisionary') ?>" onclick="<?php 
echo "javascript:if (confirm('" 
. esc_html__( "All settings in this form (including those on unselected tabs) will be reset to DEFAULTS.  Are you sure?", 'revisionary' ) 
. "')) {return true;} else {return false;}";
?>" style="float:right;" />
</p>

</div>

<?php do_action('publishpress_revisions_settings_sidebar');?>

</div>

</div>

</div>

</form>
<?php if (!empty($show_retention_form)) : ?>
	<form id="rvy-retention-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
		<input type="hidden" name="action" value="rvy_process_past_revision_retention" />
		<?php wp_nonce_field('rvy-process-past-revision-retention'); ?>
	</form>
<?php endif; ?>

<p style='clear:both'></p>

<?php
do_action('revisionary_admin_footer');
?>

</div>

<?php
} // end function


private function loadIntegrations() {
	// Fallback integrations when CompatibilityRegistry is not available
	$this->defined_integrations = \PublishPress\Revisions::getDefinedIntegrations();
	
	$this->available_integrations = [];

	foreach ($this->defined_integrations as $i => $integration) {
		if ($this->defined_integrations[$i]['available']) {
			$this->available_integrations[$integration['id']] = true;
		}
	}
}

private function renderCompatibilityPack($integration)
{
	$is_pro = defined('PUBLISHPRESS_REVISIONS_PRO_VERSION');
	$is_enabled = $is_pro;
    $schema_issue = rvy_get_option('permissions_compat_mode') && in_array('builder', $integration['categories'], true);
	$is_statuses = !empty($integration['statuses_pro_card'])
		|| ('statuses_compatibility' === $integration['id']);
	$is_statuses_installed = $is_statuses && !empty($integration['installed']);

	$is_disabled = !$is_pro || !$integration['available'];
	$is_checked = true;
	$card_class = $is_disabled ? 'pp-integration-card pp-disabled' : 'pp-integration-card';

	if ($integration['available']) {
		$card_class .= ' pp-available';
	}

	if ($integration['free']) {
		$card_class .= ' pp-free';
	}

	$icon_class = 'pp-integration-icon ' . $integration['icon_class'];
	$categories_string = implode(',', $integration['categories']);

	?>
	<div class="<?php echo esc_attr($card_class); ?>" data-categories="<?php echo esc_attr($categories_string); ?>">
		<div class="pp-integration-icon-wrap">
			<div class="pp-integration-icon <?php echo esc_attr($integration['icon_class']); ?>">
				<?php if (!empty($integration['icon_url'])) : ?>
					<img src="<?php echo esc_url($integration['icon_url']); ?>" alt="" loading="lazy" decoding="async" fetchpriority="low" />
				<?php endif; ?>
			</div>

			<?php
			$category_tags = [
				'builder' => __('Builder', 'revisionary'),
				'blocks' => __('Blocks', 'revisionary'),
				'cache' => __('Cache', 'revisionary'),
				'ecommerce' => __('Commerce', 'revisionary'),
				'fields' => __('Fields', 'revisionary'),
				'form' => __('Form', 'revisionary'),
				'multilingual' => __('Multilang', 'revisionary'),
				'seo' => __('SEO', 'revisionary'),
				'slider' => __('Slider', 'revisionary'),
				'themes' => __('Themes', 'revisionary'),
				'workflow' => __('Workflow', 'revisionary'),
			];
			foreach ($category_tags as $category => $caption) {
				if (in_array($category, $integration['categories'], true)) {
					echo '<span class="pp-category-tag pp-tag-' . esc_attr($category) . '">' . esc_html($caption) . '</span>';
				}
			}
			?>
		</div>

		<div class="pp-integration-content">
			<h3 class="pp-integration-title">
				<?php echo esc_html($integration['title']); ?>
				
				<?php if (!$is_pro && !$integration['free']): ?>
					<span class="pp-badge pp-pro-badge"><?php esc_html_e('Pro', 'revisionary');?></span>
				<?php endif; ?>

				<?php if (!empty($integration['available'])): ?>
					<span class="pp-badge pp-integration-state pp-integration-state-active"><?php esc_html_e('Active', 'revisionary'); ?></span>
				<?php endif; ?>
			</h3>

			<?php if (strlen($integration['description']) > 1):?>
			<p class="pp-integration-description"><?php echo esc_html($integration['description']); ?></p>
			<?php endif;?>

			<div class="pp-integration-features">
				<ul>
					<!--
					<?php if (!empty($integration['free'])) :?>
						<li><?php esc_html_e('Supported by PublishPress Revisions', 'revisionary');?></li>
					<?php else :?>
						<li><?php esc_html_e('Supported by Revisions Pro', 'revisionary');?></li>
					<?php endif;?>
					-->

					<?php foreach ($integration['features'] as $feature): ?>
						<li><?php echo esc_html($feature); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>

			<?php if (!$integration['free'] && $integration['available']):?>
				<div class="pp-settings-toggle">
					<?php if (($is_pro && $is_enabled) || $schema_issue): ?>
						<div class="pp-integration-status <?php echo $schema_issue ? 'config-issue' : 'active'; ?>"><?php echo esc_html($schema_issue ? __('Integration Config Issue', 'revisionary') : __('Integration Active', 'revisionary')); ?></div>
					<?php endif; ?>
				</div>
			<?php endif;?>
		</div>

		<?php if ($is_statuses_installed): ?>
			<div class="pp-upgrade-overlay">
				<h4><?php esc_html_e('Supported plugin integration', 'revisionary'); ?></h4>
				<div class="pp-upgrade-buttons">
					<?php if (!empty($integration['learn_more_url'])): ?>
						<a href="<?php echo esc_url($integration['learn_more_url']); ?>" target="_blank" class="pp-upgrade-btn-secondary">
							<?php esc_html_e('Learn More', 'revisionary'); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>

		<?php elseif ($is_statuses): ?>
			<div class="pp-upgrade-overlay">
				<h4><?php esc_html_e('Pro Feature', 'revisionary'); ?></h4>
				<p><?php esc_html_e('Unlock PublishPress Statuses Pro integration to enhance your revisions solution.', 'revisionary'); ?></p>
				<div class="pp-upgrade-buttons">
					<?php if (!empty($integration['learn_more_url'])): ?>
						<a href="<?php echo esc_url($integration['learn_more_url']); ?>" target="_blank" class="pp-upgrade-btn-secondary">
							<?php esc_html_e('Learn More', 'revisionary'); ?>
						</a>
					<?php endif; ?>
					<a href="<?php echo esc_url($integration['upgrade_url']); ?>" target="_blank" class="pp-upgrade-btn-primary">
						<?php esc_html_e('Upgrade to Statuses Pro', 'revisionary'); ?>
					</a>
				</div>
			</div>

		<?php elseif (!$is_pro && !$integration['free']): ?>
			<div class="pp-upgrade-overlay">
				<h4><?php esc_html_e('Pro Feature', 'revisionary'); ?></h4>
				<p><?php echo esc_html(sprintf(__('Unlock %s integration to enhance your revisions solution.', 'revisionary'), $integration['title'])); ?>
				</p>
				<div class="pp-upgrade-buttons">
					<?php if (!empty($integration['learn_more_url'])): ?>
						<a href="<?php echo esc_url($integration['learn_more_url']); ?>" target="_blank" class="pp-upgrade-btn-secondary">
							<?php esc_html_e('Learn More', 'revisionary'); ?>
						</a>
					<?php endif; ?>
					<a href="<?php echo esc_url(self::UPGRADE_PRO_URL); ?>" target="_blank" class="pp-upgrade-btn-primary">
						<?php esc_html_e('Upgrade to Pro', 'revisionary'); ?>
					</a>
				</div>
			</div>

		<?php elseif ($is_pro && $integration['available'] && !empty($integration['learn_more_url'])): ?>
			<div class="pp-upgrade-overlay">
				<h4><?php $integration['free'] ? esc_html_e('Active Plugin', 'revisionary') : esc_html_e('Active Plugin Integration', 'revisionary'); ?></h4>
				<div class="pp-upgrade-buttons">
						<a href="<?php echo esc_url($integration['learn_more_url']); ?>" target="_blank" class="pp-upgrade-btn-secondary">
							<?php esc_html_e('Learn More', 'revisionary'); ?>
						</a>
				</div>
			</div>

		<?php elseif (!$integration['free'] && !empty($integration['learn_more_url'])): ?>
			<div class="pp-upgrade-overlay">
				<h4><?php esc_html_e('Supported plugin integration', 'revisionary'); ?></h4>
				<div class="pp-upgrade-buttons">
						<a href="<?php echo esc_url($integration['learn_more_url']); ?>" target="_blank" class="pp-upgrade-btn-secondary">
							<?php esc_html_e('Learn More', 'revisionary'); ?>
						</a>
				</div>
			</div>

		<?php elseif ($integration['free'] && !empty($integration['learn_more_url'])): ?>
			<div class="pp-upgrade-overlay">
				<h4><?php esc_html_e('Supported Plugin', 'revisionary'); ?></h4>
				<div class="pp-upgrade-buttons">
						<a href="<?php echo esc_url($integration['learn_more_url']); ?>" target="_blank" class="pp-upgrade-btn-secondary">
							<?php esc_html_e('Learn More', 'revisionary'); ?>
						</a>
				</div>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

private function renderIntegrations()
{
	$int = wp_filter_object_list($this->defined_integrations, ['free' => false]);
	$int = \PublishPress\IntegrationCards::sortByAvailability($int);

	// Render each fallback integration
	foreach ($int as $integration) {
		$this->renderCompatibilityPack($integration);
	}
}

/**
 * Generate the color picker
 * $current_value   Selected icon for the status
 * $attributes      Insert attributes different to name and class. For example: 'default' => "#eee"
 */
private function colorPicker($current_value = '', $field_name = '', $attributes = [])
{
	// Load Color Picker
	if (is_admin()) {
		wp_enqueue_style('wp-color-picker');
		wp_enqueue_script(
			'publishpress-color-picker',
			RVY_URLPATH . '/common/libs/color-picker/color-picker.js',
			['wp-color-picker'],
			false,
			true
		);
	}

	$default_color = (!empty($attributes['default'])) ? $attributes['default'] : '#fff';

	// Set default value if empty
	if (!empty($current_value)) {
		$pp_color = $current_value;
	} else {
		$pp_color = $default_color;
	}

	echo '<input type="text" aria-required="true" aria-label="' . esc_attr__( 'Color setting', 'revisionary' ) . '" size="7" maxlength="7" name="' . esc_attr($field_name) . '" value="' . esc_attr($pp_color) . '" class="pp-color-picker" data-default-color="' . esc_attr($default_color) . '" />';
}


} // end class RvyOptionUI


function rvy_options( $sitewide = false, $customize_defaults = false ) {
	$ui = RvyOptionUI::instance(compact('sitewide', 'customize_defaults'));
	$ui->options_ui($sitewide, $customize_defaults);
}
