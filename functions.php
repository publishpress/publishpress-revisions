<?php
defined('ABSPATH') || exit;

require_once(__DIR__ . '/rvy_init-functions.php');
require_once(__DIR__ . '/admin/RevisionStatusTaxonomySecurity.php');
\PublishPress\Revisions\RevisionStatusTaxonomySecurity::register();
require_once(__DIR__ . '/admin/StatusesRestSubmission.php');
\PublishPress\Revisions\StatusesRestSubmission::register();

function revisionary() {
    return \PublishPress\Revisions::instance();
}

function revisionary_unrevisioned_postmeta() {
	$exclude = (array) apply_filters( 'revisionary_unrevisioned_postmeta', [] );

	$exclude = array_merge(
		$exclude, 
        array_fill_keys(['_rvy_publication_error', '_rvy_approval_digest', '_rvy_author_selection', '_rvy_author_selector', '_rvy_base_post_id', '_rvy_has_revisions', '_rvy_published_gmt', '_rvy_approved_by', '_rvy_updated_by', '_pp_is_autodraft', '_pp_last_parent', '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_attached_file', '_menu_item_classes', '_menu_item_menu_item_parent', '_menu_item_object', '_menu_item_object_id', '_menu_item_target', '_menu_item_type', '_menu_item_url', '_menu_item_xfn', '_rs_file_key', '_scoper_custom', '_scoper_last_parent', '_wp_attachment_backup_sizes', '_wp_attachment_metadata', '_wp_trash_meta_status', '_wp_trash_meta_time', '_last_attachment_ids', '_last_category_ids', '_encloseme', '_pingme', '_pp_statuses_last_main_status', 'peepso_postnotify', '_peepso_postnotify', '_rvy_subpost_original_source_id', 'jr_listing_views', '_jr_listing_views', '_wpas_*'], true)
	);
	
	return array_keys(array_filter($exclude));
}

/**
 * Sanitizes a string entry
 *
 * Keys are used as internal identifiers. Uppercase or lowercase alphanumeric characters,
 * spaces, periods, commas, plusses, asterisks, colons, pipes, parentheses, dashes and underscores are allowed.
 *
 * @param string $entry String entry
 * @return string Sanitized entry
 */
function pp_revisions_sanitize_entry( $entry ) {
    $entry = preg_replace( '/[^a-zA-Z0-9 \.\,\+\*\:\|\(\)_\-]/', '', $entry );

    return $entry;
}

/*
 * Same as sanitize_key(), but without applying filters
 */
function pp_revisions_sanitize_key( $key ) {
    $raw_key = $key;
    $key     = strtolower( $key );
    $key     = preg_replace( '/[^a-z0-9_\-]/', '', $key );
    
    return $key;
}

/**
 * Copies the taxonomies of a post to another post.
 * Based on Yoast Duplicate Post
 *
 * @param \WP_Post $from_post  The source post object.
 * @param int      $target_id  Target post ID.
 * @param array    $args The options array.
 * 
 * @return void
 */
/**
 * Make the user who created a duplicate its PublishPress Authors author.
 */
function rvy_set_duplicate_author_term($post_id, $user_id) {
    if (!$post_id || !$user_id || !class_exists('\MultipleAuthors\Classes\Objects\Author') || !class_exists('\MultipleAuthors\Classes\Utils')) {
        return;
    }

    $author = \MultipleAuthors\Classes\Objects\Author::get_by_user_id($user_id);

    if (!$author && ($user = get_userdata($user_id))) {
        $author = \MultipleAuthors\Classes\Objects\Author::create_from_user($user);
    }

    if ($author && !is_wp_error($author)) {
        \MultipleAuthors\Classes\Utils::set_post_authors($post_id, [$author]);
    }
}

function revisionary_copy_terms($from_post, $target_id, $args = []) {
    global $wpdb;

    $defaults = ['empty_target_only' => false, 'skip_taxonomies' => [], 'include_taxonomies' => []];
    $args = array_merge($defaults, $args);
    foreach (array_keys($defaults) as $var) {
        $$var = $args[$var];
    }

    if ( isset( $wpdb->terms ) ) {
        if (is_scalar($from_post)) {
            $from_post = get_post($from_post);
        }

        if (empty($from_post) || empty($from_post->post_type)) {
            return;
        }

        $taxonomy_type = $from_post->post_type;
        if ($taxonomy_type === 'revision') {
            // Core archives do not record taxonomy snapshots. Workflow archives retain their source marker.
            $source = get_post($from_post->post_parent);
            if (!$source || !get_post_meta($from_post->ID, '_rvy_base_post_id', true)) { return; }
            $taxonomy_type = $source->post_type;
        }

        // Clear default category (added by wp_insert_post).
        if (!$empty_target_only || !wp_get_object_terms($target_id, 'category', ['fields' => 'ids'])) {
            wp_set_object_terms( $target_id, null, 'category' );
        }

        $post_taxonomies = get_object_taxonomies( $taxonomy_type );
        
        // Several plugins just add support to post-formats but don't register post_format taxonomy.
        if (!in_array('post_format', $post_taxonomies, true) && post_type_supports($taxonomy_type, 'post-formats')) {
            $post_taxonomies[] = 'post_format';
        }

        /**
         * Filters the taxonomy excludelist when copying a post.
         *
         * @param array $skip_taxonomies The taxonomy excludelist from the options.
         *
         * @return array
         */
        $skip_taxonomies = apply_filters('revisionary_skip_taxonomies', $skip_taxonomies);
        
        if (defined('POLYLANG_VERSION')) {
            if (!empty($args['applying_revision'])) {
                $skip_taxonomies = array_merge($skip_taxonomies, ['language', 'post_translations', 'term_language', 'term_translations', '']);
            }
        }

        if ($include_taxonomies) {
            $post_taxonomies = array_intersect($post_taxonomies, $include_taxonomies);
        }

        foreach (array_diff($post_taxonomies, $skip_taxonomies) as $taxonomy) {
            if ($empty_target_only) {
                $target_terms = wp_get_object_terms($target_id, $taxonomy, ['fields' => 'ids']);
                if (!empty($target_terms)) {
                    continue;
                }
            }

            $post_term_slugs = wp_get_object_terms($from_post->ID, $taxonomy, ['fields' => 'slugs', 'orderby' => 't.term_order']);
            wp_set_object_terms($target_id, $post_term_slugs, $taxonomy);
        }
    }
}

/**
 * Copies the meta information of a post to another post.
 * Based on Yoast Duplicate Post
 *
 * @param \WP_Post $from_post  The source post object.
 * @param int      $target_id  Target post ID.
 * @param array    $args The options array.
 *
 * @return void
 */
/**
 * Decode raw postmeta once before copying; permit only plain stdClass data objects.
 */
function rvy_unserialize_meta_value($meta_value) {
    if (is_string($meta_value) && is_serialized($meta_value)) {
        $value = @unserialize(trim($meta_value), ['allowed_classes' => ['stdClass']]); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Raw postmeta is validated before copying; allow only stdClass data, never custom classes.

        if (false !== $value || 'b:0;' === trim($meta_value)) {
            return $value;
        }
    }

    return $meta_value;
}

