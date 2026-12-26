<?php
defined('ABSPATH') || exit;

class Revisionary_Submittee {

	function handle_submission($action, $sitewide = false, $customize_defaults = false) {
		global $wpdb;
		
		if ( ( $sitewide || $customize_defaults ) ) {
			if ( ! is_super_admin() )
				wp_die('');
		
		} elseif ( ! current_user_can( 'manage_options' ) )
			 wp_die('');

		// CSRF: verify the settings-form nonce before any option refresh, revision storage
		// schema sync or CREATE INDEX runs. Previously the nonce was only checked inside the
		// 'options' topic branch, so a submission with any other topic reached those side
		// effects without a nonce.
		check_admin_referer( 'rvy-update-options' );

		if ( $customize_defaults )
			$sitewide = true;		// default customization is only for per-site options, but is network-wide in terms of DB storage in sitemeta table
		
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		if (isset($_GET["page"]) && false === strpos( sanitize_key($_GET["page"]), 'revisionary-' ) && false === strpos( sanitize_key($_GET["page"]), 'rvy-' ) )
			return;
		
		if ( empty($_POST['rvy_submission_topic']) )			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
			return;

		if ( 'options' == $_POST['rvy_submission_topic'] ) {	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
			rvy_refresh_default_options();

			$method = "{$action}_options";
			if ( method_exists( $this, $method ) )
				call_user_func( array($this, $method), $sitewide, $customize_defaults );

			if ( $sitewide && ! $customize_defaults ) {
				$method = "{$action}_sitewide";
				if ( method_exists( $this, $method ) )
					call_user_func( array($this, $method) );
			}
		}

		rvy_refresh_options();

        // init may already have fired (late bulk-action admin initialization).
        // Convert after saving values AND network scope, using each site's effective setting.
        if (!empty($_POST['all_options'])	// phpcs:ignore WordPress.Security.NonceVerification.Missing
            && in_array('permissions_compat_mode', array_map('sanitize_key', explode(',', sanitize_text_field(wp_unslash($_POST['all_options'])))), true)) {  // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $site_ids = ($sitewide && is_multisite() && defined('RVY_NETWORK') && RVY_NETWORK)
                ? get_sites(['fields' => 'ids']) : [get_current_blog_id()];
            foreach ($site_ids as $site_id) {
                $switched = (int) $site_id !== get_current_blog_id();
                if ($switched) { switch_to_blog($site_id); }
                try {
                    rvy_refresh_options();
                    rvy_sync_revision_storage_schema();
                } finally {
                    if ($switched) { restore_current_blog(); }
                }
            }
            rvy_refresh_options();
        }

		if (!empty($_REQUEST['add_revisions_index'])) {													// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$wpdb->query("CREATE INDEX pp_revisions ON $wpdb->posts (comment_count, post_mime_type)");  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
        // The options form has already passed its nonce and capability checks above.
        if ('update' === $action && 'options' === $_POST['rvy_submission_topic']) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The settings update already verified the options nonce.
            $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The sanitized page selects an allowlisted redirect destination.
            $tab = isset($_POST['ppr_tab']) ? sanitize_key(wp_unslash($_POST['ppr_tab'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The nonce-verified form field only selects the redirect tab.
            if (in_array($page, ['revisionary-settings', 'rvy-net_options', 'rvy-default_options'], true)
                && in_array($tab, ['revisions', 'ppr-tab-revisions'], true)) {
                $subtab = isset($_POST['ppr_subtab']) ? sanitize_key(wp_unslash($_POST['ppr_subtab'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The nonce-verified form field only selects the redirect sub-tab.
                $url = add_query_arg([
                    'page' => $page,
                    'ppr_tab' => 'revisions',
                    'ppr_subtab' => in_array($subtab, ['preview', 'comparison', 'other'], true) ? $subtab : 'preview',
                ], is_network_admin() ? network_admin_url('admin.php') : admin_url('admin.php'));

                if (wp_safe_redirect($url, 303)) {
                    exit;
                }
            }
        }
	}
	
    /** Sanitize one unslashed native setting independently of form transport. */
    public function sanitizeSettingValue($name, $value) {
      if ('revision_excluded_terms' === $name) {
          return rvy_sanitize_excluded_terms($value);
      }
      
      if ('max_revision_days' === $name) {
          return \PublishPress\Revisions\PastRevisionRetention::sanitizeDays($value);
      }

      $post_type_options = ['enabled_post_types', 'enabled_post_types_archive', 'enabled_post_types_copy'];
      
      if (is_array($value)) {
					$value = array_map('sanitize_key', wp_unslash($value));
          $value = array_combine(array_map('sanitize_key', array_keys($value)), array_values($value));
          if (in_array($name, $post_type_options, true)) {
             // Settings are saved before most plugins register their post types on init,
             // so preserve valid keys independently of registration timing.
             $value = array_filter($value, function ($post_type) {
                return ('' !== $post_type) && (strlen($post_type) <= 20);
             }, ARRAY_FILTER_USE_KEY);
          }
			 } else {
						if ('revision_editor_bg_color' == $name) {
							$value = sanitize_hex_color(wp_unslash($value));
						} elseif (is_numeric($value)) {
							$value = intval($value);
						} else {
							$value = sanitize_key($value);
						}
       }

       return $value;
    }

	function update_options( $sitewide = false, $customize_defaults = false ) {
		global $wpdb, $rvy_options_sitewide;
		
		check_admin_referer( 'rvy-update-options' );

		$default_prefix = ( $customize_defaults ) ? 'default_' : '';

		if (!empty($_POST['all_options'])) {
			$reviewed_options = array_map('sanitize_key', explode(',', sanitize_text_field(wp_unslash($_POST['all_options']))));

			$post_type_options = ['enabled_post_types', 'enabled_post_types_archive', 'enabled_post_types_copy'];

			foreach ( $reviewed_options as $option_basename ) {
				$value = $this->sanitizeSettingValue($option_basename, isset($_POST[$option_basename]) ? wp_unslash($_POST[$option_basename]) : ''); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The setting-specific sanitizer validates scalar and array values.

				rvy_update_option( $default_prefix . $option_basename, $value, $sitewide );
			}
		}

		$wpdb->query( 											// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"UPDATE $wpdb->options SET autoload = 'no' WHERE (option_name LIKE 'rvy_%' OR option_name LIKE 'revisionary_%') AND option_name != 'rvy_next_rev_publish_gmt'" 
		);
	}
	
	function default_options( $sitewide = false, $customize_defaults = false ) {
		check_admin_referer( 'rvy-update-options' );
	
		$default_prefix = ( $customize_defaults ) ? 'default_' : '';

		if (!empty($_POST['all_options'])) {
			$reviewed_options = array_map('sanitize_key', explode(',', sanitize_text_field(wp_unslash($_POST['all_options']))));
			foreach ( $reviewed_options as $option_name ) {
				rvy_delete_option($default_prefix . $option_name, $sitewide );
			}
		}
	}
	
	function update_sitewide() {
		check_admin_referer( 'rvy-update-options' );
		
		//phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$reviewed_options = isset($_POST['rvy_all_movable_options']) ? array_map('sanitize_key', explode(',', wp_unslash($_POST['rvy_all_movable_options']))) : array();
		

		$options_sitewide = isset($_POST['rvy_options_sitewide']) ? array_map('sanitize_key', (array) wp_unslash($_POST['rvy_options_sitewide'])) : array();

		update_site_option( "rvy_options_sitewide_reviewed", $reviewed_options );
		update_site_option( "rvy_options_sitewide", $options_sitewide );
	}
	
	function default_sitewide() {
		check_admin_referer( 'rvy-update-options' );

		rvy_delete_option( 'options_sitewide', true );
		rvy_delete_option( 'options_sitewide_reviewed', true );
	}
	
	function update_page_options( $sitewide = false, $customize_defaults = false ) {
		// deprecated (moved into calling function)
	}
}
