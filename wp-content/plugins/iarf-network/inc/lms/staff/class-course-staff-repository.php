<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Prepared-SQL persistence for private, course-scoped operational access.
 *
 * Public contributors and participant enrollments deliberately do not appear
 * here. The repository also fails closed when the additive table has not yet
 * been installed, allowing the compatibility manager projection to remain in
 * service during a controlled migration.
 */
final class IARF_LMS_Course_Staff_Repository {
    private static $read_scope_depth = 0;
    private static $read_scope_database_refs = [];
    private static $read_scope_availability = [];
    private static $read_scope_relationships = [];

    private const CAPABILITY_COLUMNS = [
        'can_edit_course_content',
        'can_manage_course_staff',
        'can_manage_assessments',
        'can_view_learning_analytics',
        'can_view_participant_identity',
        'can_grade_assessments',
        'can_manage_completion_rules',
        'can_manage_certificates',
        'can_export_learning_data',
    ];

    public static function capability_columns() {
        return self::CAPABILITY_COLUMNS;
    }

    public static function begin_read_scope() {
        if ( 0 === self::$read_scope_depth ) self::clear_read_scope_cache();
        self::$read_scope_depth++;
    }

    public static function end_read_scope() {
        if ( self::$read_scope_depth < 1 ) return;
        self::$read_scope_depth--;
        if ( 0 === self::$read_scope_depth ) self::clear_read_scope_cache();
    }

    private static function clear_read_scope_cache() {
        self::$read_scope_database_refs = [];
        self::$read_scope_availability = [];
        self::$read_scope_relationships = [];
    }

    /**
     * Return a scope-local database key while retaining its object for the
     * scope lifetime, preventing object-ID reuse from crossing connections.
     */
    private function read_scope_database_key() {
        global $wpdb;
        if ( self::$read_scope_depth < 1 || ! isset( $wpdb ) || ! is_object( $wpdb ) ) return null;

        $object_id = spl_object_id( $wpdb );
        if ( ! array_key_exists( $object_id, self::$read_scope_database_refs ) ) {
            self::$read_scope_database_refs[ $object_id ] = $wpdb;
        }

        return serialize( [ $object_id, (string) ( $wpdb->prefix ?? '' ), $this->table_name() ] );
    }

    private static function has_database_error( $wpdb ) {
        return isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error;
    }

    private function relationship_cache_key( $database_key, $course_id, $user_id, $active_only ) {
        return serialize( [
            $database_key,
            absint( $course_id ),
            absint( $user_id ),
            (bool) $active_only,
        ] );
    }

    private function invalidate_scoped_relationships( $course_id, $user_id ) {
        $database_key = $this->read_scope_database_key();
        if ( null === $database_key ) return;

        foreach ( [ false, true ] as $active_only ) {
            $key = $this->relationship_cache_key( $database_key, $course_id, $user_id, $active_only );
            unset( self::$read_scope_relationships[ $key ] );
        }
    }

