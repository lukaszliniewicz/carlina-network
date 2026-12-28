<?php
/**
 * Plugin Name: IARF Calendar
 * Description: Event calendar for the Network
 * Version: 1.3.30
 * Author: Lukasz Liniewicz
 * Author URI: https://github.com/lukaszliniewicz
 * Text Domain: iarf-network
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Global to hold the current event object for single event views.
global $iarf_cal_current_event;
$iarf_cal_current_event = null;

// Define plugin constants. Guards allow this runtime to be loaded by the
// Network module while retaining standalone-plugin compatibility.
if (!defined('IARF_CAL_VERSION')) {
    define('IARF_CAL_VERSION', '1.3.35');
}
if (!defined('IARF_CAL_PLUGIN_DIR')) {
    define('IARF_CAL_PLUGIN_DIR', plugin_dir_path(__FILE__));
}
if (!defined('IARF_CAL_PLUGIN_URL')) {
    define('IARF_CAL_PLUGIN_URL', plugin_dir_url(__FILE__));
}

// Include required files
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-database.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-worship-relation.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-worship-catalogue.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-worship-query.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-worship-recurrence.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-worship-series.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-worship-embed.php';
require_once dirname( __DIR__, 3 ) . '/lms/services/class-publication-notification-policy.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-display.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-helpers.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-seo.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-equivalents.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-protected-media.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-admin.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/roster-share-redirect.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-rest-controller.php';
require_once IARF_CAL_PLUGIN_DIR . 'includes/rest-api/class-iarf-cal-rest-widgets-controller.php'; // New controller

IARF_Cal_Protected_Media::register_hooks();
IARF_Cal_Worship_Series_Storage::register_hooks();

// Calendar remains independently activatable; register its search adapter only
// after the Network provider contract is available.
add_action( 'plugins_loaded', static function() {
    if ( ! interface_exists( 'IARF_Search_Provider' ) ) return;
    require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-network-search-provider.php';
    add_filter( 'iarf_network_search_providers', static function( $providers ) {
        $providers[] = new IARF_Cal_Network_Search_Provider();
        return $providers;
    } );
}, 30 );

// BuddyPress Integration
function iarf_cal_load_buddypress_integration() {
    require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-buddypress.php';
}
add_action('bp_include', 'iarf_cal_load_buddypress_integration');

// Add rewrite rules function
function iarf_cal_add_rewrite_rules() {
    $base = trim(get_option('iarf_cal_event_url_base', 'event'), '/');
    if ($base === '') {
        $base = 'event';
    }

    $default_page_id = get_option('iarf_cal_default_page', 0);
    if ($default_page_id) {
        $page_path = trim(get_page_uri($default_page_id), '/');
        if ($page_path) {
            add_rewrite_rule(
                '^' . preg_quote($page_path, '#') . '/' . preg_quote($base, '#') . '/([^/]+)/?$',
                'index.php?page_id=' . (int) $default_page_id . '&iarf_cal_event=$matches[1]',
                'top'
            );
            // Language-prefixed event pages exist only alongside the shared
            // equivalents protocol; a standalone install keeps the bare route.
            if (function_exists('iarf_network_equivalents_helper_ready') && iarf_network_equivalents_helper_ready() && function_exists('iarf_cal_prefixed_event_rule')) {
                add_rewrite_rule(
                    iarf_cal_prefixed_event_rule($page_path, $base),
                    'index.php?page_id=' . (int) $default_page_id . '&iarf_cal_event=$matches[2]',
                    'top'
                );
            }
        }
    } else {
        add_rewrite_rule(
            '^' . preg_quote($base, '#') . '/([^/]+)/?$',
            'index.php?post_type=iarf_event&name=$matches[1]&iarf_cal_event=$matches[1]',
            'top'
        );
    }

    // Add rule for roster sharing: /roster/share/<token>
    add_rewrite_rule(
        '^roster/share/([^/]+)/?$',
        'index.php?iarf_cal_roster_token=$matches[1]',
        'top'
    );
}

// Add query vars
add_filter('query_vars', 'iarf_cal_query_vars');
function iarf_cal_query_vars($vars) {
    $vars[] = 'iarf_cal_action';
    $vars[] = 'iarf_cal_ics_export';
    $vars[] = 'iarf_cal_subscribe';
    $vars[] = 'iarf_cal_roster_token';
    $vars[] = 'iarf_cal_event';
    return $vars;
}

add_action('init', 'iarf_cal_maybe_flush_rewrite_rules', 20);
function iarf_cal_maybe_flush_rewrite_rules() {
    // The page path is part of every event rule, and WordPress does not flush
    // when a page is renamed.
    $page_id = (int) get_option('iarf_cal_default_page', 0);
    $page_path = $page_id ? trim((string) get_page_uri($page_id), '/') : '';
    $signature = md5(
        get_option('iarf_cal_event_url_base', 'event') . '|' .
        $page_id . '|' . $page_path . '|event-query-var-v1|prefixed-v1'
    );

    if (get_option('iarf_cal_rewrite_signature') !== $signature) {
        flush_rewrite_rules(false);
        update_option('iarf_cal_rewrite_signature', $signature, false);
    }
}

function iarf_cal_get_requested_event_slug() {
    $event_slug = get_query_var('iarf_cal_event');
    if ($event_slug) {
        return sanitize_text_field(wp_unslash($event_slug));
    }

    if (is_singular('iarf_event')) {
        global $post;
        if ($post) {
            return sanitize_text_field($post->post_name);
        }
    }

    return '';
}

/**
 * Redirect obsolete encoded-dash event slugs recorded by the 1.3.13 migration.
 *
 * This runs before event rendering so even a legacy request that WordPress
 * initially classified as a 404 receives a permanent canonical redirect.
 */
function iarf_cal_redirect_legacy_event_slug() {
    // Prefixed URLs never had a legacy slug, and a prefixed 404 stays a 404,
    // including an encoded prefix that only the decoded path matched.
    if (function_exists('iarf_cal_prefixed_event_request') && null !== iarf_cal_prefixed_event_request()) {
        return;
    }
    if (function_exists('iarf_cal_is_prefixed_event_not_found') && iarf_cal_is_prefixed_event_not_found()) {
        return;
    }
    $aliases = get_option('iarf_cal_legacy_slug_redirects', array());
    if (!is_array($aliases) || empty($aliases)) {
        return;
    }

    $candidates = array();
    $requested = iarf_cal_get_requested_event_slug();
    if ($requested !== '') {
        $candidates[] = (string) $requested;
        $candidates[] = sanitize_title(rawurldecode((string) $requested));
    }

    if (!empty($_SERVER['REQUEST_URI'])) {
        $path = (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH);
        $segment = basename(trim($path, '/'));
        if ($segment !== '') {
            $candidates[] = $segment;
            $candidates[] = sanitize_title(rawurldecode($segment));
        }
    }

    foreach (array_unique(array_filter($candidates)) as $candidate) {
        if (empty($aliases[$candidate])) {
            continue;
        }
        $target_slug = sanitize_title((string) $aliases[$candidate]);
        if ($target_slug === '') {
            continue;
        }
        $target = IARF_Cal_Helpers::get_event_url((object) array('slug' => $target_slug));
        wp_safe_redirect($target, 301, 'iarf-network calendar');
        exit;
    }
}
add_action('template_redirect', 'iarf_cal_redirect_legacy_event_slug', 0);

