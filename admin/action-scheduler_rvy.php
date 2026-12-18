<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/scheduled-publication-mode_rvy.php';

/** Move upcoming revisions to the selected trigger when a scheduler setting changes. */
function rvy_reschedule_upcoming_revisions_for_trigger_change() {
	if ( function_exists( 'rvy_refresh_options' ) ) rvy_refresh_options();
	if ( ! rvy_use_wp_cron_for_revision_publication() ) return;
	$now = time();
	foreach ( rvy_future_revision_ids() as $revision_id ) {
		$revision = get_post( $revision_id );
		if ( ! $revision || 'future-revision' !== $revision->post_mime_type ) continue;
		$timestamp = strtotime( $revision->post_date_gmt . ' UTC' );
		if ( ! $timestamp || $timestamp <= $now ) continue;
		rvy_reschedule_revision_publication( $revision_id, $revision->post_date_gmt );
	}
}
add_action( 'update_option_rvy_scheduled_publish_cron', 'rvy_reschedule_upcoming_revisions_for_trigger_change', 20, 2 );

add_action( 'add_option_rvy_scheduled_publish_cron', 'rvy_reschedule_upcoming_revisions_for_trigger_change', 20, 2 );


function rvy_scheduled_revision_cron_events() {
	$events = [];
	$cron = function_exists( '_get_cron_array' ) ? _get_cron_array() : [];
	foreach ( (array) $cron as $timestamp => $hooks ) {
		if ( empty( $hooks['publish_revision_rvy'] ) ) continue;
		foreach ( $hooks['publish_revision_rvy'] as $event ) {
			$args = isset( $event['args'] ) ? (array) $event['args'] : [];
			$revision_id = isset( $args['revision_id'] ) ? (int) $args['revision_id'] : (int) reset( $args );
			if ( ! $revision_id ) continue;
			$events[$revision_id][] = [
				'timestamp' => (int) $timestamp,
				'args' => $args,
                'hook' => 'publish_revision_rvy',
                'schedule' => isset($event['schedule']) ? $event['schedule'] : false,
                'interval' => isset($event['interval']) ? (int) $event['interval'] : 0,
			];
		}
	}
	return $events;
}

function rvy_future_revision_ids() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return array_map( 'intval', (array) $wpdb->get_col(
		"SELECT ID FROM $wpdb->posts WHERE post_mime_type = 'future-revision' AND post_status != 'trash'"
	) );
}

function rvy_revision_has_action_scheduler_event( $revision_id ) {
	return function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action(
		'publish_revision_rvy_action_scheduler',
		[(int) $revision_id],
		'revisionary'
	);
}

function rvy_legacy_scheduled_revision_ids() {
	$ids = array_unique( array_merge( array_keys( rvy_scheduled_revision_cron_events() ), rvy_future_revision_ids() ) );
	return array_values( array_filter( $ids, function( $revision_id ) {
		return ! rvy_revision_has_action_scheduler_event( $revision_id );
	} ) );
}

function rvy_scheduled_revision_migration_ui() {
	if ( ! is_content_administrator_rvy() || ! function_exists( 'as_schedule_single_action' ) ) return;
	$revision_ids = rvy_legacy_scheduled_revision_ids();
	$count = count( $revision_ids );
	if ( ! $count ) return;
	?>
	<div class="publish_revision_rvy_action_scheduler" data-nonce="<?php echo esc_attr( wp_create_nonce( 'rvy-migrate-scheduled-revisions' ) ); ?>">
		<button type="button" class="button rvy-migrate-scheduled-revisions">
			<?php echo esc_html(sprintf( translate_nooped_plural( _n_noop('Migrate %d Scheduled Revision', 'Migrate %d Scheduled Revisions', 'revisionary' ), (int) $count, 'revisionary' ), number_format_i18n((int) $count))); ?>
		</button>
		<span class="spinner"></span>
		<span class="rvy-scheduled-revision-migration-progress" aria-live="polite"></span>
	</div>
	<script>
	jQuery(function($) {
		var $ui = $('.publish_revision_rvy_action_scheduler');
		var $checkbox = $('#scheduled_publish_cron');
		if ($checkbox.length) $ui.insertAfter($checkbox.parent().parent());
		$ui.on('click', '.rvy-migrate-scheduled-revisions', function() {
			var $button = $(this), $spinner = $ui.find('.spinner'), $progress = $ui.find('.rvy-scheduled-revision-migration-progress');
			$button.prop('disabled', true); $spinner.addClass('is-active');
			var migrate = function() {
				$.post(ajaxurl, { action: 'rvy_migrate_scheduled_revisions', _ajax_nonce: $ui.data('nonce') })
					.done(function(response) {
						if (!response.success) { $spinner.removeClass('is-active'); $button.prop('disabled', false); $progress.text(response.data && response.data.message ? response.data.message : '<?php echo esc_js( __( 'Migration failed.', 'revisionary' ) ); ?>'); return; }
						$checkbox.prop('checked', false);
						$progress.text(response.data.message);
						if (response.data.remaining > 0) migrate(); else { $spinner.removeClass('is-active'); $ui.delay(1200).fadeOut(); }
					}).fail(function() { $spinner.removeClass('is-active'); $button.prop('disabled', false); $progress.text('<?php echo esc_js( __( 'Migration failed.', 'revisionary' ) ); ?>'); });
			};
			migrate();
		});
	});
	</script>
	<?php
}