    public function table_name() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_lms_course_staff';
    }

    public function is_available() {
        global $wpdb;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
            return false;
        }
        $cache_key = $this->read_scope_database_key();
        if ( null !== $cache_key && isset( self::$read_scope_availability[ $cache_key ] ) ) return true;

        $table = $this->table_name();
        $available = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
        if ( $available && null !== $cache_key && ! self::has_database_error( $wpdb ) ) {
            self::$read_scope_availability[ $cache_key ] = true;
        }
        return $available;
    }

	/**
	 * Read a relationship, with an explicit cache-free current lock when requested.
	 *
	 * @param int  $course_id    Exact course.
	 * @param int  $user_id      Exact principal.
	 * @param bool $active_only  Whether only active authority is relevant.
	 * @param bool $for_update   Whether the caller requires a locking current read.
	 * @return array|null Normalized relationship or absent authority.
	 */
	public function get( $course_id, $user_id, $active_only = false, $for_update = false ) {
		global $wpdb;
		$database_key = $for_update ? null : $this->read_scope_database_key();
		$cache_key    = null === $database_key ? null : $this->relationship_cache_key( $database_key, $course_id, $user_id, $active_only );
		if ( null !== $cache_key && array_key_exists( $cache_key, self::$read_scope_relationships ) ) {
			return self::$read_scope_relationships[ $cache_key ];
		}
		if ( ! $this->is_available() ) {
			return null;
		}

		$sql = "SELECT * FROM {$this->table_name()} WHERE course_id = %d AND user_id = %d";
		if ( $active_only ) {
			$sql .= " AND status = 'active'";
		}
		$sql .= ' LIMIT 1' . ( $for_update ? ' FOR UPDATE' : '' );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only this final repository's fixed table and finite status/lock suffixes form SQL; both request IDs are bound.
		$row = $wpdb->get_row( $wpdb->prepare( $sql, absint( $course_id ), absint( $user_id ) ), ARRAY_A );
		$result = $row ? $this->normalize_row( $row ) : null;
		if ( null !== $cache_key && ! self::has_database_error( $wpdb ) ) {
			self::$read_scope_relationships[ $cache_key ] = $result;
		}
		return $result;
	}

    /**
     * Reads the active relationships of several users in one query and keeps them for the current read
     * scope, so the checks that follow for those users read nothing more. Outside a read scope it does nothing.
     */
    public function prime_active( $course_id, array $user_ids ): void {
        global $wpdb;
        $database_key = $this->read_scope_database_key();
        $user_ids = array_values( array_unique( array_map( 'absint', $user_ids ) ) );
        if ( null === $database_key || ! $user_ids || ! $this->is_available() ) return;

        $placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$this->table_name()} WHERE course_id = %d AND status = 'active' AND user_id IN ({$placeholders})",
            array_merge( [ absint( $course_id ) ], $user_ids )
        ), ARRAY_A );
        if ( self::has_database_error( $wpdb ) ) return;

        $found = [];
        foreach ( (array) $rows as $row ) {
            $relationship = $this->normalize_row( $row );
            $found[ (int) $relationship['user_id'] ] = $relationship;
        }
        foreach ( $user_ids as $user_id ) {
            self::$read_scope_relationships[ $this->relationship_cache_key( $database_key, $course_id, $user_id, true ) ] = $found[ $user_id ] ?? null;
        }
    }

    public function list_for_course( $course_id, $include_inactive = false ) {
        global $wpdb;
        if ( ! $this->is_available() ) return [];

        $where = $include_inactive ? '' : " AND cs.status = 'active'";
        $users = isset( $wpdb->users ) ? $wpdb->users : $wpdb->prefix . 'users';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT cs.*,u.display_name,u.user_nicename
             FROM {$this->table_name()} cs
             LEFT JOIN {$users} u ON u.ID = cs.user_id
             WHERE cs.course_id = %d{$where}
             ORDER BY CASE cs.role
                 WHEN 'course_manager' THEN 1
                 WHEN 'instructor' THEN 2
                 WHEN 'teaching_assistant' THEN 3
                 WHEN 'grader' THEN 4
                 WHEN 'analyst' THEN 5
                 ELSE 6 END, u.display_name ASC, cs.id ASC",
            absint( $course_id )
        ), ARRAY_A );

        return array_map( [ $this, 'normalize_row' ], (array) $rows );
    }

    public function capability( $course_id, $user_id, $capability ) {
        if ( ! in_array( $capability, self::CAPABILITY_COLUMNS, true ) ) return false;
        $row = $this->get( $course_id, $user_id, true );
        return $row && ! empty( $row[ $capability ] );
    }

    public function active_manager_count( $course_id, $excluding_user_id = 0 ) {
        global $wpdb;
        if ( ! $this->is_available() ) return 0;
        $sql = "SELECT COUNT(*) FROM {$this->table_name()}
                WHERE course_id = %d AND status = 'active'
                  AND (role = 'course_manager' OR can_manage_course_staff = 1)";
        $args = [ absint( $course_id ) ];
        if ( $excluding_user_id ) {
            $sql .= ' AND user_id <> %d';
            $args[] = absint( $excluding_user_id );
        }
        return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
    }

    public function course_ids_for_user( $user_id, $capability = '' ) {
        global $wpdb;
        if ( ! $this->is_available() ) return [];
        $sql = "SELECT course_id FROM {$this->table_name()} WHERE user_id = %d AND status = 'active'";
        if ( $capability && in_array( $capability, self::CAPABILITY_COLUMNS, true ) ) {
            $sql .= " AND {$capability} = 1";
        }
        $sql .= ' ORDER BY course_id ASC';
        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, absint( $user_id ) ) ) );
    }

    public function save( $course_id, $user_id, array $data ) {
        global $wpdb;
        $this->invalidate_scoped_relationships( $course_id, $user_id );
        if ( ! $this->is_available() ) {
            return new WP_Error( 'course_staff_schema_unavailable', 'Course staff storage is not available.', [ 'status' => 503 ] );
        }

        $course_id = absint( $course_id );
        $user_id = absint( $user_id );
        $allowed = array_merge( [ 'role', 'status', 'receive_notifications', 'created_by' ], self::CAPABILITY_COLUMNS );
        $record = [];
        foreach ( $allowed as $field ) {
            if ( ! array_key_exists( $field, $data ) ) continue;
            if ( in_array( $field, self::CAPABILITY_COLUMNS, true ) || in_array( $field, [ 'receive_notifications', 'created_by' ], true ) ) {
                $record[ $field ] = 'created_by' === $field ? absint( $data[ $field ] ) : ( empty( $data[ $field ] ) ? 0 : 1 );
            } else {
                $record[ $field ] = sanitize_key( (string) $data[ $field ] );
            }
        }

        $existing = $this->get( $course_id, $user_id, false );
        if ( $existing ) {
            unset( $record['created_by'] );
            if ( $record ) {
                $this->invalidate_scoped_relationships( $course_id, $user_id );
                $record['updated_at'] = gmdate( 'Y-m-d H:i:s' );
                if ( false === $wpdb->update(
                    $this->table_name(),
                    $record,
                    [ 'course_id' => $course_id, 'user_id' => $user_id ]
                ) ) {
                    return new WP_Error( 'course_staff_save_failed', 'Could not update the course staff relationship.', [ 'status' => 500 ] );
                }
            }
        } else {
            $record = array_merge( [
                'course_id' => $course_id,
                'user_id' => $user_id,
                'role' => 'instructor',
                'status' => 'active',
            ], $record );
            $this->invalidate_scoped_relationships( $course_id, $user_id );
            $record += array( 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
            if ( false === $wpdb->insert( $this->table_name(), $record ) ) {
                return new WP_Error( 'course_staff_save_failed', 'Could not create the course staff relationship.', [ 'status' => 500 ] );
            }
        }

        return $this->get( $course_id, $user_id, false );
    }

    public function deactivate( $course_id, $user_id ) {
        global $wpdb;
        $this->invalidate_scoped_relationships( $course_id, $user_id );
        if ( ! $this->is_available() ) return false;
        $this->invalidate_scoped_relationships( $course_id, $user_id );
        return false !== $wpdb->update(
            $this->table_name(),
            [ 'status' => 'inactive', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ],
            [ 'course_id' => absint( $course_id ), 'user_id' => absint( $user_id ) ]
        );
    }

    public function normalize_row( $row ) {
        $row = (array) $row;
        foreach ( [ 'id', 'course_id', 'user_id', 'created_by' ] as $field ) {
            if ( array_key_exists( $field, $row ) ) $row[ $field ] = (int) $row[ $field ];
        }
        foreach ( array_merge( self::CAPABILITY_COLUMNS, [ 'receive_notifications' ] ) as $field ) {
            if ( array_key_exists( $field, $row ) ) $row[ $field ] = ! empty( $row[ $field ] );
        }
        return $row;
    }
}
