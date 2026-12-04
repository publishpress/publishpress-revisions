<?php
namespace PublishPress\Revisions;

\defined('ABSPATH') || exit;

/** Save Statuses block editor content before applying an authorized workflow transition. */
final class StatusesRestSubmission
{
    private static $requests = [];

    public static function register()
    {
        // Normalize before Statuses binds its REST parameters (priority 10).
        add_filter('rest_request_before_callbacks', [__CLASS__, 'prepare'], 5, 3);
        add_filter('rest_request_after_callbacks', [__CLASS__, 'complete'], 5, 3);
    }

    public static function prepare($response, $handler, $request)
    {
        if (is_wp_error($response) || !class_exists('PublishPress_Statuses\\Revisions')
            || !class_exists('PublishPress_Statuses')
            || !in_array($request->get_method(), ['POST', 'PUT', 'PATCH'], true)
            || 'publish' !== $request->get_param('status')
            || true !== rest_sanitize_boolean($request->get_param('pp_statuses_selecting_workflow'))) {
            return $response;
        }

        $callback = $handler['callback'] ?? null;
        if (!is_array($callback) || !($callback[0] instanceof \WP_REST_Posts_Controller)
            || 'update_item' !== $callback[1]) {
            return $response;
        }

        // Use URL captures and the registered controller, never a body-supplied ID.
        $url = $request->get_url_params();
        $id = absint($url['id'] ?? 0);
        $post = $id ? get_post($id) : null;
        $type = $post ? get_post_type_object($post->post_type) : null;
        if (!$post || !$type || $type->get_rest_controller() !== $callback[0]
            || (string) $request->get_param('id') !== (string) $id
            || !rvy_in_revision_workflow($post)
            || !in_array($post->post_status, array_merge(['draft', 'pending'], rvy_revision_statuses()), true)) {
            return $response;
        }

        $statuses = \PublishPress_Statuses::instance();
        $action = $request->get_param('pp_workflow_action');
        $selection = $request->get_param('pp_status_selection');
        if ($statuses->workflow_disabled || 'current' === $action
            || !in_array($action, [null, '', 'next', 'max', 'specified'], true)
            || (!empty($selection) && (!is_string($selection) || sanitize_key($selection) !== $selection))
            || ('specified' === $action && empty($selection))) {
            return $response;
        }

        if ($selection) {
            $target = $selection;
        } else {
            $sequence = ('next' === $action) || ($statuses->workflow_by_sequence
                && !\PublishPress_Statuses::canBypassStatusSequence($post->post_type));
            $target = \PublishPress_Statuses::defaultStatusProgression($id, [
                'return' => 'name', 'post_type' => $post->post_type,
                'default_by_sequence' => $sequence ? true : (('max' === $action) ? false : null),
            ]);
            $filtered = apply_filters('presspermit_selected_moderation_status', $target, $id);
            if (is_string($filtered) && $filtered !== $target
                && \PublishPress_Statuses::haveStatusPermission('set_status', $post->post_type, $filtered)) {
                $target = $filtered;
            }
        }

        if (!is_string($target) || $target === $post->post_mime_type || !rvy_is_revision_status($target)) {
            return $response;
        }
        // Scheduling and publication still go through the Revisions approval workflow.
        if (in_array($target, ['draft-revision', 'future-revision'], true)
            || ('pending-revision' === $target && 'draft-revision' !== $post->post_mime_type)) {
            return $response;
        }
        if (!self::canTransition($post, $target)) {
            return new \WP_Error('revisionary_cannot_set_status', __('You are not allowed to set this revision status.', 'revisionary'), ['status' => 403]);
        }

        self::$requests[spl_object_hash($request)] = [
            'id' => $id,
            'controller' => $callback[0],
            'source' => $post->post_mime_type,
            'storage_status' => $post->post_status,
            'target' => $target,
            'saved' => false,
        ];
        add_action('rest_after_insert_' . $type->name, [__CLASS__, 'saved'], PHP_INT_MAX, 3);
        // Core authorizes and saves the content normally. Statuses sees a retain
        // request, so it cannot advance the status during wp_insert_post_data.
        $request->set_param('status', $post->post_status);
        $request->set_param('pp_post_mime_type', $post->post_mime_type);
        $request->set_param('pp_status_selection', $post->post_mime_type);
        $request->set_param('pp_statuses_selecting_workflow', false);
        $request->set_param('pp_workflow_action', 'current');
        return $response;
    }