function revisionary_copy_postmeta($from_post, $to_post_id, $args = []) {
    $defaults = ['empty_target_only' => false, 'apply_deletions' => false, 'skip_meta_keys' => []];
    $args = array_merge($defaults, $args);
    foreach (array_keys($defaults) as $var) {
        $$var = $args[$var];
    }

    if (is_scalar($from_post)) {
        $from_post = get_post($from_post);
    }

    if (!$from_post) {
        return new WP_Error('revisionary_missing_source', __('The source post could not be found.', 'revisionary'));
    }

    if (empty($args['validate_only'])) {
        do_action('revisionary_pre_copy_postmeta', $from_post, $to_post_id, $args);
    }
    $source_meta_keys = \get_post_custom_keys( $from_post->ID );
    if ( empty( $source_meta_keys ) ) {
        if (empty($args['validate_only'])) {
            do_action('revisionary_post_copy_postmeta', $from_post, $to_post_id, $args);
        }
        return true;
    }

    $meta_excludelist = revisionary_unrevisioned_postmeta();

    $meta_excludelist_string = '(' . implode( ')|(', $meta_excludelist ) . ')';
    if ( strpos( $meta_excludelist_string, '*' ) !== false ) {
        $meta_excludelist_string = str_replace( [ '*' ], [ '[a-zA-Z0-9_]*' ], $meta_excludelist_string );

        $meta_keys = [];
        foreach ( $source_meta_keys as $meta_key ) {
            if (!in_array($meta_key, $meta_excludelist, true)
            && !preg_match( '#^' . $meta_excludelist_string . '$#', $meta_key ) 
            ) {
                $meta_keys[] = $meta_key;
            }
        }
    } else {
        $meta_keys = array_diff( $source_meta_keys, $meta_excludelist );
    }

    $target_meta_keys = (array) \get_post_custom_keys( $to_post_id );

    $skip_meta_keys = array_merge(
        $skip_meta_keys,
        ['wpil_links_outbound_external_count_data', 'wpil_links_outbound_internal_count_data', 'wpil_links_outbound_external_count']
    );

    if (!defined('REVISIONARY_REVISE_ELEMENTOR_CSS')) {
        $skip_meta_keys = array_merge($skip_meta_keys, ['_elementor_css', '_elementor_element_cache']);
    }

    if (!defined('REVISIONARY_REVISE_ELEMENTOR_ASSETS')) {
        $skip_meta_keys = array_merge($skip_meta_keys, ['_elementor_page_assets']);
    }

    if (!defined('REVISIONARY_REVISE_ELEMENTOR_CONTROLS')) {
        $skip_meta_keys = array_merge($skip_meta_keys, ['_elementor_controls_usage']);
    }

    if (!defined('REVISIONARY_REVISE_ELEMENTOR_SCREENSHOT')) {
        $skip_meta_keys = array_merge($skip_meta_keys, ['_elementor_screenshot']);
    }

    $meta_keys = apply_filters(
        'revisionary_create_revision_meta_keys',    // Bypass problematic Elementor, Link Whisper plugin postmeta by default
        array_diff($meta_keys, $skip_meta_keys)
    );

    $copy_values = [];
    $unsafe_meta_keys = [];
    foreach ($meta_keys as $meta_key) {
        if ($empty_target_only && in_array($meta_key, (array) $target_meta_keys, true)) {
            continue;
        }
        $copy_values[$meta_key] = (array) get_post_custom_values($meta_key, $from_post->ID);
        if ('_elementor_page_settings' === $meta_key) {
            foreach ($copy_values[$meta_key] as $index => $raw_value) {
                // Elementor expects an array. Unwrap a legacy serialized array stored as a string.
                $value = rvy_unserialize_meta_value($raw_value);
                if (is_string($value)) {
                    $settings = rvy_unserialize_meta_value($value);
                    if (is_array($settings)) {
                        $copy_values[$meta_key][$index] = $settings;
                    }
                }
            }
        }
        if (!rvy_revision_metadata_values_are_safe($copy_values[$meta_key])) {
            if (!empty($args['skip_unsafe_meta'])) {
                unset($copy_values[$meta_key]);
                $unsafe_meta_keys[] = $meta_key;
                if (empty($args['validate_only']) && defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Log the key only, never its value.
                    error_log(sprintf('PublishPress Revisions: skipped unsafe metadata key %s from post %d.', wp_json_encode($meta_key), $from_post->ID));
                }
                continue;
            }

            if (empty($args['validate_only'])) {
                do_action('revisionary_post_copy_postmeta', $from_post, $to_post_id, $args);
            }
            return new WP_Error('revisionary_unsafe_metadata', __('Revision metadata contains unsupported objects.', 'revisionary'));
        }
    }
    if (!empty($args['validate_only'])) {
        return true;
    }
    $meta_keys = array_diff($meta_keys, $unsafe_meta_keys);
    $skip_meta_keys = array_merge($skip_meta_keys, $unsafe_meta_keys);

    // Copy the validated snapshot, without re-reading values during writes.
    foreach ( $meta_keys as $meta_key ) {
        if ($empty_target_only && !empty($target_meta_keys) && is_array($target_meta_keys)) {
            if (in_array($meta_key, $target_meta_keys, true)) {
                continue;
            }
        }

        $meta_values = $copy_values[$meta_key] ?? [];

        if (!empty($meta_values)) {
            if (count($meta_values) > 1) {
                // delete_post_meta() redirects native revisions to the live post.
                delete_metadata('post', $to_post_id, $meta_key);

                foreach ( $meta_values as $meta_value ) {
                    // get_post_custom_values() returns raw stored values, so decode before re-saving (only stdClass objects).
                    $meta_value = rvy_unserialize_meta_value( $meta_value );
                    add_metadata( 'post', $to_post_id, $meta_key, \PublishPress\Revisions\Utils::recursively_slash_strings( $meta_value ) );
                }
            } else {
                foreach ( $meta_values as $meta_value ) {
                    // get_post_custom_values() returns raw stored values, so decode before re-saving (only stdClass objects).
                    $meta_value = rvy_unserialize_meta_value( $meta_value );
                    update_metadata( 'post', $to_post_id, $meta_key, \PublishPress\Revisions\Utils::recursively_slash_strings( $meta_value ) );
                }
            }
        }
    }

    $delete_meta_keys = [];
    if (!$empty_target_only && !empty($target_meta_keys) && is_array($target_meta_keys)) {
        if ($delete_meta_keys = array_diff($target_meta_keys, $meta_keys, $skip_meta_keys, revisionary_unrevisioned_postmeta())) {
            $deletable_keys = ['_links_to', '_links_to_target'];
            if ($from_post->post_type !== 'revision' && rvy_in_revision_workflow($from_post)) {
                // A working copy contains the image snapshot; its native editor clears images by deleting this key.
                $deletable_keys[] = '_thumbnail_id';
            }
            $deletable_keys = apply_filters('revisionary_deletable_postmeta_keys', $deletable_keys);
        }
        
        foreach($delete_meta_keys as $meta_key) {
            if (in_array($meta_key, $deletable_keys, true) || !empty($args['apply_deletions']) || defined('PP_REVISIONS_APPLY_POSTMETA_DELETION')) {
                // A key skipped during creation is absent from the revision. Keep its live value.
                if (('revision' === $from_post->post_type || rvy_in_revision_workflow($from_post))
                    && !rvy_revision_metadata_values_are_safe((array) get_post_custom_values($meta_key, $to_post_id))
                ) {
                    continue;
                }

                // delete_post_meta() redirects native revisions to the live post.
                delete_metadata('post', $to_post_id, $meta_key);
            }
        }
    }

    $args = array_merge(
        $args,
        compact('meta_keys', 'source_meta_keys')
    );

    do_action('revisionary_copy_postmeta', $from_post, $to_post_id, $args);
    do_action('revisionary_post_copy_postmeta', $from_post, $to_post_id, $args);
    return true;
}