// Shadow event posts are listed, and embedded, only for a viewer who may open the event's own page.
add_filter('the_posts', array('IARF_Cal_Database', 'hide_unviewable_shadow_posts'));
add_filter('oembed_request_post_id', array('IARF_Cal_Database', 'hide_unviewable_shadow_post_oembed'), 10, 1);
add_filter('redirect_canonical', array('IARF_Cal_Database', 'keep_unviewable_event_address'));

add_action('init', 'iarf_cal_register_cpt');
function iarf_cal_register_cpt() {
    $base = trim(get_option('iarf_cal_event_url_base', 'event'), '/');
    if ($base === '') {
        $base = 'event';
    }
    $default_page_id = get_option('iarf_cal_default_page', 0);
    $rewrite_slug = $base;

    if ($default_page_id) {
        $page_path = get_page_uri($default_page_id);
        if ($page_path) {
            $rewrite_slug = $page_path . '/' . $base;
        }
    }

    register_post_type('iarf_event', array(
        'labels'              => array('name' => 'Calendar Events', 'singular_name' => 'Event'),
        'public'              => true,
        'show_ui'             => false, // Hide from WP Admin sidebar to prevent confusion
        'publicly_queryable'  => true,
        'exclude_from_search' => true,  // Use custom search in the UI
        'rewrite'             => array('slug' => $rewrite_slug, 'with_front' => false),
        'supports'            => array('title', 'editor', 'excerpt', 'thumbnail'),
        'has_archive'         => false,
    ));
}


function iarf_cal_unsubscribe_response_headers() {
    if (function_exists('nocache_headers')) {
        nocache_headers();
    }
    if (!headers_sent()) {
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
    }
}

function iarf_cal_unsubscribe_escape($value, $attribute = false) {
    if ($attribute && function_exists('esc_attr')) {
        return esc_attr($value);
    }
    if (!$attribute && function_exists('esc_html')) {
        return esc_html($value);
    }
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function iarf_cal_unsubscribe_page($title, $message, $token = '', $action = '', $status = 200) {
    iarf_cal_unsubscribe_response_headers();

    $home = function_exists('home_url') ? home_url('/') : '/';
    $home = function_exists('esc_url') ? esc_url($home) : iarf_cal_unsubscribe_escape($home, true);
    $form = '';
    if ('' !== $token && '' !== $action) {
        $form = '<form method="post" action="' . $home . '">'
            . '<input type="hidden" name="iarf_cal_action" value="' . iarf_cal_unsubscribe_escape($action, true) . '">'
            . '<input type="hidden" name="token" value="' . iarf_cal_unsubscribe_escape($token, true) . '">'
            . '<button type="submit">' . esc_html__('Confirm unsubscribe', 'iarf-network') . '</button></form>';
    }

    wp_die(
        '<meta name="referrer" content="no-referrer">'
        . '<h2>' . iarf_cal_unsubscribe_escape($title) . '</h2>'
        . '<p>' . iarf_cal_unsubscribe_escape($message) . '</p>'
        . $form
        . '<p><a href="' . $home . '">' . esc_html__('Return to the homepage', 'iarf-network') . '</a></p>',
        iarf_cal_unsubscribe_escape($title),
        array('response' => (int) $status)
    );
    exit;
}

function iarf_cal_unsubscribe_request_value($source, $key) {
    if (!isset($source[$key]) || is_array($source[$key])) {
        return '';
    }
    $value = function_exists('wp_unslash') ? wp_unslash($source[$key]) : $source[$key];
    return sanitize_text_field($value);
}

function iarf_cal_handle_unsubscribe_reminders_action() {
    iarf_cal_handle_calendar_unsubscribe_action('unsubscribe_reminders');
}

// Handle unsubscribe links
function iarf_cal_handle_unsubscribe_action() {
    iarf_cal_handle_calendar_unsubscribe_action('unsubscribe');
}

/**
 * Calendar unsubscribe links are confirmation-only on GET.  The opaque token
 * is the capability; a mutation is performed only after an explicit POST.
 * Historical email query parameters are ignored so old links remain useful
 * without retaining the unsafe GET mutation behavior.
 */
function iarf_cal_handle_calendar_unsubscribe_action($expected_action) {
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $source = ('POST' === $method) ? $_POST : $_GET;
    $action = iarf_cal_unsubscribe_request_value($source, 'iarf_cal_action');
    // A one-click client may POST to the token-bearing URL while providing
    // only the method marker in the body. Query values remain capability
    // inputs here; legacy email values are intentionally ignored on POST.
    if ('POST' === $method && '' === $action) {
        $action = iarf_cal_unsubscribe_request_value($_GET, 'iarf_cal_action');
    }
    if ($expected_action !== $action) {
        return;
    }

    $token = iarf_cal_unsubscribe_request_value($source, 'token');
    if ('POST' === $method && '' === $token) {
        $token = iarf_cal_unsubscribe_request_value($_GET, 'token');
    }
    if ('POST' === $method) {
        $unsubscribed = 'unsubscribe_reminders' === $expected_action
            ? IARF_Cal_Database::unsubscribe_reminder_user_by_token($token)
            : IARF_Cal_Database::unsubscribe_user_by_token($token);
        iarf_cal_unsubscribe_page(
            $unsubscribed ? __('Unsubscribed Successfully', 'iarf-network') : __('Unsubscribe Failed', 'iarf-network'),
            $unsubscribed
                ? ('unsubscribe_reminders' === $expected_action
                    ? __('You have been successfully unsubscribed from automatic event reminders.', 'iarf-network')
                    : __('You have been successfully unsubscribed from new event notifications.', 'iarf-network'))
                : __('The unsubscribe link is invalid or has expired. Please try again if you wish to manage your preferences.', 'iarf-network'),
            '',
            '',
            $unsubscribed ? 200 : 400
        );
    }

    if ('' !== $token && IARF_Cal_Database::is_valid_unsubscribe_token($token)) {
        iarf_cal_unsubscribe_page(
            __('Confirm unsubscribe', 'iarf-network'),
            __('Confirm that you want to stop receiving these Calendar emails.', 'iarf-network'),
            $token,
            $expected_action
        );
    }

    iarf_cal_unsubscribe_page(__('Invalid Link', 'iarf-network'), __('The unsubscribe link is missing required information.', 'iarf-network'), '', '', 400);
}

// Handle .ics file export requests
function iarf_cal_handle_ics_export() {
    // Use $_GET which is more reliable than get_query_var() on the 'init' hook.
    if (isset($_GET['iarf_cal_ics_export']) && !empty($_GET['iarf_cal_ics_export'])) {
        $event_slug = sanitize_text_field(wp_unslash($_GET['iarf_cal_ics_export']));
        $event = IARF_Cal_Database::get_event_by_slug($event_slug);

        if ($event) {
            // This function handles sending headers and content, then calls exit().
            IARF_Cal_Helpers::generate_ics_file($event);
        } else {
            // Event not found, send a 404 header.
            status_header(404);
        }
        // Exit is crucial to prevent WordPress from rendering the rest of the page.
        // It will be reached for the 404 case. generate_ics_file() has its own exit.
        exit;
    }
}

// Add custom cron interval
add_filter('cron_schedules', 'iarf_cal_add_cron_intervals');
function iarf_cal_add_cron_intervals($schedules) {
    $schedules['fifteen_minutes'] = array(
        'interval' => 900, // 15 * 60 seconds
        'display'  => esc_html__('Every Fifteen Minutes', 'iarf-network'),
    );
    return $schedules;
}

// Hook for the cron job to send notifications
add_action('iarf_cal_send_notifications_cron', 'iarf_cal_process_notifications');
add_action('iarf_cal_send_notifications_batch', 'iarf_cal_process_notifications');
add_action('iarf_cal_refresh_reminder_window', 'iarf_cal_refresh_reminder_window_job');
add_action('init', 'iarf_cal_schedule_reminder_window_refresh', 30);
add_action('init', 'iarf_cal_schedule_unsubscribe_token_cleanup', 30);
add_action('iarf_cal_cleanup_unsubscribe_tokens', array('IARF_Cal_Database', 'cleanup_unsubscribe_tokens'));

if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
    WP_CLI::add_command('iarf-cal link-subscriptions', array('IARF_Cal_Database', 'cli_link_legacy_subscriptions'));
    WP_CLI::add_command('iarf-cal roster repair-items', array('IARF_Cal_Database', 'cli_repair_roster_items'));
    require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-leftovers-command.php';
    WP_CLI::add_command('iarf-cal leftovers', 'IARF_Cal_Leftovers_Command');
    require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-custom-card-command.php';
    require_once IARF_CAL_PLUGIN_DIR . 'includes/class-iarf-cal-course-settings-command.php';
    WP_CLI::add_command('iarf-cal course-settings', 'IARF_Cal_Course_Settings_Command');
    WP_CLI::add_command('iarf-cal custom-card', 'IARF_Cal_Custom_Card_Command');
}