function rvy_ajax_migrate_scheduled_revisions() {
	check_ajax_referer( 'rvy-migrate-scheduled-revisions' );
	if ( ! is_content_administrator_rvy() ) wp_send_json_error( [ 'message' => __( 'Permission denied.', 'revisionary' ) ], 403 );
	
	if ( ! function_exists( 'as_schedule_single_action' ) ) wp_send_json_error( [ 'message' => __( 'Action Scheduler is unavailable.', 'revisionary' ) ], 500 );

	update_option( 'rvy_scheduled_publish_cron', '0' );
	rvy_refresh_options();
	$events = rvy_scheduled_revision_cron_events();
	$candidates = array_slice( rvy_legacy_scheduled_revision_ids(), 0, 10 );
	$migrated = 0;
	foreach ( $candidates as $revision_id ) {
		$revision = get_post( $revision_id );
		if ( ! $revision ) {
			foreach ( isset( $events[$revision_id] ) ? $events[$revision_id] : [] as $event ) {
				wp_unschedule_event( $event['timestamp'], 'publish_revision_rvy', $event['args'] );
			}
			continue;
		}
		$event_timestamp = ! empty( $events[$revision_id][0]['timestamp'] ) ? $events[$revision_id][0]['timestamp'] : 0;
		$timestamp = max( time() + 1, $event_timestamp ?: strtotime( $revision->post_date_gmt . ' UTC' ) );
		$action_id = as_schedule_single_action( $timestamp, 'publish_revision_rvy_action_scheduler', [$revision_id], 'revisionary', true );
		if ( ! $action_id ) continue;
		foreach ( isset( $events[$revision_id] ) ? $events[$revision_id] : [] as $event ) {
			wp_unschedule_event( $event['timestamp'], 'publish_revision_rvy', $event['args'] );
		}
		$migrated++;
	}
	$remaining = count( rvy_legacy_scheduled_revision_ids() );
	if ( $remaining && ! $migrated ) {
		wp_send_json_error( [ 'message' => __( 'No Scheduled Revisions could be migrated.', 'revisionary' ) ], 500 );
	}
	wp_send_json_success( [
		'migrated' => $migrated,
		'remaining' => $remaining,
		'message' => $remaining
			? sprintf( __( '%d Scheduled Revisions remaining.', 'revisionary' ), $remaining )
			: __( 'Scheduled Revision migration complete.', 'revisionary' ),
	] );
}
add_action( 'wp_ajax_rvy_migrate_scheduled_revisions', 'rvy_ajax_migrate_scheduled_revisions' );

function rvy_remove_action_scheduler_tools_menu() {
	// Inspect every loaded bootstrap, not just the version selected by AS.
	// Another plugin can load an older copy while Revisions' copy wins selection.
	$plugin_root = defined('REVISIONARY_PRO_ABSPATH') ? REVISIONARY_PRO_ABSPATH : dirname(__DIR__);
	$plugin_root = trailingslashit(wp_normalize_path(realpath($plugin_root) ?: $plugin_root));
	$external = false;
	$files = get_included_files();
	if (class_exists('ActionScheduler', false)) {
		$source = (new ReflectionClass('ActionScheduler'))->getFileName();
		if ($source) { $files[] = $source; }
	}
	foreach ($files as $file) {
		if (!in_array(basename($file), ['action-scheduler.php', 'ActionScheduler.php'], true)) { continue; }
		$file = wp_normalize_path(realpath($file) ?: $file);
		if (0 !== strpos($file, $plugin_root)) {
			$external = true;
			break;
		}
	}
	if (apply_filters('revisionary_hide_action_scheduler_menu', !$external)) {
		remove_submenu_page( 'tools.php', 'action-scheduler' );
	}
}
add_action( 'admin_menu', 'rvy_remove_action_scheduler_tools_menu', 999 );

function rvy_scheduling_log_revision_id( $row ) {
	$args = isset( $row['args'] ) ? (array) $row['args'] : [];
	return isset( $args['revision_id'] ) ? (int) $args['revision_id'] : (int) reset( $args );
}

function rvy_has_scheduling_log_actions() {
	if ( ! class_exists( 'ActionScheduler' ) ) return false;

	try {
		return (bool) ActionScheduler::store()->query_actions(
			[ 'hook' => 'publish_revision_rvy_action_scheduler', 'per_page' => 1 ],
			'count'
		);
	} catch ( Exception $e ) {
		return false;
	}
}

function rvy_register_scheduling_log_menu() {
	if (! rvy_get_option('scheduled_revisions') || ! rvy_get_manageable_types()) return;

	add_submenu_page(
		'revisionary-q',
		esc_html__( 'Scheduled Revisions', 'revisionary' ),
		esc_html__( 'Scheduled Revisions', 'revisionary' ),
		'read',
		'admin.php?page=revisionary-q&post_status=future-revision'
	);
}
add_action( 'revisionary_admin_menu', 'rvy_register_scheduling_log_menu' );

