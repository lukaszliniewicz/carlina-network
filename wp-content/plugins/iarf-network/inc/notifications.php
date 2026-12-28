<?php
/**
 * Notifications Module Loader
 * Refactored into sub-handlers for maintainability.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// 1. Email kernel and utilities (the kernel is transport-neutral; WP Mail
// SMTP or another mail plugin remains an optional deployment adapter).
$email_kernel_path = plugin_dir_path( __FILE__ ) . 'notifications/email/';
require_once $email_kernel_path . 'class-email-stream-registry.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/class-notification-catalogue.php';
require_once $email_kernel_path . 'class-email-identity.php';
require_once $email_kernel_path . 'class-email-identity-resolver.php';
require_once $email_kernel_path . 'class-email-brand.php';
require_once $email_kernel_path . 'class-email-event-recorder.php';
require_once $email_kernel_path . 'class-email-provider-event-service.php';
require_once $email_kernel_path . 'class-email-provider-event-controller.php';
require_once $email_kernel_path . 'class-email-settings-store.php';
require_once $email_kernel_path . 'class-email-settings-service.php';
require_once $email_kernel_path . 'class-email-admin-controller.php';
require_once $email_kernel_path . 'class-outbound-email.php';
require_once $email_kernel_path . 'class-email-transport-result.php';
require_once $email_kernel_path . 'interface-email-transport.php';
require_once $email_kernel_path . 'class-wp-mail-transport.php';
require_once $email_kernel_path . 'class-email-delivery-service.php';
require_once $email_kernel_path . 'class-email-schema.php';
require_once $email_kernel_path . 'class-email-suppression-repository.php';
require_once $email_kernel_path . 'class-email-unsubscribe-token-store.php';
require_once $email_kernel_path . 'class-email-subscription-service.php';
require_once $email_kernel_path . 'class-email-member-subscription-service.php';
require_once $email_kernel_path . 'class-email-unsubscribe-controller.php';
require_once $email_kernel_path . 'class-email-reply-address.php';
require_once $email_kernel_path . 'class-buddypress-email-delivery.php';
IARF_BuddyPress_Email_Delivery::register();
if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
    require_once $email_kernel_path . 'class-email-cli-command.php';
}
// Runtime schema mutation is disabled by default. Managed deployments must
// run `wp iarf-email migration apply --yes` after backup/preflight; an
// open-source installation may explicitly opt into the guarded
// `IARF_EMAIL_SCHEMA_AUTO_BOOTSTRAP` path.
if ( function_exists( 'add_action' ) ) add_action( 'init', [ 'IARF_Email_Schema', 'maybe_bootstrap' ], 5 );
if ( function_exists( 'add_action' ) ) add_action( 'iarf_email_observability_cleanup', [ 'IARF_Email_Event_Recorder', 'cleanup_static' ] );
if ( function_exists( 'add_action' ) ) add_action( 'init', [ 'IARF_Email_Event_Recorder', 'schedule_cleanup' ], 25 );
if ( function_exists( 'add_action' ) ) add_action( 'rest_api_init', [ 'IARF_Email_Provider_Event_Controller', 'register_routes' ], 25 );

// 2. Utilities (Must load first for dependencies)
require_once plugin_dir_path( __FILE__ ) . 'notifications/class-mail-locale.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/preferences.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/audience.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/delivery.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/calendar-time.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/emails.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/push.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/class-library-share-notification-gateway.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/meeting-reminders.php';

// 3. Core Setup (Hooks & Suppressions)
require_once plugin_dir_path( __FILE__ ) . 'notifications/core.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/realtime.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/class-notification-controller.php';
if ( function_exists( 'add_action' ) ) add_action( 'rest_api_init', [ 'IARF_Notification_Controller', 'register_routes' ], 25 );

// 4. Handlers (Logic & Async Workers)
require_once plugin_dir_path( __FILE__ ) . 'notifications/handlers-activity.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/handlers-mentions.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/handlers-chat.php';
// require_once plugin_dir_path( __FILE__ ) . 'notifications/handlers-lms.php';

// 5. Digests (Cron Jobs)
require_once plugin_dir_path( __FILE__ ) . 'notifications/digests.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/roster-reminders.php';
require_once plugin_dir_path( __FILE__ ) . 'notifications/class-translation-work-notifications.php';
IARF_Translation_Work_Notifications::bootstrap();
require_once plugin_dir_path( __FILE__ ) . 'notifications/class-pandrator-subtitle-notices.php';
IARF_Pandrator_Subtitle_Notices::bootstrap();
// Redundant: network-digest.php logic merged into digests.php