/** Queue the reminders the coming days need, once a day and whenever a group rule is saved. */
function iarf_cal_refresh_reminder_window_job() {
    if (!class_exists('IARF_Cal_Database')) {
        return;
    }
    $result = IARF_Cal_Database::refresh_reminder_window();
    if (false === $result) {
        error_log('Calendar: the reminder window could not be refreshed.');
    }
}

function iarf_cal_schedule_reminder_window_refresh() {
    if (!wp_next_scheduled('iarf_cal_refresh_reminder_window')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'iarf_cal_refresh_reminder_window');
    }
}

function iarf_cal_schedule_unsubscribe_token_cleanup() {
    if (!wp_next_scheduled('iarf_cal_cleanup_unsubscribe_tokens')) {
        wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'iarf_cal_cleanup_unsubscribe_tokens');
    }
}

/**
 * Send the queued reminders that are due, oldest first. A run stops when its time budget is spent and
 * schedules an immediate follow-up while rows remain. Each row is claimed before it is sent, so two runs
 * cannot send the same reminder.
 */
function iarf_cal_process_notifications() {
    if (get_option('iarf_cal_notifications_disabled', 0)) {
        return;
    }
    // A run that stopped after claiming rows left them in sending; release those claims before reading the due rows.
    if (class_exists('IARF_Cal_Database')) {
        IARF_Cal_Database::release_stale_claims();
    }
    $limit = 100;
    /**
     * Filters how many seconds one reminder run may spend sending before it stops and schedules a follow-up.
     * Return a number of seconds; the default is 20.
     */
    $budget = (float) apply_filters('iarf_cal_reminder_send_budget_seconds', 20);
    $started = microtime(true);
    $late = 0;
    $out_of_time = false;
    $notifications = IARF_Cal_Database::get_pending_notifications();

    foreach ($notifications as $notification) {
        if (microtime(true) - $started >= $budget) {
            $out_of_time = true;
            break;
        }
        // The row carries the tries column only when the queue has it, so a site without it claims as it always did.
        $counts_tries = property_exists($notification, 'attempts');
        if (!IARF_Cal_Database::claim_notification((int) $notification->id, $counts_tries)) {
            continue;
        }
        if ( function_exists( 'iarf_reminder_is_suppressed_by_recovery' )
            && iarf_reminder_is_suppressed_by_recovery( $notification->notify_at ) ) {
            IARF_Cal_Database::set_notification_status($notification->id, 'cancelled');
            continue;
        }
        $event = IARF_Cal_Database::get_event($notification->event_id);
        if ($event) {
            if ( !empty($event->start_date) && strtotime($event->start_date . ' UTC') <= time() ) {
                IARF_Cal_Database::set_notification_status($notification->id, 'cancelled');
                ++$late;
                continue;
            }
            if ( 'suppress' === IARF_LMS_Publication_Notification_Policy::for_event( $event )['reminders'] ) {
                IARF_Cal_Database::set_notification_status($notification->id, 'cancelled');
                continue;
            }
            // A rule that was changed or stopped since the reminder was queued no longer sends it.
            if (!IARF_Cal_Database::reminder_still_wanted($notification, $event)) {
                IARF_Cal_Database::set_notification_status($notification->id, 'cancelled');
                continue;
            }
            // Checked at send time: the person may have left the group, lost the right to
            // see a restricted event, or closed their account since the reminder was queued.
            $recipient = IARF_Cal_Database::calendar_mail_recipient($notification->user_id ?? 0, $notification->email ?? '');
            if (null === $recipient || !IARF_Cal_Database::user_can_view_event($event, $recipient['user_id'])) {
                IARF_Cal_Database::set_notification_status($notification->id, 'cancelled');
                continue;
            }
            // A person who said they cannot come is not reminded of this start. Their reminder waits, as one whose time has passed
            // does, and follows the event to another start, for which the "no" does not count. A guest has no answer to give.
            if (!empty($recipient['user_id']) && class_exists('IARF_Attendance_Replies') && IARF_Attendance_Replies::declined_event($event, (int) $recipient['user_id'])) {
                IARF_Cal_Database::set_notification_status($notification->id, 'reschedule_expired');
                continue;
            }
            $send_callback = static function() use ($notification, $event) {
                return IARF_Cal_Helpers::send_event_reminder_notification($notification, $event);
            };
            if (
                !empty($notification->user_id)
                && function_exists('iarf_notification_deliver_once')
                && function_exists('iarf_calendar_timed_delivery_identity')
            ) {
                $lead_minutes = !empty($notification->remind_before)
                    ? (int) $notification->remind_before
                    : max(1, (int) round(
                        (strtotime($event->start_date . ' UTC') - strtotime($notification->notify_at . ' UTC')) / 60
                    ));
                $identity = iarf_calendar_timed_delivery_identity(
                    'event',
                    (int) $event->id,
                    (string) $event->start_date,
                    $lead_minutes
                );
                $sent = iarf_notification_deliver_once(
                    $identity['source_type'],
                    $identity['source_id'],
                    (int) $notification->user_id,
                    'email',
                    $send_callback
                );
            } else {
                // Anonymous reminder subscriptions cannot safely share the
                // user-indexed Network delivery ledger.
                $sent = $send_callback();
            }
            if ($sent) {
                IARF_Cal_Database::set_notification_status($notification->id, 'sent');
            } else {
                // The claim above counted this try when the queue has the column. A failed reminder waits for its next try
                // while the event is ahead. Without the column there is no count to limit retries, so it is marked failed.
                $tries = $counts_tries ? (int) $notification->attempts + 1 : 0;
                $wait = IARF_Cal_Database::reminder_retry_wait_minutes($tries);
                $retry_at = null === $wait ? '' : gmdate('Y-m-d H:i:s', time() + $wait * MINUTE_IN_SECONDS);
                if ('' !== $retry_at && strtotime($retry_at . ' UTC') < strtotime($event->start_date . ' UTC')) {
                    IARF_Cal_Database::queue_notification_retry($notification->id, $retry_at);
                } else {
                    IARF_Cal_Database::set_notification_status($notification->id, 'failed');
                    error_log($counts_tries
                        ? sprintf('Calendar: reminder %d could not be sent after %d attempt(s) and was given up.', (int) $notification->id, $tries)
                        : sprintf('Calendar: reminder %d could not be sent and was marked failed; the reminder queue has no attempts column, so it is not retried.', (int) $notification->id));
                }
            }
        } else {
            // Event was deleted, so we can cancel this notification.
            IARF_Cal_Database::set_notification_status($notification->id, 'cancelled');
        }
    }

    if ($late > 0) {
        error_log(sprintf('Calendar: %d reminder(s) came too late and were cancelled because their event had started.', $late));
    }
    // The follow-up is queued without a second copy pending, so a busy run does not pile up sweeps.
    if ($out_of_time || count($notifications) >= $limit) {
        if (function_exists('iarf_notification_schedule_action')) {
            iarf_notification_schedule_action('iarf_cal_send_notifications_batch', array(), 0, 'iarf-calendar');
        } elseif (!wp_next_scheduled('iarf_cal_send_notifications_batch')) {
            wp_schedule_single_event(time(), 'iarf_cal_send_notifications_batch');
        }
    }
}