function rvy_revision_base_statuses($args = []) {
	$defaults = ['output' => 'names', 'return' => 'array'];
	$args = array_merge($defaults, $args);
	foreach (array_keys($defaults) as $var) {
		$$var = $args[$var];
	}

	$arr = array_map('sanitize_key', (array) apply_filters('rvy_revision_base_statuses', ['draft', 'pending', 'future']));

	if ('object' == $output) {
		$status_keys = array_values($arr);
		$arr = [];

		foreach($status_keys as $k) {
			$arr[$k] = get_post_status_object($k);
		}
	}

	return ('csv' == $return) ? "'" . implode("','", $arr) . "'" : $arr;
}

function rvy_revision_statuses($args = []) {
	$defaults = ['output' => 'names', 'return' => 'array'];
	$args = array_merge($defaults, $args);
	foreach (array_keys($defaults) as $var) {
		$$var = $args[$var];
	}
	
	$arr = apply_filters('rvy_revision_statuses', ['draft-revision', 'pending-revision', 'future-revision'], $args);

    // Work around duplication of revision count by Statuses Pro < 1.3.5
    $rvy_seen_statuses = [];
    foreach ($arr as $rvy_k => $rvy_status) {
        $rvy_status_name = is_object($rvy_status) ? $rvy_status->name : $rvy_status;
        if (isset($rvy_seen_statuses[$rvy_status_name])) {
            unset($arr[$rvy_k]);
        } else {
            $rvy_seen_statuses[$rvy_status_name] = true;
        }
    }
    $arr = array_values($arr);

    if ('object' == $output) {
        foreach($arr as $k => $status) {
            if (!is_object($status)) {
                $arr[$k] = get_post_status_object($status);
            }

            if (empty($arr[$k])) {
                unset($arr[$k]);
            }
        }
    }

	return ('csv' == $return) ? "'" . implode("','", $arr) . "'" : $arr;
}

function rvy_is_revision_status($post_status) {
	return in_array($post_status, rvy_revision_statuses(), true);
}

function rvy_in_revision_workflow($post, $args = []) {
	if (!empty($post) && is_numeric($post)) {
		$post = get_post($post);
	}

	if (empty($post) || empty($post->post_mime_type)) {
		return false;
	}

    // A stale MIME flag must never turn a live post's comment count into an ID.
    // Permissions Compat Mode uses the dedicated revision statuses instead.
    if (in_array($post->post_status, ['publish', 'private', 'future'], true)) {
        return false;
    }

    return rvy_is_revision_status($post->post_mime_type) ? $post->post_mime_type : false;
}

/** Whether approval will schedule publication for a future revision date. */
function rvy_approval_will_schedule($revision) {
    return strtotime($revision->post_date_gmt) > agp_time_gmt();
}

/** Hide the submit action when an approver has opted to approve directly. */
function rvy_hide_submit_button($revision_id) {
    return rvy_get_option('hide_submit_if_can_approve')
        && current_user_can('approve_revision', $revision_id);
}

/** Resolve the editor caption from the persisted workflow status. */
function rvy_editor_revision_status_label($post_id) {
    $status = get_post_field('post_mime_type', $post_id, 'raw');
    if (!$status || !rvy_is_revision_status($status)) {
        return '';
    }

    if (class_exists('PublishPress_Statuses\\Revisions') && class_exists('PublishPress_Statuses')) {
        $status_object = \PublishPress_Statuses::instance()->get_post_status_object($status);
        if (!empty($status_object->label)) {
            return $status_object->label;
        }
    }

    $status_object = get_post_status_object($status);
    return $status_object->label ?? $status;
}

function rvy_from_revision_workflow($post, $args=[]) {
    if (!empty($post) && is_numeric($post)) {
		$post = get_post($post);
	}

	if (empty($post) || ('revision' != $post->post_type) || ('inherit' != $post->post_status)) {
		return false;
	}

    if ($prev_revision_status = get_post_meta($post->ID, '_rvy_prev_revision_status', true)) {
        return $prev_revision_status;
    
    } elseif (get_post_meta($post->ID, '_rvy_published_gmt', true)) {
        return true;
    } else {
        return false;
    }
}

function rvy_status_revisions_active($post_type = '') {
    if (defined('PUBLISHPRESS_STATUSES_PRO_VERSION') && class_exists('PublishPress_Statuses')) {
        if ($post_type) {
            $status_revisions_active = in_array($post_type, \PublishPress_Statuses::getEnabledPostTypes(), true);
        } else {
            $status_revisions_active = true;
        }
    } else {
        $status_revisions_active = false;
    }

    return $status_revisions_active;
}

function rvy_post_id($revision_id) {
    if ($_post = get_post($revision_id)) {
        // if ID passed in is not a revision, return it as is
        if (('revision' != $_post->post_type) && !rvy_in_revision_workflow($_post)) {
            return $revision_id;

        } elseif ('revision' == $_post->post_type) {
            return $_post->post_parent;

        } else {
            // Keep the guard active through metadata reads and legacy repairs.
            static $resolving = [];
            if (!empty($resolving[$_post->ID])) {
                return 0;
            }
            $resolving[$_post->ID] = true;
            try {
                $meta_id = (int) get_post_meta($_post->ID, '_rvy_base_post_id', true);
                $count_id = (int) $_post->comment_count;
                if ($meta_id && $count_id && ($meta_id !== $count_id)) {
                    return 0;
                }

                $published_id = $count_id ?: $meta_id;
                $base_post = $published_id ? get_post($published_id) : null;
                $repair_meta = false;

                // Legacy metadata can reference a native revision of the base post.
                // Preserve recovery only when comment_count has not supplied an ID.
                if (!$count_id && $base_post && ('revision' === $base_post->post_type)
                    && ('inherit' === $base_post->post_status)
                ) {
                    $published_id = (int) $base_post->post_parent;
                    $base_post = $published_id ? get_post($published_id) : null;
                    $repair_meta = true;
                }

                if (!$base_post || ($published_id == $_post->ID)
                    || ($base_post->post_type !== $_post->post_type)
                    || rvy_in_revision_workflow($base_post)
                ) {
                    return 0;
                }

                // Repair only after the final parent has passed every check.
                if (!$count_id) {
                    if ($repair_meta) {
                        rvy_update_post_meta($_post->ID, '_rvy_base_post_id', $published_id);
                    }

                    global $wpdb;
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    $wpdb->update($wpdb->posts, ['comment_count' => $published_id], ['ID' => $_post->ID]);
                    clean_post_cache($_post->ID);
                }
            } finally {
                unset($resolving[$_post->ID]);
            }
        }
    }

	return (!empty($published_id)) ? $published_id : 0;
}

// Append a random argument for cache busting
function rvy_nc_url($url, $args = []) {
    $nc = (!empty($args['nc'])) ? $args['nc'] : substr(md5(wp_rand(1, 99999999)), 1, 8);
    return add_query_arg('nc', $nc, $url);
}

// Complete an admin URL, appending a random argument for cache busting
function rvy_admin_url($partial_admin_url) {
    return rvy_nc_url( admin_url($partial_admin_url) );
}


/**
 * Build a raw creation URL. Escape only when rendering an HTML attribute;
 * localized script data and subsequent URL helpers must receive raw separators.
 *
 * @param int    $post_id Source post or revision.
 * @param string $action  copy or revise.
 * @param array  $args    Optional navigation arguments, supplied unencoded.
 * @return string Raw URL with an operation- and source-bound nonce.
 */
function rvy_creation_action_url($post_id, $action, $args = []) {
    $post_id = absint($post_id);
    if (!$post_id || !in_array($action, ['copy', 'revise'], true)) {
        return '';
    }
    $args = array_merge($args, [
        'page' => 'rvy-revisions',
        'post' => $post_id,
        'action' => $action,
        '_wpnonce' => wp_create_nonce('rvy-' . $action . '-' . $post_id),
    ]);
    return add_query_arg(urlencode_deep($args), rvy_admin_url('admin.php'));
}

