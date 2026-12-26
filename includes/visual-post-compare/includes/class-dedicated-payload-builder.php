<?php
namespace PublishPress;

/**
 * Builds payloads used by the dedicated compare_only screen.
 *
 * Loaded lazily only for Visual Post Compare REST requests.
 */

\defined('ABSPATH') || exit;

final class Visual_Post_Compare_Dedicated_Payload_Builder {
	const PAST_COMPARE_USER_OPTION = 'rvy_visual_compare_to_current';

	public static function compare_past_to_current() {
		$value = get_user_meta( get_current_user_id(), self::PAST_COMPARE_USER_OPTION, true );

		return '' !== $value && '0' !== (string) $value;
	}

	/**
	 * Builds the dedicated compare_only comparison set.
	 *
	 * @param WP_Post $revision       URL-selected comparison post.
	 * @param string  $comparison_key Optional sidebar definition key.
	 * @return array
	 */
	public static function build( \WP_Post $revision, $comparison_key = '', $args = [] ) {
		$authorized = Visual_Post_Compare::authorized_comparison( $revision );
		if ( is_wp_error( $authorized ) ) {
			return array();
		}

		/**
		 * Filters additional posts available on the compare_only selection slider.
		 *
		 * @param array<int|WP_Post> $posts Additional post IDs and/or WP_Post objects.
		 * @param WP_Post            $revision URL-selected comparison post.
		 */
		$arr    = (array) apply_filters( 'visual_post_compare_listed_revisions', array(), $revision, $args );
		$listed = array();

		if (!empty($arr['listed'])) {
			$listed = $arr['listed'];
		}

		if (!empty($arr['comparison_key'])) {
			$comparison_key = $arr['comparison_key'];
		}

		if (!$current_post_id = wp_is_post_revision($revision)) {
			if (rvy_in_revision_workflow($revision)) {
				$current_post_id = rvy_post_id($revision);
			} elseif (!empty($args['post']) && rvy_is_revision_status($revision)) {
				$current_post_id = (int) $args['post'];
			}
		}

		if (!$current_post_id) {
			return [];
		}

		if (!$current_post = get_post($current_post_id)) {
			return [];
		}
		if ( (int) $authorized['current_post']->ID !== (int) $current_post->ID ) {
			return array();
		}

		$active_revision_title = esc_html__('This was an update to a revision which is still in the workflow process.', 'revisionary');
		$from_revision_title = esc_html__('This was an update to a revision which was published after further editing.', 'revisionary');

		$comparison_posts = [];
		$seen             = array( $current_post->ID => true );

		foreach ( $listed as $post_item ) {
			$post = $post_item instanceof \WP_Post ? $post_item : get_post( absint( $post_item ) );
			if ( ! $post || isset( $seen[ $post->ID ] ) || ! Visual_Post_Compare::can_access_comparison_post( $post, $revision ) ) {
				continue;
			}
			$post_parent = wp_is_post_revision( $post ) ?: ( rvy_in_revision_workflow( $post ) ? rvy_post_id( $post ) : 0 );
			if ( (int) $post_parent !== (int) $current_post->ID ) {
				continue;
			}

			$seen[ $post->ID ]  = true;
			$comparison_posts[] = $post;
		}

		if (empty($seen[ $revision->ID ])) {
			$comparison_posts []= $revision;
		}

		$is_past_comparison = (bool) wp_is_post_revision( $revision );
		$compare_to_current = ! $is_past_comparison || self::compare_past_to_current();
		$previous_revision  = null;
		$select_current = ! empty( $args['select_current'] ) && $is_past_comparison && ! $compare_to_current;

		if ( $select_current ) {
			$previous_revision = self::latest_revision( $current_post_id );
		} elseif ( $is_past_comparison && ! $compare_to_current ) {
			$previous_revision = self::previous_revision( $revision, $current_post_id );
		}

		$comparison_base = $previous_revision ?: $current_post;
		$slider_posts = array_merge( array( $current_post ), array_reverse( $comparison_posts ) );
		$historical_mode = $is_past_comparison && ! $compare_to_current;
		$slider_data = $historical_mode
			? array_map( array( __CLASS__, 'slider_post_data' ), $slider_posts )
			: array_map( static function ( $post ) use ( $revision ) {
				return self::post_data( $post, true, $revision );
			}, $slider_posts );
		$current_data = self::post_data( $current_post, true, $revision );

		$payload = array(
			'presentation' => self::presentation_options( $comparison_key, $comparison_posts ),
			'current'      => $current_data,
			'revision'     => $select_current ? $current_data : self::post_data( $revision, true, $revision ),
			'posts'        => $slider_data,
			'selectedId'   => $select_current ? (int) $current_post->ID : (int) $revision->ID,
			'isPastComparison' => $is_past_comparison,
			'compareToCurrent' => $compare_to_current,
			'hasPreviousRevision' => (bool) $previous_revision,
			'isCurrentSelectionComparison' => $select_current,
			'authorizationRevisionId' => (int) $revision->ID,
		);
		if ( $is_past_comparison && ! $compare_to_current && $previous_revision ) {
			$payload['comparisonBase'] = self::post_data( $comparison_base, true, $revision );
		}

		return apply_filters( 'visual_post_compare_comparison_payload', $payload, $current_post, $slider_posts );
	}

