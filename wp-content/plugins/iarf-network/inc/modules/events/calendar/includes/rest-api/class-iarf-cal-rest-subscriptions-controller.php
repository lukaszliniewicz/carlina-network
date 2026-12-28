<?php
/**
 * Calendar REST API Subscriptions Controller
 *
 * @package IARF_Calendar
 */

class IARF_Cal_REST_Subscriptions_Controller extends WP_REST_Controller {

    protected $namespace = 'iarf-cal/v1';

    public function __construct() {
        add_action('rest_api_init', array($this, 'register_routes'));
    }

    public function register_routes() {
        register_rest_route($this->namespace, '/subscriptions/me', array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'get_current_subscription'), 'permission_callback' => array($this, 'authenticated_permission_check'), 'iarf_mcp' => array('summary' => 'Read the current member Calendar criteria and delivery state.', 'side_effects' => 'none')),
        ));
        register_rest_route($this->namespace, '/subscriptions', array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array($this, 'get_subscriptions'), 'permission_callback' => array($this, 'admin_permission_check'), 'iarf_mcp' => array('summary' => 'List calendar category and organiser subscribers. Administrator only.', 'side_effects' => 'none')),
            array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'create_subscription'), 'permission_callback' => array($this, 'authenticated_permission_check'), 'iarf_mcp' => array('summary' => 'Create or replace the current member calendar subscription preferences.', 'semantics' => 'replace', 'replacement_fields' => array('categories', 'organisers'), 'side_effects' => 'Stores the authenticated member email and timezone preferences used for event announcements.')),
        ));
        register_rest_route($this->namespace, '/subscriptions/reconciliation', array(
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array($this, 'get_reconciliation'),
                'permission_callback' => array($this, 'admin_permission_check'),
                'args' => array(
                    'email' => array('required' => true, 'type' => 'string', 'format' => 'email', 'maxLength' => 254),
                ),
                'iarf_mcp' => array('summary' => 'Reconcile one Calendar row with central email delivery state. Administrator only; submit the lookup address in the JSON body.', 'side_effects' => 'none'),
            ),
        ));
        register_rest_route($this->namespace, '/reminders', array(
            array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'create_reminder_subscription'), 'permission_callback' => array($this, 'authenticated_permission_check'), 'iarf_mcp' => array('summary' => 'Create or replace the current member recurring calendar reminder preferences.', 'semantics' => 'replace', 'replacement_fields' => array('categories', 'organisers', 'remind_before'), 'side_effects' => 'Stores authenticated member reminder preferences.')),
        ));
        register_rest_route($this->namespace, '/events/(?P<id>[\d]+)/notifications', array(
            array('methods' => WP_REST_Server::CREATABLE, 'callback' => array($this, 'create_notification'), 'permission_callback' => array($this, 'authenticated_permission_check'), 'iarf_mcp' => array('summary' => 'Schedule one reminder for the current member for a specific approved event.', 'semantics' => 'create', 'side_effects' => 'Queues a future notification for the selected event occurrence.')),
        ));

        // Admin routes for subscribers
        register_rest_route($this->namespace, '/subscriptions/(?P<id>[\d]+)', array(
            array('methods' => WP_REST_Server::DELETABLE, 'callback' => array($this, 'delete_subscription'), 'permission_callback' => array($this, 'admin_permission_check'), 'iarf_mcp' => array('summary' => 'Delete one calendar subscription after reading the subscriber list.', 'side_effects' => 'Stops future category/organiser announcement emails for that subscription.')),
        ));
    }

    public function admin_permission_check() {
        return current_user_can('manage_options');
    }

    public function authenticated_permission_check() {
        if ( is_user_logged_in() ) return true;
        return new WP_Error(
            'rest_not_logged_in',
            'You must be signed in to manage calendar notifications.',
            array('status' => function_exists('rest_authorization_required_code') ? rest_authorization_required_code() : 401)
        );
    }

    public function get_subscriptions($request) {
        $subscribers = IARF_Cal_Database::get_all_subscribers();
        return new WP_REST_Response($subscribers, 200);
    }

    /**
     * Return only the authenticated member's Calendar projection.  The
     * projection intentionally omits recipient email and unsubscribe token.
     */
    public function get_current_subscription($request) {
        $user = wp_get_current_user();
        $email = sanitize_email($user->user_email ?? '');
        if (empty($email) || !is_email($email)) {
            return new WP_Error('rest_invalid_identity', 'Your account email is not available.', array('status' => 503));
        }

        return new WP_REST_Response(IARF_Cal_Database::get_subscription_projection_by_email($email, (int) $user->ID), 200);
    }

    /**
     * Admin-only read-only diagnostic for Calendar/central-policy drift.
     * The requested email is used for lookup but is never echoed, and neither
     * Calendar capability tokens nor provider event identifiers are returned.
     */
    public function get_reconciliation($request) {
        $params = method_exists($request, 'get_json_params') ? $request->get_json_params() : array();
        $params = is_array($params) ? $params : array();
        $email = sanitize_email($params['email'] ?? '');
        if (empty($email) || !is_email($email)) {
            return new WP_Error('rest_invalid_param', 'A valid email address is required for reconciliation.', array('status' => 400));
        }

        $matched_user_id = $this->unambiguous_user_id($email);
        $projection = IARF_Cal_Database::get_subscription_projection_by_email($email, (int) $matched_user_id);
        $delivery = array(
            'available' => false,
            'suppressed' => false,
            'effective_enabled' => false,
            'reason' => 'suppression_repository_unavailable',
            'scope' => '',
        );
        if (class_exists('IARF_Email_Suppression_Repository')) {
            $repository = new IARF_Email_Suppression_Repository();
            $check = $repository->check($email, 'calendar_subscription', (int) $matched_user_id);
            $delivery = array(
                'available' => !empty($check['available']),
                'suppressed' => !empty($check['suppressed']),
                'effective_enabled' => !empty($check['available']) && empty($check['suppressed']),
                'reason' => sanitize_key((string) ($check['reason'] ?? '')),
                'scope' => IARF_Email_Suppression_Repository::valid_scope($check['scope'] ?? ''),
            );
        }

        return new WP_REST_Response(array(
            'calendar' => $projection,
            'matched_user_id' => $matched_user_id,
            'central_delivery' => $delivery,
        ), 200);
    }

    private function unambiguous_user_id($email) {
        if (!function_exists('get_users')) {
            return null;
        }
        $users = get_users(array(
            'fields' => array('ID', 'user_email'),
            'search' => $email,
            'search_columns' => array('user_email'),
            'number' => 2,
        ));
        $matches = array();
        foreach ((array) $users as $user) {
            if (strcasecmp((string) ($user->user_email ?? ''), (string) $email) === 0) {
                $matches[] = (int) ($user->ID ?? 0);
            }
        }
        return 1 === count($matches) && $matches[0] > 0 ? $matches[0] : null;
    }

    public function create_subscription($request) {
        $params = $request->get_params();
        $user = wp_get_current_user();
        $email = $user->user_email;

        if (empty($email) || !is_email($email)) return new WP_Error('rest_invalid_param', 'Please provide a valid email address.', array('status' => 400));
        if (empty($params['categories']) && empty($params['organisers'])) return new WP_Error('rest_invalid_param', 'Please select at least one category or organiser.', array('status' => 400));

        if (!$this->lift_calendar_unsubscribe((int) $user->ID)) {
            return new WP_Error('rest_db_error', 'There was an error subscribing. Please try again.', array('status' => 500));
        }
        $result = IARF_Cal_Database::add_or_update_subscription($email, $params['categories'], $params['organisers'], $params['timezone'], (int) $user->ID);

        if ($result !== false) return new WP_REST_Response(array('message' => 'You have been successfully subscribed!'), 200);
        return new WP_Error('rest_db_error', 'There was an error subscribing. Please try again.', array('status' => 500));
    }

    /**
     * Choosing calendar mail again lifts the member's earlier one-click unsubscribe from it. When the lift is not
     * stored, the choice is not saved either, and the member is told so.
     */
    private function lift_calendar_unsubscribe($user_id) {
        if (!class_exists('IARF_Email_Member_Subscription_Service')) return true;
        return (new IARF_Email_Member_Subscription_Service())->lift_stream_unsubscribe($user_id, 'calendar_subscription');
    }

    public function create_reminder_subscription($request) {
        $params = $request->get_params();
        $user = wp_get_current_user();
        $email = $user->user_email;

        if (empty($email) || !is_email($email)) return new WP_Error('rest_invalid_param', 'Please provide a valid email address.', array('status' => 400));
        if (empty($params['categories']) && empty($params['organisers'])) return new WP_Error('rest_invalid_param', 'Please select at least one category or organiser.', array('status' => 400));

        $timezone = sanitize_text_field($params['timezone'] ?? ($params['user_timezone'] ?? 'UTC'));
        if ($user && get_user_meta($user->ID, 'timezone_string', true)) {
            $timezone = sanitize_text_field(get_user_meta($user->ID, 'timezone_string', true));
        }
        $data = array(
            'categories' => $params['categories'],
            'organisers' => $params['organisers'],
            'remind_before' => $params['remind_before'],
            'timezone' => $timezone,
        );
        if (!$this->lift_calendar_unsubscribe((int) $user->ID)) {
            return new WP_Error('rest_db_error', 'There was an error saving your reminder preferences.', array('status' => 500));
        }
        $result = IARF_Cal_Database::add_or_update_reminder_subscription($email, $user->ID, $data);

        if ($result !== false) return new WP_REST_Response(array('message' => 'Reminder preferences saved successfully!'), 200);
        return new WP_Error('rest_db_error', 'There was an error saving your reminder preferences.', array('status' => 500));
    }

    public function create_notification($request) {
        $user = wp_get_current_user();
        $email = $user->user_email;

        if (empty($email) || !is_email($email)) return new WP_Error('rest_invalid_param', 'Please provide a valid email address.', array('status' => 400));

        $event = IARF_Cal_Database::get_viewable_event((int) $request['id']);
        if (!$event || $event->status !== 'approved') return new WP_Error('rest_not_found', 'This event is not available for notifications.', array('status' => 404));

        $event_for_reminder = ($event->event_type === 'parent') ? IARF_Cal_Helpers::get_best_session_for_timezone($event, $request['user_timezone']) : $event;

        if (empty($event_for_reminder->start_date)) {
            return new WP_Error('rest_notification_no_date', 'Notifications require an event date.', array('status' => 400));
        }

        try {
            $event_start_date = new DateTime($event_for_reminder->start_date, new DateTimeZone('UTC'));
            $notify_at = IARF_Cal_Database::reminder_notify_at($event_start_date->format('Y-m-d H:i:s'), (int) $request['remind_before']);

            if (strtotime($notify_at . ' UTC') < time()) return new WP_Error('rest_notification_in_past', 'It is too late to set a notification for this event.', array('status' => 400));

            $result = IARF_Cal_Database::add_notification(
                $event_for_reminder->id,
                $email,
                $user->ID,
                $notify_at,
                'individual',
                (int) $request['remind_before']
            );

            if ($result !== false) return new WP_REST_Response(array('message' => 'Notification set successfully!'), 201);
            return new WP_Error('rest_db_error', 'Could not set notification. Please try again.', array('status' => 500));
        } catch (Exception $e) {
            return new WP_Error('rest_date_error', 'There was an error processing the notification time.', array('status' => 500));
        }
    }

    public function delete_subscription($request) {
        $id = (int) $request['id'];
        if (IARF_Cal_Database::delete_subscriber($id)) {
            return new WP_REST_Response(array('deleted' => true, 'id' => $id), 200);
        }
        return new WP_Error('rest_db_error', __('Failed to delete subscriber.', 'iarf-network'), array('status' => 500));
    }
}