// deprecated
function publishpress_revisions_post_updated($post) {
    return [];
}

// deprecated
function publishpress_revisions_get_revision_author($revision_id) {
    return false;
}

/*
 * Get supplemental information about a revision.
 * 
 * @param WP_Post|int $post Revision to get information for.
 * 
 * @return array
 *      'updated_by' :          WP_User User who last updated the revision
 *      'updaters' :            array All users who updated the revision (userID => date)
 *      'is_revision' :         boolean Is the post a revision?
 *      'is_archive' :          boolean Is the post a past revision?
 *      'publish_method' :      string Publication method (Revision Publication / Scheduled Revision Publication / Direct Edit / Edit of Revision)
 *      'update_type' :         string Update type (Scheduled Rev / Submitted Rev / Direct Edit)
 *      'approved_by' :         WP_User User who approved the revision
 *      'main_post' :           WP_Post Main post the revision is based on
 */
function publishpress_get_revision_info($post) {
    global $revisionary;

    $arr = [];

    if (empty($revisionary)) {
        return false;
    }

    if (!empty($post) && is_numeric($post)) {
		$post = get_post($post);
	}

    if (empty($post)) {
        return false;
    }

    if ($revision_published_gmt = get_post_meta($post->ID, '_rvy_published_gmt', true)) {
        $from_revision_workflow = get_post_meta($post->ID, '_rvy_prev_revision_status', true);
        
        if (!$from_revision_workflow) {
            $from_revision_workflow = true;
        }

    } elseif ($revision_status = rvy_in_revision_workflow($post->post_parent)) {
        $parent_in_revision_workflow = $revision_status;
    
    } elseif ($revision_status = rvy_from_revision_workflow($post->post_parent)) {
        $parent_from_revision_workflow = $revision_status;
    } else {
        $direct_edit = true;
    }

    $prev_revision_status = get_post_meta($post->ID, '_rvy_prev_revision_status', true);

    $main_post_id = rvy_post_id($post->ID);

    if (!empty($from_revision_workflow)) {
        // $from_revision_workflow may be boolean true, which a loose switch comparison would match to 'future-revision'
        if ('future-revision' === $from_revision_workflow) {
            $arr['publish_method'] = esc_html__('Scheduled Revision Publication', 'revisionary');
        } else {
            $arr['publish_method'] = esc_html__('Revision Publication', 'revisionary');
        }
    } elseif (!empty($parent_in_revision_workflow)) {
        if ($status_obj = get_post_status_object($parent_in_revision_workflow)) {
            $status_label = $status_obj->label;
        } else {
            $status_label = $status_name;
        }

        if (0 === strpos($post->post_name, $post->post_parent . '-autosave')) {
            $arr['publish_method'] = sprintf(
                esc_html__('Autosave of %s', 'revisionary'),
                "<span title='$this->active_revision_title'>" . $status_label . '</span>'
            );
        } else {
        $arr['publish_method'] = sprintf(
            esc_html__('Edit of %s', 'revisionary'),
            "<span title='$this->active_revision_title'>" . $status_label . '</span>'
        );
        }

    } elseif (!empty($parent_from_revision_workflow)) {
        if (0 === strpos($post->post_name, $post->post_parent . '-autosave')) {
            $arr['publish_method'] = sprintf("<span title='%s'>%s</span>",
                $from_revision_title,
                esc_html__('Autosave of published Revision', 'revisionary')
            );
        } else {
        $arr['publish_method'] = sprintf("<span title='%s'>%s</span>",
            $from_revision_title,
            esc_html__('Edit of published Revision', 'revisionary')
        );
        }
    } elseif (!empty($direct_edit)) {
        if (0 === strpos($post->post_name, $post->post_parent . '-autosave')) {
            $arr['publish_method'] = esc_html__('Autosave', 'revisionary');
        } else {
        $arr['publish_method'] = esc_html__('Direct Edit', 'revisionary');
        }
    }

    if (!empty($direct_edit)) {
        $approver_id = $post->post_author;

    } elseif ($from_revision_workflow) {
        $approver_id = get_post_meta($post->ID, '_rvy_approved_by', true);
    }

    $approver = (!empty($approver_id)) ? new WP_User($approver_id) : false;

    $updated_by = 0;

    if (rvy_in_revision_workflow($post)) {
        $is_revision = $post->post_mime_type;

        $updaters = get_post_meta($post->ID, '_rvy_updated_by', true);

        if (!empty($updaters)) {
            $updated_by = array_key_last($updaters);
        }
    } elseif ('revision' == $post->post_type) {
        $is_revision = $post->post_status;
        
        if ('inherit' == $post->post_status) {
            $is_archive = true;
            $updated_by = $post->post_author;

            $prev_revision_status = get_post_meta($post->ID, '_rvy_prev_revision_status', true);
            $revision_publication = get_post_meta($post->ID, '_rvy_published_gmt', true);
        }

    } else {
        if ($revisions = wp_get_post_revisions($post)) {
            $last_revision = reset($revisions);

            $updated_by = $last_revision->post_author;

            $prev_revision_status = get_post_meta($last_revision->ID, '_rvy_prev_revision_status', true);
            $revision_publication = get_post_meta($last_revision->ID, '_rvy_published_gmt', true);
        }
    }

    if (!empty($prev_revision_status) || !empty($revision_publication)) {
        switch ($prev_revision_status) {
            case 'future-revision':
                $arr['update_type'] = esc_html__('Scheduled Rev.', 'revisionary');
                break;

            case 'pending-revision':
            case 'draft-revision':
                $arr['update_type'] = esc_html__('Submitted Rev.', 'revisionary');
                break;

            default:
                if (!empty($revision_publication)) {
                    $arr['update_type'] = esc_html__('Submitted Rev.', 'revisionary');
                }
        }
    }

    if (empty($update_type)) {
        $arr['update_type'] = esc_html__('Direct Edit', 'revisionary');
        $direct_update = true;
    }

    $updated_by_user = (!empty($updated_by)) ? new WP_User($updated_by) : false;

    return array_merge($arr, [
        'updated_by' => $updated_by_user,
        'updaters' => !empty($updaters) ? $updaters : [],
        'is_revision' => !empty($from_revision_workflow) || !empty($parent_from_revision_workflow),
        'is_archive' => !empty($is_archive),
        'direct_update' => !empty($direct_update),
        'approved_by' => $approver,
        'main_post' => ($main_post_id && $main_post_id != $post->ID) ? get_post($main_post_id) : $post
    ]);
}

function rvy_version_updates_disabled() {
    return defined('REVISIONARY_DISABLE_VERSION_UPDATE') && REVISIONARY_DISABLE_VERSION_UPDATE;
}

/** Serialize automatic upgrade work across requests sharing the site's database. */
function rvy_with_version_update_lock($callback) {
    global $wpdb;
    static $running = false;

    if ($running || rvy_version_updates_disabled()) {
        return;
    }

    $key = 'rvy-version-' . md5(DB_NAME . ':' . $wpdb->options);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Database session lock.
    if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $key))) {
        return;
    }

    $running = true;
    try {
        $callback();
    } finally {
        $running = false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the database session lock.
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
    }
}

function pp_revisions_plugin_updated($current_version, $args = []) {
    if (rvy_version_updates_disabled() || !is_string($current_version) || '' === $current_version
        || !version_compare($current_version, (string) get_option('revisionary_last_version'), '>')) {
        return;
    }

    rvy_with_version_update_lock(static function () use ($current_version, $args) {
        global $wpdb;

        // Another request may have completed the update since the cached read.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the shared version marker under the lock.
        $last_ver = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name = %s", 'revisionary_last_version'));
        if ($wpdb->last_error || !version_compare($current_version, (string) $last_ver, '>')) {
            return;
        }

        rvy_run_plugin_update((string) $last_ver, $current_version, $args);
    });
}

