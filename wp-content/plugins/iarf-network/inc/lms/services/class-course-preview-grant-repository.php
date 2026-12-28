<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Fail-closed storage for read-only draft-preview grants.
 *
 * DDL is owned exclusively by the controlled LMS installer/migration
 * (table iarf_lms_course_preview_grants with the contracted columns and
 * keys). This repository performs no DDL: when the table is absent every
 * check fails closed and every write reports unavailable, so unpublished
 * drafts can never leak through a missing table.
 */
final class IARF_LMS_Course_Preview_Grant_Repository {
    const TABLE_SUFFIX = 'iarf_lms_course_preview_grants';

    /** Open read scopes of this request; the table check and grant reads are kept only while one is open. */
    private static $read_scope_depth = 0;
    /** @var bool|null */
    private static $read_scope_available = null;
    /** @var array<string,array<string,mixed>|null> Active grant per course and user. */
    private static $read_scope_active = [];

    /** Open a read scope: the table is checked once and each active grant read once while it is open. */
    public static function begin_read_scope() {
        if ( 0 === self::$read_scope_depth ) self::clear_read_scope();
        self::$read_scope_depth++;
    }

    public static function end_read_scope() {
        if ( self::$read_scope_depth < 1 ) return;
        self::$read_scope_depth--;
        if ( 0 === self::$read_scope_depth ) self::clear_read_scope();
    }

    private static function clear_read_scope() {
        self::$read_scope_available = null;
        self::$read_scope_active = [];
    }

    public function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    public function is_available() {
        if ( null !== self::$read_scope_available ) return self::$read_scope_available;
        global $wpdb;
        $table = $this->table();
        $available = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
        if ( self::$read_scope_depth > 0 ) self::$read_scope_available = $available;
        return $available;
    }

    public function has_active_grant( $course_id, $user_id ) {
        return null !== $this->get_active( $course_id, $user_id );
    }

    public function get_active( $course_id, $user_id ) {
        global $wpdb;
        $course_id = absint( $course_id );
        $user_id = absint( $user_id );
        if ( $course_id < 1 || $user_id < 1 ) return null;
        $key = $course_id . ':' . $user_id;
        if ( array_key_exists( $key, self::$read_scope_active ) ) return self::$read_scope_active[ $key ];
        if ( ! $this->is_available() ) return null;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, course_id, user_id, granted_by, created_at, expires_at, revoked_at
              FROM {$this->table()}
             WHERE course_id = %d AND user_id = %d AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP()
             LIMIT 1",
            $course_id,
            $user_id
        ), ARRAY_A );
        $active = is_array( $row ) ? $row : null;
        if ( self::$read_scope_depth > 0 ) self::$read_scope_active[ $key ] = $active;
        return $active;
    }

    public function list_for_course( $course_id ) {
        global $wpdb;
        $course_id = absint( $course_id );
        if ( $course_id < 1 || ! $this->is_available() ) return [];
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, course_id, user_id, granted_by, created_at, expires_at, revoked_at
              FROM {$this->table()}
             WHERE course_id = %d
             ORDER BY revoked_at IS NOT NULL ASC, expires_at DESC, user_id ASC
             LIMIT 200",
            $course_id
        ), ARRAY_A );
        return is_array( $rows ) ? $rows : [];
    }

    /**
     * Issue or renew one grant. The UNIQUE(course_id, user_id) row is renewed
     * in place; revocation state is cleared on re-grant.
     */
    public function grant( $course_id, $user_id, $granted_by, $expires_at_mysql ) {
        global $wpdb;
        $course_id = absint( $course_id );
        $user_id = absint( $user_id );
        $granted_by = absint( $granted_by );
        $expires_at_mysql = (string) $expires_at_mysql;
        if ( $course_id < 1 || $user_id < 1 || $granted_by < 1 || '' === $expires_at_mysql ) return false;
        if ( ! $this->is_available() ) return false;
        $table = $this->table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- bounded grant lifecycle write.
        $result = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$table} (course_id, user_id, granted_by, created_at, expires_at, revoked_at)
             VALUES (%d, %d, %d, UTC_TIMESTAMP(), %s, NULL)
             ON DUPLICATE KEY UPDATE granted_by = VALUES(granted_by), expires_at = VALUES(expires_at), revoked_at = NULL",
            $course_id,
            $user_id,
            $granted_by,
            $expires_at_mysql
        ) );
        return false !== $result;
    }

    public function revoke( $course_id, $user_id ) {
        global $wpdb;
        $course_id = absint( $course_id );
        $user_id = absint( $user_id );
        if ( $course_id < 1 || $user_id < 1 || ! $this->is_available() ) return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- bounded grant lifecycle write.
        $result = $wpdb->query( $wpdb->prepare(
            "UPDATE {$this->table()} SET revoked_at = UTC_TIMESTAMP()
              WHERE course_id = %d AND user_id = %d AND revoked_at IS NULL",
            $course_id,
            $user_id
        ) );
        return false !== $result && (int) $wpdb->rows_affected > 0;
    }
}