// Hook for the cron job to send delayed new event notifications
add_action('iarf_cal_send_delayed_new_event_notification', 'iarf_cal_process_delayed_new_event_notification', 10, 1);
function iarf_cal_process_delayed_new_event_notification($event_id) {
    if (get_option('iarf_cal_notifications_disabled', 0)) {
        return;
    }

    $event = IARF_Cal_Database::get_event($event_id);

    // Check if event still exists and is approved before sending. It might have been deleted or rejected in the 15-min window.
    if ($event && $event->status === 'approved') {
        IARF_Cal_Helpers::start_event_announcements($event);

        // REMOVED: iarf_cal_post_event_activity($event);
        // Activity is now posted immediately via REST Controller
    }
}

// Announcements go out in pages: each batch sends the next page and queues the one after it.
add_action('iarf_cal_announce_batch', 'iarf_cal_process_announcement_batch', 10, 2);
function iarf_cal_process_announcement_batch($event_id, $kind) {
    if (class_exists('IARF_Cal_Helpers')) {
        IARF_Cal_Helpers::run_announcement_batch((int) $event_id, (string) $kind);
    }
}

// A page whose scheduled run was lost is queued again by the 15-minute cron.
add_action('iarf_cal_send_notifications_cron', 'iarf_cal_resume_stalled_announcements');
function iarf_cal_resume_stalled_announcements() {
    if (class_exists('IARF_Cal_Helpers')) {
        IARF_Cal_Helpers::resume_stalled_announcements();
    }
}

// Initialize plugin
add_action('init', 'iarf_cal_init');
function iarf_cal_init() {
    // Handle unsubscribe and cancel actions
    iarf_cal_handle_unsubscribe_action();
    iarf_cal_handle_unsubscribe_reminders_action();

    // Handle ICS export
    iarf_cal_handle_ics_export();

    // Initialize REST API controllers
    new IARF_Cal_REST_Controller();

    // Add rewrite rules
    iarf_cal_add_rewrite_rules();
}

// Initialize admin interface
if (is_admin()) {
    new IARF_Cal_Admin();
}

// The old share link opens the app's guest page. Only the edit link's query (edit_item and token)
// comes along; the app decides whether the link is still valid.
add_action('template_redirect', 'iarf_cal_handle_shared_roster');
function iarf_cal_handle_shared_roster() {
    $token = get_query_var('iarf_cal_roster_token');
    if (!$token) {
        return;
    }
    $query = array();
    foreach (array('edit_item', 'token') as $key) {
        if (isset($_GET[$key])) {
            $query[$key] = sanitize_text_field(wp_unslash($_GET[$key]));
        }
    }
    wp_safe_redirect(home_url(iarf_cal_roster_share_path($token, $query)), 302);
    exit;
}

// Handle individual event display
add_action('template_redirect', 'iarf_cal_handle_event_display');
function iarf_cal_handle_event_display() {
    global $iarf_cal_current_event, $wp_query;
    $event_slug = iarf_cal_get_requested_event_slug();
    if (!$event_slug) {
        return;
    }

    // The lookup applies the visibility rule. A person who may not see the event gets the same answer as for
    // an unknown address, so a refusal cannot show that the event exists.
    $event = IARF_Cal_Database::get_event_by_slug_with_category($event_slug);
    if (!$event) {
        if (!is_user_logged_in()) {
            iarf_cal_event_guest_not_found();
        }
        if ($wp_query instanceof WP_Query) {
            $wp_query->set_404();
        }
        status_header(404);
        nocache_headers();
        return;
    }
    $iarf_cal_current_event = $event;
}

/**
 * Answer an address that is unknown, or that a signed-out visitor may not see, with one 404 page. It says that a
 * group event needs a sign-in and offers one that returns to this address. The page is the same for both cases,
 * so it cannot show whether an event exists, and it names no title.
 */