function rvy_run_plugin_update($last_ver, $current_version, $args) {
    global $wpdb;

    do_action('revisionary_plugin_updated', $last_ver, $current_version);

    if ((defined('PUBLISHPRESS_REVISIONS_PRO_VERSION') || !empty($args['is_pro'])) && version_compare($last_ver, '3.6.6-rc3', '<')) {
        update_option('revisionary_pro_fix_revision_scheduled_notification', true);
        update_option('revisionary_pro_fix_default_notifications_meta_key', true);
    }

    if ((defined('PUBLISHPRESS_REVISIONS_PRO_VERSION') || !empty($args['is_pro'])) && version_compare($last_ver, '3.6.6-beta5', '<')) {
        update_option('revisionary_pro_fix_default_notification_shortcodes', true);
    }

    if ((defined('PUBLISHPRESS_REVISIONS_PRO_VERSION') || !empty($args['is_pro'])) && version_compare($last_ver, '3.6.4-beta3', '<')) {
        update_option('revisionary_pro_restore_notifications', true);
    }

    if (version_compare($last_ver, '3.8.2', '<')) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( 
            $wpdb->prepare(
                "UPDATE $wpdb->posts SET post_status = %s WHERE post_mime_type = 'future-revision'", 
                (get_option('rvy_permissions_compat_mode')) ? 'future-revision' : 'pending'
            )
        );
    }

    if (version_compare($last_ver, '3.7.20', '<')) {
        if ($role = @get_role('administrator')) {
            $role->add_cap('view_revision_archive');
        }

        if ($role = @get_role('editor')) {
            $role->add_cap('view_revision_archive');
        }
    }

    if (version_compare($last_ver, '3.0.5-beta', '<')) {
        if ($role = @get_role('revisor')) {
            $role->add_cap('list_others_posts');
            $role->add_cap('list_others_pages');
            $role->add_cap('list_published_posts');
            $role->add_cap('list_published_pages');
            $role->add_cap('list_private_posts');
            $role->add_cap('list_private_pages');
        }
    }

    if (version_compare($last_ver, '3.0.1', '<')) {
        // convert pending / scheduled revisions to v3.0 format
		$revision_statuses     = array_map('sanitize_key', rvy_revision_statuses());
		$status_placeholders   = implode(', ', array_fill(0, count($revision_statuses), '%s'));
		$wpdb->query(                                                                                                                                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"UPDATE $wpdb->posts SET post_mime_type = post_status WHERE post_status IN ($status_placeholders)",                                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are generated from the value count.
				$revision_statuses
			)
		);
		$wpdb->query("UPDATE $wpdb->posts SET post_status = 'draft', post_mime_type = 'draft-revision' WHERE post_status IN ('draft-revision')");       // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query("UPDATE $wpdb->posts SET post_status = 'pending', post_mime_type = 'pending-revision' WHERE post_status IN ('pending-revision')"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query("UPDATE $wpdb->posts SET post_status = 'pending', post_mime_type = 'future-revision' WHERE post_status IN ('future-revision')");   // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    } 

    if (version_compare($last_ver, '3.0.7-rc4', '<') && !defined('PRESSPERMIT_DEBUG')) {
        // delete revisions that were erroneously trashed instead of deleted
        $wpdb->query("DELETE FROM $wpdb->posts WHERE post_mime_type IN ('draft-revision', 'pending-revision', 'future-revision') AND post_status = 'trash'");   // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    if (version_compare($last_ver, '3.0-rc7', '<')) {
        if ($role = @get_role('administrator')) {
            $role->add_cap('manage_unsubmitted_revisions');
        }

        if ($role = @get_role('revisor')) {
            $role->add_cap('upload_files');
        }
    } 

    require_once dirname(__FILE__) . '/lib/agapetry_wp_core_lib.php';
    require_once dirname(__FILE__) . '/rvy_init.php';

    // Silent update reactivation skips activation hooks. Honor the selected schema.
    rvy_sync_revision_storage_schema();
    revisionary_refresh_revision_flags();

    delete_option('revisionary_sent_mail');

    // Default-enable legacy notifications for existing installations.
    if (!empty($last_ver) && null === get_option('rvy_legacy_notifications', null)) {
        update_option('rvy_legacy_notifications', 1);
    }

    update_option('revisionary_last_version', $current_version);
}

function pp_revisions_get_revision_statuses() {
    $revision_statuses = rvy_revision_statuses();

    if (defined('PUBLISHPRESS_STATUSES_PRO_VERSION')) {
        $revision_statuses = array_merge($revision_statuses, ['revision-deferred', 'revision-needs-work', 'revision-rejected']);
        
        if (!taxonomy_exists('pp_revision_status')) {
            register_taxonomy(
                'pp_revision_status',
                'post',
                [
                    'hierarchical'          => false,
                    'query_var'             => false,
                    'rewrite'               => false,
                    'show_ui'               => false,
                ]
            );
        }

        $stored_statuses = get_terms(['taxonomy' => 'pp_revision_status', 'hide_empty' => false]);

        foreach ($stored_statuses as $status) {
            if (is_object($status) && property_exists($status, 'slug') && !in_array($status->slug, $revision_statuses, true)) {
                $revision_statuses[] = $status->slug;
            }
        }
    }

    return $revision_statuses;
}

function rvy_bulk_remove_revision_statuses() {
    global $wpdb;

    $revision_statuses   = array_map('sanitize_key', pp_revisions_get_revision_statuses());
    $status_placeholders = implode(', ', array_fill(0, count($revision_statuses), '%s'));

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $revision_ids = $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM $wpdb->posts WHERE post_status IN ($status_placeholders)",      // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $revision_statuses
    ));
                                                                                                                                                //  -- Placeholders are generated from the value count.
    $wpdb->query(                                                                                                                               // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->prepare(                                                                                                                         // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            "UPDATE $wpdb->posts SET post_mime_type = post_status WHERE post_status IN ($status_placeholders)",                                 // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $revision_statuses
        )
    );
                                                                                                                                                //  -- Placeholders are generated from the value count.
    $wpdb->query(                                                                                                                               // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->prepare(                                                                                                                         // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            "UPDATE $wpdb->posts SET post_status = 'pending' WHERE post_status IN ($status_placeholders) AND post_status != 'draft-revision'",  // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $revision_statuses
        )
    );
    
    $wpdb->query("UPDATE $wpdb->posts SET post_status = 'draft' WHERE post_status IN ('draft-revision')");       // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    foreach ($revision_ids as $revision_id) {
        clean_post_cache((int) $revision_id);
    }
}

function rvy_bulk_apply_revision_statuses() {
    global $wpdb;
    
    // Prevents pending / scheduled revisions from being listed as regular drafts / pending posts after plugin is deactivated
    $revision_statuses = array_merge(rvy_revision_statuses(), ['revision-deferred', 'revision-needs-work', 'revision-rejected']);
            
    if (!taxonomy_exists('pp_revision_status')) {
        register_taxonomy(
            'pp_revision_status',
            'post',
            [
                'hierarchical'          => false,
                'query_var'             => false,
                'rewrite'               => false,
                'show_ui'               => false,
            ]
        );
    }

    $stored_statuses = get_terms(['taxonomy' => 'pp_revision_status', 'hide_empty' => false]);

    foreach ($stored_statuses as $status) {
        if (is_object($status) && property_exists($status, 'slug') && !in_array($status->slug, $revision_statuses, true)) {
            $revision_statuses[] = $status->slug;
        }
    }

    $revision_statuses   = array_map('sanitize_key', $revision_statuses);
    $status_placeholders = implode(', ', array_fill(0, count($revision_statuses), '%s'));

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $revision_ids = $wpdb->get_col($wpdb->prepare(                                                          // -- Placeholders are generated from the value count.
        "SELECT ID FROM $wpdb->posts WHERE post_mime_type IN ($status_placeholders)", $revision_statuses    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
    ));
                                                                                                                                                // -- Placeholders are generated from the value count.
    $wpdb->query(                                                                                                                               // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->prepare(
            "UPDATE $wpdb->posts SET post_status = post_mime_type WHERE post_mime_type IN ($status_placeholders)",                              // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $revision_statuses
        )
    );
    foreach ($revision_ids as $revision_id) { clean_post_cache((int) $revision_id); }
}