	private static function latest_revision( $parent_id ) {
		global $wpdb;
		$autosave_pattern = $wpdb->esc_like( $parent_id . '-autosave-' ) . '%';

		$revision_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_type = 'revision'
				AND post_status = 'inherit'
				AND post_parent = %d
				AND post_name NOT LIKE %s
				ORDER BY post_modified_gmt DESC, ID DESC
				LIMIT 1",
				$parent_id,
				$autosave_pattern
			)
		);

		if ( ! $revision_id || ! Visual_Post_Compare::can_access_revision( (int) $revision_id ) ) {
			return null;
		}

		return get_post( (int) $revision_id );
	}

	private static function previous_revision( \WP_Post $revision, $parent_id ) {
		global $wpdb;

		// Revisions can share a modified timestamp, so the ID is used as a stable
		// chronological tie-breaker instead of relying on the limited slider set.
		// Exclude autosaves from the comparison base, matching latest_revision().
		$autosave_pattern = $wpdb->esc_like( $parent_id . '-autosave-' ) . '%';
		$previous_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_type = 'revision'
				AND post_status = 'inherit'
				AND post_parent = %d
				AND post_name NOT LIKE %s
				AND (post_modified_gmt < %s OR (post_modified_gmt = %s AND ID < %d))
				ORDER BY post_modified_gmt DESC, ID DESC
				LIMIT 1",
				$parent_id,
				$autosave_pattern,
				$revision->post_modified_gmt,
				$revision->post_modified_gmt,
				$revision->ID
			)
		);

		if ( ! $previous_id || ! Visual_Post_Compare::can_access_revision( (int) $previous_id ) ) {
			return null;
		}

		return get_post( (int) $previous_id );
	}

	/**
	 * Returns presentation options for the dedicated comparison screen.
	 *
	 * @param string $key Optional comparison sidebar key.
	 * @return array
	 */
	private static function presentation_options( $key = '', $posts = [] ) {
		$definition = $key ? Visual_Post_Compare::comparison_sidebar_by_key( $key, $posts ) : null;
		if ( ! $definition ) {
			$definitions = Visual_Post_Compare::comparison_sidebar_definitions();
			$definition  = ! empty( $definitions ) ? reset( $definitions ) : array();
		}

		$presentation = array(
			'showRightStatus'  => isset( $definition['showRightStatus'] ) ? (bool) $definition['showRightStatus'] : true,
			'mimeTypeStatus' => isset( $definition['mimeTypeStatus'] ) ? (bool) $definition['mimeTypeStatus'] : false,
			'showModified'     => isset( $definition['showModified'] ) ? (bool) $definition['showModified'] : true,
			'showPostDate'     => isset( $definition['showPostDate'] ) ? (bool) $definition['showPostDate'] : true,
			'sliderPostDate'     => isset( $definition['sliderPostDate'] ) ? (bool) $definition['sliderPostDate'] : true,
			'modifiedPrefix'   => esc_html__( 'Modified: ', 'revisionary' ),
			'approvedDatePrefix'   => '',
			'postDatePrefix'   => isset( $definition['postDatePrefix'] ) ? (string) $definition['postDatePrefix'] : esc_html__( 'Post Date: ', 'revisionary' ),
			'showAuthor'       => isset( $definition['showAuthor'] ) ? (bool) $definition['showAuthor'] : true,
			'authorName'	   => esc_html__('Author: %s', 'revisionary'),
			'currentStatusCaption' => esc_html__('Status: %s', 'revisionary'),
			'actionCaption'	   => esc_html__('Action: %s', 'revisionary'),
			'currentCaption'   => esc_html__('Current', 'revisionary'),
			/* translators: %s: revision approver display name. */
			'approvedByCaption' => esc_html__('(approved by %s)', 'revisionary'),
			/* translators: %s: direct editor display name. */
			'directEditByCaption' => esc_html__('(%s)', 'revisionary'),
			'legendCaption' => esc_html__('Comparison legend', 'revisionary'),
			'addedCaption' => esc_html__('Added', 'revisionary'),
			'removedCaption' => esc_html__('Removed', 'revisionary'),
			'modifiedCaption' => esc_html__('Modified', 'revisionary'),
			'loadingComparison' => esc_html__('Loading comparison...', 'revisionary'),
			'revisionApplied' => esc_html__('The target post content has been replaced with the approved content.', 'revisionary'),
			'classicCompareCaption' => esc_html__('Classic compare screen', 'revisionary'),
			'settingsURL'	  => current_user_can('manage_options') ? admin_url('admin.php?page=revisionary-settings&ppr_tab=revisions&ppr_subtab=comparison') : '',
			'settingsCaption' => current_user_can('manage_options') ? esc_html__('Visual comparison settings', 'revisionary') : '',
		);

		if ( ! defined( 'PUBLISHPRESS_REVISIONS_PRO_VERSION' ) ) {
			$presentation['fieldsPromo'] = array(
				'url' => 'https://publishpress.com/links/revisions-compare',
				'integrationUrl' => current_user_can( 'manage_options' )
					? admin_url( 'admin.php?page=revisionary-settings&ppr_tab=ppr-tab-integrations#ppr-tab-integrations' )
					: '',
			);
		}

		return $presentation;
	}

	/**
	 * Keep comparison attributes out of editable markup without changing stored content.
	 */
	private static function strip_comparison_attributes( $html, $shortcode_keys = array() ) {
		if ( false === stripos( $html, 'data-visual-post-compare-' ) || ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $html;
		}

		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			foreach ( $tags->get_attribute_names_with_prefix( 'data-visual-post-compare-' ) as $name ) {
				if ( in_array( $name, array( 'data-visual-post-compare-shortcode-start', 'data-visual-post-compare-shortcode-end' ), true )
					&& isset( $shortcode_keys[ (string) $tags->get_attribute( $name ) ] ) ) {
					continue;
				}
				$tags->remove_attribute( $name );
			}
		}

		return $tags->get_updated_html();
	}

	/**
	 * Processes registered shortcodes in Classic Editor content for comparison.
	 *
	 * Only Classic Editor content is expanded. If a shortcode callback fails,
	 * the sanitized input is used.
	 *
	 * @param WP_Post $source_post Post being serialized.
	 * @return string
	 */
	private static function comparison_content( \WP_Post $source_post ) {
		$content = self::strip_comparison_attributes( Visual_Post_Compare::strip_stray_empty_blocks( $source_post->post_content ) );

		if ( has_blocks( $content ) || false === strpos( $content, '[' ) || ! function_exists( 'do_shortcode' ) ) {
			return $content;
		}

		$had_global_post = isset( $GLOBALS['post'] );
		$global_post     = $had_global_post ? $GLOBALS['post'] : null;
		$shortcode_keys  = array();
		$context_filter  = static function ( $output, $tag, $attr, $match ) use ( &$shortcode_keys ) {
			if ( ! is_string( $output ) || false === strpos( $output, '<' ) ) {
				return $output;
			}

			// Nested callbacks may already have produced legitimate shortcode markers.
			$output = self::strip_comparison_attributes( $output, $shortcode_keys );
			$source = isset( $match[0] ) ? preg_replace( '/\s+/', ' ', trim( (string) $match[0] ) ) : '';
			$key    = sanitize_key( $tag ) . ':' . substr( md5( $source ), 0, 12 );
			$shortcode_keys[ $key ] = true;

			return sprintf(
				'<!-- visual-post-compare-shortcode:%1$s --><span hidden aria-hidden="true" data-visual-post-compare-shortcode-start="%1$s"></span>%2$s<span hidden aria-hidden="true" data-visual-post-compare-shortcode-end="%1$s"></span><!-- /visual-post-compare-shortcode:%1$s -->',
				$key,
				$output
			);
		};

		try {
			$GLOBALS['post'] = $source_post;		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			add_filter( 'do_shortcode_tag', $context_filter, PHP_INT_MAX, 4 );
			$processed       = do_shortcode( $content );

			return is_string( $processed ) ? $processed : $content;
		} catch ( \Throwable $throwable ) {
			return $content;
		} finally {
			remove_filter( 'do_shortcode_tag', $context_filter, PHP_INT_MAX );
			if ( $had_global_post ) {
				$GLOBALS['post'] = $global_post;	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			} else {
				unset( $GLOBALS['post'] );
			}
		}
	}

	/**
	 * Serializes one post for the standalone JavaScript application.
	 *
	 * @param WP_Post $post            Post object.
	 * @param bool    $include_content Whether to process and include comparison content.
	 * @param int|WP_Post|null $workflow_revision Workflow comparison context.
	 * @return array
	 */
	public static function post_data( \WP_Post $post, $include_content = true, $workflow_revision = null ) {
		$revision_parent_id = wp_is_post_revision($post);

		$author   = get_userdata( $post->post_author );
		$can_edit = current_user_can( 'edit_post', $post->ID );
		$url      = $can_edit ? get_edit_post_link( $post->ID, 'raw' ) : get_permalink( $post );

		$status_obj = get_post_status_object($post->post_status);
		$mime_type_status_obj = get_post_status_object($post->post_mime_type);

		$submit_url = '';
		if ($can_edit && 'draft-revision' === rvy_in_revision_workflow($post)
			&& !rvy_hide_submit_button($post->ID)
			&& (is_content_administrator_rvy() || current_user_can('set_revision_pending-revision', $post->ID))
			&& ($parent_id = rvy_post_id($post->ID))) {
			$submit_url = add_query_arg(
				'_wpnonce',
				wp_create_nonce("submit-post_{$parent_id}|{$post->ID}"),
				rvy_admin_url("admin.php?page=rvy-revisions&revision={$post->ID}&action=submit")
			);
		}

		$_post = array(
			'id'                  => (int) $post->ID,
			'type'                => $post->post_type,
			'title'               => (string) $post->post_title,
			'status'			  => $post->post_status,
			'statusLabel'		  => ('inherit' == $post->post_status) ? esc_html__('Past Revision', 'revisionary') : ((!empty($status_obj) && !empty($status_obj->label)) ? (!rvy_get_option('permissions_compat') && rvy_in_revision_workflow($post->ID) ? $mime_type_status_obj->label : $status_obj->label) : $post->post_status),
			'mimeTypeStatusLabel' => ('inherit' == $post->post_status) ? esc_html__('Past Revision', 'revisionary') : ((!empty($mime_type_status_obj) && !empty($mime_type_status_obj->label)) ? $mime_type_status_obj->label : $post->post_mime_type),
			'modified'            => mysql_to_rfc3339( $post->post_modified ),
			'modifiedLabel'       => mysql2date( get_option('date_format') . ' ' . get_option('time_format'), $post->post_modified, true ),
			'postDate'            => mysql_to_rfc3339( $post->post_date ),
			'postDateLabel'       => mysql2date( get_option('date_format') . ' ' . get_option('time_format'), $post->post_date, true ),
			'author'              => (int) $post->post_author,
			'authorName'          => $author ? $author->display_name : '',
			'authorAvatar'        => get_option('show_avatars') ? esc_url_raw( get_avatar_url( $post->post_author, array( 'size' => 32 ) ) ) : '',
			'sliderModifiedLabel' => mysql2date( get_option('date_format') . ' ' . get_option('time_format'), $post->post_modified, true ),
			'sliderModifiedTitle' => mysql2date( get_option('date_format') . ' ' . get_option('time_format'), $post->post_modified, true ),
			'sliderPostDateLabel' => mysql2date( get_option('date_format') . ' ' . get_option('time_format'), $post->post_date, true ),
			'sliderPostDateTitle' => mysql2date( get_option('date_format') . ' ' . get_option('time_format'), $post->post_date, true ),
			'canEdit'             => (bool) $can_edit,
			'isPastRevision'      => (bool) $revision_parent_id,
			'submitURL'           => esc_url_raw($submit_url),
			'canApprove'		  => Visual_Post_Compare::can_apply_revision( $post ),
			'url'                 => $url ? esc_url_raw( $url ) : '',
			'viewURL'			  => rvy_in_revision_workflow($post->ID) ? rvy_preview_url($post->ID) : get_permalink($post),
			'previewURL'          => $revision_parent_id ? esc_url_raw( rvy_preview_url( $post ) ) : '',
			'classicCompareURL'	  => rvy_compare_url($post->ID, ['use_visual' => false]),

			'direct_edit' => false,
			'from_revision_workflow' => false,
			'parent_in_revision_workflow' => false,
			'parent_from_revision_workflow' => false,
			'revision_action' => '',
			'approver' => 0,
		);

		if ( $include_content && Visual_Post_Compare::can_access_comparison_post( $post, $workflow_revision ) ) {
			$_post['content'] = self::comparison_content( $post );
		}

		if ('inherit' == $post->post_status) {
			$_post['approveCaption'] = esc_html__('Restore', 'revisionary');
			$_post['approvingCaption'] = esc_html__('Restoring', 'revisionary');

			unset($_post['viewURL']);

			$approver_id = 0;

			if ($published_gmt = get_post_meta($post->ID, '_rvy_published_gmt', true)) {
				// phpcs:ignore Squiz.PHP.CommentedOutCode.Found
				/*
				if ($published_gmt && ($published_gmt != $post->post_date_gmt)) {
					$_post['revision_published'] = self::friendly_date(get_date_from_gmt($published_gmt), $published_gmt);
				}
				*/

				$_post['from_revision_workflow'] = get_post_meta($post->ID, '_rvy_prev_revision_status', true);
				
				if (!$_post['from_revision_workflow']) {
					$_post['from_revision_workflow'] = true;
				}

			} elseif ($revision_status = rvy_in_revision_workflow($post->post_parent)) {
				$_post['parent_in_revision_workflow'] = $revision_status;
			
			} elseif ($revision_status = rvy_from_revision_workflow($post->post_parent)) {
				$_post['parent_from_revision_workflow'] = $revision_status;
			} else {
				$_post['direct_edit'] = true;
			}

			if ($_post['from_revision_workflow']) {
				// from_revision_workflow may be boolean true, which a loose switch comparison would match to 'future-revision'
				if ('future-revision' === $_post['from_revision_workflow']) {
					$_post['revision_action'] = esc_html__('Published by Scheduled Revision', 'revisionary');
				} else {
					$_post['revision_action'] = esc_html__('Published by Revision', 'revisionary');
				}
			} elseif ($_post['parent_in_revision_workflow']) {
				if ($status_obj = get_post_status_object($_post['parent_in_revision_workflow'])) {
					$status_label = $status_obj->label;
				} else {
					$status_label = $status_name;
				}

				if (0 === strpos($post->post_name, $post->post_parent . '-autosave')) {
					$_post['revision_action'] = sprintf(esc_html__('Autosave of %s', 'revisionary'), $status_label);
				} else {
					$_post['revision_action'] = sprintf(esc_html__('Edit of %s', 'revisionary'), $status_label);
				}

			} elseif ($_post['parent_from_revision_workflow']) {
				if (0 === strpos($post->post_name, $post->post_parent . '-autosave')) {
					$_post['revision_action'] = esc_html__('Autosave of published Revision', 'revisionary');
				} else {
					$_post['revision_action'] = esc_html__('Edit of published Revision', 'revisionary');
				}

			} elseif ($_post['direct_edit']) {
				if (0 === strpos($post->post_name, $post->post_parent . '-autosave')) {
					$_post['revision_action'] = esc_html__('Autosave', 'revisionary');
				} else {
					$_post['revision_action'] = esc_html__('Published by Direct Edit', 'revisionary');
				}
			}

			if ($_post['direct_edit']) {
				$approver_id = $post->post_author;

			} elseif ($_post['from_revision_workflow']) {
				$approver_id = get_post_meta($post->ID, '_rvy_approved_by', true);
			}

			if (!empty($approver_id)) {
				$_post['approver'] = esc_html(get_the_author_meta('display_name', $approver_id));
			}
		} elseif ('future-revision' == $post->post_mime_type) {
			$_post['approveCaption'] = esc_html__('Publish', 'revisionary');
			$_post['approvingCaption'] = esc_html__('Publishing', 'revisionary');
		} else {
			$_post['approveCaption'] = esc_html__('Approve', 'revisionary');
			$_post['approvingCaption'] = esc_html__('Approving', 'revisionary');
		}
		
		return $_post;
	}

	/**
	 * Serializes only the values needed to render and select a slider item.
	 * Historical comparisons load the selected revision through REST, so
	 * processing content, permissions and revision metadata for every slider
	 * item only delays the response and produces data the browser discards.
	 *
	 * @param WP_Post $post Post object.
	 * @return array
	 */
	public static function slider_post_data( \WP_Post $post ) {
		return array(
			'id'                  => (int) $post->ID,
			'sliderModifiedLabel' => mysql2date( get_option('date_format') . ' ' . get_option('time_format'), $post->post_modified, true ),
			'sliderModifiedTitle' => mysql2date( get_option('date_format') . ' ' . get_option('time_format'), $post->post_modified, true ),
			'sliderPostDateLabel' => mysql2date( get_option('date_format') . ' ' . get_option('time_format'), $post->post_date, true ),
			'sliderPostDateTitle' => mysql2date( get_option('date_format') . ' ' . get_option('time_format'), $post->post_date, true ),
		);
	}

	private static function friendly_date( $time, $time_gmt ) {
		$timestamp_gmt 	= strtotime($time_gmt);
		$current_time 	= time();
		$time_diff		= $current_time - $timestamp_gmt;
		
		$timestamp 		= strtotime( $time );
		$date_format 	= sanitize_text_field( get_option( 'date_format' ) );
		$time_format 	= sanitize_text_field( get_option( 'time_format' ) );

		if ( $time_diff < 60 ) {
			$result = esc_html__( 'just now', 'revisionary' );

		} elseif ( $time_diff < 3600 ) {
			$diff = floor( $time_diff / 60 );
			
			$caption = ($diff > 1) ? esc_html__('%s minutes ago', 'revisionary') : esc_html__('%s minute ago', 'revisionary');

			$result = sprintf($caption, $diff);

		} elseif ( $time_diff < 86400 ) {
			$diff = floor( $time_diff / 3600 );
			
			$caption = ($diff > 1) ? esc_html__('%s hours ago', 'revisionary') : esc_html__('%s hour ago', 'revisionary');

			$result = sprintf($caption, $diff);

		} else {
			$result = date_i18n( "$date_format @ $time_format", $timestamp );
		}

		$saved_time = date_i18n( get_option('date_format') . ' ' . get_option('time_format'), $timestamp );

		return $result;
	}
}