function iarf_cal_event_guest_not_found() {
    $host = sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'] ?? ''));
    $path = wp_unslash($_SERVER['REQUEST_URI'] ?? '/');
    $here = esc_url_raw((is_ssl() ? 'https://' : 'http://') . $host . $path);
    status_header(404);
    nocache_headers();
    if (function_exists('wp_is_block_theme') && wp_is_block_theme()) {
        // A block theme has no classic header and footer to frame the page, so the plain message page stays.
        wp_die(
            '<p>' . esc_html__('We could not find this event.', 'iarf-network') . '</p>'
            . '<p>' . esc_html__('If this event belongs to a group, sign in to see it.', 'iarf-network') . '</p>'
            . '<p><a href="' . esc_url(wp_login_url($here)) . '">' . esc_html__('Sign in', 'iarf-network') . '</a></p>',
            esc_html__('Page not found', 'iarf-network'),
            array('response' => 404)
        );
    }
    wp_enqueue_style('iarf-cal-style', IARF_CAL_PLUGIN_URL . 'build/index.css', array(), IARF_CAL_VERSION);
    wp_enqueue_style('iarf-cal-appearance', IARF_CAL_PLUGIN_URL . 'assets/css/iarf-cal-appearance.css', array(), IARF_CAL_VERSION);
    add_filter('document_title_parts', static function ($parts) {
        $parts['title'] = __('Page not found', 'iarf-network');
        return $parts;
    });
    get_header();
    echo '<main class="iarf-cal-not-found">'
        . '<h1>' . esc_html__('Page not found', 'iarf-network') . '</h1>'
        . '<p>' . esc_html__('We could not find this event.', 'iarf-network') . '</p>'
        . '<p>' . esc_html__('If this event belongs to a group, sign in to see it.', 'iarf-network') . '</p>'
        . '<p><a class="iarf-cal-action-btn" href="' . esc_url(wp_login_url($here)) . '">' . esc_html__('Sign in', 'iarf-network') . '</a></p>'
        . '</main>';
    get_footer();
    exit;
}

// Generate missing slugs for existing events
function iarf_cal_generate_missing_slugs() {
    global $wpdb;
    $table = $wpdb->prefix . 'iarf_cal_events';

    // Check if slug column exists first
    $column_exists = $wpdb->get_results("SHOW COLUMNS FROM $table LIKE 'slug'");
    if (empty($column_exists)) {
        // Add slug column if it doesn't exist
        $wpdb->query("ALTER TABLE $table ADD COLUMN slug varchar(255) NOT NULL DEFAULT '', ADD KEY slug (slug)");
    }

    $events = $wpdb->get_results("SELECT id, title FROM $table WHERE slug = '' OR slug IS NULL");

    foreach ($events as $event) {
        $slug = IARF_Cal_Database::generate_slug($event->title, $event->id);
        $wpdb->update($table, array('slug' => $slug, 'updated_at' => gmdate('Y-m-d H:i:s')), array('id' => $event->id));
    }
}

/**
 * Replace the legacy percent-encoded Unicode dash slugs that custom event
 * rewrites cannot resolve reliably, preserving an explicit 301 alias.
 */
function iarf_cal_normalize_legacy_dash_slugs() {
    global $wpdb;
    $table = $wpdb->prefix . 'iarf_cal_events';
    $literal_percent = '%' . $wpdb->esc_like('%') . '%';
    $events = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT id, slug FROM {$table} WHERE slug LIKE %s",
            $literal_percent
        )
    );
    $aliases = get_option('iarf_cal_legacy_slug_redirects', array());
    if (!is_array($aliases)) {
        $aliases = array();
    }

    foreach ((array) $events as $event) {
        $old_slug = (string) $event->slug;
        $decoded = rawurldecode($old_slug);
        if (!preg_match('/[‐‑‒–—―−]/u', $decoded)) {
            continue;
        }
        $new_slug = IARF_Cal_Database::generate_slug($decoded, (int) $event->id);
        if ($new_slug === '' || $new_slug === $old_slug) {
            continue;
        }
        $updated = $wpdb->update(
            $table,
            array('slug' => $new_slug, 'updated_at' => gmdate('Y-m-d H:i:s')),
            array('id' => (int) $event->id),
            array('%s', '%s'),
            array('%d')
        );
        if ($updated === false) {
            continue;
        }
        $aliases[$old_slug] = $new_slug;
        IARF_Cal_Database::sync_shadow_post((int) $event->id);
    }

    update_option('iarf_cal_legacy_slug_redirects', $aliases, false);
}

// Register shortcode
add_shortcode('iarf-calendar', 'iarf_cal_shortcode');
function iarf_cal_shortcode($atts) {
    $display = new IARF_Cal_Display();
    return $display->render($atts);
}

// Force the Shadow CPT to use the Default Page's template (e.g., standard page layout with sidebars)
add_filter('template_include', 'iarf_cal_shadow_post_template', 99);
function iarf_cal_shadow_post_template($template) {
    if (is_singular('iarf_event')) {
        $default_page_id = get_option('iarf_cal_default_page', 0);
        if ($default_page_id) {
            $page_template = get_page_template_slug($default_page_id);
            if ($page_template) {
                $new_template = locate_template(array($page_template));
                if ($new_template) return $new_template;
            }
            // Fallback to standard page
            $new_template = locate_template(array('page.php', 'single.php', 'index.php'));
            if ($new_template) return $new_template;
        }
    }
    return $template;
}

// Render the UI inside the shadow post
add_filter('the_content', 'iarf_cal_content_filter');
function iarf_cal_content_filter($content) {
    if (is_main_query() && in_the_loop() && is_singular('iarf_event')) {
        return do_shortcode('[iarf-calendar]');
    }

    // Auto-render calendar on the default page if the shortcode is missing.
    if (is_main_query() && in_the_loop()) {
        $default_page_id = get_option('iarf_cal_default_page', 0);
        if ($default_page_id && is_page($default_page_id) && !has_shortcode($content, 'iarf-calendar')) {
            return do_shortcode('[iarf-calendar]') . $content;
        }
    }
    return $content;
}

// Enqueue scripts and styles
add_action('wp_enqueue_scripts', 'iarf_cal_enqueue_scripts');

function iarf_cal_get_calendar_shortcode_modes($content) {
    if (!is_string($content) || false === strpos($content, '[iarf-calendar')) {
        return array();
    }

    $modes = array();
    $pattern = get_shortcode_regex(array('iarf-calendar'));

    if (preg_match_all('/' . $pattern . '/s', $content, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $shortcode) {
            if ('iarf-calendar' !== $shortcode[2]) {
                continue;
            }

            $atts = shortcode_parse_atts($shortcode[3]);
            $mode = isset($atts['mode']) ? sanitize_key($atts['mode']) : 'normal';
            $modes[] = $mode ?: 'normal';
        }
    }

    return $modes;
}

function iarf_cal_shortcode_modes_are_carousel_only($modes) {
    return !empty($modes) && empty(array_diff($modes, array('carousel')));
}

