<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The deadline of an attempt in progress, moved along with the published due date.
 *
 * A due date that moves later moves the deadline with it, never past the
 * attempt's own time limit and never earlier than the deadline the attempt
 * already has. A removed date frees the attempt from the date and keeps its
 * time limit. An attempt that began with no deadline never gets one.
 */
final class IARF_LMS_Assessment_Deadlines {
    /** A save this close to its deadline, or past it, asks the published version for the current date. */
    public const NEAR_SECONDS = 900;

    private $attempts;

    public function __construct( $attempts = null ) {
        $this->attempts = $attempts ?: new IARF_LMS_Assessment_Attempt_Repository();
    }

    public static function register_hooks() {
        add_action( 'iarf_lms_course_revision_published', [ __CLASS__, 'handle_published' ], 30 );
    }

    /** A new version of the course is live: the attempts in progress follow its dates. */
    public static function handle_published( $course_id ) {
        ( new self() )->refresh_course( (int) $course_id );
    }

    /**
     * The UTC deadline (Y-m-d H:i:s) that an attempt should have, given the due
     * date its placement has in the published version, or null for none.
     *
     * Only an attempt in progress moves; any other keeps the deadline it has.
     */
    public static function deadline_for( array $attempt, $published_due_at ): ?string {
        $own = '' === (string) ( $attempt['server_deadline_at'] ?? '' ) ? null : (string) $attempt['server_deadline_at'];
        if ( null === $own || 'in_progress' !== (string) ( $attempt['status'] ?? '' ) ) return $own;
        $own_ts   = strtotime( $own . ' UTC' );
        $minutes  = (int) ( $attempt['attempt_snapshot']['policy']['time_limit_minutes'] ?? 0 );
        $limit_ts = null;
        if ( $minutes > 0 ) {
            $started_ts = '' === (string) ( $attempt['started_at'] ?? '' ) ? false : strtotime( $attempt['started_at'] . ' UTC' );
            // A time limit that cannot be read is not dropped: the deadline stays where it is.
            if ( false === $started_ts ) return $own;
            $limit_ts = $started_ts + 60 * $minutes;
        }
        $due = trim( (string) ( $published_due_at ?? '' ) );
        if ( '' === $due ) {
            // The date is gone: only the time limit still applies, and never less than the deadline the attempt has.
            return null === $limit_ts ? null : gmdate( 'Y-m-d H:i:s', max( $own_ts, $limit_ts ) );
        }
        $due_ts = strtotime( $due . ' UTC' );
        if ( false === $due_ts ) return $own;
        $deadline = max( $own_ts, $due_ts );
        if ( null !== $limit_ts ) $deadline = min( $deadline, max( $own_ts, $limit_ts ) );
        return gmdate( 'Y-m-d H:i:s', $deadline );
    }

    /**
     * Brings the deadline of an attempt up to the published date and returns the
     * attempt as it now stands. The published version is read when the attempt
     * was just opened, or when its deadline is near or past; a save far from its
     * deadline cannot be affected by a date, so it reads nothing.
     *
     * The move is one conditional write that does not change the attempt's
     * revision. When another writer has moved the deadline first, the stored
     * attempt is read back and returned.
     */
    public function refresh( array $attempt, bool $opened = false ): array {
        $own = (string) ( $attempt['server_deadline_at'] ?? '' );
        if ( '' === $own || 'in_progress' !== (string) ( $attempt['status'] ?? '' ) ) return $attempt;
        if ( ! $opened && strtotime( $own . ' UTC' ) - self::NEAR_SECONDS > time() ) return $attempt;
        $due = $this->published_due_at( (int) $attempt['course_id'], (int) $attempt['assessment_placement_id'] );
        if ( false === $due ) return $attempt;
        $target = self::deadline_for( $attempt, $due );
        if ( $target === $own ) return $attempt;
        if ( $this->attempts->move_deadline( (int) $attempt['id'], $own, $target ) ) {
            $attempt['server_deadline_at'] = $target;
            return $attempt;
        }
        return $this->attempts->get( (int) $attempt['course_id'], (int) $attempt['id'] ) ?? $attempt;
    }

    /**
     * Moves every attempt in progress of a course to the deadline its placement now
     * has in the published version. Returns how many moved, or null when the attempts
     * could not be read. Then nothing moved, and the next read of each attempt brings
     * its deadline up to date.
     */
    public function refresh_course( $course_id ): ?int {
        $course_id = (int) $course_id;
        $dues      = $this->published_due_dates( $course_id );
        if ( ! $dues ) return 0;
        $attempts = $this->attempts->in_progress_with_deadline( $course_id );
        if ( null === $attempts ) return null;
        $moved = 0;
        foreach ( $attempts as $attempt ) {
            $placement_id = (int) $attempt['assessment_placement_id'];
            if ( ! array_key_exists( $placement_id, $dues ) ) continue;
            $own    = (string) $attempt['server_deadline_at'];
            $target = self::deadline_for( $attempt, $dues[ $placement_id ] );
            if ( $target !== $own && $this->attempts->move_deadline( (int) $attempt['id'], $own, $target ) ) ++$moved;
        }
        return $moved;
    }

    /** The due date the published version gives a placement; false when the version does not list the placement. */
    private function published_due_at( $course_id, $placement_id ) {
        $dues = $this->published_due_dates( $course_id );
        return array_key_exists( $placement_id, $dues ) ? $dues[ $placement_id ] : false;
    }

    /** Placement ID to its due date in the published version, null for none. Empty when nothing is published. */
    private function published_due_dates( $course_id ): array {
        $snapshot   = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( (int) $course_id );
        $placements = is_array( $snapshot ) ? ( $snapshot['learning_operations']['placements'] ?? [] ) : [];
        $dues       = [];
        foreach ( (array) $placements as $placement ) {
            if ( ! is_array( $placement ) ) continue;
            $dues[ (int) ( $placement['id'] ?? 0 ) ] = ( $placement['due_at'] ?? '' ) ?: null;
        }
        return $dues;
    }
}
