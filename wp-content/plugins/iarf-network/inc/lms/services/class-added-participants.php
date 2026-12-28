<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The participants of one course whom somebody else added, and what that means for their email address.
 *
 * A member who enrols shares their address with the course team. A member who was added did not decide that, so the team
 * does not see it: otherwise a course manager could read anybody's address by adding them. Site administrators see it.
 */
final class IARF_LMS_Added_Participants {
    private const EVENT = 'participant_added';

    private bool $sees_every_address;
    /** @var array<int, true>|null Keyed by user; null when they could not be read, and then no address is shown. */
    private ?array $added;

    public function __construct( int $course_id, int $viewer_id ) {
        $this->sees_every_address = user_can( $viewer_id, 'manage_options' );
        $this->added              = self::read( $course_id );
    }

    /** Part of the enrolment's own transaction: without this record nobody is added. */
    public static function record( int $course_id, int $enrollment_id, int $added_by ): bool {
        return $enrollment_id > 0 && IARF_LMS_Learning_Audit_Service::record(
            self::EVENT, $course_id, 'enrollment', $enrollment_id, [ 'status' => 'active' ], '', null, null, $added_by
        );
    }

    public function was_added( int $user_id ): bool {
        return isset( $this->added[ $user_id ] );
    }

    /** The address as this viewer may see it: empty when it is kept from them. */
    public function address( int $user_id, string $email ): string {
        return $this->sees_every_address || ( null !== $this->added && ! isset( $this->added[ $user_id ] ) ) ? $email : '';
    }

    /** The same rule as a condition, so that a search does not find somebody by an address it may not show. */
    public function shown_sql( string $user_column ): string {
        if ( $this->sees_every_address || [] === $this->added ) return '1=1';
        if ( null === $this->added ) return '1=0';
        return $user_column . ' NOT IN (' . implode( ',', array_keys( $this->added ) ) . ')';
    }

    /** @return array<int, true>|null */
    private static function read( int $course_id ): ?array {
        global $wpdb;
        $events = $wpdb->prefix . 'iarf_lms_learning_audit_events';
        // A site without the table has nobody who was added, because the addition could not have been recorded.
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $events ) ) !== $events ) {
            return '' === (string) $wpdb->last_error ? [] : null;
        }
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT e.user_id FROM {$events} a
             INNER JOIN {$wpdb->prefix}iarf_lms_enrollment e ON e.id = a.target_id AND e.course_id = a.course_id
             WHERE a.course_id = %d AND a.target_type = 'enrollment' AND a.event_type = %s",
            $course_id,
            self::EVENT
        ) );
        return '' === (string) $wpdb->last_error ? array_fill_keys( array_map( 'intval', $ids ), true ) : null;
    }
}