function iarf_cal_get_current_shortcode_modes() {
    global $post;

    $sources = array();
    if (is_a($post, 'WP_Post')) {
        $sources[] = $post->post_content;
    }

    /**
     * Filters the texts scanned for the calendar shortcode, so that the page loads the right calendar assets.
     * Return an array of strings, adding any content outside the post body that holds the shortcode.
     */
    $sources = apply_filters('iarf_cal_shortcode_sources', $sources);
    if (!is_array($sources)) {
        return array();
    }

    $modes = array();
    foreach ($sources as $source) {
        if (!is_string($source)) {
            continue;
        }

        $modes = array_merge($modes, iarf_cal_get_calendar_shortcode_modes($source));
    }

    return array_values(array_unique($modes));
}

/**
 * Page language as a BCP 47 tag for Intl/fullcalendar formatting.
 *
 * The Network locale context already resolves regional variants; standalone
 * installs fall back to the WordPress locale with a hyphen.
 *
 * @return string BCP 47 language tag, for example de-DE.
 */
function iarf_cal_get_page_locale() {
    if (function_exists('iarf_locale_context_v1')) {
        $context = iarf_locale_context_v1();
        if (is_array($context) && !empty($context['htmlLang']) && is_string($context['htmlLang'])) {
            return $context['htmlLang'];
        }
    }

    return str_replace('_', '-', determine_locale());
}

function iarf_cal_get_frontend_script_data($default_page_id) {
    $admin_of_groups = array();
    if (is_user_logged_in() && function_exists('groups_get_user_groups')) {
        $user_groups = groups_get_user_groups(get_current_user_id());
        if (!empty($user_groups['groups'])) {
            foreach ($user_groups['groups'] as $group_id) {
                if (groups_is_user_admin(get_current_user_id(), $group_id)) {
                    $admin_of_groups[] = intval($group_id);
                }
            }
        }
    }

    $design_options = array(
        'borders_disabled' => (bool) get_option('iarf_cal_design_borders_disabled', 0),
        'title_link_only'  => (bool) get_option('iarf_cal_design_title_link_only', 0),
        'time_options'     => get_option('iarf_cal_design_time_options', array('dropdown', 'local', 'utc')),
        'first_day'        => (int) get_option('iarf_cal_design_first_day', 0),
    );

    $saved_event_ids = array();
    if (is_user_logged_in()) {
        $saved_event_ids = array_slice(
            array_values(array_unique(array_filter(array_map(
                'absint',
                (array) get_user_meta(get_current_user_id(), 'iarf_network_saved_calendar_events', true)
            )))),
            0,
            500
        );
    }

    /**
     * Filters how many events the calendar asks for per request when the shortcode does not set a number.
     * Return a number from 1 to 100; the default is 50.
     */
    return array(
        'rest_url' => esc_url_raw(rest_url('iarf-cal/v1/')),
        'rest_nonce' => wp_create_nonce('wp_rest'),
        'is_logged_in' => is_user_logged_in(),
        'network_name' => iarf_network_name(),
        'login_url' => esc_url_raw(wp_login_url($default_page_id ? get_permalink($default_page_id) : home_url('/'))),
        'can_moderate' => IARF_Cal_Database::current_user_can_moderate_events(),
        'admin_of_groups' => $admin_of_groups,
        'user_id' => get_current_user_id(),
        'default_page_url' => $default_page_id ? get_permalink($default_page_id) : '',
        'timezones' => DateTimeZone::listIdentifiers(),
        'worship_available' => IARF_Cal_Worship_Catalogue::frontend_flag(),
        'design_options' => $design_options,
        'event_page_size' => (int) apply_filters('iarf_cal_event_page_size', 50),
        'personal_calendar_url' => esc_url_raw(rest_url('iarf/v1/members/me/calendar')),
        'saved_event_url' => esc_url_raw(rest_url('iarf/v1/members/me/calendar/saved/')),
        'attendance_url' => esc_url_raw(rest_url('iarf/v1/attendance/event/')),
        'personal_calendar_page_url' => esc_url_raw(home_url('/network/calendar')),
        'saved_event_ids' => $saved_event_ids,
        'auto_open_subscribe' => (isset($_GET['iarf_cal_subscribe']) || get_query_var('iarf_cal_subscribe')),
        'organiser_types' => IARF_Cal_Database::get_organiser_types(),
        'locale' => iarf_cal_get_page_locale(),
        // REST requests from a page whose language differs from the site's
        // add `_iarf_locale=<wp_locale>` beside `_locale=user` (TR-69).
        'wp_locale' => iarf_cal_get_page_wp_locale(),
        'site_locale' => get_locale(),
    );
}

/**
 * The page's WordPress locale, for example pl_PL, as the Network locale context gives it.
 *
 * @return string WordPress locale.
 */
function iarf_cal_get_page_wp_locale() {
    if (function_exists('iarf_locale_context_v1')) {
        $context = iarf_locale_context_v1();
        if (is_array($context) && !empty($context['wpLocale']) && is_string($context['wpLocale'])) {
            return $context['wpLocale'];
        }
    }

    return determine_locale();
}

