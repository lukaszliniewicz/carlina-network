<?php
/**
 * Private, owner-scoped meetings.  These deliberately do not share the group
 * meeting tables: a group_id=0 record would inherit too many group visibility,
 * activity, poll, and calendar assumptions.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Personal_Meetings_Migration {
    public const VERSION = '1.3.0';
    private const OPTION = 'iarf_personal_meetings_db_version';
    /** One answer per request, so the ordinary callers share it. Cleared when install() writes the version. */
    private static $request_ready = null;

    public static function tables() {
        global $wpdb;
        return [
            'meetings' => $wpdb->prefix . 'iarf_personal_meetings',
            'participants' => $wpdb->prefix . 'iarf_personal_meeting_participants',
            'artifacts' => $wpdb->prefix . 'iarf_personal_meeting_artifacts',
            'zoom_cleanup' => $wpdb->prefix . 'iarf_personal_meeting_zoom_cleanup',
        ];
    }

    /**
     * Ordinary requests. A stored version that matches this code answers with no query, because install()
     * writes it only after inspect_schema() passed. Otherwise the full inspection runs, once per request.
     */
    public static function schema_ready() {
        if ( null === self::$request_ready ) {
            self::$request_ready = IARF_Schema_Version::is_current( self::OPTION, self::VERSION ) || self::inspect_schema();
        }
        return self::$request_ready;
    }

    /** The full inspection: every table, column and unique key. Used by install() and the status command. */
    public static function inspect_schema() {
        global $wpdb;
        $required = [
            'meetings' => [ 'id', 'owner_user_id', 'title', 'start_at', 'timezone', 'duration_minutes', 'status', 'zoom_effect_key', 'created_at', 'updated_at' ],
            'participants' => [ 'id', 'meeting_id', 'user_id', 'role', 'status', 'invited_by', 'created_at', 'updated_at' ],
            'artifacts' => [ 'id', 'meeting_id', 'kind', 'title', 'provider', 'url', 'created_at', 'updated_at' ],
            'zoom_cleanup' => [ 'id', 'zoom_meeting_id', 'zoom_effect_key', 'state', 'reason', 'attempts', 'claim_token', 'last_error_code', 'next_attempt_at', 'created_at', 'updated_at' ],
        ];
        foreach ( self::tables() as $name => $table ) {
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) return false;
            $columns = array_map( 'strval', (array) $wpdb->get_col( "SHOW COLUMNS FROM `" . str_replace( '`', '``', $table ) . "`" ) );
            if ( array_diff( $required[ $name ], $columns ) ) return false;
        }
        $participants = self::tables()['participants'];
        $indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `" . str_replace( '`', '``', $participants ) . "`", ARRAY_A );
        $unique = [];
        foreach ( $indexes as $index ) if ( 0 === (int) ( $index['Non_unique'] ?? 1 ) && (string) ( $index['Key_name'] ?? '' ) === 'meeting_user' ) $unique[] = (int) ( $index['Seq_in_index'] ?? 0 ) . ':' . (string) ( $index['Column_name'] ?? '' );
        sort( $unique );
        if ( $unique !== [ '1:meeting_id', '2:user_id' ] ) return false;
        $meetings = self::tables()['meetings'];
        $meeting_indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `" . str_replace( '`', '``', $meetings ) . "`", ARRAY_A );
        $effect_unique = [];
        foreach ( $meeting_indexes as $index ) if ( 0 === (int) ( $index['Non_unique'] ?? 1 ) && (string) ( $index['Key_name'] ?? '' ) === 'zoom_effect' ) $effect_unique[] = (int) ( $index['Seq_in_index'] ?? 0 ) . ':' . (string) ( $index['Column_name'] ?? '' );
        if ( $effect_unique !== [ '1:zoom_effect_key' ] ) return false;
        $cleanup = self::tables()['zoom_cleanup'];
        $cleanup_indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `" . str_replace( '`', '``', $cleanup ) . "`", ARRAY_A );
        $cleanup_effect_unique = [];
        foreach ( $cleanup_indexes as $index ) if ( 0 === (int) ( $index['Non_unique'] ?? 1 ) && (string) ( $index['Key_name'] ?? '' ) === 'zoom_effect' ) $cleanup_effect_unique[] = (int) ( $index['Seq_in_index'] ?? 0 ) . ':' . (string) ( $index['Column_name'] ?? '' );
        if ( $cleanup_effect_unique !== [ '1:zoom_effect_key' ] ) return false;
        return true;
    }

    /**
     * Creates the tables and stores the version only after inspect_schema() has verified them. Called by the schema
     * runner, on activation, on a new site, on an update that finds the tables incomplete, and by the upgrade button
     * and command; and by the iarf-personal-meetings migration command.
     */
    public static function install() {
        global $wpdb;
        if ( ! defined( 'ABSPATH' ) || ! file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
            return new WP_Error( 'personal_meetings_upgrade_unavailable', __( 'WordPress database upgrade support is unavailable.', 'iarf-network' ), [ 'status' => 503 ] );
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $tables = self::tables();
        dbDelta( "CREATE TABLE {$tables['meetings']} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            owner_user_id bigint(20) unsigned NOT NULL,
            title text NOT NULL,
            description longtext,
            agenda longtext,
            status varchar(30) NOT NULL DEFAULT 'scheduled',
            start_at datetime NOT NULL,
            timezone varchar(80) NOT NULL DEFAULT 'UTC',
            duration_minutes int(11) NOT NULL DEFAULT 60,
            zoom_meeting_id varchar(80) NOT NULL DEFAULT '',
            zoom_join_url text,
            zoom_start_url text,
            zoom_passcode varchar(80) NOT NULL DEFAULT '',
            zoom_created tinyint(1) NOT NULL DEFAULT 0,
            zoom_effect_key varchar(80) DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            KEY owner_start (owner_user_id, start_at),
            KEY start_status (start_at, status),
            UNIQUE KEY zoom_effect (zoom_effect_key)
        ) {$charset};" );
        dbDelta( "CREATE TABLE {$tables['participants']} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            meeting_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            role varchar(30) NOT NULL DEFAULT 'invitee',
            status varchar(30) NOT NULL DEFAULT 'invited',
            invited_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY meeting_user (meeting_id, user_id),
            KEY user_status (user_id, status)
        ) {$charset};" );
        dbDelta( "CREATE TABLE {$tables['artifacts']} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            meeting_id bigint(20) unsigned NOT NULL,
            kind varchar(30) NOT NULL DEFAULT 'other',
            title text NOT NULL,
            provider varchar(20) NOT NULL DEFAULT 'external',
            url text,
            sort_order int(11) NOT NULL DEFAULT 0,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            KEY meeting_sort (meeting_id, sort_order, id)
        ) {$charset};" );
        dbDelta( "CREATE TABLE {$tables['zoom_cleanup']} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            zoom_meeting_id varchar(80) NOT NULL,
            zoom_effect_key varchar(80) DEFAULT NULL,
            state varchar(20) NOT NULL DEFAULT 'pending',
            reason varchar(60) NOT NULL DEFAULT '',
            attempts int(10) unsigned NOT NULL DEFAULT 0,
            claim_token char(64) NOT NULL DEFAULT '',
            last_error_code varchar(80) NOT NULL DEFAULT '',
            next_attempt_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY zoom_meeting (zoom_meeting_id),
            UNIQUE KEY zoom_effect (zoom_effect_key),
            KEY state_next (state, next_attempt_at)
        ) {$charset};" );
        if ( ! self::inspect_schema() ) return new WP_Error( 'personal_meetings_schema_incomplete', __( 'The personal-meetings schema could not be verified.', 'iarf-network' ), [ 'status' => 500 ] );
        update_option( self::OPTION, self::VERSION, true );
        self::$request_ready = null;
        return [ 'ready' => true, 'version' => self::VERSION, 'tables' => self::tables() ];
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
    WP_CLI::add_command( 'iarf-personal-meetings migration', function( $args, $assoc_args ) {
        unset( $args );
        if ( empty( $assoc_args['apply'] ) ) {
            WP_CLI::line( wp_json_encode( [ 'ready' => IARF_Personal_Meetings_Migration::inspect_schema(), 'installed_version' => get_option( 'iarf_personal_meetings_db_version', '' ), 'required_version' => IARF_Personal_Meetings_Migration::VERSION ] ) );
            return;
        }
        if ( empty( $assoc_args['yes'] ) ) WP_CLI::error( 'Refusing to run personal-meetings DDL without --yes.' );
        $result = IARF_Personal_Meetings_Migration::install();
        if ( is_wp_error( $result ) ) WP_CLI::error( $result->get_error_message() );
        WP_CLI::success( 'Personal-meetings schema is ready.' );
    } );
}

require_once __DIR__ . '/services/class-personal-meetings-service.php';
require_once __DIR__ . '/services/class-personal-meeting-notices.php';
add_action( 'bp_notification_before_delete', [ 'IARF_Personal_Meeting_Notices', 'forget_meta_before_delete' ] );
require_once __DIR__ . '/services/class-personal-meeting-zoom-cleanup-service.php';
require_once __DIR__ . '/api/class-personal-meetings-controller.php';