function pp_revisions_plugin_activation() {
    global $wpdb;
    
    // force this timestamp to be regenerated, in case something went wrong before
    delete_option( 'rvy_next_rev_publish_gmt' );

    require_once(dirname(__FILE__).'/functions.php');

    if (!defined('REVISIONARY_DISABLE_ACTIVATION_TRASH_QUERY')) {
        $revision_statuses   = array_map('sanitize_key', pp_revisions_get_revision_statuses());
        $status_placeholders = implode(', ', array_fill(0, count($revision_statuses), '%s'));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID, comment_count FROM $wpdb->posts WHERE post_mime_type IN ($status_placeholders) AND post_status = 'trash'",           // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are generated from the value count.
                $revision_statuses
            )
        );

        $trashed_ids = [];

        foreach ($results as $row) {
            $trashed_ids[$row->comment_count] = $row->ID;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $revision_post_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT comment_count FROM $wpdb->posts WHERE post_mime_type IN ($status_placeholders)",                                      // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are generated from the value count.
                $revision_statuses
            )
        );

        $revision_post_ids = array_map('intval', $revision_post_ids);

        if ($revision_post_ids) {
            $id_placeholders = implode(', ', array_fill(0, count($revision_post_ids), '%d'));

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $deleted_ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT post_id FROM $wpdb->postmeta WHERE post_id NOT IN ($id_placeholders) AND meta_key = '_rvy_base_post_id'",            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are generated from the value count.
                    $revision_post_ids
                )
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $deleted_ids = $wpdb->get_col("SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_rvy_base_post_id'");
        }

        foreach (array_merge($trashed_ids, $deleted_ids) as $revision_id) {
            delete_post_meta($revision_id, '_rvy_base_post_id', true);
        }

        if (get_option('rvy_revision_limit_per_post')) {
            foreach (array_keys($trashed_ids) as $post_id) {
                if ($post_id) {
                    revisionary_refresh_postmeta($post_id);
                }
            }
        }
    }

    if (!get_option('revisionary_activation_done')) {
        update_option('revisionary_activation_done', true); 
        update_option('revisionary_activation', true); 
    }

    // Revisions were prevented from being being listed as regular drafts / pending posts after plugin deactivation
    rvy_sync_revision_storage_schema();
}

function pp_revisions_plugin_deactivation() {
    global $wpdb;

    // Also covers silent reactivation of the SAME version (no upgrade callback).
    update_option('rvy_storage_schema_pending', 1);

    require_once(dirname(__FILE__).'/functions.php');

    if (rvy_get_option('permissions_compat_mode')) {
        return;
    }

    $revision_status_csv = implode("','", array_map('sanitize_key', pp_revisions_get_revision_statuses()));

    $wpdb->query("UPDATE $wpdb->posts SET post_status = post_mime_type WHERE post_mime_type IN ('$revision_status_csv')");  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

    if ($timestamp = wp_next_scheduled('rvy_mail_buffer_hook')) {
        wp_unschedule_event($timestamp,'rvy_mail_buffer_hook');
    }
}

/**
 * Resolve only the explicitly requested, authorized native archive preview.
 * Renderers may use the parent for relations, but must overlay revision content.
 *
 * @return WP_Post|null
 */
function rvy_get_native_revision_preview($revision_id) {
    $preview_arg = defined('RVY_PREVIEW_ARG') ? sanitize_key(RVY_PREVIEW_ARG) : 'rv_preview';
    if (is_admin() || empty($_GET[$preview_arg]) || !is_user_logged_in()) {                                         // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return null;
    }
    $requested_id = !empty($_GET['page_id']) ? wp_unslash($_GET['page_id']) : (isset($_GET['p']) ? wp_unslash($_GET['p']) : 0);             // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    if (!is_scalar($requested_id) || ((int) $requested_id !== (int) $revision_id)) {
        return null;
    }
    $revision = get_post($revision_id);
    if (!$revision || 'revision' !== $revision->post_type || 'inherit' !== $revision->post_status) {
        return null;
    }
    $parent = get_post($revision->post_parent);
    if (!$parent || 'revision' === $parent->post_type
        || (!current_user_can('edit_post', $revision_id) && !current_user_can('edit_post', $parent->ID))) {
        return null;
    }
    return clone $revision;
}

/** Identify revision contributors by primitive capabilities, without role names.
 * Accept a role's capabilities or a user's resolved allcaps. Avoid has_cap()
 * here because this helper is also called from user_has_cap filters.
 */
function rvy_has_revisor_capabilities($caps) {
    foreach (get_post_types(['show_ui' => true], 'objects') as $type) {
        if (!empty($caps[$type->cap->edit_posts]) && !empty($caps[$type->cap->edit_others_posts])
            && empty($caps[$type->cap->publish_posts]) && empty($caps[$type->cap->edit_published_posts])) {
            return true;
        }
    }
    return false;
}

add_action('rest_api_init', function () {
    foreach (get_post_types(['show_in_rest' => true], 'objects') as $type) {
        register_rest_field($type->name, 'rvy_revision_status_label', [
            'get_callback' => static function ($record) {
                $revision = get_post((int) ($record['id'] ?? 0));
                if ($revision && rvy_in_revision_workflow($revision) && current_user_can('edit_post', $revision->ID)) {
                    return rvy_editor_revision_status_label($revision->ID);
                }
                return '';
            },
            'schema' => ['type' => 'string', 'context' => ['edit']],
        ]);

        add_filter('rest_pre_insert_' . $type->name, function ($prepared, $request) use ($type) {
            if (is_wp_error($prepared)) { return $prepared; }
            $id = absint($request->get_param('id'));
            $alias = absint($request->get_param('post'));
            if (!$id && $alias && rvy_in_revision_workflow($alias)) {
                // For a new attachment, 'post' identifies its parent rather than a post to publish.
                $authorized_attachment = ('attachment' === $type->name)
                    && current_user_can('upload_files') && current_user_can('edit_post', $alias);

                if (!$authorized_attachment) {
                    return new WP_Error('revisionary_invalid_rest_create', __('A workflow revision cannot be published through a post creation request.', 'revisionary'), ['status' => 403]);
                }
            }
            if ($id && rvy_in_revision_workflow($id)) {
                $status = isset($prepared->post_status) ? $prepared->post_status : $request->get_param('status');
                $old = get_post($id);
                // Core REST saves content; workflow actions perform authorized transitions.
                // Reject every explicit transition, including compatibility status aliases.
                if ($status && $status !== $old->post_status) {
                    return new WP_Error('revisionary_workflow_transition', __('Use the Revisions workflow controls to change revision status.', 'revisionary'), ['status' => 403]);
                }
                if (isset($prepared->post_mime_type) && $prepared->post_mime_type !== $old->post_mime_type) {
                    return new WP_Error('revisionary_workflow_transition', __('Use the Revisions workflow controls to change revision status.', 'revisionary'), ['status' => 403]);
                }
                $status_object = get_post_status_object($status);
                if (('future' === $status || ($status_object && ($status_object->public || $status_object->private)))
                    && !current_user_can($type->cap->publish_posts)) {
                    return new WP_Error('revisionary_cannot_publish', __('You are not allowed to publish this post type.', 'revisionary'), ['status' => 403]);
                }
            }
            return $prepared;
        }, PHP_INT_MAX, 2);
    }
});