function iarf_cal_enqueue_scripts() {
    wp_register_style(
        'iarf-cal-activity',
        IARF_CAL_PLUGIN_URL . 'assets/css/iarf-cal-activity.css',
        array(),
        IARF_CAL_VERSION
    );
    // Owned appearance companion: re-homes hardcoded light literals in
    // calendar chrome to the v1 semantic tokens at migrated roots.
    wp_register_style(
        'iarf-cal-appearance',
        IARF_CAL_PLUGIN_URL . 'assets/css/iarf-cal-appearance.css',
        array(),
        IARF_CAL_VERSION
    );

    // Only enqueue if shortcode is present or if we're displaying an individual event
    global $post;
    $should_enqueue_full = false;
    $should_enqueue_carousel = false;
    $calendar_shortcode_modes = iarf_cal_get_current_shortcode_modes();
    $has_calendar_shortcode = !empty($calendar_shortcode_modes);

    // Check for shortcode
    if ($has_calendar_shortcode) {
        if (iarf_cal_shortcode_modes_are_carousel_only($calendar_shortcode_modes)) {
            $should_enqueue_carousel = true;
        } else {
            $should_enqueue_full = true;
        }
    }

    // Check for individual event pages
    if (get_query_var('iarf_cal_event') || is_singular('iarf_event')) {
        $should_enqueue_full = true;
        $should_enqueue_carousel = false;
    }

    // Check if this is the default events page
    $default_page_id = get_option('iarf_cal_default_page', 0);
    if ($default_page_id && is_page($default_page_id)) {
        $should_enqueue_full = true;
        $should_enqueue_carousel = false;
    }

    // Check if this is a BuddyPress group events page
    if (function_exists('bp_is_group_single') && bp_is_group_single() && bp_is_current_action('events')) {
        $should_enqueue_full = true;
        $should_enqueue_carousel = false;
    }

    if ($should_enqueue_full || iarf_cal_should_enqueue_activity_assets()) {
        wp_enqueue_style('iarf-cal-activity');
        wp_enqueue_style('iarf-cal-appearance');
    }

    if ($should_enqueue_carousel) {
        $asset_file_path = IARF_CAL_PLUGIN_DIR . 'build/carousel.asset.php';
        if (file_exists($asset_file_path)) {
            $asset_file = include($asset_file_path);

            wp_enqueue_style(
                'iarf-cal-carousel',
                IARF_CAL_PLUGIN_URL . 'build/carousel.css',
                array(),
                $asset_file['version']
            );
            wp_enqueue_style('iarf-cal-appearance');

            wp_enqueue_script(
                'iarf-cal-carousel',
                IARF_CAL_PLUGIN_URL . 'build/carousel.js',
                array_unique(array_merge($asset_file['dependencies'], array('wp-i18n'))),
                $asset_file['version'],
                true
            );
            if (function_exists('iarf_network_register_locale_scripts_v1')) {
                iarf_network_register_locale_scripts_v1(array('iarf-cal-carousel'));
            }

            wp_localize_script('iarf-cal-carousel', 'iarf_cal_data', iarf_cal_get_frontend_script_data($default_page_id));
        }
    }

    if ($should_enqueue_full) {
        $asset_file_path = IARF_CAL_PLUGIN_DIR . 'build/index.asset.php';
        if (file_exists($asset_file_path)) {
            $asset_file = include($asset_file_path);

            wp_enqueue_style(
                'iarf-cal-style',
                IARF_CAL_PLUGIN_URL . 'build/index.css',
                array(),
                $asset_file['version']
            );
            wp_enqueue_style('iarf-cal-appearance');

            wp_enqueue_script(
                'iarf-cal-script',
                IARF_CAL_PLUGIN_URL . 'build/index.js',
                array_unique(array_merge($asset_file['dependencies'], array('wp-i18n'))),
                $asset_file['version'],
                true
            );
            if (function_exists('iarf_network_register_locale_scripts_v1')) {
                iarf_network_register_locale_scripts_v1(array('iarf-cal-script'));
            }
        }

        if (is_user_logged_in()) {
            wp_enqueue_media();
        }

        // Localize script
        wp_localize_script('iarf-cal-script', 'iarf_cal_data', iarf_cal_get_frontend_script_data($default_page_id));
    }
}

function iarf_cal_should_enqueue_activity_assets() {
    if (function_exists('bp_is_activity_component') && bp_is_activity_component()) {
        return true;
    }

    if (
        function_exists('bp_is_group_single')
        && bp_is_group_single()
        && function_exists('bp_is_current_action')
        && bp_is_current_action('activity')
    ) {
        return true;
    }

    if (
        function_exists('bp_is_user')
        && bp_is_user()
        && function_exists('bp_current_component')
        && 'activity' === bp_current_component()
    ) {
        return true;
    }

    return false;
}

// Add admin notices for pending events
add_action('admin_notices', 'iarf_cal_admin_notices');
function iarf_cal_admin_notices() {
    if (!IARF_Cal_Database::current_user_can_moderate_events()) {
        return;
    }

    $pending_count = IARF_Cal_Database::count_pending_events();

    if ($pending_count > 0) {
        $admin_url = admin_url('admin.php?page=iarf-calendar&tab=pending');
        echo '<div class="notice notice-warning">';
        echo '<p><strong>' . esc_html( iarf_network_short_name() ) . ' Calendar:</strong> ';
        echo sprintf(
            /* translators: %d: number of events awaiting approval. */
            _n('There is %d event pending approval.', 'There are %d events pending approval.', $pending_count, 'iarf-network'),
            $pending_count
        );
        echo ' <a href="' . esc_url($admin_url) . '">' . esc_html__('Review now', 'iarf-network') . '</a></p>';
        echo '</div>';
    }
}

// Add body class for better styling control
add_filter('body_class', 'iarf_cal_body_class');
function iarf_cal_body_class($classes) {
    if (is_singular('iarf_event') || get_query_var('iarf_cal_event')) {
        $classes[] = 'iarf-cal-individual-event-page';
    }

    $default_page_id = get_option('iarf_cal_default_page', 0);
    if ($default_page_id && is_page($default_page_id)) {
        $classes[] = 'iarf-cal-default-page';
    }

    return $classes;
}

// Flush rewrite rules when settings are updated
add_action('update_option_iarf_cal_event_url_base', 'iarf_cal_flush_rewrite_rules');
add_action('update_option_iarf_cal_default_page', 'iarf_cal_flush_rewrite_rules');
function iarf_cal_flush_rewrite_rules() {
    flush_rewrite_rules();
}

// Run schema upgrades on every WordPress execution surface, including REST and WP-CLI.
// `init` is late enough for rewrite globals and still precedes REST dispatch.
add_action('init', 'iarf_cal_check_upgrade', 1);

/**
 * Upgrade the calendar schema once per release. One request holds the named lock while it runs, and a
 * request that finds the lock taken leaves the work to it. A failed run is retried after five minutes,
 * not on every visit.
 */
function iarf_cal_check_upgrade() {
    // Every request: a pending course seed is tried when it is due, and this reads only an autoloaded marker otherwise.
    IARF_Cal_Database::complete_course_publication_seed();
    if (version_compare(get_option('iarf_cal_version', '0.0.0'), IARF_CAL_VERSION, '>=') || get_transient('iarf_cal_schema_upgrade_retry')) {
        return;
    }

    global $wpdb;
    $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', 'iarf_cal_schema_upgrade'));
    if ('1' !== (string) $locked) {
        return;
    }
    try {
        // Read the version again: another request may have finished the upgrade while this one waited.
        $recorded = iarf_cal_run_upgrade(get_option('iarf_cal_version', '0.0.0'));
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', 'iarf_cal_schema_upgrade'));
    }
    if (!$recorded) {
        set_transient('iarf_cal_schema_upgrade_retry', 1, 5 * MINUTE_IN_SECONDS);
    }
}

/**
 * Run the schema steps a site needs from its recorded version. The version is recorded only when every
 * statement succeeded and the tables, columns and indexes of this release are in place.
 *
 * @param string $current_version Version recorded before the run.
 * @return bool True when the site is at this release, false when the run must be retried.
 */
