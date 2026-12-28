<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-publication-notification-policy.php';
require_once __DIR__ . '/class-calendar-image-intent.php';
require_once __DIR__ . '/class-zoom-historical-meeting-policy.php';
if ( ! class_exists( 'IARF_LMS_Published_Calendar_Image_Service' ) ) {
	require_once __DIR__ . '/class-published-calendar-image-service.php';
}

final class IARF_LMS_Course_Publication_Integration_Service {
    /** Calendar categories for course sessions and webinars: an array with the keys session and webinar, 0 when unset. */
    public const CALENDAR_CATEGORIES_OPTION = 'iarf_cal_course_categories';
    /** Organiser names mapped to organiser types; a course whose organisers match none is typed other. */
    public const CALENDAR_ORGANISERS_OPTION = 'iarf_cal_course_organiser_types';

    /** @var callable(mixed): (object|null) */
    private $course_reader;

    /** The calendar category a course session (or a webinar) is published under; 0 when the site has not set one. */
    public static function calendar_category_id( string $type ): int {
        $categories = get_option( self::CALENDAR_CATEGORIES_OPTION, [] );
        $key = 'webinar' === $type ? 'webinar' : 'session';
        return is_array( $categories ) ? (int) ( $categories[ $key ] ?? 0 ) : 0;
    }

    /** The organiser type a course is published with: the type of the first organiser the site maps, otherwise other. */
    public static function calendar_organiser_type( array $organiser_names ): string {
        $mapping = get_option( self::CALENDAR_ORGANISERS_OPTION, [] );
        if ( is_array( $mapping ) ) {
            foreach ( $organiser_names as $name ) {
                if ( is_string( $name ) && is_string( $mapping[ $name ] ?? null ) && '' !== $mapping[ $name ] ) {
                    return $mapping[ $name ];
                }
            }
        }
        return 'other';
    }

    /**
     * @param callable(mixed): (object|null) $course_reader Canonical course record reader.
     */
    public function __construct( callable $course_reader ) {
        $this->course_reader = $course_reader;
    }

    /** Trust only the exact request object during one internal Calendar dispatch. */
    private function dispatch_bound_calendar_request( WP_REST_Request $request, array $policy ) {
        $bound = IARF_LMS_Publication_Notification_Policy::bind_request( $request, $policy );
        if ( is_wp_error( $bound ) ) return $bound;
        try {
            return IARF_Events_Service::dispatch_request( $request );
        } finally {
            IARF_LMS_Publication_Notification_Policy::unbind_request( $request );
        }
    }

    /**
     * Read the course through its canonical facade without changing the supplied identifier.
     *
     * @param mixed $course_id
     * @return object|null
     */
    private function get_course_record( $course_id ) {
        return call_user_func( $this->course_reader, $course_id );
    }

    /** Author-facing publication preflight refusal naming the session it blocks. */
    private function publication_preflight_error( $code, $item ) {
        $title = is_object( $item ) ? (string) ( $item->title ?? '' ) : '';
        $label = '' !== trim( $title ) ? '“' . $title . '”' : 'This session';
        if ( 'zoom_start_time_required' === $code ) {
            $message = $label . ' has a generated Zoom meeting but no start time. Give it a time, or switch generated Zoom off for this session.';
        } elseif ( 'calendar_sessions_required' === $code ) {
            $message = $label . ' is listed on the calendar as a repeated session but none of its occurrences has a start time. Give at least one occurrence a time, or take it off the calendar.';
        } else {
            $message = $label . ' is listed on the calendar but has no start time. Give it a time, or take it off the calendar.';
        }
        return new WP_Error( $code, $message, [
            'status' => 422,
            'syllabus_id' => is_object( $item ) ? (int) ( $item->id ?? 0 ) : 0,
            'title' => $title,
        ] );
    }
    private function calendar_source_payload( $course, $syllabus_id, $candidate_snapshot = null ) {
        $service = new IARF_LMS_Contributor_Service();
        $relationships = is_array( $candidate_snapshot )
            ? (array) ( $candidate_snapshot['course_relationships'] ?? [ 'contributors' => [], 'organisers' => [] ] )
            : $service->get_for_course( (int) $course->id );
        $relationships['contributors'] = array_values( (array) ( $relationships['contributors'] ?? [] ) );
        $relationships['organisers'] = array_values( (array) ( $relationships['organisers'] ?? [] ) );
        $organiser_names = array_values( array_filter( array_map( static function ( $row ) {
            return $row['name'] ?? '';
        }, $relationships['organisers'] ) ) );
        if ( is_array( $candidate_snapshot ) ) {
            $syllabus_relationships = (array) ( $candidate_snapshot['syllabus_relationships'] ?? [] );
            $assigned = array_values( (array) ( $syllabus_relationships[(int) $syllabus_id] ?? $syllabus_relationships[(string) (int) $syllabus_id] ?? [] ) );
            if ( ! $assigned ) $assigned = $relationships['contributors'];
            $contributors = array_map( static function ( $row ) {
                return [
                    'library_author_id' => (int) ( $row['library_author_id'] ?? 0 ),
                    'role' => (string) ( $row['role'] ?? '' ),
                    'name' => (string) ( $row['name'] ?? $row['display_name'] ?? '' ),
                    'photo_url' => (string) ( $row['photo_url'] ?? '' ),
                    'bio' => (string) ( $row['bio'] ?? '' ),
                    'profile_url' => (string) ( $row['profile_url'] ?? '' ),
                    'network_profile_url' => (string) ( $row['network_profile_url'] ?? '' ),
                ];
            }, $assigned );
        } else {
            $contributors = $service->calendar_snapshot( (int) $course->id, (int) $syllabus_id );
        }
        // The Calendar source revision describes this event's source-owned
        // fields, not an unrelated LMS media/content revision. Keeping the
        // latter out lets recording-only publications reuse the full payload
        // hash and avoid a needless Calendar PUT.
        $revision_data = [
            'course_id' => (int) $course->id,
            'syllabus_id' => (int) $syllabus_id,
            'organisers' => $organiser_names,
            'contributors' => $contributors,
        ];

        return [
            'organiser_type' => self::calendar_organiser_type( $organiser_names ),
            'organiser_detail' => implode( ', ', $organiser_names ),
            'organisers' => $organiser_names,
            'contributors' => $contributors,
            'source_type' => 'iarf_lms',
            'source_id' => (int) $course->id,
            'source_sub_id' => (int) $syllabus_id,
            'source_revision' => hash( 'sha256', wp_json_encode( $revision_data ) ),
            'source_sync' => true,
        ];
    }

    /**
     * Hide the course's sessions that have not started, as its withdrawal does, and a series that has begun
     * but still has sessions to come. The calendar lists and sends reminders only for approved events, so a
     * hidden session's reminders wait with it.
     *
     * @param object $database  Transaction connection the withdrawal writes through.
     * @param int    $course_id Course whose sessions are hidden.
     * @return int|false Rows changed, or false on a database error.
     */
    public static function hide_course_sessions( $database, $course_id ) {
        return self::set_course_session_status( $database, (int) $course_id, 'approved', 'lms_hidden', true );
    }

    /**
     * Show again the sessions that hide_course_sessions() hid, with their ids and reminders. Sessions an
     * editor set aside under another status keep it.
     *
     * @param object $database  Transaction connection the publication writes through.
     * @param int    $course_id Course whose sessions are shown again.
     * @return int|false Rows changed, or false on a database error.
     */
    public static function restore_course_sessions( $database, $course_id ) {
        return self::set_course_session_status( $database, (int) $course_id, 'lms_hidden', 'approved', false );
    }

    /** Move the course's LMS-owned calendar events from one status to another. */
    private static function set_course_session_status( $database, int $course_id, string $from, string $to, bool $future_only ) {
        if ( $course_id < 1 ) return 0;
        $events = $database->prefix . 'iarf_cal_events';
        if ( ! $future_only ) {
            return $database->query( $database->prepare(
                "UPDATE %i SET status = %s, updated_at = UTC_TIMESTAMP() WHERE status = %s AND source_type = 'iarf_lms' AND source_id = %d",
                $events,
                $to,
                $from,
                $course_id
            ) );
        }
        // DISTINCT keeps the inner list a table of its own, which MySQL needs to read the table it updates.
        return $database->query( $database->prepare(
            "UPDATE %i SET status = %s, updated_at = UTC_TIMESTAMP() WHERE status = %s AND source_type = 'iarf_lms' AND source_id = %d
             AND ( start_date > UTC_TIMESTAMP() OR id IN ( SELECT parent_id FROM (
                SELECT DISTINCT parent_id FROM %i
                WHERE status = %s AND source_type = 'iarf_lms' AND source_id = %d AND parent_id > 0 AND start_date > UTC_TIMESTAMP()
             ) AS upcoming ) )",
            $events,
            $to,
            $from,
            $course_id,
            $events,
            $from,
            $course_id
        ) );
    }