function rvy_get_scheduling_log_table() {
	static $table;
	if ( $table ) return $table;
	if ( ! class_exists( 'ActionScheduler_ListTable' ) ) return null;
	if ( ! class_exists( 'Revisionary_Scheduling_Log_Table' ) ) {
		class Revisionary_Scheduling_Log_Table extends ActionScheduler_ListTable {
			public function __construct( $store, $logger, $runner ) {
				parent::__construct( $store, $logger, $runner );
				$this->table_header = __( 'Scheduling Log', 'revisionary' );
				$this->columns = [
					'revision' => __( 'Revision', 'revisionary' ),
					'preview' => '<span class="screen-reader-text">' . __( 'Preview', 'revisionary' ) . '</span>',
					'hook' => __( 'Hook', 'revisionary' ),
					'status' => __( 'Publication', 'revisionary' ),
					'args' => __( 'Arguments', 'revisionary' ),
					'schedule' => __( 'Scheduled Date', 'revisionary' ),
					'log_entries' => __( 'Log', 'revisionary' ),
				];
				$this->sort_by = ['schedule'];
				$this->bulk_actions = [];
				$this->row_actions = [];
			}

			public function get_search_box_button_text() {
				return __( 'Search revision or hook ID', 'revisionary' );
			}

			public function get_columns() { return $this->columns; }

			public function prepare_items() {
				$this->prepare_column_headers();
				$per_page = $this->get_items_per_page( $this->get_per_page_option_name(), $this->items_per_page );
				$query = [
					'hook' => 'publish_revision_rvy_action_scheduler',
					'per_page' => $per_page,
					'offset' => $this->get_items_offset(),
					'status' => $this->get_request_status(),
					'orderby' => $this->get_request_orderby(),
					'order' => $this->get_request_order(),
					'search' => $this->get_request_search_query(),
				];
				if ( 'past-due' === $this->get_request_status() ) {
					$query['status'] = ActionScheduler_Store::STATUS_PENDING;
					$query['date'] = as_get_datetime_object();
				}
				$this->items = [];
				$total = $this->store->query_actions( $query, 'count' );
				$labels = $this->store->get_status_labels();
				foreach ( $this->store->query_actions( $query ) as $action_id ) {
					try { $action = $this->store->fetch_action( $action_id ); } catch ( Exception $e ) { continue; }
					if ( is_a( $action, 'ActionScheduler_NullAction' ) ) continue;
					$status = $this->store->get_status( $action_id );
					$this->items[$action_id] = [
						'ID' => $action_id, 'hook' => $action->get_hook(), 'status_name' => $status,
						'status' => isset( $labels[$status] ) ? $labels[$status] : $status,
						'args' => $action->get_args(), 'group' => $action->get_group(),
						'log_entries' => $this->logger->get_logs( $action_id ),
						'claim_id' => null, 'recurrence' => $this->get_recurrence( $action ),
						'schedule' => $action->get_schedule(),
					];
				}
				$this->set_pagination_args( [ 'total_items' => $total, 'per_page' => $per_page, 'total_pages' => ceil( $total / $per_page ) ] );
				$this->status_counts = [];
				foreach ( $labels as $status => $label ) {
					$this->status_counts[$status] = $this->store->query_actions( [ 'hook' => 'publish_revision_rvy_action_scheduler', 'status' => $status ], 'count' );
				}
			}

			public function column_revision( $row ) {
				$revision = get_post( rvy_scheduling_log_revision_id( $row ) );
				if ( ! $revision ) return '<span aria-hidden="true">—</span>';
				return rvy_scheduling_log_revision_cell( $revision );
			}

			public function column_preview( $row ) {
				$revision_id = rvy_scheduling_log_revision_id( $row );
				$preview_url = $revision_id ? rvy_preview_url($revision_id) : '';
				if (!$preview_url) {
					return '';
				}
				return sprintf( '<a href="%s" aria-label="%s"><span class="dashicons dashicons-cover-image" title="%s" aria-hidden="true"></span></a>', esc_url( $preview_url ), esc_attr__( 'View preview', 'revisionary' ), esc_attr__( 'View preview', 'revisionary' ) );
				}
			}
	}
	$table = new Revisionary_Scheduling_Log_Table( ActionScheduler::store(), ActionScheduler::logger(), ActionScheduler::runner() );
	return $table;
}


function rvy_scheduling_log_revision_cell( $revision ) {
	static $renderer;
	if ( ! $renderer ) {
		require_once( dirname( __FILE__ ) . '/class-list-table_rvy.php' );
		$renderer = new Revisionary_List_Table( [ 'screen' => 'revisionary-q' ] );
	}
	return $renderer->rvy_scheduling_log_title_cell( $revision );
}

function rvy_process_scheduling_log() {
	$table = rvy_get_scheduling_log_table();
	if ( $table ) $table->process_actions();
}

function rvy_render_scheduling_log() {
	if ( ! is_content_administrator_rvy() ) wp_die( esc_html__( 'Permission denied.', 'revisionary' ) );
	$legacy_count = count( rvy_legacy_scheduled_revision_ids() );
	if ( $legacy_count ) {
		$url = admin_url( 'admin.php?page=revisionary-settings&ppr_tab=scheduling' );

		echo '<div class="notice notice-info"><p>';
		
		echo esc_html(sprintf(_n(
			'Note: %1$d Revision is scheduled for future publication with legacy triggering.',
			'Note: %1$d Revisions are scheduled for future publication with legacy triggering.',
			$legacy_count,
			'revisionary'
		), $legacy_count));

		echo ' <a href="' . esc_url( $url ) . '">';
		
		echo esc_html(_n(
			'Migrate it to Action Scheduler for better reliability',
			'Migrate those to Action Scheduler for better reliability',
			$legacy_count,
			'revisionary'
		));
		
		echo esc_html( $link_text ) . '</a>';

		echo '</p></div>';
	}
	$table = rvy_get_scheduling_log_table();
	if ( $table ) $table->display_page();
}

function rvy_load_scheduled_revisions() {
	wp_enqueue_script( 'jquery-ui-dialog' );
	wp_enqueue_style( 'wp-jquery-ui-dialog' );
}