function iarf_cal_run_upgrade($current_version) {
    if (version_compare($current_version, IARF_CAL_VERSION, '>=')) {
        return true;
    }

    global $wpdb;
    $failed  = false;
    $checked = static function ($sql) use ($wpdb, &$failed) {
        if (false === $wpdb->query($sql)) {
            $failed = true;
            error_log('iarf-network: calendar schema statement failed: ' . $wpdb->last_error);
        }
    };

    // Safe Index Migration for Rosters. A table that does not exist yet is created below, with its indexes.
    $rosters_table = $wpdb->prefix . 'iarf_cal_rosters';
    if (iarf_cal_table_exists($rosters_table)) {
        $index_check = $wpdb->get_row("SHOW INDEXES FROM $rosters_table WHERE Key_name = 'group_id' AND Non_unique = 0");
        if ($index_check) {
            $checked("ALTER TABLE $rosters_table DROP INDEX group_id");
            $checked("ALTER TABLE $rosters_table ADD INDEX group_id (group_id)");
        }
    }

    // Add composite index for roster items (roster_id, date) to avoid filesort
    $roster_items_table = $wpdb->prefix . 'iarf_cal_roster_items';
    if (iarf_cal_table_exists($roster_items_table)) {
        $roster_date_index = $wpdb->get_row("SHOW INDEXES FROM $roster_items_table WHERE Key_name = 'roster_date'");
        if (!$roster_date_index) {
            $checked("ALTER TABLE $roster_items_table ADD KEY roster_date (roster_id, date)");
        }
    }

    // Add composite index for events (parent_id, event_type, start_date) to speed up session fetches
    $event_table = $wpdb->prefix . 'iarf_cal_events';
    if (iarf_cal_table_exists($event_table)) {
        $parent_session_index = $wpdb->get_row("SHOW INDEXES FROM $event_table WHERE Key_name = 'parent_session_sort'");
        if (!$parent_session_index) {
            $checked("ALTER TABLE $event_table ADD KEY parent_session_sort (parent_id, event_type, start_date)");
        }

        $event_indexes = array(
            'status_event_start'   => 'ADD KEY status_event_start (status, event_type, start_date)',
            'category_status_start' => 'ADD KEY category_status_start (category_id, status, start_date)',
            'group_status_start'   => 'ADD KEY group_status_start (working_group_id, status, start_date)',
        );
        foreach ($event_indexes as $index_name => $alter_clause) {
            $index_exists = $wpdb->get_row($wpdb->prepare("SHOW INDEXES FROM $event_table WHERE Key_name = %s", $index_name));
            if (!$index_exists) {
                $checked("ALTER TABLE $event_table $alter_clause");
            }
        }
    }

    // Perform upgrade tasks
    IARF_Cal_Database::create_tables(); // This will add new columns via dbDelta
    IARF_Cal_Database::insert_default_data();
    iarf_cal_generate_missing_slugs();
    iarf_cal_add_rewrite_rules();
    flush_rewrite_rules();

    if (version_compare($current_version, '1.2.9', '<')) {
        IARF_Cal_Database::migrate_organiser_types();
    }
    if (version_compare($current_version, '1.3.12', '<')) {
        $event_ids = $wpdb->get_col("SELECT id FROM {$wpdb->prefix}iarf_cal_events WHERE event_type != 'session'");
        foreach ($event_ids as $event_id) {
            IARF_Cal_Database::sync_shadow_post((int) $event_id);
        }
    }
    if (version_compare($current_version, '1.3.13', '<')) {
        iarf_cal_normalize_legacy_dash_slugs();
    }
    if (version_compare($current_version, '1.3.15', '<')) {
        // Populate the new semantic reminder offset for existing rows so
        // delivery de-duplication can match the same occurrence and lead.
        $checked(
            "UPDATE {$wpdb->prefix}iarf_cal_notifications n
             INNER JOIN {$wpdb->prefix}iarf_cal_events e ON e.id = n.event_id
             SET n.remind_before = GREATEST(
                0,
                TIMESTAMPDIFF(MINUTE, n.notify_at, e.start_date)
             )
             WHERE n.remind_before = 0 AND e.start_date IS NOT NULL"
        );
    }

    // Each category takes its kind from its present name, and the course publication settings take their seed, once;
    // the release that gives categories kinds raises the version.
    if (version_compare($current_version, '1.3.34', '<')) {
        IARF_Cal_Database::migrate_category_kinds($current_version);
        IARF_Cal_Database::migrate_course_publication_settings($current_version);
    }

    if ($failed || !iarf_cal_schema_is_present()) {
        error_log('iarf-network: calendar schema upgrade is incomplete; the version stays at ' . $current_version . ' and the upgrade is retried.');
        return false;
    }
    // Reminders still go out without the tries column, so a missing column is logged rather than failing the upgrade.
    if (!iarf_cal_column_exists($wpdb->prefix . 'iarf_cal_notifications', 'attempts')) {
        error_log('iarf-network: calendar: the reminder queue has no attempts column, so reminders are sent without retries until it is added.');
    }
    update_option('iarf_cal_version', IARF_CAL_VERSION);
    // Answers stored by the release before have its shape: from here on they are built again.
    iarf_cal_bump_public_cache_version();
    return true;
}

/**
 * Whether a table exists in the current database.
 *
 * @param string $table Full table name including the prefix.
 * @return bool
 */
function iarf_cal_table_exists($table) {
    global $wpdb;
    return null !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
}

/**
 * Whether a column exists in a table.
 *
 * @param string $table  Full table name including the prefix.
 * @param string $column Column name.
 * @return bool
 */
function iarf_cal_column_exists($table, $column) {
    global $wpdb;
    return null !== $wpdb->get_row($wpdb->prepare("SHOW COLUMNS FROM $table LIKE %s", $column));
}

/**
 * Whether the tables, columns and indexes this release relies on are in place. The indexes are the ones
 * the table definitions create, so a fresh install has them after the upgrade's table step.
 *
 * @return bool
 */
function iarf_cal_schema_is_present() {
    global $wpdb;
    foreach (array('iarf_cal_events', 'iarf_cal_rosters', 'iarf_cal_roster_items', 'iarf_cal_notifications') as $table) {
        if (!iarf_cal_table_exists($wpdb->prefix . $table)) {
            return false;
        }
    }
    if (!iarf_cal_column_exists($wpdb->prefix . 'iarf_cal_notifications', 'remind_before')) {
        return false;
    }
    // The category kind is read by the event queries once the release is recorded, so the release is not recorded without it.
    if (!iarf_cal_column_exists($wpdb->prefix . 'iarf_cal_categories', 'kind')) {
        return false;
    }
    // Every event save writes the reply switch, so the release is not recorded until the column is in the table.
    if (!iarf_cal_column_exists($wpdb->prefix . 'iarf_cal_events', 'ask_attendance')) {
        return false;
    }
    $required = array(
        array('iarf_cal_rosters', 'group_id'),
        array('iarf_cal_roster_items', 'roster_date'),
        array('iarf_cal_events', 'parent_session_sort'),
        array('iarf_cal_events', 'status_event_start'),
        array('iarf_cal_events', 'category_status_start'),
        array('iarf_cal_events', 'group_status_start'),
    );
    foreach ($required as $pair) {
        $found = $wpdb->get_row($wpdb->prepare("SHOW INDEXES FROM {$wpdb->prefix}{$pair[0]} WHERE Key_name = %s", $pair[1]));
        if (!$found) {
            return false;
        }
    }
    return true;
}