    /** Validate structural requirements and provider health before publication. */
    public function validate_publication_integrations( $course_id, $candidate_snapshot = null, $zoom_policy = 'required' ) {
        global $wpdb;
        $zoom_policy = in_array( (string) $zoom_policy, [ 'required', 'defer' ], true ) ? (string) $zoom_policy : 'required';
        $course = is_array( $candidate_snapshot ) && ! empty( $candidate_snapshot['course'] )
            ? (object) $candidate_snapshot['course']
            : $this->get_course_record( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( (int) ( $course->id ?? 0 ) !== (int) $course_id ) return new WP_Error( 'publication_snapshot_course_mismatch', 'The immutable candidate belongs to another course.', [ 'status' => 409 ] );
        $rows = is_array( $candidate_snapshot )
            ? array_map( static function ( $row ) { return (object) $row; }, array_values( (array) ( $candidate_snapshot['syllabus'] ?? [] ) ) )
            : $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d", $course_id ) );
        $previous_rows = [];
        if ( is_array( $candidate_snapshot ) && class_exists( 'IARF_LMS_Publication_Service' ) ) {
            $published = ( new IARF_LMS_Publication_Service() )->get_last_published_snapshot( (int) $course_id );
            $previous_rows = array_map( static function ( $row ) { return (object) $row; }, array_values( (array) ( $published['syllabus'] ?? [] ) ) );
        }
        if ( is_array( $candidate_snapshot ) ) {
            $foreign = $this->assert_candidate_zoom_numbers_published( $rows, $previous_rows );
            if ( is_wp_error( $foreign ) ) return $foreign;
        }
        $needs_zoom = false;
        foreach ( $rows as $item ) {
            if ( ( $item->zoom_mode ?? 'none' ) === 'generated' ) {
                $needs_zoom = true;
                if ( empty( $item->start_date ) ) return $this->publication_preflight_error( 'zoom_start_time_required', $item );
                if ( empty( $item->zoom_meeting_id ) && strtotime( $item->start_date . ' UTC' ) <= time() ) return new WP_Error( 'zoom_not_created_for_past_session', 'A new Zoom meeting cannot be created for a past session.' );
            }
            if ( empty( $item->parent_id ) && ! empty( $item->publish_to_calendar ) ) {
                $children = array_filter( $rows, function( $candidate ) use ( $item ) { return (int) $candidate->parent_id === (int) $item->id; } );
                if ( ! $children && empty( $item->start_date ) ) return $this->publication_preflight_error( 'calendar_start_required', $item );
                if ( $children && ! array_filter( $children, function( $child ) { return ! empty( $child->start_date ); } ) ) return $this->publication_preflight_error( 'calendar_sessions_required', $item );
            }
        }
        if ( ! $needs_zoom ) {
            foreach ( $previous_rows as $item ) {
                if ( ! empty( $item->zoom_meeting_id ) ) {
                    $needs_zoom = true;
                    break;
                }
            }
        }
        $zoom = [ 'required' => $needs_zoom, 'policy' => $zoom_policy, 'healthy' => null, 'deferred' => false ];
        $warnings = [];
        if ( $needs_zoom ) {
            $health = class_exists( 'IARF_LMS_Zoom_Service' )
                ? ( new IARF_LMS_Zoom_Service() )->preflight()
                : new WP_Error( 'zoom_auth_required', 'The Zoom integration service is unavailable.', [
                    'status' => 503,
                    'retryable' => false,
                    'integration' => 'zoom',
                    'remediation' => 'Restore the Zoom integration service, or explicitly use zoom_policy=defer.',
                ] );
            if ( is_wp_error( $health ) ) {
                if ( 'defer' !== $zoom_policy ) return $health;
                $candidate_rows = [];
                foreach ( $rows as $candidate ) $candidate_rows[(int) ( $candidate->id ?? 0 )] = $candidate;
                foreach ( $previous_rows as $previous ) {
                    $previous_id = (int) ( $previous->id ?? 0 );
                    if ( $previous_id <= 0 || empty( $previous->zoom_meeting_id ) ) continue;
                    $candidate = $candidate_rows[$previous_id] ?? null;
                    $candidate_mode = $candidate ? (string) ( $candidate->zoom_mode ?? 'none' ) : 'deleted';
                    if ( ! $candidate || 'generated' !== $candidate_mode ) {
                        return new WP_Error( 'zoom_defer_unsafe', 'Zoom cannot be deferred while deleting or disabling a syllabus item that still owns a meeting.', [
                            'status' => 409,
                            'retryable' => false,
                            'integration' => 'zoom',
                            'syllabus_id' => $previous_id,
                            'requested_zoom_mode' => $candidate_mode,
                            'remediation' => 'Restore Zoom authentication before publishing this meeting deletion or disablement.',
                        ] );
                    }
                }
                $zoom['healthy'] = false;
                $zoom['deferred'] = true;
                $zoom['code'] = $health->get_error_code();
                $zoom['remediation'] = (array) $health->get_error_data();
                $warnings[] = [
                    'code' => 'zoom_deferred',
                    'message' => 'Zoom reconciliation is deferred; generated-meeting intent remains in the published syllabus.',
                    'cause' => $health->get_error_code(),
                    'remediation' => (array) $health->get_error_data(),
                ];
            } else {
                $zoom['healthy'] = true;
                $zoom['checked_at'] = (string) ( $health['checked_at'] ?? gmdate( 'c' ) );
            }
        }
        return [
            'valid' => true,
            'zoom' => $zoom,
            'warnings' => $warnings,
        ];
    }

    /**
     * A candidate may carry a Zoom meeting number only when the last published
     * snapshot of this course holds it. Publication creates every meeting it
     * owns and records the number in that snapshot, so any other number (one
     * written before the draft-side check, or one imported) would let this
     * publication rename, reschedule or delete another course's meeting.
     *
     * @param iterable<object|array> $candidate_rows Candidate syllabus rows.
     * @param iterable<object|array> $published_rows Rows of the last published snapshot.
     * @return WP_Error|null
     */
    private function assert_candidate_zoom_numbers_published( $candidate_rows, $published_rows ) {
        $published = [];
        foreach ( $published_rows as $row ) {
            $number = (string) ( ( (object) $row )->zoom_meeting_id ?? '' );
            if ( '' !== $number ) $published[ $number ] = true;
        }
        foreach ( $candidate_rows as $row ) {
            $row    = (object) $row;
            $number = (string) ( $row->zoom_meeting_id ?? '' );
            if ( '' === $number || isset( $published[ $number ] ) ) continue;
            return new WP_Error( 'zoom_meeting_not_owned', 'This Zoom meeting has not been published by this course.', [
                'status' => 409,
                'retryable' => false,
                'integration' => 'zoom',
                'syllabus_id' => (int) ( $row->id ?? 0 ),
            ] );
        }
        return null;
    }

    public function reconcile_publication_integrations( $course_id, $previous_snapshot = null, $candidate_snapshot = null, $publication_job_id = 0, $lease_token = '', $lease_guard = null ) {
        global $wpdb;
        $course = is_array( $candidate_snapshot ) && ! empty( $candidate_snapshot['course'] )
            ? (object) $candidate_snapshot['course']
            : $this->get_course_record( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( (int) ( $course->id ?? 0 ) !== (int) $course_id ) return new WP_Error( 'publication_snapshot_course_mismatch', 'The immutable candidate belongs to another course.', [ 'status' => 409 ] );
        if ( is_array( $candidate_snapshot ) ) {
            $rows = [];
            foreach ( (array) ( $candidate_snapshot['syllabus'] ?? [] ) as $row ) {
                $row = (object) $row;
                $rows[(int) $row->id] = $row;
            }
        } else {
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d ORDER BY parent_id, sort_order, id", $course_id ), OBJECT_K );
        }
        $previous = [];
        foreach ( (array) ( $previous_snapshot['syllabus'] ?? [] ) as $row ) $previous[(int) $row['id']] = (object) $row;
        $foreign = $this->assert_candidate_zoom_numbers_published( $rows, $previous );
        if ( is_wp_error( $foreign ) ) return $foreign;
        $zoom = class_exists( 'IARF_LMS_Zoom_Service' ) ? new IARF_LMS_Zoom_Service() : null;
        $publication_options = is_array( $candidate_snapshot ) ? (array) ( $candidate_snapshot['publication_options'] ?? [] ) : [];
        $notification_policy = IARF_LMS_Publication_Notification_Policy::from_snapshot( $candidate_snapshot );
        $zoom_policy = in_array( (string) ( $publication_options['zoom_policy'] ?? 'required' ), [ 'required', 'defer' ], true )
            ? (string) $publication_options['zoom_policy']
            : 'required';
        $uses_zoom = false;
        foreach ( $rows as $candidate ) {
            if ( 'generated' === (string) ( $candidate->zoom_mode ?? 'none' ) || ! empty( $candidate->zoom_meeting_id ) ) {
                $uses_zoom = true;
                break;
            }
        }
        if ( ! $uses_zoom ) {
            foreach ( $previous as $old ) {
                if ( ! empty( $old->zoom_meeting_id ) ) {
                    $uses_zoom = true;
                    break;
                }
            }
        }
        $zoom_health = $uses_zoom
            ? ( $zoom ? $zoom->preflight() : new WP_Error( 'zoom_auth_required', 'The Zoom integration service is unavailable.', [
                'status' => 503,
                'retryable' => false,
                'integration' => 'zoom',
            ] ) )
            : [ 'healthy' => null, 'integration' => 'zoom' ];
        $defer_zoom = $uses_zoom && 'defer' === $zoom_policy && is_wp_error( $zoom_health );
        $integration_state = [
            'syllabus' => [],
            'notification_receipt' => IARF_LMS_Publication_Notification_Policy::admission_receipt( $notification_policy ),
        ];
        $capture = static function ( $item ) use ( &$integration_state ) {
            $integration_state['syllabus'][(string) (int) $item->id] = [
                'id' => (int) $item->id,
                'parent_id' => (int) ( $item->parent_id ?? 0 ),
                'zoom_mode' => (string) ( $item->zoom_mode ?? 'none' ),
                'zoom_meeting_id' => (string) ( $item->zoom_meeting_id ?? '' ),
                'zoom_join_url' => (string) ( $item->zoom_join_url ?? '' ),
                'zoom_passcode' => (string) ( $item->zoom_passcode ?? '' ),
                'calendar_event_id' => (int) ( $item->calendar_event_id ?? 0 ),
            ];
        };
        foreach ( $rows as $item ) $capture( $item );
        $failure = static function ( $error ) use ( &$integration_state ) {
            if ( ! is_wp_error( $error ) ) $error = new WP_Error( 'publication_integration_failed', (string) $error );
            $data = $error->get_error_data();
            if ( ! is_array( $data ) ) $data = [];
            $data['integration_state'] = $integration_state;
            $error->add_data( $data, $error->get_error_code() );
            return $error;
        };
        $journal = $this->load_publication_integration_journal( (int) $publication_job_id, (string) $lease_token );
        if ( is_wp_error( $journal ) ) return $failure( $journal );
        $record_operation = function ( $key, array $state ) use ( &$journal, $publication_job_id, $lease_token, $failure ) {
            $existing = (array) ( $journal['integration_operations'][(string) $key] ?? [] );
            $journal['integration_operations'][(string) $key] = array_merge( $existing, $state );
            $saved = $this->persist_publication_integration_journal( (int) $publication_job_id, $journal, (string) $lease_token );
            return is_wp_error( $saved ) ? $failure( $saved ) : true;
        };
        $begin_operation = function ( $key, array $state ) use ( $record_operation, $lease_guard, $failure ) {
            $state['status'] = 'planned';
            $saved = $record_operation( $key, $state );
            if ( is_wp_error( $saved ) ) return $saved;
            if ( ! is_callable( $lease_guard ) ) return $failure( new WP_Error( 'publication_job_lease_lost', 'The publication worker lease guard is unavailable.', [ 'status' => 409 ] ) );
            $guarded = call_user_func( $lease_guard );
            if ( is_wp_error( $guarded ) ) return $failure( $guarded );
            $state['status'] = 'executing';
            return $record_operation( $key, $state );
        };

        if ( $uses_zoom && is_wp_error( $zoom_health ) && ! $defer_zoom ) return $failure( $zoom_health );
        if ( $defer_zoom ) {
            $integration_state['zoom'] = [
                'deferred' => true,
                'policy' => 'defer',
                'code' => $zoom_health->get_error_code(),
                'message' => $zoom_health->get_error_message(),
            ];
            // A removed or disabled generated row cannot safely retain the
            // provider meeting for later authenticated cleanup.
            foreach ( $previous as $old_id => $old ) {
                if ( empty( $old->zoom_meeting_id ) ) continue;
                $candidate_mode = isset( $rows[$old_id] ) ? (string) ( $rows[$old_id]->zoom_mode ?? 'none' ) : 'deleted';
                if ( ! isset( $rows[$old_id] ) || 'generated' !== $candidate_mode ) {
                    return $failure( new WP_Error( 'zoom_defer_unsafe', 'Zoom cannot be deferred while deleting or disabling a syllabus item that still owns a meeting.', [
                        'status' => 409,
                        'retryable' => false,
                        'integration' => 'zoom',
                        'syllabus_id' => (int) $old_id,
                        'requested_zoom_mode' => $candidate_mode,
                        'remediation' => 'Restore Zoom authentication before publishing this meeting deletion or disablement.',
                    ] ) );
                }
            }
        }

        // Provider IDs for removed working rows survive in the last published
        // snapshot, so deletions can happen only at candidate publication.
        foreach ( $previous as $old_id => $old ) {
            if ( isset( $rows[$old_id] ) ) continue;
            if ( ! empty( $old->calendar_event_id ) ) {
                $key = 'calendar:delete:removed:' . (int) $old_id;
                $operation = (array) ( $journal['integration_operations'][$key] ?? [] );
                if ( 'completed' !== ( $operation['status'] ?? '' ) ) {
                    $saved = $begin_operation( $key, [
                        'provider_id' => (int) $old->calendar_event_id,
                        'mutation' => 'delete',
                        'before' => (array) $old,
                        'before_course' => (array) ( $previous_snapshot['course'] ?? (array) $course ),
                    ] );
                    if ( is_wp_error( $saved ) ) return $saved;
                    $request = new WP_REST_Request( 'DELETE', '/iarf-cal/v1/events/' . (int) $old->calendar_event_id );
                    $request->set_param( 'force', true );
                    $response = IARF_Events_Service::dispatch_request( $request );
                    if ( $response->is_error() && 404 !== (int) $response->get_status() ) return $failure( new WP_Error( 'calendar_delete_failed', 'Could not remove a calendar event for a deleted session.' ) );
                    $this->forget_calendar_payload_hash( (int) $old->calendar_event_id );
                    $saved = $record_operation( $key, [ 'status' => 'completed', 'provider_id' => (int) $old->calendar_event_id ] );
                    if ( is_wp_error( $saved ) ) return $saved;
                }
            }
            if ( $zoom && ! $defer_zoom && ! empty( $old->zoom_meeting_id ) ) {
                $key = 'zoom:delete:removed:' . (int) $old_id;
                $operation = (array) ( $journal['integration_operations'][$key] ?? [] );
                if ( 'completed' !== ( $operation['status'] ?? '' ) ) {
                    $saved = $begin_operation( $key, [
                        'provider_id' => (string) $old->zoom_meeting_id,
                        'mutation' => 'delete',
                        'before' => (array) $old,
                        'before_course' => (array) ( $previous_snapshot['course'] ?? (array) $course ),
                    ] );
                    if ( is_wp_error( $saved ) ) return $saved;
                    $deleted = $zoom->delete_meeting( $old->zoom_meeting_id );
                    if ( is_wp_error( $deleted ) ) return $failure( $deleted );
                    $saved = $record_operation( $key, [ 'status' => 'completed', 'provider_id' => (string) $old->zoom_meeting_id ] );
                    if ( is_wp_error( $saved ) ) return $saved;
                }
            }
        }

        foreach ( $rows as $item_id => $item ) {
            $old = $previous[$item_id] ?? null;
            $mode = in_array( $item->zoom_mode ?? '', [ 'none', 'generated', 'manual' ], true ) ? $item->zoom_mode : ( ! empty( $item->zoom_meeting_id ) ? 'generated' : 'none' );
            if ( $defer_zoom ) {
                if ( $old && ! empty( $old->zoom_meeting_id ) && empty( $item->zoom_meeting_id ) ) {
                    $item->zoom_meeting_id = (string) $old->zoom_meeting_id;
                    if ( 'manual' !== $mode ) {
                        $item->zoom_join_url = (string) ( $old->zoom_join_url ?? '' );
                        $item->zoom_passcode = (string) ( $old->zoom_passcode ?? '' );
                    }
                }
                $capture( $item );
            } elseif ( $mode === 'generated' ) {
                if ( ! $zoom ) return $failure( new WP_Error( 'zoom_unavailable', 'Zoom service is unavailable.' ) );
                if ( empty( $item->start_date ) ) return $failure( $this->publication_preflight_error( 'zoom_start_time_required', $item ) );
                $topic = $course->title . ' - ' . $item->title;
                if ( empty( $item->zoom_meeting_id ) ) {
                    if ( strtotime( $item->start_date . ' UTC' ) <= time() ) return $failure( new WP_Error( 'zoom_not_created_for_past_session', 'A new Zoom meeting cannot be created for a past session.' ) );
                    $key = 'zoom:create:' . (int) $item_id;
                    $operation = (array) ( $journal['integration_operations'][$key] ?? [] );
                    $result = 'completed' === ( $operation['status'] ?? '' ) ? (array) ( $operation['result'] ?? [] ) : [];
                    if ( empty( $result['id'] ) ) {
                        $idempotency_key = hash( 'sha256', implode( '|', [ (int) $course_id, (int) ( $course->content_revision ?? 0 ), $key ] ) );
                        $saved = $begin_operation( $key, [
                            'idempotency_key' => $idempotency_key,
                            'mutation' => 'create',
                            'before' => $old ? (array) $old : (array) $item,
                            'before_course' => (array) ( $previous_snapshot['course'] ?? (array) $course ),
                        ] );
                        if ( is_wp_error( $saved ) ) return $saved;
                        $result = $zoom->create_meeting( $topic, $item->start_date . ' UTC', (int) $item->duration_minutes, $course->timezone, $idempotency_key );
                        if ( is_wp_error( $result ) ) return $failure( $result );
                        $saved = $record_operation( $key, [ 'status' => 'completed', 'idempotency_key' => $idempotency_key, 'result' => $result ] );
                        if ( is_wp_error( $saved ) ) return $saved;
                    }
                    $item->zoom_meeting_id = $result['id'];
                    $item->zoom_join_url = $result['join_url'];
                    $item->zoom_passcode = $result['password'] ?? '';
                    $capture( $item );
                } else {
                    $previous_course = (object) ( $previous_snapshot['course'] ?? [] );
                    $zoom_projection_changed = ! $old
                        || (string) ( $old->title ?? '' ) !== (string) $item->title
                        || (string) ( $old->start_date ?? '' ) !== (string) $item->start_date
                        || (int) ( $old->duration_minutes ?? 0 ) !== (int) $item->duration_minutes
                        || (string) ( $previous_course->title ?? $course->title ) !== (string) $course->title
                        || (string) ( $previous_course->timezone ?? $course->timezone ) !== (string) $course->timezone;
                    // A past meeting cannot be rescheduled reliably. Preserve
                    // its historical provider record when both the previously
                    // published and proposed sessions are already past.
                    $historical_meeting = $old && IARF_LMS_Zoom_Historical_Meeting_Policy::both_dates_past(
                        $old->start_date ?? '', $item->start_date ?? ''
                    );
                    if ( $zoom_projection_changed && ! $historical_meeting ) {
                        $key = 'zoom:update:' . (int) $item_id;
                        $saved = $begin_operation( $key, [
                            'provider_id' => (string) $item->zoom_meeting_id,
                            'mutation' => 'update',
                            'before' => $old ? (array) $old : (array) $item,
                            'before_course' => (array) ( $previous_snapshot['course'] ?? (array) $course ),
                        ] );
                        if ( is_wp_error( $saved ) ) return $saved;
                        $result = $zoom->update_meeting( $item->zoom_meeting_id, $topic, $item->start_date . ' UTC', (int) $item->duration_minutes, $course->timezone );
                        if ( is_wp_error( $result ) ) return $failure( $result );
                        $saved = $record_operation( $key, [ 'status' => 'completed', 'provider_id' => (string) $item->zoom_meeting_id ] );
                        if ( is_wp_error( $saved ) ) return $saved;
                    }
                }
            } elseif ( $zoom && $old && ! empty( $old->zoom_meeting_id ) ) {
                $key = 'zoom:delete:disabled:' . (int) $item_id;
                $operation = (array) ( $journal['integration_operations'][$key] ?? [] );
                if ( 'completed' !== ( $operation['status'] ?? '' ) ) {
                    $saved = $begin_operation( $key, [
                        'provider_id' => (string) $old->zoom_meeting_id,
                        'mutation' => 'delete',
                        'before' => (array) $old,
                        'before_course' => (array) ( $previous_snapshot['course'] ?? (array) $course ),
                    ] );
                    if ( is_wp_error( $saved ) ) return $saved;
                    $deleted = $zoom->delete_meeting( $old->zoom_meeting_id );
                    if ( is_wp_error( $deleted ) ) return $failure( $deleted );
                    $saved = $record_operation( $key, [ 'status' => 'completed', 'provider_id' => (string) $old->zoom_meeting_id ] );
                    if ( is_wp_error( $saved ) ) return $saved;
                }
                $item->zoom_meeting_id = '';
                if ( 'manual' !== $mode ) {
                    $item->zoom_join_url = '';
                    $item->zoom_passcode = '';
                }
                $capture( $item );
            }

            if ( (int) $item->parent_id !== 0 ) continue;
            $plan = $this->plan_calendar_item( $course_id, $course, $item, $rows, $previous, $previous_snapshot, $candidate_snapshot );
            if ( is_wp_error( $plan ) ) return $failure( $plan );
            $event_id = (int) $plan['event_id'];
            if ( in_array( $plan['action'], [ 'delete', 'disabled' ], true ) ) {
                if ( $event_id ) {
                    $key = 'calendar:delete:disabled:' . (int) $item_id;
                    $operation = (array) ( $journal['integration_operations'][$key] ?? [] );
                    if ( 'completed' !== ( $operation['status'] ?? '' ) ) {
                        $saved = $begin_operation( $key, [
                            'provider_id' => $event_id,
                            'mutation' => 'delete',
                            'before' => $old ? (array) $old : (array) $item,
                            'before_course' => (array) ( $previous_snapshot['course'] ?? (array) $course ),
                        ] );
                        if ( is_wp_error( $saved ) ) return $saved;
                        $request = new WP_REST_Request( 'DELETE', '/iarf-cal/v1/events/' . $event_id );
                        $request->set_param( 'force', true );
                        $response = IARF_Events_Service::dispatch_request( $request );
                        if ( $response->is_error() && 404 !== (int) $response->get_status() ) return $failure( new WP_Error( 'calendar_delete_failed', 'Could not remove the disabled calendar event.' ) );
                        $this->forget_calendar_payload_hash( $event_id );
                        $saved = $record_operation( $key, [ 'status' => 'completed', 'provider_id' => $event_id ] );
                        if ( is_wp_error( $saved ) ) return $saved;
                    }
                    $item->calendar_event_id = 0;
                    $capture( $item );
                }
                continue;
            }

            if ( 'unchanged' === $plan['action'] ) {
                $item->calendar_event_id = (int) $plan['event_id'];
                $capture( $item );
                continue;
            }
            $event_id = (int) $plan['event_id'];
            $payload = $plan['payload'];
            $key = 'calendar:upsert:' . (int) $item_id;
            $operation = (array) ( $journal['integration_operations'][$key] ?? [] );
            if ( 'completed' === ( $operation['status'] ?? '' ) && ! empty( $operation['provider_id'] ) ) {
                $event_id = (int) $operation['provider_id'];
                $calendar_receipt = (array) ( $operation['notification_receipt'] ?? [] );
            } else {
                // The Calendar is in the same WordPress database. Its immutable
                // source identity lets a retry adopt a POST whose response was
                // lost after commit instead of creating a duplicate.
                if ( ! $event_id ) {
                    $event_id = $this->find_calendar_event_by_source_revision( $course_id, $item_id, (string) ( $payload['source_revision'] ?? '' ) );
                    if ( $event_id && ! empty( $payload['has_sessions'] ) ) {
                        $payload = $this->bind_calendar_session_ids( $event_id, $payload, is_array( $previous_snapshot ) ? $previous_snapshot : $candidate_snapshot );
                        if ( is_wp_error( $payload ) ) return $failure( $payload );
                    }
                }
                $saved = $begin_operation( $key, [
                    'provider_id' => $event_id,
                    'mutation' => $event_id ? 'update' : 'create',
                    'source_revision' => (string) ( $payload['source_revision'] ?? '' ),
                    'before' => $old ? (array) $old : (array) $item,
                    'before_course' => (array) ( $previous_snapshot['course'] ?? (array) $course ),
                ] );
                if ( is_wp_error( $saved ) ) return $saved;
                $request = new WP_REST_Request( $event_id ? 'PUT' : 'POST', $event_id ? '/iarf-cal/v1/events/' . $event_id : '/iarf-cal/v1/events' );
                $request->set_body_params( $payload );
                $request->set_param( 'bypass_requirements', true );
                $request->set_param( 'notification_policy', $notification_policy );
                $response = $this->dispatch_bound_calendar_request( $request, $notification_policy );
                if ( is_wp_error( $response ) ) return $failure( $response );
                if ( $response->is_error() ) return $failure( new WP_Error( 'calendar_sync_failed', 'Calendar reconciliation failed.', [ 'response' => $response->get_data() ] ) );
                $data = $response->get_data();
                $calendar_receipt = (array) ( $data['notification_receipt'] ?? [] );
                $event_id = (int) ( $data['id'] ?? $event_id );
                if ( ! $event_id ) return $failure( new WP_Error( 'calendar_sync_identity_missing', 'Calendar reconciliation returned no stable event identity.' ) );
                $saved = $record_operation( $key, [
                    'status' => 'completed',
                    'provider_id' => $event_id,
                    'source_revision' => (string) ( $payload['source_revision'] ?? '' ),
                    'notification_receipt' => $calendar_receipt,
                ] );
                if ( is_wp_error( $saved ) ) return $saved;
            }
            if ( 'queued' === (string) ( $calendar_receipt['announcements']['status'] ?? '' ) ) {
                $integration_state['notification_receipt']['announcements'] = [ 'status' => 'queued' ];
            }
            if ( 'queued' === (string) ( $calendar_receipt['reminders']['status'] ?? '' ) ) {
                $count = (int) ( $calendar_receipt['reminders']['count'] ?? 0 );
                if ( $count > 0 ) {
                    $prior = (int) ( $integration_state['notification_receipt']['reminders']['count'] ?? 0 );
                    $integration_state['notification_receipt']['reminders'] = [ 'status' => 'queued', 'count' => $prior + $count ];
                }
            }
            if ( $event_id ) {
                $item->calendar_event_id = $event_id;
                $capture( $item );
                $this->persist_calendar_payload_hash( $event_id, $this->get_calendar_payload_hash( $payload ) );
            }
        }
        return $integration_state;
    }

	/**
	 * Compare a finalized candidate with the prior published Calendar payload.
	 *
	 * @param mixed $course_id Current course identity.
	 * @param mixed $item Current top-level syllabus item.
	 * @param mixed $event_id Effective Calendar event binding.
	 * @param array $payload Finalized candidate Calendar payload.
	 * @param mixed $previous_snapshot Prior immutable publication snapshot.
	 * @return bool Whether the published Calendar intent is unchanged.
	 */
	private function published_calendar_payload_unchanged( $course_id, $item, $event_id, array $payload, $previous_snapshot ): bool {
		if ( ! is_array( $previous_snapshot ) || ! isset( $previous_snapshot['course'], $previous_snapshot['syllabus'] ) ) {
			return false;
		}
		if ( ! is_array( $previous_snapshot['course'] ) || ! is_array( $previous_snapshot['syllabus'] ) || ! is_object( $item ) ) {
			return false;
		}

		$positive_id         = static function ( $value ) {
			if ( is_int( $value ) ) {
				return $value > 0 ? $value : null;
			}
			if ( ! is_string( $value ) || ! preg_match( '/^[1-9][0-9]*$/D', $value ) ) {
				return null;
			}
			$parsed = filter_var( $value, FILTER_VALIDATE_INT );
			return false !== $parsed && $parsed > 0 ? $parsed : null;
		};
		$nonnegative_id      = static function ( $value ) {
			if ( is_int( $value ) ) {
				return $value >= 0 ? $value : null;
			}
			if ( ! is_string( $value ) || ! preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) ) {
				return null;
			}
			$parsed = filter_var( $value, FILTER_VALIDATE_INT );
			return false !== $parsed && $parsed >= 0 ? $parsed : null;
		};
		$enabled             = static function ( $value ) {
			return true === $value || 1 === $value || '1' === $value;
		};
		$nonnegative_minutes = static function ( $value ) {
			if ( is_int( $value ) ) {
				return $value >= 0;
			}
			if ( ! is_string( $value ) || ! preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) ) {
				return false;
			}
			return false !== filter_var( $value, FILTER_VALIDATE_INT );
		};

		$expected_course_id = $positive_id( $course_id );
		$snapshot_course    = $previous_snapshot['course'];
		if ( null === $expected_course_id || ! array_key_exists( 'id', $snapshot_course )
			|| $expected_course_id !== $positive_id( $snapshot_course['id'] ) ) {
			return false;
		}
		foreach ( array( 'title', 'timezone', 'type', 'requires_enrollment', 'image_url' ) as $field ) {
			if ( ! array_key_exists( $field, $snapshot_course ) ) {
				return false;
			}
		}
		foreach ( array( 'title', 'timezone', 'type' ) as $field ) {
			if ( ! is_string( $snapshot_course[ $field ] ) ) {
				return false;
			}
		}
		if ( ! ( is_string( $snapshot_course['image_url'] ) || null === $snapshot_course['image_url'] ) ) {
			return false;
		}
		$requires_enrollment = $snapshot_course['requires_enrollment'];
		if ( ! ( is_bool( $requires_enrollment )
			|| ( is_int( $requires_enrollment ) && in_array( $requires_enrollment, array( 0, 1 ), true ) )
			|| ( is_string( $requires_enrollment ) && in_array( $requires_enrollment, array( '0', '1' ), true ) ) ) ) {
			return false;
		}
		if ( ! array_key_exists( 'course_relationships', $previous_snapshot )
			|| ! array_key_exists( 'syllabus_relationships', $previous_snapshot ) ) {
			return false;
		}
		$course_relationships   = $previous_snapshot['course_relationships'];
		$syllabus_relationships = $previous_snapshot['syllabus_relationships'];
		if ( ! is_array( $course_relationships ) || ! is_array( $syllabus_relationships ) ) {
			return false;
		}
		foreach ( array( 'contributors', 'organisers' ) as $field ) {
			if ( ! isset( $course_relationships[ $field ] ) || ! is_array( $course_relationships[ $field ] ) ) {
				return false;
			}
			foreach ( $course_relationships[ $field ] as $relationship ) {
				if ( ! is_array( $relationship ) ) {
					return false;
				}
			}
		}
		foreach ( $syllabus_relationships as $relationships ) {
			if ( ! is_array( $relationships ) ) {
				return false;
			}
			foreach ( $relationships as $relationship ) {
				if ( ! is_array( $relationship ) ) {
					return false;
				}
			}
		}

		$target_id          = isset( $item->id ) ? $positive_id( $item->id ) : null;
		$effective_event_id = $nonnegative_id( $event_id );
		if ( null === $target_id || null === $effective_event_id
			|| ! isset( $item->publish_to_calendar ) || ! $enabled( $item->publish_to_calendar ) ) {
			return false;
		}

		$indexed_rows = array();
		$target_row   = null;
		$seen_ids     = array();
		foreach ( $previous_snapshot['syllabus'] as $row ) {
			if ( ! is_array( $row ) || ! array_key_exists( 'id', $row )
				|| ! array_key_exists( 'parent_id', $row ) ) {
				return false;
			}
			$id        = $positive_id( $row['id'] );
			$parent_id = $nonnegative_id( $row['parent_id'] );
			if ( null === $id || null === $parent_id || array_key_exists( (string) $id, $seen_ids ) ) {
				return false;
			}
			$seen_ids[ (string) $id ]     = true;
			$indexed_rows[ (string) $id ] = array( 'row' => (object) $row );
			if ( $id === $target_id ) {
				$target_row = $row;
			}
		}
		if ( ! is_array( $target_row ) || 0 !== $nonnegative_id( $target_row['parent_id'] ) ) {
			return false;
		}
		foreach ( array( 'title', 'description', 'start_date', 'duration_minutes', 'publish_to_calendar', 'calendar_event_id' ) as $field ) {
			if ( ! array_key_exists( $field, $target_row ) ) {
				return false;
			}
		}
		if ( ! is_string( $target_row['title'] ) || ! is_string( $target_row['description'] )
			|| ! ( is_string( $target_row['start_date'] ) || null === $target_row['start_date'] ) ) {
			return false;
		}
		if ( ! $nonnegative_minutes( $target_row['duration_minutes'] ) || ! $enabled( $target_row['publish_to_calendar'] ) ) {
			return false;
		}
		if ( $effective_event_id !== $nonnegative_id( $target_row['calendar_event_id'] ) ) {
			return false;
		}

		$has_sessions = false;
		foreach ( $indexed_rows as $entry ) {
			$child = $entry['row'];
			if ( $target_id !== (int) $child->parent_id ) {
				continue;
			}
			$has_sessions = true;
			foreach ( array( 'title', 'start_date', 'duration_minutes' ) as $field ) {
				if ( ! property_exists( $child, $field ) ) {
					return false;
				}
			}
			if ( ! is_string( $child->title ) || ! is_string( $child->start_date )
				|| ! $nonnegative_minutes( $child->duration_minutes ) ) {
				return false;
			}
		}
		if ( ! $has_sessions && '' === $target_row['start_date'] ) {
			return false;
		}

		try {
			$previous_payload = $this->calendar_payload_from_snapshot(
				(object) $snapshot_course,
				(object) $target_row,
				$indexed_rows,
				$previous_snapshot
			);
		} catch ( Throwable $exception ) {
			return false;
		}

		if ( is_wp_error( $previous_payload ) ) return false;
		return $this->normalize_calendar_payload_for_hash( $previous_payload )
			=== $this->normalize_calendar_payload_for_hash( $payload );
	}