/**
 * Authorize every source, including the parent behind a workflow/native revision.
 * A creation nonce and copy capabilities do not grant access to source content.
 */
function rvy_can_access_copy_source($post_id, $revise = false) {
    $seen = [];
    $post_id = (int) $post_id;

    while ($post_id > 0 && !isset($seen[$post_id])) {
        $seen[$post_id] = true;
        $source = get_post($post_id);
        if (!$source) {
            return false;
        }

        // Duplicating workflow changes is an editing operation on the source
        // revision, followed by a duplication permission check on its parent.
        // Do not map duplicate_post against the revision itself.
        if (!$revise && rvy_in_revision_workflow($source)) {
            if (!current_user_can('edit_post', $source->ID)) {
                return false;
            }
            $post_id = (int) $source->comment_count;
            continue;
        }

        if (!rvy_can_read_post($source->ID)) {
            return false;
        }

        if (!$revise && !current_user_can('duplicate_post', $source->ID)) {
            return false;
        }

        if ('revision' === $source->post_type) {
            $post_id = (int) $source->post_parent;
        } elseif (rvy_in_revision_workflow($source)) {
            $post_id = (int) $source->comment_count;
        } else {
            // copy_post is the plugin's post-specific Create Revision capability.
            // It includes configured copy/revise permissions and full editors,
            // without requiring direct editing access to the published source.
            return !$revise || ((empty($source->post_password) || current_user_can('edit_post', $source->ID))
                && current_user_can('copy_post', $source->ID));
        }
    }

    // Missing parents and cyclic revision associations fail closed.
    return false;
}

require_once __DIR__ . '/admin/duplicate-capabilities_rvy.php';

require_once __DIR__ . '/permissions-read_rvy.php';

/** Match workflow MIME statuses without a MIME subtype, as used by the native queue. */
function rvy_revision_mime_where($where) {
    $where = str_replace("-revision/%'", "-revision'", $where);
    return preg_replace("#post_mime_type LIKE '([a-z0-9_\\-]*)/%'#", "post_mime_type LIKE '$1'", $where);
}

/** Save the post-author choice independently of the working copy's revision owner. */
function rvy_set_revision_author($revision_id, $author_id) {
    $revision = get_post($revision_id);
    $type = $revision ? get_post_type_object($revision->post_type) : null;
    if (!$revision || !rvy_in_revision_workflow($revision) || !rvy_get_option('allow_post_author_revision') || !$type
        || !current_user_can('edit_post', $revision_id) || !is_user_member_of_blog($author_id)
        || !user_can($author_id, $type->cap->edit_posts)) { return false; }
    update_post_meta($revision_id, '_rvy_author_selection', (int) $author_id);
    return (int) get_post_meta($revision_id, '_rvy_author_selection', true) === (int) $author_id;
}

/** Convert disabled native field switches into metadata keys; default to revision fields. */
function revisionary_disabled_meta_keys($fields = null) {
    if (null === $fields) {
        global $revisionary;
        $fields = $revisionary->enabled_fields ?? null;
    }
    if (!is_array($fields)) { return []; }
    $keys = array_keys(array_filter($fields, static fn($enabled) => !$enabled));
    return array_values(array_unique(array_map(static fn($key) => match ($key) {
        'post_thumbnail' => '_thumbnail_id',
        'post_template' => '_wp_page_template',
        default => $key,
    }, $keys)));
}

/** Visibility policy shared by preview, history and comparison. */
function rvy_can_view_workflow_revision($revision) {
    $revision = get_post($revision);
    if (!$revision || !rvy_in_revision_workflow($revision)) return true;
    if (rvy_is_post_author($revision) || rvy_is_post_author(rvy_post_id($revision->ID)) || rvy_is_full_editor(rvy_post_id($revision->ID))) return true;
    if (current_user_can('preview_others_revisions') || current_user_can('list_others_revisions')) return true;
    return !rvy_get_option('revisor_hide_others_revisions');
}

/** Require the source post password unless the user can edit the source post. */
function rvy_revision_parent_password_allows_read($parent_id) {
    $parent = $parent_id ? get_post($parent_id) : null;
    return $parent && (empty($parent->post_password)
        || current_user_can('edit_post', $parent->ID)
        || !post_password_required($parent));
}

/**
 * Native revision reads require authority over the parent, beyond its public read capability.
 */
function rvy_can_read_native_revision($revision) {
    if (!$revision || 'revision' !== $revision->post_type || !is_user_logged_in()) {
        return false;
    }

    $visited = [];
    $is_autosave = false;
    $parent = $revision;
    // The archive also accepts legacy revisions attached to another native revision.
    while ('revision' === $parent->post_type) {
        if ('inherit' !== $parent->post_status || isset($visited[$parent->ID]) || !$parent->post_parent) {
            return false;
        }
        $visited[$parent->ID] = true;
        $is_autosave = $is_autosave || (bool) wp_is_post_autosave($parent);
        $parent = get_post($parent->post_parent);
        if (!$parent) {
            return false;
        }
    }

    if (!rvy_can_read_post($parent->ID) || !rvy_can_view_workflow_revision($parent)) {
        return false;
    }

    if (current_user_can('edit_post', $parent->ID)) {
        return true;
    }

    return !$is_autosave
        && !empty($GLOBALS['revisionary']->enabled_post_types_archive[$parent->post_type])
        && (is_content_administrator_rvy() || current_user_can('view_revision_archive') || current_user_can('restore_revisions'));
}

/** Require password access and check read permissions for source posts and revisions. */
function rvy_can_read_post($post_id) {
    $post = get_post($post_id);
    if (!$post) { return false; }

    if ('revision' === $post->post_type) {
        return rvy_can_read_native_revision($post);
    }

    $workflow = rvy_in_revision_workflow($post);
    $parent_id = $workflow ? rvy_post_id($post->ID) : 0;
    $source_id = $workflow ? $parent_id : $post->ID;
    if (($workflow && (int) $parent_id === (int) $post->ID)
        || !rvy_revision_parent_password_allows_read($source_id)) {
        return false;
    }

    if (current_user_can('read_post', $post_id)) { return true; }

    return $parent_id && rvy_can_view_workflow_revision($post)
        && current_user_can('edit_post', $post_id)
        && current_user_can('read_post', $parent_id);
}

function rvy_can_read_revision_and_parent($revision_id) {
    $revision = get_post($revision_id);
    if (!$revision) return false;

    if ('revision' === $revision->post_type) {
        $parent_id = $revision->post_parent;
        // Extensions can restrict native reads, but cannot replace parent or archive authorization.
        if (!rvy_can_read_native_revision($revision)) {
            return false;
        }
        $can_read = true;
    } else {
        $workflow = rvy_in_revision_workflow($revision);
        $parent_id = $workflow ? rvy_post_id($revision->ID) : $revision->ID;
        // A preview token cannot substitute for the workflow parent password.
        if ($workflow && (!rvy_revision_parent_password_allows_read($parent_id)
            || (int) $parent_id === (int) $revision->ID)) {
            return false;
        }

        $can_read = $parent_id && rvy_can_view_workflow_revision($revision)
            && rvy_can_read_post($revision->ID)
            && rvy_can_read_post($parent_id);
    }

    /**
     * Allows integrations to restrict revision access or use a verified preview token for a workflow revision.
     */
    return (bool) apply_filters('revisionary_can_read_revision_and_parent', $can_read, $revision->ID, (int) $parent_id);
}

