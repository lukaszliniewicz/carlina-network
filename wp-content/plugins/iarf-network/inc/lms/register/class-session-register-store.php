<?php
/**
 * Storage of attendance registers: one register for each dated session of a course, and one mark for each person a
 * register names. Who may take a register and how a save is checked belong to IARF_LMS_Session_Register_Service.
 *
 * Writes and the reads that feed the register screens throw RuntimeException when the database fails. The readers that
 * other screens use (learning record, participant detail, rollup recomputation) treat a site without the tables as a
 * site with no marks, and never create the tables.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_LMS_Session_Register_Store {
    const DB_VERSION = '1.0.0';
    const OPTION     = 'iarf_lms_session_register_db_version';

    /** @var array<string,bool> Tables seen to exist in this request. Only positive answers are kept. */
    private static $present = [];

    public static function register_hooks() {
        add_action( 'init', array( __CLASS__, 'install_schema' ), 6 );
    }

    public static function registers_table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_lms_registers';
    }

    public static function marks_table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_lms_register_marks';
    }

    public static function install_schema() {
        if ( get_option( self::OPTION ) === self::DB_VERSION ) return;

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $registers       = self::registers_table();
        $marks           = self::marks_table();
        $charset_collate = $wpdb->get_charset_collate();

        dbDelta( "CREATE TABLE {$registers} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            course_id bigint(20) unsigned NOT NULL,
            session_id bigint(20) unsigned NOT NULL,
            title varchar(255) NOT NULL DEFAULT '',
            session_start datetime NOT NULL,
            planned_minutes int(10) unsigned NOT NULL DEFAULT 60,
            revision int(10) unsigned NOT NULL DEFAULT 1,
            taken_by bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY course_session (course_id, session_id)
        ) {$charset_collate};" );

        dbDelta( "CREATE TABLE {$marks} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            register_id bigint(20) unsigned NOT NULL,
            course_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            present tinyint(1) unsigned NOT NULL DEFAULT 0,
            minutes int(10) unsigned NOT NULL DEFAULT 0,
            typed_minutes int(10) unsigned NOT NULL DEFAULT 0,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY register_user (register_id, user_id),
            KEY course_user (course_id, user_id),
            KEY user_id (user_id)
        ) {$charset_collate};" );

        if ( self::available() ) {
            update_option( self::OPTION, self::DB_VERSION, false );
        } else {
            error_log( 'iarf-network: session register schema installation failed.' );
        }
    }

    /** True when both register tables exist. A positive answer is kept for the rest of the request. */
    public static function available() {
        global $wpdb;
        foreach ( array( self::registers_table(), self::marks_table() ) as $table ) {
            if ( ! empty( self::$present[ $table ] ) ) continue;
            $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
            if ( $found !== $table ) return false;
            self::$present[ $table ] = true;
        }
        return true;
    }

    /** Forgets the answers kept for this request, so a table created or dropped later is seen again. */
    public static function forget_availability() {
        self::$present = array();
    }

    /** Every register of a course, ordered by start and then id. */
    public static function registers_of_course( $course_id ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::registers_table() . ' WHERE course_id = %d ORDER BY session_start ASC, id ASC',
            (int) $course_id
        ), ARRAY_A );
        self::read_checked();
        return is_array( $rows ) ? $rows : array();
    }

    /** The register of one session of a course, or null. Locks the row when asked, for a save or a delete. */
    public static function register_for_session( $course_id, $session_id, $lock = false ) {
        global $wpdb;
        $sql = $wpdb->prepare(
            'SELECT * FROM ' . self::registers_table() . ' WHERE course_id = %d AND session_id = %d',
            (int) $course_id,
            (int) $session_id
        );
        if ( $lock ) $sql .= ' FOR UPDATE';
        $row = $wpdb->get_row( $sql, ARRAY_A );
        self::read_checked();
        return is_array( $row ) ? $row : null;
    }

    public static function insert_register( array $row ) {
        global $wpdb;
        self::write_checked( $wpdb->insert( self::registers_table(), $row ) );
        return (int) $wpdb->insert_id;
    }

    public static function update_register( $register_id, array $changes ) {
        global $wpdb;
        self::write_checked( $wpdb->update( self::registers_table(), $changes, array( 'id' => (int) $register_id ) ) );
    }

    public static function delete_register( $register_id ) {
        global $wpdb;
        self::write_checked( $wpdb->delete( self::registers_table(), array( 'id' => (int) $register_id ) ) );
    }

    /** The marks of one register keyed by user id: id, present (bool) and minutes. Locks the rows when asked. */
    public static function marks_of_register( $register_id, $lock = false ) {
        global $wpdb;
        $sql = $wpdb->prepare(
            'SELECT id, user_id, present, minutes FROM ' . self::marks_table() . ' WHERE register_id = %d ORDER BY user_id ASC',
            (int) $register_id
        );
        if ( $lock ) $sql .= ' FOR UPDATE';
        $rows = $wpdb->get_results( $sql, ARRAY_A );
        self::read_checked();
        $marks = array();
        foreach ( (array) $rows as $row ) {
            $marks[ (int) $row['user_id'] ] = array(
                'id'      => (int) $row['id'],
                'present' => 1 === (int) $row['present'],
                'minutes' => (int) $row['minutes'],
            );
        }
        return $marks;
    }

    /** Which of the given users have a mark in the register. */
    public static function marked_user_ids( $register_id, array $user_ids ) {
        global $wpdb;
        $user_ids = self::int_list( $user_ids );
        if ( ! $user_ids ) return array();
        $ids = $wpdb->get_col( $wpdb->prepare(
            'SELECT user_id FROM ' . self::marks_table() . ' WHERE register_id = %d AND user_id IN (' . self::placeholders( $user_ids ) . ')',
            array_merge( array( (int) $register_id ), $user_ids )
        ) );
        self::read_checked();
        return array_map( 'intval', (array) $ids );
    }

    public static function insert_mark( array $row ) {
        global $wpdb;
        self::write_checked( $wpdb->insert( self::marks_table(), $row ) );
    }

    public static function update_mark( $mark_id, array $changes ) {
        global $wpdb;
        self::write_checked( $wpdb->update( self::marks_table(), $changes, array( 'id' => (int) $mark_id ) ) );
    }

    /** Removes marks by their ids. */
    public static function delete_marks( array $mark_ids ) {
        $mark_ids = self::int_list( $mark_ids );
        if ( ! $mark_ids ) return;
        global $wpdb;
        self::write_checked( $wpdb->query( $wpdb->prepare(
            'DELETE FROM ' . self::marks_table() . ' WHERE id IN (' . self::placeholders( $mark_ids ) . ')',
            $mark_ids
        ) ) );
    }

    /** Removes every mark of a register, whatever the person's state. */
    public static function delete_marks_of_register( $register_id ) {
        global $wpdb;
        self::write_checked( $wpdb->query( $wpdb->prepare(
            'DELETE FROM ' . self::marks_table() . ' WHERE register_id = %d',
            (int) $register_id
        ) ) );
    }

    /** Per register of a course: the marks it holds and how many of them are present. */
    public static function counts_by_register( $course_id ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT register_id, COUNT(*) AS marked, SUM(CASE WHEN present = 1 THEN 1 ELSE 0 END) AS present
             FROM ' . self::marks_table() . ' WHERE course_id = %d GROUP BY register_id',
            (int) $course_id
        ), ARRAY_A );
        self::read_checked();
        $counts = array();
        foreach ( (array) $rows as $row ) {
            $counts[ (int) $row['register_id'] ] = array( 'marked' => (int) $row['marked'], 'present' => (int) $row['present'] );
        }
        return $counts;
    }

    /**
     * What one person's marks in a course add up to: the number of marks, of registers they appear in, of present
     * marks, and the minutes of the present ones. All zero when the tables are not there yet.
     */
    public static function mark_totals( $course_id, $user_id ) {
        global $wpdb;
        $totals = array( 'marks' => 0, 'sessions' => 0, 'present' => 0, 'minutes' => 0 );
        if ( ! self::available() ) return $totals;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT COUNT(*) AS marks, COUNT(DISTINCT register_id) AS sessions,
                    SUM(CASE WHEN present = 1 THEN 1 ELSE 0 END) AS present,
                    SUM(CASE WHEN present = 1 THEN minutes ELSE 0 END) AS minutes
             FROM ' . self::marks_table() . ' WHERE course_id = %d AND user_id = %d',
            (int) $course_id,
            (int) $user_id
        ), ARRAY_A );
        self::read_checked();
        if ( ! is_array( $row ) ) return $totals;
        return array(
            'marks'    => (int) $row['marks'],
            'sessions' => (int) $row['sessions'],
            'present'  => (int) $row['present'],
            'minutes'  => (int) $row['minutes'],
        );
    }

    /**
     * What the given users' marks in a course hold: the minutes of the present ones, and the total typed by hand that the
     * first mark took the place of. A user without a mark is absent from the answer.
     *
     * @return array<int,array{minutes:int,typed:int}>
     */
    public static function marks_by_user( $course_id, array $user_ids ) {
        global $wpdb;
        $user_ids = self::int_list( $user_ids );
        if ( ! $user_ids ) return array();
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT user_id, SUM(CASE WHEN present = 1 THEN minutes ELSE 0 END) AS total, MAX(typed_minutes) AS typed
             FROM ' . self::marks_table() . '
             WHERE course_id = %d AND user_id IN (' . self::placeholders( $user_ids ) . ') GROUP BY user_id',
            array_merge( array( (int) $course_id ), $user_ids )
        ), ARRAY_A );
        self::read_checked();
        $marks = array();
        foreach ( (array) $rows as $row ) $marks[ (int) $row['user_id'] ] = array( 'minutes' => (int) $row['total'], 'typed' => (int) $row['typed'] );
        return $marks;
    }

    /** The enrolments of the given users in a course, keyed by user id, with the fields a rollup write needs. */
    public static function enrollments_of_users( $course_id, array $user_ids ) {
        global $wpdb;
        $user_ids = self::int_list( $user_ids );
        if ( ! $user_ids ) return array();
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT id, course_id, user_id FROM ' . $wpdb->prefix . 'iarf_lms_enrollment
             WHERE course_id = %d AND user_id IN (' . self::placeholders( $user_ids ) . ')',
            array_merge( array( (int) $course_id ), $user_ids )
        ), ARRAY_A );
        self::read_checked();
        $enrollments = array();
        foreach ( (array) $rows as $row ) {
            $enrollments[ (int) $row['user_id'] ] = array(
                'id'        => (int) $row['id'],
                'course_id' => (int) $row['course_id'],
                'user_id'   => (int) $row['user_id'],
            );
        }
        return $enrollments;
    }

    /** The stored live minutes of the participant rollups of the given enrolments, keyed by enrolment id. */
    public static function live_minutes_of_enrollments( array $enrollment_ids ) {
        global $wpdb;
        $enrollment_ids = self::int_list( $enrollment_ids );
        if ( ! $enrollment_ids ) return array();
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT enrollment_id, live_minutes_attended FROM ' . $wpdb->prefix . 'iarf_lms_participant_rollups
             WHERE enrollment_id IN (' . self::placeholders( $enrollment_ids ) . ')',
            $enrollment_ids
        ), ARRAY_A );
        self::read_checked();
        $minutes = array();
        foreach ( (array) $rows as $row ) $minutes[ (int) $row['enrollment_id'] ] = (int) $row['live_minutes_attended'];
        return $minutes;
    }

    /**
     * Stores new live minutes on the rollups of several enrolments in one statement, stamping updated_at on each row it
     * changes. The caller passes only the rows that differ.
     *
     * @param array<int,int> $minutes Enrolment id to minutes.
     */
    public static function set_live_minutes( array $minutes, $now ) {
        if ( ! $minutes ) return;
        global $wpdb;
        $case = array();
        $args = array();
        foreach ( $minutes as $enrollment_id => $value ) {
            $case[] = 'WHEN %d THEN %d';
            array_push( $args, (int) $enrollment_id, (int) $value );
        }
        $ids = array_map( 'intval', array_keys( $minutes ) );
        $args[] = (string) $now;
        $args   = array_merge( $args, $ids );
        self::write_checked( $wpdb->query( $wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'iarf_lms_participant_rollups
             SET live_minutes_attended = CASE enrollment_id ' . implode( ' ', $case ) . ' ELSE live_minutes_attended END,
                 updated_at = %s
             WHERE enrollment_id IN (' . self::placeholders( $ids ) . ')',
            $args
        ) ) );
    }

    /**
     * The sessions a person has a mark in, for the learning record: session, title, start (an ISO 8601 UTC string), present
     * and minutes, by start. Empty when there are no marks or no tables.
     */
    public static function attendance_of_user( $course_id, $user_id ) {
        global $wpdb;
        if ( ! self::available() ) return array();
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT r.session_id, r.title, r.session_start, m.present, m.minutes
             FROM ' . self::marks_table() . ' m
             INNER JOIN ' . self::registers_table() . ' r ON r.id = m.register_id
             WHERE m.course_id = %d AND m.user_id = %d
             ORDER BY r.session_start ASC, r.session_id ASC',
            (int) $course_id,
            (int) $user_id
        ), ARRAY_A );
        self::read_checked();
        $attendance = array();
        foreach ( (array) $rows as $row ) {
            $attendance[] = array(
                'session_id' => (int) $row['session_id'],
                'title'      => (string) $row['title'],
                'start'      => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $row['session_start'] . ' UTC' ) ),
                'present'    => 1 === (int) $row['present'],
                'minutes'    => (int) $row['minutes'],
            );
        }
        return $attendance;
    }

    /** The display names of the given users, keyed by id. A user who does not exist is absent. */
    public static function display_names( array $user_ids ) {
        global $wpdb;
        $user_ids = self::int_list( $user_ids );
        if ( ! $user_ids ) return array();
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT ID, display_name FROM ' . $wpdb->users . ' WHERE ID IN (' . self::placeholders( $user_ids ) . ')',
            $user_ids
        ), ARRAY_A );
        self::read_checked();
        $names = array();
        foreach ( (array) $rows as $row ) $names[ (int) $row['ID'] ] = (string) $row['display_name'];
        return $names;
    }

    /** Throws when a read reports a database error, so that a failed read is never taken for an empty register. */
    public static function read_checked() {
        global $wpdb;
        if ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) {
            throw new RuntimeException( 'The attendance registers could not be read.' );
        }
    }

    private static function write_checked( $result ) {
        global $wpdb;
        if ( false === $result || ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) ) {
            throw new RuntimeException( 'The attendance registers could not be written.' );
        }
    }

    private static function int_list( array $values ) {
        return array_values( array_unique( array_map( 'intval', $values ) ) );
    }

    private static function placeholders( array $values ) {
        return implode( ',', array_fill( 0, count( $values ), '%d' ) );
    }
}