function rvy_render_scheduled_revisions() {
	global $rvy_scheduled_revisions_mode;
	$rvy_scheduled_revisions_mode = true;
	require dirname( __FILE__ ) . '/revision-queue_rvy.php';
}

function rvy_scheduled_revision_uses_summary_store() {
	global $wpdb;
	return class_exists('ActionScheduler') && 'ActionScheduler_DBStore' === get_class(ActionScheduler::store())
		&& !empty($wpdb->actionscheduler_actions);
}

/**
 * Apply the same object visibility policy before including scheduler summaries.
 */
function rvy_scheduled_revision_summary_access($revision_id, $is_future) {
	$revision = get_post($revision_id);
	if (!$revision || 'trash' === $revision->post_status) return false;
	if ($is_future) {
		if ('future-revision' !== $revision->post_mime_type || !rvy_in_revision_workflow($revision)) return false;
		$parent_id = rvy_post_id($revision_id);
	} elseif (rvy_in_revision_workflow($revision)) {
		// Historical scheduling attempts can belong to a returned-to-pending revision.
		if ('trash' === $revision->post_status || 'future-revision' === $revision->post_mime_type) return false;
		$parent_id = rvy_post_id($revision_id);
	} else {
		if ('revision' !== $revision->post_type || 'inherit' !== $revision->post_status) return false;
		$parent_id = (int) $revision->post_parent;
	}
	if (!$parent_id || !rvy_can_read_post($revision_id) || !rvy_can_read_post($parent_id)) return false;
	return !rvy_get_option('revisor_hide_others_revisions') || rvy_is_post_author($revision)
		|| rvy_is_full_editor($parent_id) || current_user_can('list_others_revisions')
		|| current_user_can('preview_others_revisions');
}

/**
 * Keep one compact summary per status, without hydrating actions or logs.
 * The Action Scheduler database store serializes short argument arrays as JSON.
 */
function rvy_scheduled_revision_summary_add(&$rows, $record, $labels) {
	$arguments = json_decode($record->args, true);
	if (!is_array($arguments)) return;
	$revision_id = rvy_scheduling_log_revision_id(['args' => $arguments]);
	if (!$revision_id) return;
	$status_name = $record->status;
	$timestamp = $record->scheduled_date_gmt ? (strtotime($record->scheduled_date_gmt . ' UTC') ?: 0) : 0;
	$entry = [
		'ID' => (int) $record->latest_id,
		'hook' => 'publish_revision_rvy_action_scheduler',
		'status_name' => $status_name,
		'status' => $labels[$status_name] ?? $status_name,
		'args' => $arguments,
		'scheduled_timestamp' => $timestamp,
		'search_match' => !empty($record->search_match),
		'summary' => true,
	];
	if (isset($rows[$revision_id][$status_name])) {
		$existing = $rows[$revision_id][$status_name];
		$entry['search_match'] = $entry['search_match'] || $existing['search_match'];
		if ([$existing['scheduled_timestamp'], $existing['ID']] > [$timestamp, $entry['ID']]) {
			$existing['search_match'] = $entry['search_match'];
			$entry = $existing;
		}
	}
	$rows[$revision_id][$status_name] = $entry;
}

function rvy_scheduled_revision_summary_rows($revision_ids, $search) {
	global $wpdb;
	$store = ActionScheduler::store();
	$labels = $store->get_status_labels();
	$hook = 'publish_revision_rvy_action_scheduler';
	$search_pattern = '%' . $wpdb->esc_like($search) . '%';
	$rows = [];
	$authorized = [];
	foreach (array_unique(array_map('absint', $revision_ids)) as $revision_id) {
		if (rvy_scheduled_revision_summary_access($revision_id, true)) $authorized[$revision_id] = true;
	}

	// Bounded batches of authorized argument values. Aggregate in SQL rather than loading
	// every action object; counts are calculated over the resulting per-status summaries.
	foreach (array_chunk(array_keys($authorized), 100) as $batch) {
		$arguments = [];
		foreach ($batch as $revision_id) {
			$arguments[] = wp_json_encode([$revision_id]);
			$arguments[] = wp_json_encode(['revision_id' => $revision_id]);
		}
		$placeholders = implode(',', array_fill(0, count($arguments), '%s'));
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- The table is registered by Action Scheduler and argument values are prepared.
		$records = $wpdb->get_results($wpdb->prepare("SELECT args, status, MAX(action_id) AS latest_id, MAX(scheduled_date_gmt) AS scheduled_date_gmt, MAX(CASE WHEN CAST(action_id AS CHAR) LIKE %s THEN 1 ELSE 0 END) AS search_match FROM {$wpdb->actionscheduler_actions} WHERE hook = %s AND args IN ($placeholders) GROUP BY args, status", array_merge([$search_pattern, $hook], $arguments)));
		foreach ((array) $records as $record) {
			$revision_id = rvy_scheduling_log_revision_id(['args' => json_decode($record->args, true)]);
			if (isset($authorized[$revision_id])) rvy_scheduled_revision_summary_add($rows, $record, $labels);
		}
	}

	// Historical actions may belong to native revisions or workflow revisions returned
	// to review. Read grouped summaries in keyset pages; authorize each object before
	// retaining a row. Never hydrate historical action objects for the list.
	foreach (['complete', 'failed', 'canceled'] as $history_status) {
		$after = '';
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only the Action Scheduler registered table name is interpolated.
			$records = $wpdb->get_results($wpdb->prepare("SELECT args, status, MAX(action_id) AS latest_id, MAX(scheduled_date_gmt) AS scheduled_date_gmt, MAX(CASE WHEN CAST(action_id AS CHAR) LIKE %s THEN 1 ELSE 0 END) AS search_match FROM {$wpdb->actionscheduler_actions} WHERE hook = %s AND status = %s AND args > %s GROUP BY args, status ORDER BY args ASC LIMIT 200", $search_pattern, $hook, $history_status, $after));
			foreach ((array) $records as $record) {
				$after = $record->args;
				$revision_id = rvy_scheduling_log_revision_id(['args' => json_decode($record->args, true)]);
				if (!isset($authorized[$revision_id]) && rvy_scheduled_revision_summary_access($revision_id, false)) {
					rvy_scheduled_revision_summary_add($rows, $record, $labels);
				}
			}
		} while (is_array($records) && count($records) === 200);
	}

	foreach ($rows as &$revision_rows) {
		$revision_rows = array_values($revision_rows);
		usort($revision_rows, static function($a, $b) {
			return [$b['scheduled_timestamp'], $b['ID']] <=> [$a['scheduled_timestamp'], $a['ID']];
		});
	}
	unset($revision_rows);
	return $rows;
}