    /** Persist only provider-created identifiers after the publisher's final CAS. */
    public function apply_publication_integration_state( $course_id, array $integration_state ) {
        global $wpdb;
        foreach ( (array) ( $integration_state['syllabus'] ?? [] ) as $id => $state ) {
            $state = (array) $state;
            $syllabus_id = (int) ( $state['id'] ?? $id );
            if ( $syllabus_id < 1 ) return new WP_Error( 'publication_integration_identity_missing', 'A provider result has no stable syllabus identity.' );
            $saved = $wpdb->update( $wpdb->prefix . 'iarf_lms_syllabus', [
                'calendar_event_id' => (int) ( $state['calendar_event_id'] ?? 0 ),
                'zoom_meeting_id' => (string) ( $state['zoom_meeting_id'] ?? '' ),
                'zoom_join_url' => (string) ( $state['zoom_join_url'] ?? '' ),
                'zoom_passcode' => (string) ( $state['zoom_passcode'] ?? '' ),
            ], [ 'id' => $syllabus_id, 'course_id' => (int) $course_id ] );
            if ( false === $saved ) return new WP_Error( 'publication_integration_mapping_failed', 'Could not retain provider identifiers for the immutable candidate.' );
        }
        return true;
    }

    private function load_publication_integration_journal( $job_id, $lease_token = '' ) {
        global $wpdb;
        if ( $job_id < 1 ) return [ 'integration_operations' => [] ];
        if ( '' === (string) $lease_token ) return new WP_Error( 'publication_job_lease_lost', 'A worker lease is required to read the mutable provider journal.', [ 'status' => 409 ] );
        $raw = $wpdb->get_var( $wpdb->prepare(
            "SELECT before_state FROM {$wpdb->prefix}iarf_lms_sync_jobs
             WHERE id = %d AND lease_token = %s AND job_status = 'running'",
            (int) $job_id,
            (string) $lease_token
        ) );
        if ( null === $raw ) return new WP_Error( 'publication_job_lease_lost', 'The provider journal is no longer owned by this worker.', [ 'status' => 409 ] );
        $journal = json_decode( (string) $raw, true );
        if ( ! is_array( $journal ) ) $journal = [];
        if ( ! isset( $journal['integration_operations'] ) || ! is_array( $journal['integration_operations'] ) ) $journal['integration_operations'] = [];
        return $journal;
    }