/** Require source edit access when copying protected posts or editing their workflow revisions. */
function rvy_limit_password_protected_revision_write_caps($caps, $cap, $user_id, $args) {
    if (!in_array($cap, ['copy_post', 'duplicate_post', 'edit_post', 'edit_page'], true) || empty($args[0])
        || in_array('do_not_allow', $caps, true)) {
        return $caps;
    }

    $post = get_post($args[0]);
    if (!$post) {
        return $caps;
    }

    if ('revision' === $post->post_type) {
        $post = $post->post_parent ? get_post($post->post_parent) : null;
    }

    if ($post && rvy_in_revision_workflow($post)) {
        $parent_id = (int) rvy_post_id($post->ID);
        $post = $parent_id ? get_post($parent_id) : null;
        if (!$post) {
            return ['do_not_allow'];
        }
    } elseif ('edit_post' === $cap || 'edit_page' === $cap) {
        // Core handles edit checks for ordinary posts and their native revisions.
        return $caps;
    }

    return $post && !empty($post->post_password) && !user_can($user_id, 'edit_post', $post->ID)
        ? ['do_not_allow']
        : $caps;
}

/**
 * Scheduled revisions may only be edited by users who can edit their live parent.
 *
 * Use the stored workflow status, not request data, and the user being checked.
 * Returning existing caps on success preserves all other revision restrictions.
 */
function rvy_limit_scheduled_revision_edit_caps($caps, $cap, $user_id, $args) {
    if (!in_array($cap, ['edit_post', 'edit_page'], true) || empty($args[0])) {
        return $caps;
    }

    $revision = get_post($args[0]);
    if ($revision && ('revision' === $revision->post_type)) {
        // Autosaves and core revisions inherit the scheduled revision's lock.
        $revision = get_post($revision->post_parent);
    }

    if (!$revision || ('future-revision' !== $revision->post_mime_type)
        || !rvy_in_revision_workflow($revision)
    ) {
        return $caps;
    }

    $parent_id = (int) rvy_post_id($revision->ID);
    $parent = $parent_id ? get_post($parent_id) : null;
    if (!$parent || ($parent_id === (int) $revision->ID)
        || ('revision' === $parent->post_type) || rvy_in_revision_workflow($parent)
        || ($parent->post_type !== $revision->post_type)
        || !user_can($user_id, 'edit_post', $parent_id)
    ) {
        return ['do_not_allow'];
    }

    return $caps;
}

/** Reject objects before any target changes; serialized-looking strings stay strings. */
function rvy_revision_metadata_values_are_safe($values) {
    $safe = static function ($value, $depth = 0) use (&$safe) {
        if ($depth > 64 || is_resource($value)) return false;
        // Plain stdClass data objects (e.g. Beaver Builder layout nodes) have no magic methods.
        if (is_object($value) && !($value instanceof \stdClass)) return false;
        if (is_array($value) || is_object($value)) foreach ((array) $value as $item) if (!$safe($item, $depth + 1)) return false;
        return true;
    };
    // Match rvy_unserialize_meta_value(): allow only stdClass data, never custom classes.
    foreach ($values as $value) {
        if (is_serialized($value)) {
            $value = @unserialize(trim($value), ['allowed_classes' => ['stdClass']]); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Legacy metadata inspection allows only stdClass and rejects other objects.
        }
        if (!$safe($value)) return false;
    }
    return true;
}

/** Validate the same eligible values as copying, without changing either post. */
function rvy_revision_metadata_is_safe($post_id, $target_id = 0, $args = []) {
    return !is_wp_error(revisionary_copy_postmeta($post_id, $target_id, array_merge($args, ['validate_only' => true])));
}

/**
 * Authority to propose ownership changes is separate from target-user eligibility.
 * Keep revision access checks and also honor object-specific live-post edit denials.
 */
function rvy_can_change_revision_author($revision_id, $selector_id = 0) {
    $revision = get_post($revision_id);
    if (!$revision || !rvy_in_revision_workflow($revision) || !rvy_get_option('allow_post_author_revision')) {
        return false;
    }
    $parent = get_post(rvy_post_id($revision_id));
    $type = $parent ? get_post_type_object($parent->post_type) : null;
    $selector = get_user_by('id', $selector_id ?: get_current_user_id());
    return $type && $selector
        && $revision->post_type === $parent->post_type
        && user_can($selector, 'edit_post', $revision_id)
        && user_can($selector, 'read_post', $parent->ID)
        && user_can($selector, 'edit_post', $parent->ID)
        && user_can($selector, $type->cap->edit_others_posts);
}

/** The AJAX writer and application sink use the same author policy. */
function rvy_can_select_revision_author($revision_id, $author_id, $selector_id = 0) {
    if (!rvy_can_change_revision_author($revision_id, $selector_id)) {
        return false;
    }
    $parent = get_post(rvy_post_id($revision_id));
    $type = get_post_type_object($parent->post_type);
    $author = get_user_by('id', $author_id);
    return $author && user_can($author, $type->cap->edit_posts);
}

/**
 * Compare effective proposed owners, never the revision's post_author editor.
 * Ignore legacy or revoked proposals exactly as the application sink does.
 */
function rvy_revision_author_diff($compare_from, $compare_to) {
    $compare_to = get_post($compare_to);
    if (!$compare_to || !($parent = get_post(rvy_post_id($compare_to->ID)))) {
        return [];
    }
    $effective_author = static function ($revision) use ($parent) {
        $revision = $revision ? get_post($revision) : null;
        if ($revision && rvy_in_revision_workflow($revision)
            && (int) rvy_post_id($revision->ID) === (int) $parent->ID) {
            $selection = (int) get_post_meta($revision->ID, '_rvy_author_selection', true);
            $selector = (int) get_post_meta($revision->ID, '_rvy_author_selector', true);
            if ($selection && $selector && rvy_can_select_revision_author($revision->ID, $selection, $selector)) {
                return $selection;
            }
        }
        return (int) $parent->post_author;
    };
    $from_author = $effective_author($compare_from);
    $to_author = $effective_author($compare_to);
    if ($from_author === $to_author) {
        return [];
    }
    return [
        'id' => 'rvy_post_author',
        'name' => esc_html__('Post Author', 'revisionary'),
        'diff' => wp_text_diff(
            sprintf('%s (#%d)', get_the_author_meta('display_name', $from_author), $from_author),
            sprintf('%s (#%d)', get_the_author_meta('display_name', $to_author), $to_author),
            ['show_split_view' => true]
        ),
    ];
}

add_filter('preview_post_link', static function ($url, $post) {
    return rvy_in_revision_workflow($post) && !rvy_revision_has_public_preview($post) ? '' : $url;
}, 100, 2);

add_filter('rest_wp_block_query', static function ($args) {
    $args['rvy_hide_workflow_patterns'] = true;
    return $args;
});

add_filter('posts_where', static function ($where, $query) {
    if ($query->get('rvy_hide_workflow_patterns') && 'wp_block' === $query->get('post_type')) {
        global $wpdb;
        $statuses = rvy_revision_statuses();
        if ($statuses) {
            $placeholders = implode(', ', array_fill(0, count($statuses), '%s'));
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only generated %s placeholders are interpolated; all status values are bound.
            $where .= $wpdb->prepare(" AND $wpdb->posts.post_mime_type NOT IN ($placeholders)", array_values($statuses));
        }
    }
    return $where;
}, 10, 2);
