<?php
/**
 * Storage of the replies to meetings and events: one row for each person and gathering, holding the start the
 * person answered for. Who may answer, and who may read the answers, is decided by IARF_Attendance_Replies.
 *
 * Reads and writes throw RuntimeException when the database fails, so that a failed read is never taken for an
 * empty list of answers.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Attendance_Reply_Store {
    const DB_VERSION = '1.0.0';
    const OPTION     = 'iarf_attendance_replies_db_version';

    public static function register_hooks() {
        add_action( 'init', array( __CLASS__, 'install_schema' ), 6 );
    }

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_attendance_replies';
    }

    public static function install_schema() {
        if ( get_option( self::OPTION ) === self::DB_VERSION ) return;

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            kind varchar(20) NOT NULL,
            object_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            answer varchar(10) NOT NULL,
            start_at datetime NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY gathering_user (kind, object_id, user_id),
            KEY user_id (user_id)
        ) {$charset_collate};";

        dbDelta( $sql );
        $installed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $installed === $table ) {
            update_option( self::OPTION, self::DB_VERSION, false );
        } else {
            error_log( 'iarf-network: attendance replies schema installation failed.' );
        }
    }

    /** Writes the person's answer for the start they saw, replacing whatever they answered before. */
    public static function save( string $kind, int $object_id, int $user_id, string $answer, string $start_utc ): void {
        global $wpdb;
        $now = current_time( 'mysql', true );
        $result = $wpdb->query( $wpdb->prepare(
            'INSERT INTO ' . self::table() . ' (kind, object_id, user_id, answer, start_at, created_at, updated_at)
             VALUES (%s, %d, %d, %s, %s, %s, %s)
             ON DUPLICATE KEY UPDATE answer = %s, start_at = %s, updated_at = %s',
            $kind, $object_id, $user_id, $answer, $start_utc, $now, $now,
            $answer, $start_utc, $now
        ) );
        self::write_checked( $result );
    }

    /** The person's own answer to a gathering for whatever start it was given, or null. */
    public static function own( string $kind, int $object_id, int $user_id ): ?object {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT answer, start_at FROM ' . self::table() . ' WHERE kind = %s AND object_id = %d AND user_id = %d',
            $kind,
            $object_id,
            $user_id
        ) );
        self::read_checked();
        return is_object( $row ) ? $row : null;
    }

    /** The answers given for one start: rows of user_id and answer, oldest first. */
    public static function answers_for_start( string $kind, int $object_id, string $start_utc ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT user_id, answer FROM ' . self::table() . ' WHERE kind = %s AND object_id = %d AND start_at = %s ORDER BY id ASC',
            $kind,
            $object_id,
            $start_utc
        ) );
        self::read_checked();
        return is_array( $rows ) ? $rows : array();
    }

    /** Takes one person's answer back for every start it was given for. */
    public static function forget_user( string $kind, int $object_id, int $user_id ): void {
        global $wpdb;
        $result = $wpdb->query( $wpdb->prepare(
            'DELETE FROM ' . self::table() . ' WHERE kind = %s AND object_id = %d AND user_id = %d',
            $kind,
            $object_id,
            $user_id
        ) );
        self::write_checked( $result );
    }

    /** Removes the answers of some people to one gathering. */
    public static function forget_users( string $kind, int $object_id, array $user_ids ): void {
        $user_ids = array_values( array_unique( array_map( 'intval', $user_ids ) ) );
        if ( empty( $user_ids ) ) return;

        global $wpdb;
        $placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
        $result = $wpdb->query( $wpdb->prepare(
            'DELETE FROM ' . self::table() . " WHERE kind = %s AND object_id = %d AND user_id IN ({$placeholders})",
            array_merge( [ $kind, $object_id ], $user_ids )
        ) );
        self::write_checked( $result );
    }

    /** Removes every answer to a gathering that no longer exists. */
    public static function forget_gathering( string $kind, int $object_id ): void {
        global $wpdb;
        $result = $wpdb->query( $wpdb->prepare(
            'DELETE FROM ' . self::table() . ' WHERE kind = %s AND object_id = %d',
            $kind,
            $object_id
        ) );
        self::write_checked( $result );
    }

    /** The events a person answered, for whatever start. */
    public static function answered_event_ids( int $user_id ): array {
        global $wpdb;
        $ids = $wpdb->get_col( $wpdb->prepare( 'SELECT object_id FROM ' . self::table() . " WHERE kind = 'event' AND user_id = %d", $user_id ) );
        self::read_checked();
        return array_map( 'intval', (array) $ids );
    }

    /** Removes a person's answers to the meetings of one group. */
    public static function forget_group_meetings( int $group_id, int $user_id ): void {
        global $wpdb;
        $result = $wpdb->query( $wpdb->prepare(
            'DELETE FROM ' . self::table() . " WHERE kind = 'meeting' AND user_id = %d
             AND object_id IN (SELECT id FROM {$wpdb->prefix}iarf_group_meetings WHERE group_id = %d)",
            $user_id,
            $group_id
        ) );
        self::write_checked( $result );
    }

    /** Removes one person's answers to some events. */
    public static function forget_events( array $event_ids, int $user_id ): void {
        if ( ! $event_ids ) return;
        global $wpdb;
        $placeholders = implode( ',', array_fill( 0, count( $event_ids ), '%d' ) );
        $result = $wpdb->query( $wpdb->prepare(
            'DELETE FROM ' . self::table() . " WHERE kind = 'event' AND user_id = %d AND object_id IN ({$placeholders})",
            $user_id,
            ...$event_ids
        ) );
        self::write_checked( $result );
    }

    /** Throws when a read reports a database error, so that the caller never takes a failure for an empty answer. */
    public static function read_checked(): void {
        global $wpdb;
        if ( '' !== (string) $wpdb->last_error ) {
            throw new RuntimeException( 'The attendance replies could not be read.' );
        }
    }

    private static function write_checked( $result ): void {
        global $wpdb;
        if ( false === $result || '' !== (string) $wpdb->last_error ) {
            throw new RuntimeException( 'The attendance replies could not be written.' );
        }
    }
}