    private function persist_publication_integration_journal( $job_id, array $journal, $lease_token = '' ) {
        global $wpdb;
        if ( $job_id < 1 ) return true;
        if ( '' === (string) $lease_token ) return new WP_Error( 'publication_job_lease_lost', 'A worker lease is required to update the provider journal.', [ 'status' => 409 ] );
        $payload = wp_json_encode( $journal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $payload ) ) return new WP_Error( 'publication_integration_journal_encode_failed', 'Could not encode the durable provider-operation journal.' );
        $saved = $wpdb->update(
            $wpdb->prefix . 'iarf_lms_sync_jobs',
            [ 'before_state' => $payload, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ],
            [ 'id' => (int) $job_id, 'lease_token' => (string) $lease_token, 'job_status' => 'running' ]
        );
        if ( 1 === (int) $saved ) return true;
        // MySQL reports no changed row when the journal already holds this value, and the lease is still held then.
        $owned = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE id = %d AND lease_token = %s AND job_status = 'running'",
            (int) $job_id,
            (string) $lease_token
        ) );
        if ( 1 !== $owned ) return new WP_Error( 'publication_job_lease_lost', 'The provider journal lease expired before it could be saved.', [ 'status' => 409 ] );
        return true;
    }

    public function reset_publication_integration_journal( $job_id, $lease_token = '' ) {
        $journal = $this->load_publication_integration_journal( (int) $job_id, (string) $lease_token );
        if ( is_wp_error( $journal ) ) return $journal;
        $journal['integration_operations'] = [];
        return $this->persist_publication_integration_journal( (int) $job_id, $journal, (string) $lease_token );
    }

    public function mark_publication_integration_journal_compensating( $job_id, $lease_token = '' ) {
        $journal = $this->load_publication_integration_journal( (int) $job_id, (string) $lease_token );
        if ( is_wp_error( $journal ) ) return $journal;
        foreach ( (array) $journal['integration_operations'] as $key => $operation ) {
            $operation = (array) $operation;
            if ( ! in_array( (string) ( $operation['status'] ?? '' ), [ 'executing', 'completed', 'compensating' ], true ) ) continue;
            $operation['status'] = 'compensating';
            $operation['compensation_attempts'] = (int) ( $operation['compensation_attempts'] ?? 0 ) + 1;
            $journal['integration_operations'][$key] = $operation;
        }
        return $this->persist_publication_integration_journal( (int) $job_id, $journal, (string) $lease_token );
    }

    /** Reconstruct provider IDs even when a worker died before returning them. */
    public function publication_integration_state_from_journal( $course_id, array $candidate_snapshot, $job_id, $lease_token = '' ) {
        $journal = $this->load_publication_integration_journal( (int) $job_id, (string) $lease_token );
        if ( is_wp_error( $journal ) ) return $journal;
        $candidate_rows = [];
        foreach ( (array) ( $candidate_snapshot['syllabus'] ?? [] ) as $row ) {
            $row = (array) $row;
            $id = (int) ( $row['id'] ?? 0 );
            if ( $id > 0 ) $candidate_rows[(string) $id] = $row;
        }
        $state = [ 'syllabus' => [], 'integration_operations' => [] ];
        $zoom = class_exists( 'IARF_LMS_Zoom_Service' ) ? new IARF_LMS_Zoom_Service() : null;
        foreach ( (array) $journal['integration_operations'] as $key => $operation ) {
            $operation = (array) $operation;
            if ( ! in_array( (string) ( $operation['status'] ?? '' ), [ 'executing', 'completed', 'compensating' ], true ) ) continue;
            if ( ! preg_match( '/^(?:zoom|calendar):[^:]+:(?:[^:]+:)?(\d+)$/', (string) $key, $identity ) ) continue;
            $id = (int) $identity[1];
            $row = (array) ( $candidate_rows[(string) $id] ?? $operation['before'] ?? [] );
            if ( $id < 1 || ! $row ) continue;
            $row['id'] = $id;
            $state['syllabus'][(string) $id] = $row;
            $state['integration_operations'][(string) $key] = $operation;
            if ( preg_match( '/^zoom:create:(\d+)$/', (string) $key, $match ) ) {
                $id = (int) $match[1];
                $result = (array) ( $operation['result'] ?? [] );
                if ( empty( $result['id'] ) && $zoom && ! empty( $operation['idempotency_key'] ) ) {
                    $result = $zoom->find_meeting_by_idempotency_key( (string) $operation['idempotency_key'] );
                    if ( is_wp_error( $result ) ) return $result;
                    $result = (array) $result;
                }
                if ( isset( $state['syllabus'][(string) $id] ) && ! empty( $result['id'] ) ) {
                    $state['syllabus'][(string) $id]['zoom_meeting_id'] = (string) $result['id'];
                    $state['syllabus'][(string) $id]['zoom_join_url'] = (string) ( $result['join_url'] ?? '' );
                    $state['syllabus'][(string) $id]['zoom_passcode'] = (string) ( $result['password'] ?? '' );
                }
            } elseif ( preg_match( '/^calendar:upsert:(\d+)$/', (string) $key, $match ) ) {
                $id = (int) $match[1];
                $event_id = (int) ( $operation['provider_id'] ?? 0 );
                if ( ! $event_id && ! empty( $operation['source_revision'] ) ) $event_id = $this->find_calendar_event_by_source_revision( $course_id, $id, (string) $operation['source_revision'] );
                if ( isset( $state['syllabus'][(string) $id] ) && $event_id ) $state['syllabus'][(string) $id]['calendar_event_id'] = $event_id;
            }
        }
        return $state;
    }

    private function find_calendar_event_by_source_revision( $course_id, $syllabus_id, $source_revision ) {
        return class_exists( 'IARF_Events_Repository' )
            ? IARF_Events_Repository::find_event_by_source_revision(
                'iarf_lms',
                $course_id,
                $syllabus_id,
                $source_revision
            )
            : 0;
    }

    /** Best-effort saga compensation back to the immutable public snapshot. */
    public function compensate_publication_integrations( $course_id, $snapshot, $integration_state = null, $lease_guard = null, $baseline_revision_id = 0 ) {
        global $wpdb;
        $errors = [];
        $operations = (array) ( is_array( $integration_state ) ? ( $integration_state['integration_operations'] ?? [] ) : [] );
        // Compensation is fail-closed: candidate/live provider identifiers are
        // never enough evidence that this publication worker created or
        // changed them. Only an executing/completed durable journal entry may
        // authorize a compensating provider call.
        if ( ! $operations ) return true;
        $guard_provider = static function () use ( $lease_guard ) {
            if ( ! is_callable( $lease_guard ) ) return new WP_Error( 'publication_job_lease_lost', 'The compensation worker lease guard is unavailable.', [ 'status' => 409 ] );
            $guarded = call_user_func( $lease_guard );
            return is_wp_error( $guarded ) ? $guarded : true;
        };
        $rest_failed = static function ( $response ) {
            return is_object( $response ) && method_exists( $response, 'is_error' ) && $response->is_error() && 404 !== (int) $response->get_status();
        };
        $affected_ids = [];
        foreach ( array_keys( $operations ) as $key ) {
            if ( preg_match( '/:(\d+)$/', (string) $key, $match ) ) $affected_ids[(int) $match[1]] = true;
        }
        if ( ! $affected_ids ) return true;
        // The revision the snapshot was read from. Without one from the caller, the course's current release is the baseline, read before any provider call.
        $baseline_revision_id = (int) $baseline_revision_id > 0 ? (int) $baseline_revision_id : (int) $wpdb->get_var( $wpdb->prepare( "SELECT published_revision_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ) );
        $live_rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d", $course_id ), OBJECT_K );
        $current = [];
        foreach ( array_keys( $affected_ids ) as $id ) if ( isset( $live_rows[$id] ) ) $current[$id] = $live_rows[$id];
        foreach ( (array) ( is_array( $integration_state ) ? ( $integration_state['syllabus'] ?? [] ) : [] ) as $id => $state ) {
            $id = (int) ( $state['id'] ?? $id );
            if ( $id < 1 || empty( $affected_ids[$id] ) ) continue;
            if ( isset( $current[$id] ) ) {
                foreach ( [ 'calendar_event_id', 'zoom_meeting_id', 'zoom_join_url', 'zoom_passcode', 'zoom_mode', 'parent_id' ] as $field ) {
                    if ( array_key_exists( $field, $state ) ) $current[$id]->{$field} = $state[$field];
                }
            } else {
                $current[$id] = (object) array_merge( [
                    'id' => $id, 'calendar_event_id' => 0, 'zoom_meeting_id' => '',
                    'zoom_join_url' => '', 'zoom_passcode' => '', 'zoom_mode' => 'none', 'parent_id' => 0,
                ], (array) $state );
            }
        }
        $previous = [];
        $journal_fallback = ! is_array( $snapshot ) || empty( $snapshot );
        if ( $journal_fallback ) {
            $snapshot = [ 'course' => [], 'syllabus' => [] ];
            foreach ( $operations as $operation ) {
                $operation = (array) $operation;
                $before = (array) ( $operation['before'] ?? [] );
                $id = (int) ( $before['id'] ?? 0 );
                if ( $id > 0 && empty( $snapshot['syllabus'][(string) $id] ) ) $snapshot['syllabus'][(string) $id] = $before;
                if ( ! $snapshot['course'] && ! empty( $operation['before_course'] ) ) $snapshot['course'] = (array) $operation['before_course'];
            }
            $snapshot['syllabus'] = array_values( $snapshot['syllabus'] );
        }
        $full_previous = [];
        foreach ( (array) ( $snapshot['syllabus'] ?? [] ) as $index => $row ) {
            $id = (int) ( $row['id'] ?? 0 );
            if ( $id > 0 ) $full_previous[$id] = [ 'row' => (object) $row, 'index' => $index ];
            if ( $id > 0 && ! empty( $affected_ids[$id] ) ) $previous[$id] = $full_previous[$id];
        }
        // Validate all Calendar restoration intent before provider calls or pointer writes.
        // Only an event the restored state already had is restored. Without a
        // published snapshot the journal's "before" row is the candidate itself,
        // so a first publication has nothing to restore; posting one would leave
        // a public event behind for every failed attempt.
        $calendar_restorations = [];
        foreach ( $previous as $id => $entry ) {
            $old = $entry['row'];
            if ( ! empty( $old->parent_id ) || empty( $old->publish_to_calendar ) || (int) ( $old->calendar_event_id ?? 0 ) < 1 ) continue;
            try {
                $payload = $this->calendar_payload_from_snapshot( (object) $snapshot['course'], $old, $full_previous, $snapshot );
                if ( ! is_wp_error( $payload ) && $journal_fallback && empty( $payload['has_sessions'] ) ) {
                    $parent = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_cal_events WHERE id = %d", (int) $old->calendar_event_id ) );
                    if ( ! $parent || 'parent' === (string) ( $parent->event_type ?? '' ) ) return new WP_Error( 'calendar_sessions_required', 'The compensation journal does not contain the published occurrence schedule.' );
                }
                if ( ! is_wp_error( $payload ) && ! empty( $payload['has_sessions'] ) && ! empty( $old->calendar_event_id ) ) {
                    $payload = $this->bind_calendar_session_ids( (int) $old->calendar_event_id, $payload, $snapshot );
                }
            } catch ( Throwable $error ) {
                $payload = new WP_Error( 'calendar_payload_invalid', 'The Calendar restoration payload could not be planned.' );
            }
            if ( is_wp_error( $payload ) ) return $payload;
            $calendar_restorations[$id] = $payload;
        }
        $zoom = class_exists( 'IARF_LMS_Zoom_Service' ) ? new IARF_LMS_Zoom_Service() : null;

        foreach ( $current as $id => $item ) {
            if ( isset( $previous[$id] ) ) continue;
            if ( ! empty( $item->calendar_event_id ) ) {
                $guarded = $guard_provider();
                if ( is_wp_error( $guarded ) ) return $guarded;
                $request = new WP_REST_Request( 'DELETE', '/iarf-cal/v1/events/' . (int) $item->calendar_event_id ); $request->set_param( 'force', true );
                $response = IARF_Events_Service::dispatch_request( $request );
                if ( $rest_failed( $response ) ) $errors[] = 'Could not remove candidate Calendar event ' . (int) $item->calendar_event_id . '.';
                else $this->forget_calendar_payload_hash( (int) $item->calendar_event_id );
            }
            if ( $zoom && ! empty( $item->zoom_meeting_id ) && ( $item->zoom_mode ?? '' ) === 'generated' ) {
                $guarded = $guard_provider();
                if ( is_wp_error( $guarded ) ) return $guarded;
                $deleted = $zoom->delete_meeting( $item->zoom_meeting_id );
                if ( is_wp_error( $deleted ) ) $errors[] = $deleted->get_error_message();
            }
        }

        // Remove provider records created for a candidate when the previously
        // published row either had no provider record or used a different ID.
        foreach ( $previous as $id => $entry ) {
            $old = $entry['row'];
            $candidate = $current[$id] ?? null;
            if ( ! $candidate ) continue;
            if ( ! empty( $candidate->calendar_event_id ) && (int) $candidate->calendar_event_id !== (int) ( $old->calendar_event_id ?? 0 ) ) {
                $guarded = $guard_provider();
                if ( is_wp_error( $guarded ) ) return $guarded;
                $request = new WP_REST_Request( 'DELETE', '/iarf-cal/v1/events/' . (int) $candidate->calendar_event_id );
                $request->set_param( 'force', true );
                $response = IARF_Events_Service::dispatch_request( $request );
                if ( $rest_failed( $response ) ) $errors[] = 'Could not remove replacement Calendar event ' . (int) $candidate->calendar_event_id . '.';
                else $this->forget_calendar_payload_hash( (int) $candidate->calendar_event_id );
            }
            if ( $zoom && ! empty( $candidate->zoom_meeting_id ) && (string) $candidate->zoom_meeting_id !== (string) ( $old->zoom_meeting_id ?? '' ) ) {
                $guarded = $guard_provider();
                if ( is_wp_error( $guarded ) ) return $guarded;
                $deleted = $zoom->delete_meeting( $candidate->zoom_meeting_id );
                if ( is_wp_error( $deleted ) ) $errors[] = $deleted->get_error_message();
            }
        }

        $course = (object) $snapshot['course'];
        foreach ( $previous as $id => &$entry ) {
            $old = $entry['row'];
            $live = $current[$id] ?? null;
            if ( $zoom && ! empty( $old->zoom_meeting_id ) && ( ( $old->zoom_mode ?? 'generated' ) === 'generated' )
                && ! IARF_LMS_Zoom_Historical_Meeting_Policy::date_past( $old->start_date ?? '' ) ) {
                if ( $live && ! empty( $live->zoom_meeting_id ) && $live->zoom_meeting_id !== $old->zoom_meeting_id ) {
                    $guarded = $guard_provider();
                    if ( is_wp_error( $guarded ) ) return $guarded;
                    $deleted = $zoom->delete_meeting( $live->zoom_meeting_id );
                    if ( is_wp_error( $deleted ) ) $errors[] = $deleted->get_error_message();
                }
                $guarded = $guard_provider();
                if ( is_wp_error( $guarded ) ) return $guarded;
                $restored = $zoom->update_meeting( $old->zoom_meeting_id, $course->title . ' - ' . $old->title, $old->start_date . ' UTC', (int) $old->duration_minutes, $course->timezone );
                if ( is_wp_error( $restored ) ) {
                    $compensation_key = hash( 'sha256', implode( '|', [ 'compensate', (int) $course_id, (int) $id, (int) ( $course->content_revision ?? 0 ) ] ) );
                    $guarded = $guard_provider();
                    if ( is_wp_error( $guarded ) ) return $guarded;
                    $created = $zoom->create_meeting( $course->title . ' - ' . $old->title, $old->start_date . ' UTC', (int) $old->duration_minutes, $course->timezone, $compensation_key );
                    if ( ! is_wp_error( $created ) ) {
                        $old->zoom_meeting_id = $created['id']; $old->zoom_join_url = $created['join_url']; $old->zoom_passcode = $created['password'] ?? '';
                    } else $errors[] = $created->get_error_message();
                }
            }
            if ( isset( $calendar_restorations[$id] ) ) {
                $payload = $calendar_restorations[$id];
                $event_id = (int) $old->calendar_event_id;
                $request = new WP_REST_Request( 'PUT', '/iarf-cal/v1/events/' . $event_id );
                $request->set_body_params( $payload ); $request->set_param( 'bypass_requirements', true );
                $prior_policy = IARF_LMS_Publication_Notification_Policy::from_snapshot( $snapshot );
                $prior_policy['announcements'] = 'suppress';
                $request->set_param( 'notification_policy', $prior_policy );
                $guarded = $guard_provider();
                if ( is_wp_error( $guarded ) ) return $guarded;
                $response = $this->dispatch_bound_calendar_request( $request, $prior_policy );
                if ( is_wp_error( $response ) ) return $response;
                if ( $response->is_error() && empty( $payload['has_sessions'] ) ) {
                    $adopted = $this->find_calendar_event_by_source_revision( $course_id, (int) $old->id, (string) ( $payload['source_revision'] ?? '' ) );
                    $request = new WP_REST_Request( $adopted ? 'PUT' : 'POST', $adopted ? '/iarf-cal/v1/events/' . $adopted : '/iarf-cal/v1/events' );
                    $request->set_body_params( $payload ); $request->set_param( 'bypass_requirements', true );
                    $request->set_param( 'notification_policy', $prior_policy );
                    $guarded = $guard_provider();
                    if ( is_wp_error( $guarded ) ) return $guarded;
                    $response = $this->dispatch_bound_calendar_request( $request, $prior_policy );
                }
                if ( is_wp_error( $response ) ) return $response;
                if ( ! $response->is_error() ) { $data = $response->get_data(); $old->calendar_event_id = (int) ( $data['id'] ?? $event_id ); $this->persist_calendar_payload_hash( (int) $old->calendar_event_id, $this->get_calendar_payload_hash( $payload ) ); }
                else return new WP_Error( 'publication_integration_compensation_failed', 'Could not restore Calendar event for syllabus item ' . (int) $old->id . '.' );
            }
            $snapshot['syllabus'][$entry['index']] = (array) $old;
            if ( $live ) {
                $guarded = $guard_provider();
                if ( is_wp_error( $guarded ) ) return $guarded;
                if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_syllabus', [ 'calendar_event_id' => (int) $old->calendar_event_id, 'zoom_meeting_id' => (string) $old->zoom_meeting_id, 'zoom_join_url' => (string) $old->zoom_join_url, 'zoom_passcode' => (string) $old->zoom_passcode ], [ 'id' => $id, 'course_id' => $course_id ] ) ) $errors[] = 'Could not persist restored provider identifiers for syllabus item ' . (int) $id . '.';
            }
        }
        unset( $entry );
        $payload = wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        if ( $payload ) {
            $guarded = $guard_provider();
            if ( is_wp_error( $guarded ) ) return $guarded;
            // Only the baseline row is written, and only while it is still the published revision. A release that went live
            // meanwhile keeps its own payload. Zero rows is not an error: the baseline may no longer be published, or may already hold this payload.
            if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}iarf_lms_course_revisions SET payload = %s, checksum = %s WHERE id = %d AND revision_state = 'published' AND id = (SELECT published_revision_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d)", $payload, hash( 'sha256', $payload ), $baseline_revision_id, $course_id ) ) ) $errors[] = 'Could not persist the compensated published snapshot.';
            if ( class_exists( 'IARF_LMS_Course_Card' ) ) IARF_LMS_Course_Card::forget( $baseline_revision_id );
        }
        return $errors ? new WP_Error( 'publication_integration_compensation_failed', implode( ' ', $errors ), [ 'errors' => $errors ] ) : true;
    }

    /**
     * Use one item title for a single session and retain series/session context.
     * Occurrences belong to their parent session and do not increase its count.
     *
     * @param object $course Published course record.
     * @param object $item Published parent session.
     * @param array $indexed_rows Published syllabus rows, indexed with a row key.
     * @return string Calendar event title.
     */
    public static function calendar_event_title( $course, $item, array $indexed_rows ) {
        $course_title = trim( (string) ( $course->title ?? '' ) );
        $session_title = trim( (string) ( $item->title ?? '' ) );
        if ( '' === $course_title ) return $session_title;
        if ( '' === $session_title ) return $course_title;

        $sessions = 0;
        foreach ( $indexed_rows as $entry ) {
            if ( 0 === (int) ( $entry['row']->parent_id ?? 0 ) ) ++$sessions;
        }
        $normalized_course = preg_replace( '/\s+/u', ' ', $course_title ) ?? $course_title;
        $normalized_session = preg_replace( '/\s+/u', ' ', $session_title ) ?? $session_title;
        if ( 1 === $sessions || 0 === strcasecmp( $normalized_course, $normalized_session ) ) {
            return $course_title;
        }
        return $course_title . ': ' . $session_title;
    }

    private function calendar_payload_from_snapshot( $course, $item, $indexed_rows, $snapshot = null ) {
        $image_id = 0;
        $image_url = '';
        $image_review_required = false;
        try {
            $image = IARF_LMS_Published_Calendar_Image_Service::resolve_snapshot_image( (array) $course, (array) $item );
            if ( is_array( $image ) ) {
                $image_review_required = ! empty( $image['review_required'] );
                $resolved_id = $image['image_id'] ?? 0;
                if ( is_int( $resolved_id ) || ( is_string( $resolved_id ) && '' !== trim( $resolved_id ) ) ) {
                    $validated_id = filter_var( $resolved_id, FILTER_VALIDATE_INT );
                    if ( false !== $validated_id && $validated_id > 0 ) {
                        $image_id = (int) $validated_id;
                    }
                }
                if ( 0 === $image_id && is_string( $image['image_url'] ?? null ) ) {
                    $image_url = (string) $image['image_url'];
                }
            }
        } catch ( Throwable $error ) {
            // A media projection is optional; a missing public image stays blank.
        }
        $image_identity = $image_review_required
            ? ''
            : IARF_LMS_Calendar_Image_Intent::for_item( (array) $course, (array) $item, is_array( $snapshot ) ? $snapshot : null );
        $payload = [
            'title' => self::calendar_event_title( $course, $item, $indexed_rows ), 'description' => $item->description,
            'event_timezone' => $course->timezone, 'category_id' => self::calendar_category_id( (string) $course->type ),
            'location_type' => 'online', 'contact_user_id' => 0, 'requires_registration' => (bool) $course->requires_enrollment,
            'registration_link' => IARF_LMS_Permalink_Service::course_url( $course ),
            'course_link' => IARF_LMS_Permalink_Service::course_url( $course, 'content', $item ),
            'bypass_requirements' => true,
        ];
        if ( ! $image_review_required ) {
            $payload['image_id'] = $image_id;
            $payload['image_url'] = $image_url;
        }
        $children = [];
        foreach ( $indexed_rows as $entry ) if ( (int) $entry['row']->parent_id === (int) $item->id ) $children[] = $entry['row'];
        if ( $children ) {
            $payload['has_sessions'] = true; $payload['sessions'] = [];
            foreach ( $children as $child ) {
                if ( empty( $child->start_date ) ) continue;
                $start = ( new DateTimeImmutable( $child->start_date, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( $course->timezone ?: 'UTC' ) );
                $payload['sessions'][] = [ 'id' => 0, 'source_sub_id' => (int) $child->id, 'title' => $child->title, 'start_date' => $start->format( 'Y-m-d H:i:s' ), 'end_date' => $start->modify( '+' . (int) $child->duration_minutes . ' minutes' )->format( 'Y-m-d H:i:s' ) ];
            }
            if ( ! $payload['sessions'] ) return $this->publication_preflight_error( 'calendar_sessions_required', $item );
        } else {
            if ( empty( $item->start_date ) ) return $this->publication_preflight_error( 'calendar_start_required', $item );
            $start = ( new DateTimeImmutable( $item->start_date, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( $course->timezone ?: 'UTC' ) );
            $payload['start_date'] = $start->format( 'Y-m-d H:i:s' ); $payload['end_date'] = $start->modify( '+' . (int) $item->duration_minutes . ' minutes' )->format( 'Y-m-d H:i:s' );
        }
        return $this->finalize_calendar_payload( array_merge(
            $payload,
            $this->calendar_source_payload( $course, (int) $item->id, $snapshot )
        ), $image_identity );
    }

    /** Resolve provider child IDs without mutating legacy rows during reads/previews. */
    private function bind_calendar_session_ids( $event_id, array $payload, $baseline ) {
        global $wpdb;
        $conflict = static function () {
            return new WP_Error( 'calendar_session_identity_conflict', 'Calendar occurrence identity is missing or ambiguous. Reload and review the published schedule.', [ 'status' => 409 ] );
        };
        $wpdb->last_error = '';
        $parent = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_cal_events WHERE id = %d", $event_id ) );
        if ( ! empty( $wpdb->last_error ) || ! $parent || ! empty( $parent->parent_id ) || 'iarf_lms' !== (string) ( $parent->source_type ?? '' )
            || (int) ( $parent->source_id ?? 0 ) !== (int) $payload['source_id']
            || (int) ( $parent->source_sub_id ?? 0 ) !== (int) $payload['source_sub_id'] ) return $conflict();
        $children = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_cal_events WHERE parent_id = %d ORDER BY id", $event_id ) );
        if ( ! is_array( $children ) || ! empty( $wpdb->last_error ) ) return $conflict();
        $baseline_schedules = [];
        foreach ( (array) ( $baseline['syllabus'] ?? [] ) as $row ) {
            if ( (int) ( $row['parent_id'] ?? 0 ) !== (int) $payload['source_sub_id'] || empty( $row['start_date'] ) ) continue;
            try {
                $start = new DateTimeImmutable( $row['start_date'], new DateTimeZone( 'UTC' ) );
            } catch ( Throwable $error ) {
                return $conflict();
            }
            $key = $start->format( 'Y-m-d H:i:s' ) . '|' . $start->modify( '+' . (int) $row['duration_minutes'] . ' minutes' )->format( 'Y-m-d H:i:s' );
            $baseline_schedules[$key][] = (int) $row['id'];
        }
        $mapping = [];
        foreach ( $children as $child ) {
            if ( 'session' !== (string) ( $child->event_type ?? '' ) || 'iarf_lms' !== (string) ( $child->source_type ?? '' )
                || (int) ( $child->source_id ?? 0 ) !== (int) $payload['source_id'] ) return $conflict();
            $occurrence_id = (int) ( $child->source_sub_id ?? 0 );
            if ( $occurrence_id === (int) $payload['source_sub_id'] ) {
                $matches = $baseline_schedules[(string) $child->start_date . '|' . (string) $child->end_date] ?? [];
                if ( 1 !== count( $matches ) ) return $conflict();
                $occurrence_id = $matches[0];
            }
            if ( $occurrence_id < 1 || isset( $mapping[$occurrence_id] ) ) return $conflict();
            $mapping[$occurrence_id] = (int) $child->id;
        }
        $seen = [];
        foreach ( $payload['sessions'] as &$session ) {
            $occurrence_id = (int) $session['source_sub_id'];
            if ( $occurrence_id < 1 || isset( $seen[$occurrence_id] ) ) return $conflict();
            $seen[$occurrence_id] = true;
            $session['id'] = $mapping[$occurrence_id] ?? 0;
        }
        unset( $session );
        return $payload;
    }

    /** Read-only Calendar intent planner shared by preview and dispatch. */
    private function plan_calendar_item( $course_id, $course, $item, $rows, $previous, $previous_snapshot, $candidate_snapshot ) {
        $item_id = (int) $item->id;
        $old = $previous[$item_id] ?? null;
        $event_id = (int) ( $item->calendar_event_id ?: ( $old->calendar_event_id ?? 0 ) );
        if ( empty( $item->publish_to_calendar ) ) {
            return [ 'action' => $event_id ? 'delete' : 'disabled', 'reason' => 'calendar_disabled', 'syllabus_id' => $item_id, 'event_id' => $event_id ];
        }
        $indexed = [];
        foreach ( $rows as $row ) $indexed[(int) $row->id] = [ 'row' => $row ];
        try {
            $payload = $this->calendar_payload_from_snapshot( $course, $item, $indexed, $candidate_snapshot );
        } catch ( Throwable $error ) {
            return new WP_Error( 'calendar_payload_invalid', 'The Calendar payload could not be planned.' );
        }
        if ( is_wp_error( $payload ) ) return $payload;
        if ( ! empty( $payload['has_sessions'] ) && empty( $payload['sessions'] ) ) return $this->publication_preflight_error( 'calendar_sessions_required', $item );
        if ( empty( $payload['has_sessions'] ) && empty( $item->start_date ) ) return $this->publication_preflight_error( 'calendar_start_required', $item );
        if ( $this->published_calendar_payload_unchanged( $course_id, $item, $event_id, $payload, $previous_snapshot ) ) {
            return [ 'action' => 'unchanged', 'reason' => 'published_intent_equal', 'syllabus_id' => $item_id, 'event_id' => $event_id, 'payload' => $payload ];
        }
        $hash = $this->get_calendar_payload_hash( $payload );
        if ( $event_id && '' !== $hash && $this->get_persisted_calendar_payload_hash( $event_id ) === $hash ) {
            return [ 'action' => 'unchanged', 'reason' => 'persisted_payload_equal', 'syllabus_id' => $item_id, 'event_id' => $event_id, 'payload' => $payload ];
        }
        if ( ! $event_id ) $event_id = $this->find_calendar_event_by_source_revision( $course_id, $item_id, (string) ( $payload['source_revision'] ?? '' ) );
        if ( $event_id && ! empty( $payload['has_sessions'] ) ) {
            try {
                $payload = $this->bind_calendar_session_ids( $event_id, $payload, is_array( $previous_snapshot ) ? $previous_snapshot : $candidate_snapshot );
            } catch ( Throwable $error ) {
                return new WP_Error( 'calendar_session_identity_conflict', 'The published occurrence schedule could not be read.', [ 'status' => 409 ] );
            }
            if ( is_wp_error( $payload ) ) return $payload;
        }
        return [ 'action' => $event_id ? 'update' : 'create', 'reason' => $event_id ? 'source_intent_changed' : 'unbound_new_intent', 'syllabus_id' => $item_id, 'event_id' => (int) $event_id, 'payload' => $payload ];
    }

    public function preview_calendar_effects( $course_id, $candidate_snapshot, $previous_snapshot = null ) {
        if ( ! is_array( $candidate_snapshot ) || empty( $candidate_snapshot['course'] ) ) return [];
        $course = (object) $candidate_snapshot['course'];
        $rows = [];
        foreach ( (array) ( $candidate_snapshot['syllabus'] ?? [] ) as $row ) $rows[(int) $row['id']] = (object) $row;
        $previous = [];
        foreach ( (array) ( $previous_snapshot['syllabus'] ?? [] ) as $row ) $previous[(int) $row['id']] = (object) $row;
        $effects = [];
        foreach ( $previous as $id => $old ) {
            if ( isset( $rows[$id] ) || empty( $old->calendar_event_id ) ) continue;
            $effects[] = [ 'action' => 'delete', 'reason' => 'syllabus_removed', 'syllabus_id' => (int) $id, 'event_id' => (int) $old->calendar_event_id ];
        }
        foreach ( $rows as $item ) {
            if ( (int) ( $item->parent_id ?? 0 ) ) continue;
            $plan = $this->plan_calendar_item( $course_id, $course, $item, $rows, $previous, $previous_snapshot, $candidate_snapshot );
            if ( is_wp_error( $plan ) ) return $plan;
            unset( $plan['payload'] );
            $effects[] = $plan;
        }
        return $effects;
    }

    /**
     * Refresh the organisers and speakers of the sessions a published revision holds, from that revision. Only the
     * people's profile details (name, photo, bio and links) follow the Library; who is listed stays as published.
     * A course without a published revision has nothing public to refresh, so the calendar is left alone.
     */
    public function resync_calendar_snapshots( $course_id, $published_snapshot = null ) {
        global $wpdb;
        $course = $this->get_course_record( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( null === $published_snapshot ) $published_snapshot = $this->published_snapshot_for_course( $course_id );
        if ( ! is_array( $published_snapshot ) ) return [];
        $published_snapshot = $this->with_current_profiles( $published_snapshot, $course_id );
        $published_sessions = array_map( 'intval', array_column( (array) ( $published_snapshot['syllabus'] ?? [] ), 'id' ) );
        $items = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, calendar_event_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d AND calendar_event_id > 0",
            (int) $course_id
        ) );
        $warnings = [];
        foreach ( $items as $item ) {
            if ( ! in_array( (int) $item->id, $published_sessions, true ) ) continue;
            $payload = $this->calendar_source_payload( $course, (int) $item->id, $published_snapshot );
            $payload['contact_user_id'] = 0;
            $payload['bypass_requirements'] = true;
            $request = new WP_REST_Request( 'PUT', '/iarf-cal/v1/events/' . (int) $item->calendar_event_id );
            $request->set_body_params( $payload );
            $response = IARF_Events_Service::dispatch_request( $request );
            if ( $response->is_error() ) {
                $data = $response->get_data();
                $warnings[] = [
                    'calendar_event_id' => (int) $item->calendar_event_id,
                    'message' => is_array( $data ) ? ( $data['message'] ?? 'Calendar sync failed.' ) : 'Calendar sync failed.',
                ];
                continue;
            }
        }
        return $warnings;
    }

    /** The course's last published revision as a snapshot, or null when it has none. */
    private function published_snapshot_for_course( $course_id ) {
        if ( ! class_exists( 'IARF_LMS_Publication_Service' ) ) return null;
        $snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( (int) $course_id );
        return is_array( $snapshot ) ? $snapshot : null;
    }

    /**
     * The snapshot with the current profile details of the people it names, matched by Library author. Roles,
     * sessions and who is listed are left as they were published.
     */
    private function with_current_profiles( array $snapshot, $course_id ) {
        $live = ( new IARF_LMS_Contributor_Service() )->get_for_course( (int) $course_id );
        $fields = [ 'name', 'photo_url', 'bio', 'profile_url', 'network_profile_url' ];
        $profiles = [];
        foreach ( [ 'contributors', 'organisers' ] as $key ) {
            foreach ( (array) ( $live[ $key ] ?? [] ) as $row ) {
                $author_id = (int) ( $row['library_author_id'] ?? 0 );
                if ( $author_id > 0 ) $profiles[ $author_id ] = array_intersect_key( $row, array_flip( $fields ) );
            }
        }
        $refresh = static function ( $rows ) use ( $profiles ) {
            $rows = (array) $rows;
            foreach ( $rows as $index => $row ) {
                $author_id = is_array( $row ) ? (int) ( $row['library_author_id'] ?? 0 ) : 0;
                if ( isset( $profiles[ $author_id ] ) ) $rows[ $index ] = array_merge( $row, $profiles[ $author_id ] );
            }
            return $rows;
        };
        $relationships = (array) ( $snapshot['course_relationships'] ?? [] );
        foreach ( [ 'contributors', 'organisers' ] as $key ) {
            if ( isset( $relationships[ $key ] ) ) $relationships[ $key ] = $refresh( $relationships[ $key ] );
        }
        $snapshot['course_relationships'] = $relationships;
        $sessions = (array) ( $snapshot['syllabus_relationships'] ?? [] );
        foreach ( $sessions as $syllabus_id => $rows ) $sessions[ $syllabus_id ] = $refresh( $rows );
        $snapshot['syllabus_relationships'] = $sessions;
        return $snapshot;
    }

    private function finalize_calendar_payload( $payload, $image_identity = '' ) {
        if ( ! is_array( $payload ) ) return $payload;
        unset( $payload['source_revision'] );
        $revision_basis = $payload;
        $revision_basis['calendar_image_intent'] = is_string( $image_identity ) ? $image_identity : '';
        $payload['source_revision'] = hash( 'sha256', wp_json_encode( $this->normalize_calendar_payload_for_hash( $revision_basis ) ) );
        return $payload;
    }

    private function get_persisted_calendar_payload_hash( $event_id ) {
        $event_id = (int) $event_id;
        if ( $event_id <= 0 ) return '';
        return (string) get_option( 'iarf_lms_calendar_payload_hash_' . $event_id, '' );
    }

    private function get_calendar_payload_hash( $payload ) {
        if ( empty($payload) || !is_array($payload) ) return '';

        $normalized = $this->normalize_calendar_payload_for_hash( $payload );
        $encoded = wp_json_encode( $normalized );

        return is_string($encoded) ? md5($encoded) : '';
    }

    private function normalize_calendar_payload_for_hash( $value ) {
        if ( !is_array($value) ) return $value;

        // Provider row IDs are bookkeeping; occurrence source identity is semantic.
        if ( isset( $value['sessions'] ) && is_array( $value['sessions'] ) ) {
            foreach ( $value['sessions'] as &$session ) if ( is_array( $session ) ) unset( $session['id'] );
            unset( $session );
        }

        if ( $this->is_list_array($value) ) {
            return array_map([ $this, 'normalize_calendar_payload_for_hash' ], $value);
        }

        ksort($value);
        foreach ($value as $key => $item) {
            $value[$key] = $this->normalize_calendar_payload_for_hash($item);
        }

        return $value;
    }

    private function is_list_array( $value ) {
        if ( !is_array($value) ) return false;

        $expected_index = 0;
        foreach ( array_keys($value) as $key ) {
            if ( $key !== $expected_index ) return false;
            $expected_index++;
        }

        return true;
    }

    private function persist_calendar_payload_hash( $event_id, $payload_hash ) {
        $event_id = (int) $event_id;
        if ( $event_id <= 0 || $payload_hash === '' ) return;

        update_option( 'iarf_lms_calendar_payload_hash_' . $event_id, $payload_hash, false );
    }

    private function forget_calendar_payload_hash( $event_id ) {
        if ( (int) $event_id > 0 ) delete_option( 'iarf_lms_calendar_payload_hash_' . (int) $event_id );
    }
}