    public static function saved($post, $request, $creating)
    {
        $key = spl_object_hash($request);
        if (!$creating && isset(self::$requests[$key]) && (int) $post->ID === self::$requests[$key]['id']) {
            self::$requests[$key]['saved'] = true;
        }
    }

    public static function complete($response, $handler, $request)
    {
        $key = spl_object_hash($request);
        if (!isset(self::$requests[$key])) {
            return $response;
        }
        $context = self::$requests[$key];
        unset(self::$requests[$key]);
        // This hook runs after Core saved content, terms, metadata and additional
        // fields. A failed save must never submit the old revision content.
        if (is_wp_error($response) || !($response instanceof \WP_REST_Response)
            || $response->get_status() < 200 || $response->get_status() >= 300) {
            return $response;
        }
        if (!$context['saved']) {
            return new \WP_Error('revisionary_submission_not_saved', __('The revision save could not be verified. Please save it before changing its workflow status.', 'revisionary'), ['status' => 500]);
        }

        $id = $context['id'];
        clean_post_cache($id);
        $post = get_post($id);
        $target = $context['target'];
        if (!$post || !rvy_in_revision_workflow($post) || $context['source'] !== $post->post_mime_type
            || $context['storage_status'] !== $post->post_status || !self::canTransition($post, $target)) {
            return new \WP_Error('revisionary_cannot_set_status', __('The revision was saved, but its workflow status could not be changed.', 'revisionary'), ['status' => 403]);
        }

        $status = rvy_get_option('permissions_compat_mode') ? $target : 'pending';
        if ('pending-revision' === $target) {
            require_once dirname(REVISIONARY_FILE) . '/admin/revision-action_rvy.php';
            $updated = rvy_revision_submit($id);
        } else {
            global $wpdb;
            // Match Revisions' storage format and avoid overwriting a concurrent
            // workflow transition after the content save.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $updated = $wpdb->update(
                $wpdb->posts,
                ['post_status' => $status, 'post_mime_type' => $target],
                ['ID' => $id, 'post_status' => $post->post_status, 'post_mime_type' => $post->post_mime_type]
            );
        }

        clean_post_cache($id);
        $post = get_post($id);
        if (is_wp_error($updated)) {
            return $updated;
        }
        if (!$updated || !$post || $target !== $post->post_mime_type || $status !== $post->post_status) {
            return new \WP_Error('revisionary_status_change_failed', __('The revision was saved, but its workflow status could not be changed.', 'revisionary'), ['status' => 500]);
        }

        if ('pending-revision' !== $target && 'draft-revision' === $context['source']
            && defined('REVISIONARY_LIMIT_IGNORE_UNSUBMITTED') && ($parent_id = rvy_post_id($id))) {
            rvy_update_post_meta($parent_id, '_rvy_has_revisions', true);
        }

        // Return the stored workflow state to Gutenberg, including Statuses'
        // additional REST field.
        return $context['controller']->prepare_item_for_response($post, $request);
    }

    private static function canTransition($post, $target)
    {
        if (!current_user_can('edit_post', $post->ID)) {
            return false;
        }
        if ('pending-revision' === $target) {
            return is_content_administrator_rvy() || current_user_can('set_revision_pending-revision', $post->ID);
        }

        $status = get_post_status_object($target);
        $allowed = \PublishPress_Statuses::getPostStati(
            ['taxonomy' => 'pp_revision_status', 'post_type' => $post->post_type],
            'names'
        );
        return $status && !$status->public && !$status->private
            && in_array($target, (array) $allowed, true)
            && (is_content_administrator_rvy()
                || \PublishPress_Statuses::haveStatusPermission('set_status', $post->post_type, $target, ['internal_call' => true]));
    }
}