/** Argument formats used by the current and earlier publication schedulers. */
function rvy_scheduled_revision_argument_sets($revision_id) {
	return [[(int) $revision_id], ['revision_id' => (int) $revision_id]];
}

/** Check the queue policy as well as the selected revision and its parent. */
function rvy_scheduled_revision_history_access($revision_id) {
	if (!rvy_get_option('scheduled_revisions')) return false;
	if (rvy_get_option('revision_queue_capability') && !is_content_administrator_rvy()
		&& !current_user_can('manage_revision_queue')) return false;
	$types = (array) rvy_get_manageable_types();
	$revision = get_post($revision_id);
	if (!$revision || !rvy_scheduled_revision_summary_access($revision_id, 'future-revision' === $revision->post_mime_type)) return false;
	$parent_id = rvy_in_revision_workflow($revision) ? rvy_post_id($revision_id) : (int) $revision->post_parent;
	$parent = get_post($parent_id);
	return $parent && in_array($parent->post_type, $types, true);
}

/** Portable store summaries: resolve only the newest action per status, after authorization. */
function rvy_scheduled_revision_portable_summary_add(&$rows, $store, $revision_id, $search, $statuses) {
	$labels = $store->get_status_labels();
	foreach (rvy_scheduled_revision_argument_sets($revision_id) as $arguments) {
		$base = ['hook' => 'publish_revision_rvy_action_scheduler', 'args' => $arguments];
		try {
			// Most native revisions were never scheduled. Avoid status queries for those.
			if (!$store->query_actions($base + ['per_page' => 1])) continue;
			foreach ($statuses as $state) {
				$query = $base + ['status' => $state, 'orderby' => 'date', 'order' => 'DESC', 'per_page' => 1];
				$ids = $store->query_actions($query);
				if (!$ids) continue;
				$action_id = (int) reset($ids);
				$action = $store->fetch_action($action_id);
				if (is_a($action, 'ActionScheduler_NullAction') || 'publish_revision_rvy_action_scheduler' !== $action->get_hook()
					|| $revision_id !== rvy_scheduling_log_revision_id(['args' => $action->get_args()])) continue;
				$date = $action->get_schedule()->get_date();
				$record = (object) [
					'args' => wp_json_encode($arguments),
					'status' => $state,
					'latest_id' => $action_id,
					'scheduled_date_gmt' => $date ? gmdate('Y-m-d H:i:s', $date->getTimestamp()) : '',
					'search_match' => $search !== '' && $store->query_actions($query + ['search' => $search], 'count'),
				];
				rvy_scheduled_revision_summary_add($rows, $record, $labels);
			}
		} catch (Exception $e) {
			continue;
		}
	}
}

