<?php
/**
 * Exclusive ownership and lifecycle boundary for the Network Events module.
 *
 * The embedded Calendar runtime intentionally keeps the historical table names,
 * REST namespaces, shortcode, cron hooks, and public URLs. Only one runtime may
 * own those contracts during a request.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-events-repository.php';
require_once __DIR__ . '/class-events-service.php';

class IARF_Events_Module {
    const OWNER_OPTION = 'iarf_calendar_owner';
    const OWNER_NETWORK = 'network';
    const OWNER_DISABLED = 'disabled';

    private static $booted = false;
    private static $boot_reason = 'not_evaluated';
    private static $network_plugin_file = '';

    public static function bootstrap( $network_plugin_file ) {
        self::$network_plugin_file = (string) $network_plugin_file;

        if ( self::OWNER_DISABLED === self::configured_owner() ) {
            self::$boot_reason = 'disabled_by_configuration';
            return false;
        }

        // A second copy of the Calendar runtime would redeclare its functions and classes.
        if ( defined( 'IARF_CAL_VERSION' ) || class_exists( 'IARF_Cal_Database', false ) ) {
            self::$boot_reason = 'calendar_runtime_already_loaded';
            return false;
        }

        define( 'IARF_CAL_NETWORK_MODULE', true );
        define( 'IARF_CAL_NETWORK_PLUGIN_FILE', self::$network_plugin_file );

        require_once __DIR__ . '/calendar/iarf-cal.php';

        self::$booted = true;
        self::$boot_reason = 'network_owner';

        add_action( 'init', array( __CLASS__, 'ensure_runtime' ), 30 );

        if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
            WP_CLI::add_command( 'iarf events status', array( __CLASS__, 'cli_status' ) );
        }

        return true;
    }

    /** The Network runs the Calendar unless a site has switched it off. */
    public static function configured_owner() {
        $setting = sanitize_key( (string) get_option( self::OWNER_OPTION, self::OWNER_NETWORK ) );
        return self::OWNER_DISABLED === $setting ? self::OWNER_DISABLED : self::OWNER_NETWORK;
    }

    public static function status() {
        $event_count = self::$booted ? IARF_Events_Repository::event_count() : null;

        return array(
            'configured_owner' => self::configured_owner(),
            'effective_owner'  => self::$booted ? self::OWNER_NETWORK : self::OWNER_DISABLED,
            'booted'           => self::$booted,
            'boot_reason'      => self::$boot_reason,
            'calendar_version' => defined( 'IARF_CAL_VERSION' ) ? IARF_CAL_VERSION : null,
            'event_count'      => $event_count,
            'notification_cron'=> self::$booted ? (int) wp_next_scheduled( 'iarf_cal_send_notifications_cron' ) : 0,
        );
    }

    public static function ensure_runtime() {
        if ( ! self::$booted ) return;

        if ( ! wp_next_scheduled( 'iarf_cal_send_notifications_cron' ) ) {
            wp_schedule_event( time() + 60, 'fifteen_minutes', 'iarf_cal_send_notifications_cron' );
        }
    }

    public static function activate() {
        if ( ! self::$booted ) return;
        IARF_Cal_Database::create_tables();
        IARF_Cal_Database::insert_default_data();
        self::ensure_runtime();
        iarf_cal_add_rewrite_rules();
        flush_rewrite_rules( false );
    }

    public static function deactivate() {
        if ( ! self::$booted ) return;
        wp_clear_scheduled_hook( 'iarf_cal_send_notifications_cron' );
        wp_clear_scheduled_hook( 'iarf_cal_cleanup_unsubscribe_tokens' );
        wp_clear_scheduled_hook( 'iarf_cal_refresh_reminder_window' );
        if ( class_exists( 'IARF_Cal_Protected_Media' ) ) {
            wp_clear_scheduled_hook( IARF_Cal_Protected_Media::CRON_HOOK );
        }
        flush_rewrite_rules( false );
    }

    public static function cli_status() {
        WP_CLI::line( wp_json_encode( self::status(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    }
}