/** Discover historical candidates in bounded WordPress ID pages, not a global action scan. */
function rvy_scheduled_revision_portable_summary_rows($revision_ids, $search) {
	global $wpdb;
	$store = ActionScheduler::store();
	$rows = [];
	$authorized_future = [];
	foreach (array_unique(array_map('absint', $revision_ids)) as $revision_id) {
		if (!rvy_scheduled_revision_history_access($revision_id)) continue;
		$authorized_future[$revision_id] = true;
		rvy_scheduled_revision_portable_summary_add($rows, $store, $revision_id, $search, array_keys($store->get_status_labels()));
	}

	$mime_types = array_values(array_diff(array_map('sanitize_key', rvy_revision_statuses()), ['future-revision']));
	$after = 0;
	do {
		$workflow_clause = $mime_types ? ' OR (post_mime_type IN (' . implode(',', array_fill(0, count($mime_types), '%s')) . ') AND post_status <> %s)' : '';
		$args = $mime_types ? array_merge([$after, 'revision', 'inherit'], $mime_types, ['trash']) : [$after, 'revision', 'inherit'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Keyset query over known WordPress post types and prepared workflow MIME types.
		$ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND ((post_type = %s AND post_status = %s)$workflow_clause) ORDER BY ID ASC LIMIT 200", $args));
		foreach ((array) $ids as $candidate_id) {
			$after = (int) $candidate_id;
			if (isset($authorized_future[$after]) || !rvy_scheduled_revision_summary_access($after, false)
				|| !rvy_scheduled_revision_history_access($after)) continue;
			rvy_scheduled_revision_portable_summary_add($rows, $store, $after, $search, ['complete', 'failed', 'canceled']);
		}
	} while (is_array($ids) && count($ids) === 200);

	foreach ($rows as &$revision_rows) {
		$revision_rows = array_values($revision_rows);
		usort($revision_rows, static function($a, $b) {
			return [$b['scheduled_timestamp'], $b['ID']] <=> [$a['scheduled_timestamp'], $a['ID']];
		});
	}
	unset($revision_rows);
	return $rows;
}

function rvy_scheduled_revision_action_rows($revision_ids = [], $search = '') {
	if (!class_exists('ActionScheduler')) return [];
	if (rvy_scheduled_revision_uses_summary_store()) return rvy_scheduled_revision_summary_rows($revision_ids, $search);
	return rvy_scheduled_revision_portable_summary_rows($revision_ids, $search);
}

/**
 * Page every execution attempt for one authorized revision, using the portable store API.
 * Legacy and current argument formats form independent ordered ranges.
 */
function rvy_scheduled_revision_attempt_page($store, $revision_id, $page, $per_page = 20) {
	$ranges = [];
	$total = 0;
	foreach (rvy_scheduled_revision_argument_sets($revision_id) as $arguments) {
		$query = ['hook' => 'publish_revision_rvy_action_scheduler', 'args' => $arguments];
		$count = (int) $store->query_actions($query, 'count');
		$ranges[] = [$query, $count];
		$total += $count;
	}
	$pages = max(1, (int) ceil($total / $per_page));
	$page = max(1, min($pages, (int) $page));
	$offset = ($page - 1) * $per_page;
	$remaining = $per_page;
	$ids = [];
	foreach ($ranges as [$query, $count]) {
		if ($offset >= $count) {
			$offset -= $count;
			continue;
		}
		$limit = min($remaining, $count - $offset);
		$orderby = 'ActionScheduler_DBStore' === get_class($store) ? 'action_id' : 'date';
		$action_ids = $store->query_actions($query + ['per_page' => $limit, 'offset' => $offset, 'orderby' => $orderby, 'order' => 'DESC']);
		$ids = array_merge($ids, array_map('intval', $action_ids));
		$remaining -= $limit;
		$offset = 0;
		if (!$remaining) break;
	}
	return ['ids' => array_values(array_unique($ids)), 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/** Authenticated, revision-bound history dialog. No global scheduler actions or logs are exposed. */
function rvy_ajax_scheduled_revision_history() {
	$revision_id = isset($_POST['revision_id']) && is_scalar($_POST['revision_id']) ? absint($_POST['revision_id']) : 0;
	check_ajax_referer('rvy_scheduled_revision_history_' . $revision_id);
	if (!$revision_id || !class_exists('ActionScheduler') || !rvy_scheduled_revision_history_access($revision_id)) {
		wp_send_json_error(['message' => __('Permission denied.', 'revisionary')], 403);
	}
	$page = isset($_POST['history_page']) && is_scalar($_POST['history_page']) ? absint($_POST['history_page']) : 1;
	$requested_action = isset($_POST['action_id']) && is_scalar($_POST['action_id']) ? absint($_POST['action_id']) : 0;
	try {
		$store = ActionScheduler::store();
		$result = rvy_scheduled_revision_attempt_page($store, $revision_id, $page);
		$labels = $store->get_status_labels();
		$attempts = [];
		$logs = [];
		$selected = 0;
		$selected_details = [];
		foreach ($result['ids'] as $action_id) {
			$action = $store->fetch_action($action_id);
			if (is_a($action, 'ActionScheduler_NullAction') || 'publish_revision_rvy_action_scheduler' !== $action->get_hook()
				|| $revision_id !== rvy_scheduling_log_revision_id(['args' => $action->get_args()])) continue;
			$state = $store->get_status($action_id);
			$date = $action->get_schedule()->get_date();
			$attempts[] = [
				'id' => $action_id, 'status' => $labels[$state] ?? $state,
				'date' => $date ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $date->getTimestamp()) : '',
			];
			// Only a selected attempt on this authorized page may load its log.
			if ($requested_action === $action_id) {
				$selected = $action_id;
				$selected_details = ['hook' => $action->get_hook(), 'arguments' => wp_json_encode($action->get_args())];
				foreach (ActionScheduler::logger()->get_logs($action_id) as $entry) {
					$logs[] = ['date' => $entry->get_date()->format('Y-m-d H:i:s O'), 'message' => $entry->get_message()];
				}
			}
		}
		wp_send_json_success([
			'attempts' => $attempts, 'page' => $result['page'], 'pages' => $result['pages'],
			'total' => $result['total'], 'selected' => $selected, 'selected_details' => $selected_details, 'logs' => $logs,
		]);
	} catch (Exception $e) {
		wp_send_json_error(['message' => __('Unable to load scheduling history.', 'revisionary')], 500);
	}
}
add_action('wp_ajax_rvy_scheduled_revision_history', 'rvy_ajax_scheduled_revision_history');

function rvy_scheduled_revision_history_link($revision_id, $label, $state = '') {
	return '<a href="#" class="rvy-scheduled-history-open rvy-action-status rvy-action-status--'
		. esc_attr(sanitize_html_class($state)) . '" data-revision="' . (int) $revision_id . '" data-nonce="'
		. esc_attr(wp_create_nonce('rvy_scheduled_revision_history_' . (int) $revision_id)) . '" role="button" aria-haspopup="dialog" title="'
		. esc_attr__('Click to view scheduling log.', 'revisionary') . '">' . esc_html($label)
		. '<span class="screen-reader-text"> ' . esc_html__('(view scheduling log)', 'revisionary') . '</span></a>';
}

/** Display the current WP-Cron schedule, without inventing execution history. */
function rvy_scheduled_revision_wp_cron_cell($revision, $events) {
    $format = get_option('date_format') . ' ' . get_option('time_format');
    usort($events, static function ($a, $b) { return $a['timestamp'] <=> $b['timestamp']; });
    $timestamp = $events ? $events[0]['timestamp'] : strtotime($revision->post_date_gmt . ' UTC');
    $missed = $timestamp && current_time('timestamp', true) >= $timestamp + MINUTE_IN_SECONDS;
    $label = $missed ? __('Missed Schedule', 'revisionary') : __('Scheduled', 'revisionary');
    $modal_id = 'rvy-wp-cron-' . (int) $revision->ID;
    $details = '<dl class="rvy-scheduled-action-details">'
        . '<dt>' . esc_html__('Scheduler', 'revisionary') . '</dt><dd>' . esc_html__('WP-Cron', 'revisionary') . '</dd>';
    if ($events) {
        foreach ($events as $event) {
            $recurrence = !empty($event['schedule']) ? $event['schedule'] : __('Non-repeating', 'revisionary');
            if (!empty($event['interval'])) {
                $recurrence .= ' (' . sprintf(__('%s seconds', 'revisionary'), number_format_i18n($event['interval'])) . ')';
            }
            $details .= '<dt>' . esc_html__('Hook', 'revisionary') . '</dt><dd><code>publish_revision_rvy</code></dd>'
                . '<dt>' . esc_html__('Arguments', 'revisionary') . '</dt><dd><code>' . esc_html(wp_json_encode($event['args'])) . '</code></dd>'
                . '<dt>' . esc_html__('Scheduled Date', 'revisionary') . '</dt><dd>' . esc_html(wp_date($format, $event['timestamp'])) . '</dd>'
                . '<dt>' . esc_html__('Recurrence', 'revisionary') . '</dt><dd>' . esc_html($recurrence) . '</dd>';
        }
    } else {
        $details .= '<dt>' . esc_html__('Requested Publication', 'revisionary') . '</dt><dd>'
            . esc_html(mysql2date($format, $revision->post_date)) . '</dd>'
            . '<dt>' . esc_html__('Event', 'revisionary') . '</dt><dd>'
            . esc_html__('No matching WP-Cron event was found.', 'revisionary') . '</dd>';
    }
    $details .= '<dt>' . esc_html__('Log', 'revisionary') . '</dt><dd>'
        . esc_html__('WP-Cron does not retain an execution log. These details show the currently registered events only.', 'revisionary') . '</dd></dl>';
    return '<a href="#' . esc_attr($modal_id) . '" class="rvy-publication-modal-open rvy-action-status rvy-action-status--pending" data-modal="'
        . esc_attr($modal_id) . '" title="' . esc_attr__('Click to view scheduling log.', 'revisionary') . '" role="button" aria-haspopup="dialog">'
        . esc_html($label) . '<span class="screen-reader-text"> ' . esc_html__('(view scheduling log)', 'revisionary')
        . '</span></a><div id="' . esc_attr($modal_id) . '" class="rvy-scheduled-action-modal" title="'
        . esc_attr__('Scheduled Revision Publication', 'revisionary') . '" hidden>' . $details . '</div>';
}

function rvy_scheduled_revision_publication_cell( $row, $revision_id ) {
    static $cron_events;
    if (!isset($cron_events)) $cron_events = rvy_scheduled_revision_cron_events();
    $revision = get_post($revision_id);
    $events = isset($cron_events[$revision_id]) ? $cron_events[$revision_id] : [];
    $view = isset($_REQUEST['action_status']) ? sanitize_key(wp_unslash($_REQUEST['action_status'])) : 'pending';				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
    if ($revision && 'future-revision' === $revision->post_mime_type
        && rvy_use_wp_cron_for_revision_publication()
        && (empty($row) || ($events && 'pending' !== $row['status_name'] && in_array($view, ['pending', 'all'], true)))) {
        return rvy_scheduled_revision_wp_cron_cell($revision, $events)
            . ($row ? ' ' . rvy_scheduled_revision_history_link($revision_id, __('Scheduling Log', 'revisionary')) : '');
    }

	if ( empty( $row ) ) {
		$revision = get_post( $revision_id );

		if ( $revision && ( 'future-revision' === $revision->post_mime_type ) ) {
			$publication_time = strtotime( $revision->post_date_gmt . ' UTC' );

			if ( $publication_time && ( current_time( 'timestamp', true ) >= $publication_time + MINUTE_IN_SECONDS ) ) {
				return esc_html__( 'Missed Schedule', 'revisionary' );
			}

			return esc_html__( 'Scheduled', 'revisionary' );
		}

		return '<span aria-hidden="true">—</span>';
	}
	$status_label = ( 'pending' === $row['status_name'] ) ? esc_html__( 'Scheduled', 'revisionary' ) : $row['status'];

	return rvy_scheduled_revision_history_link($revision_id, $status_label, $row['status_name']);
}

function rvy_scheduled_revisions_modal_ui() {
	?>
	<style>
	.rvy-scheduled-action-details{display:grid;grid-template-columns:max-content 1fr;gap:8px 14px}.rvy-scheduled-action-details dt{font-weight:600}.rvy-scheduled-action-details dd{margin:0;min-width:0;overflow-wrap:anywhere}.rvy-scheduled-action-details ul{margin-top:0}.rvy-scheduled-action-log-entry{margin:0 0 12px;padding:0;font-weight:400}.rvy-scheduled-action-log-entry:last-child{margin-bottom:0}.rvy-scheduled-action-modal{max-width:760px}.rvy-scheduled-action-dialog,.rvy-scheduled-action-dialog .ui-dialog-content{background:#fff}.rvy-scheduled-action-dialog .ui-dialog-titlebar,.rvy-scheduled-action-dialog .rvy-scheduled-action-details,.rvy-scheduled-action-dialog .rvy-scheduled-action-log-entry{background:transparent}
	</style>
	<script>
	jQuery(function($) {
		var labels = <?php echo wp_json_encode([
			'title' => __('Scheduling Log', 'revisionary'),
			'loading' => __('Loading…', 'revisionary'),
			'error' => __('Unable to load scheduling history.', 'revisionary'),
			'empty' => __('No scheduling attempts found.', 'revisionary'),
			'id' => __('Action ID', 'revisionary'),
			'status' => __('Publication', 'revisionary'),
			'date' => __('Scheduled Date', 'revisionary'),
			'log' => __('Log', 'revisionary'),
			'hook' => __('Hook', 'revisionary'),
			'arguments' => __('Arguments', 'revisionary'),
			'noLog' => __('No log entries.', 'revisionary'),
			'previous' => __('Previous', 'revisionary'),
			'next' => __('Next', 'revisionary'),
		], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-encoded translation strings for inline JavaScript. ?>;

		function dialogOptions(close) {
			return {dialogClass: 'rvy-scheduled-action-dialog', modal: true, width: Math.min(760, $(window).width() - 40), maxHeight: $(window).height() - 60, close: close};
		}
		$(document).on('click', '.rvy-publication-modal-open', function(event) {
			event.preventDefault();
			var $modal = $('#' + $(this).data('modal'));
			$modal.removeAttr('hidden').dialog(dialogOptions(function() {
				$modal.attr('hidden', 'hidden').dialog('destroy');
			}));
		});
		$(document).on('click', '.rvy-scheduled-history-open', function(event) {
			event.preventDefault();
			var $source = $(this), revision = $source.data('revision'), nonce = $source.data('nonce'), request;
			var $dialog = $('<div>').attr('title', labels.title).appendTo(document.body);
			$dialog.dialog(dialogOptions(function() {
				if (request) request.abort();
				$dialog.dialog('destroy').remove();
				$source.trigger('focus');
			}));
			function load(page, actionId) {
				$dialog.empty().append($('<p>').attr('role', 'status').text(labels.loading));
				request = $.ajax({url: ajaxurl, method: 'POST', dataType: 'json', data: {
					action: 'rvy_scheduled_revision_history', revision_id: revision, _ajax_nonce: nonce,
					history_page: page, action_id: actionId || 0
				}}).done(function(response) {
					if (!response || !response.success || !response.data) {
						$dialog.empty().append($('<p>').attr('role', 'alert').text(labels.error));
						return;
					}
					var result = response.data;
					$dialog.empty();
					if (!result.attempts.length) $dialog.append($('<p>').text(labels.empty));
					else {
						var $table = $('<table>').addClass('widefat striped');
						var $header = $('<tr>');
						[labels.id, labels.status, labels.date, labels.log].forEach(function(label) {
							$header.append($('<th>').attr('scope', 'col').text(label));
						});
						$table.append($('<thead>').append($header));
						var $body = $('<tbody>');
						result.attempts.forEach(function(attempt) {
							var $row = $('<tr>').append($('<td>').text(attempt.id), $('<td>').text(attempt.status), $('<td>').text(attempt.date));
							var $button = $('<button>').attr({type: 'button', 'aria-label': labels.log + ' #' + attempt.id}).addClass('button').text(labels.log);
							$button.on('click', function() { load(result.page, attempt.id); });
							$row.append($('<td>').append($button));
							$body.append($row);
						});
						$dialog.append($table.append($body));
					}
					var $previous = $('<button>').attr('type', 'button').addClass('button').text(labels.previous).prop('disabled', result.page <= 1);
					var $next = $('<button>').attr('type', 'button').addClass('button').text(labels.next).prop('disabled', result.page >= result.pages);
					$previous.on('click', function() { load(result.page - 1); });
					$next.on('click', function() { load(result.page + 1); });
					$dialog.append($('<p>').append($previous, ' ' + result.page + ' / ' + result.pages + ' ', $next));
					if (result.selected) {
						$dialog.append($('<h3>').text(labels.log + ' #' + result.selected));
						$dialog.append($('<dl>').addClass('rvy-scheduled-action-details').append(
							$('<dt>').text(labels.hook), $('<dd>').text(result.selected_details.hook),
							$('<dt>').text(labels.arguments), $('<dd>').text(result.selected_details.arguments)
						));
						var $logs = $('<div>').addClass('rvy-scheduled-action-log');
						if (!result.logs.length) $logs.append($('<p>').text(labels.noLog));
						result.logs.forEach(function(entry) {
							$logs.append($('<div>').addClass('rvy-scheduled-action-log-entry').append(
								$('<strong>').text(entry.date), $('<br>'), document.createTextNode(entry.message)
							));
						});
						$dialog.append($logs);
					}
				}).fail(function(xhr, status) {
					if (status !== 'abort') $dialog.empty().append($('<p>').attr('role', 'alert').text(labels.error));
				});
			}
			load(1);
		});
		$(document).on('keydown', '.rvy-publication-modal-open, .rvy-scheduled-history-open', function(event) {
			if (' ' === event.key) { event.preventDefault(); $(this).trigger('click'); }
		});
	});
	</script>
	<?php
}
