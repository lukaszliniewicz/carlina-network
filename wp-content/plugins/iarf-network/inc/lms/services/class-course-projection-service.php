<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-iarf-lms-attachment-download-source.php';
require_once __DIR__ . '/class-iarf-lms-syllabus-download-source.php';
require_once __DIR__ . '/class-course-cover-service.php';
require_once __DIR__ . '/class-media-track-reader.php';
require_once __DIR__ . '/class-recording-plan.php';
require_once __DIR__ . '/class-published-snapshot-reader.php';
require_once __DIR__ . '/class-course-card.php';
require_once __DIR__ . '/class-unit-progression.php';
require_once __DIR__ . '/class-session-header-layout-schema.php';
require_once dirname( __DIR__, 2 ) . '/profiles/class-profile-public-biography.php';

/**
 * Actor-scoped LMS course read projection.
 *
 * This service owns catalogue/detail hydration and course image/media
 * projection. Lifecycle commands and publication compensation remain in
 * IARF_Course_Service.
 */
final class IARF_LMS_Course_Projection_Service {
    /** The SQL form of IARF_LMS_Access_Policy::is_published_lifecycle() for the courses table as c. */
    private const PUBLISHED_LIFECYCLE_SQL = "c.status IN ('published', 'archived') AND c.published_revision_id > 0";

    private $course_image_cache = [];

    /**
     * Scheduled syllabus projection for the actor-scoped Network calendar.
     *
     * Rows come from each course's published snapshot only (a published or
     * archived course, never a draft), one per time slot (repeated sessions
     * yield their occurrences, never the parent), so an editor's unpublished
     * change never reaches members. Each row keeps the
     * syllabus row shape plus course_title, course_slug and course_timezone
     * from the same snapshot. reminder_sent is delivery state, not editorial
     * content: it is read from the working row only while that row still
     * starts at the published time, as the reminder sender marks it.
     */
    public static function calendar_rows_for_courses( array $course_ids, $from_mysql, $to_mysql ) {
        $course_ids = array_values( array_unique( array_filter( array_map( 'absint', $course_ids ) ) ) );
        if ( ! $course_ids ) return array();
        $from = IARF_LMS_Published_Snapshot_Reader::start_timestamp( (string) $from_mysql );
        $to = IARF_LMS_Published_Snapshot_Reader::start_timestamp( (string) $to_mysql );
        if ( null === $from || null === $to ) return array();

        // Archived courses stay in members' Calendars, past sessions included.
        $snapshots = ( new IARF_LMS_Published_Snapshot_Reader() )->get_many( $course_ids, true );
        $rows = array();
        foreach ( $course_ids as $course_id ) {
            $snapshot = $snapshots[$course_id] ?? null;
            $course = is_array( $snapshot ) && is_array( $snapshot['course'] ?? null ) ? $snapshot['course'] : null;
            if ( ! $course ) continue;
            foreach ( IARF_LMS_Published_Snapshot_Reader::leaf_rows( $snapshot ) as $row ) {
                $start = IARF_LMS_Published_Snapshot_Reader::start_timestamp( $row['start_date'] ?? null );
                $duration = null === ( $row['duration_minutes'] ?? null ) ? 60 : max( 1, (int) $row['duration_minutes'] );
                if ( $start >= $to || $start + $duration * 60 < $from ) continue;
                $row['course_id'] = $course_id;
                $row['course_title'] = (string) ( $course['title'] ?? '' );
                $row['course_slug'] = (string) ( $course['slug'] ?? '' );
                $row['course_timezone'] = (string) ( $course['timezone'] ?? '' );
                $row['reminder_sent'] = 0;
                $row['_start'] = $start;
                $rows[] = $row;
            }
        }
        usort( $rows, static function( $left, $right ) {
            return array( $left['_start'], (int) $left['id'] ) <=> array( $right['_start'], (int) $right['id'] );
        } );
        $rows = array_slice( $rows, 0, 2000 );
        if ( ! $rows ) return array();

        global $wpdb;
        $leaf_ids = array_map( static function( $row ) { return (int) $row['id']; }, $rows );
        $delivery = array();
        foreach ( (array) $wpdb->get_results( $wpdb->prepare(
            sprintf( "SELECT id,start_date,reminder_sent FROM {$wpdb->prefix}iarf_lms_syllabus WHERE id IN (%s)", implode( ',', array_fill( 0, count( $leaf_ids ), '%d' ) ) ),
            $leaf_ids
        ), ARRAY_A ) as $working ) {
            $delivery[(int) ( $working['id'] ?? 0 )] = $working;
        }
        foreach ( $rows as &$row ) {
            $working = $delivery[(int) $row['id']] ?? null;
            if ( $working && (string) ( $working['start_date'] ?? '' ) === (string) $row['start_date'] ) {
                $row['reminder_sent'] = (int) ( $working['reminder_sent'] ?? 0 );
            }
            unset( $row['_start'] );
            $row = (object) $row;
        }
        unset( $row );
        return $rows;
    }

    /**
     * Project the subset of actor-visible courses with automatic 24-hour
     * syllabus reminders enabled.
     */
    public static function reminder_enabled_course_ids( array $course_ids ) {
        $course_ids = array_values( array_unique( array_filter( array_map( 'absint', $course_ids ) ) ) );
        if ( ! $course_ids ) return array();

        global $wpdb;
        $courses = $wpdb->prefix . 'iarf_lms_courses';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $courses ) ) !== $courses ) {
            return array();
        }
        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            sprintf( "SELECT id FROM {$wpdb->prefix}iarf_lms_courses
             WHERE enable_reminders = 1 AND id IN (%s)", implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) ),
            $course_ids
        ) ) );
    }

    public function get_courses( $scope, $user_id, array $options = [], ?array &$course_records = null ) {
        if ( null !== $course_records ) $course_records = [];
        global $wpdb;
        $is_network_member = IARF_LMS_Access_Policy::is_network_member( $user_id );
        // A card read takes each published course's card in place of its whole snapshot.
        $card_mode = ( $options['fields'] ?? '' ) === 'card';
        $language_table = $wpdb->prefix . 'iarf_lms_course_languages';
        $language_table_ready = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $language_table ) ) === $language_table;
        // One access answer per course and language bag, from the shared
        // translation-access service (direct assignment, declared reviewer,
        // bound invitation, shared grant, manager no longer excluded).
        $assigned_translation_languages = array();
        $translation_access_by_course = array();
        $translation_all_languages = array();
        if ( $user_id && $language_table_ready && class_exists( 'IARF_LMS_Translation_Access' ) ) {
            $catalogue_access = IARF_LMS_Translation_Access::catalogue_access( (int) $user_id );
            $translation_access_by_course = $catalogue_access['courses'];
            $translation_all_languages = $catalogue_access['all_languages'];
            foreach ( $translation_access_by_course as $catalogue_course_id => $by_language ) {
                foreach ( (array) $by_language as $code => $slim ) {
                    if ( ! empty( $slim['read'] ) ) $assigned_translation_languages[(int) $catalogue_course_id][] = (string) $code;
                }
            }
        }

        $sql = "SELECT c.*,
                (SELECT MIN(start_date) FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = c.id AND start_date IS NOT NULL) as first_session_date,
                (SELECT MAX(start_date) FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = c.id AND start_date IS NOT NULL) as last_session_date,
                (SELECT MIN(start_date) FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = c.id AND start_date > UTC_TIMESTAMP()) as next_session_date,
                (SELECT id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = c.id AND start_date > UTC_TIMESTAMP() ORDER BY start_date ASC, (parent_id > 0) DESC, id ASC LIMIT 1) as next_session_id,
                (SELECT title FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = c.id AND start_date > UTC_TIMESTAMP() ORDER BY start_date ASC, (parent_id > 0) DESC, id ASC LIMIT 1) as next_session_title,
                (SELECT duration_minutes FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = c.id AND start_date > UTC_TIMESTAMP() ORDER BY start_date ASC, (parent_id > 0) DESC, id ASC LIMIT 1) as next_session_duration_minutes
                FROM {$wpdb->prefix}iarf_lms_courses c WHERE 1=1";

        if ( $scope === 'mine' && $is_network_member ) {
            $sql .= $wpdb->prepare(" AND c.id IN (SELECT course_id FROM {$wpdb->prefix}iarf_lms_enrollment WHERE user_id = %d AND status IN ('active', 'completed'))", $user_id);
            $sql .= ' AND ' . self::PUBLISHED_LIFECYCLE_SQL;
        } elseif ( $scope === 'instructor' && $is_network_member && ! current_user_can( 'manage_options' ) ) {
            $staff_available = class_exists( 'IARF_LMS_Course_Staff_Repository' )
                && ( new IARF_LMS_Course_Staff_Repository() )->is_available();
            if ( $staff_available ) {
                $sql .= $wpdb->prepare(
                    " AND (c.manager_user_id = %d OR (c.manager_user_id = 0 AND c.instructor_id = %d) OR EXISTS (
                        SELECT 1 FROM {$wpdb->prefix}iarf_lms_course_staff cs
                        WHERE cs.course_id = c.id AND cs.user_id = %d AND cs.status = 'active'
                    ))",
                    $user_id,
                    $user_id,
                    $user_id
                );
            } else {
                $sql .= $wpdb->prepare(
                    " AND (c.manager_user_id = %d OR (c.manager_user_id = 0 AND c.instructor_id = %d))",
                    $user_id,
                    $user_id
                );
            }
        } elseif ( $scope === 'translations' && $is_network_member && $language_table_ready && ! empty( $translation_all_languages ) ) {
            // Staff and whole-kind shared grants may read every course in
            // their languages; the per-course answers below still decide
            // whether each listed course is offered to this reader.
        } elseif ( $scope === 'translations' && $is_network_member && $language_table_ready ) {
            $translation_course_ids = array_keys( $assigned_translation_languages );
            if ( $translation_course_ids ) {
                $sql .= $wpdb->prepare(
                    sprintf( " AND c.id IN (%s)", implode( ',', array_fill( 0, count( $translation_course_ids ), '%d' ) ) ),
                    $translation_course_ids
                );
            } else {
                $sql .= ' AND 1=0';
            }
        } elseif ( $scope === 'translations' ) {
            $sql .= ' AND 1=0';
        } else {
            if ( current_user_can('manage_options') ) {
                // Site administrators can audit every lifecycle state.
            } elseif ( $is_network_member ) {
                $sql .= ' AND ' . self::PUBLISHED_LIFECYCLE_SQL;
            } else {
                // Logged-out visitors receive the same published catalogue
                // metadata as members; content permissions are projected below.
                $sql .= ' AND ' . self::PUBLISHED_LIFECYCLE_SQL;
            }
        }

        $sql .= " ORDER BY c.created_at DESC";
        if ( array_key_exists( 'candidate_limit', $options ) ) {
            $candidate_limit = max( 1, min( 120, (int) $options['candidate_limit'] ) );
            $sql .= $wpdb->prepare( ' LIMIT %d', $candidate_limit );
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL is built from literal/trusted-prefix fragments and separately prepared actor/ID/limit values.
        $courses = $wpdb->get_results( $sql );
        $syllabus_rows_by_course = [];
        $course_ids = array_values( array_filter( array_map( 'intval', wp_list_pluck( (array) $courses, 'id' ) ) ) );
        if ( $course_ids ) {
            // The session layout column exists only after its WP-CLI command
            // (or on fresh installs); naming it before then would fail the
            // whole catalogue query, so it is selected only when present.
            $layout_column = IARF_LMS_Session_Header_Layout_Schema::column_ready() ? ',header_layout' : '';
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The layout fragment is a fixed literal chosen by the schema probe; course IDs remain bound placeholders.
            $syllabus_rows = (array) $wpdb->get_results( $wpdb->prepare(
                sprintf( "SELECT id,course_id,parent_id,title,start_date,duration_minutes,sort_order,image_attachment_id,image_position_x,image_position_y,image_fit%s
                 FROM {$wpdb->prefix}iarf_lms_syllabus
                 WHERE course_id IN (%s)
                 ORDER BY course_id ASC,parent_id ASC,sort_order ASC,id ASC", $layout_column, implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) ),
                $course_ids
            ), ARRAY_A );
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
            foreach ( $syllabus_rows as $syllabus_row ) {
                $syllabus_rows_by_course[(int) $syllabus_row['course_id']][] = $syllabus_row;
            }
        }
        $enrollment_status_by_course = [];
        $enrolled_course_ids = [];
        if ( $is_network_member ) {
            foreach ( (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT course_id,status FROM {$wpdb->prefix}iarf_lms_enrollment WHERE user_id = %d",
                (int) $user_id
            ), ARRAY_A ) as $enrollment_row ) {
                $enrollment_course_id = (int) ( $enrollment_row['course_id'] ?? 0 );
                if ( $enrollment_course_id < 1 ) continue;
                $enrollment_status = (string) ( $enrollment_row['status'] ?? '' );
                $enrollment_status_by_course[ $enrollment_course_id ] = $enrollment_status;
                if ( in_array( $enrollment_status, [ 'active', 'completed' ], true ) ) {
                    $enrolled_course_ids[] = $enrollment_course_id;
                }
            }
        }
        // Load once on the first row needing a public snapshot. Include all
        // pointed candidates so each row can retain its fresh management check.
        $snapshot_course_ids = [];
        foreach ( (array) $courses as $course ) {
            if ( 'translations' === $scope && empty( $assigned_translation_languages[(int) $course->id] ) && $user_id && class_exists( 'IARF_LMS_Translation_Access' ) ) {
                foreach ( IARF_LMS_Translation_Access::read_languages( (int) $course->id, (int) $user_id, $course ) as $code ) {
                    $assigned_translation_languages[(int) $course->id][] = $code;
                }
            }
            $translation_workspace = 'translations' === $scope
                && ! empty( $assigned_translation_languages[(int) $course->id] );
            if ( ! $translation_workspace && ! empty( $course->published_revision_id ) ) {
                $snapshot_course_ids[] = (int) $course->id;
            }
        }
        $published_snapshots = null;
        // The catalogue calendar lists published dates only, for every reader:
        // managers read working rows elsewhere in this list, never here.
        $catalogue_calendar = 'all' === $scope;
        $visible_courses = [];
        foreach ($courses as $course) {
            $course_record = null !== $course_records ? clone $course : null;
            $snapshot = null;
            $syllabus_rows_for_upcoming = (array) ( $syllabus_rows_by_course[(int) $course->id] ?? [] );
            $cover_syllabus_rows = $syllabus_rows_for_upcoming;
            $course_translation_languages = array_values( array_unique( $assigned_translation_languages[(int) $course->id] ?? [] ) );
            $course_translation_access = (array) ( $translation_access_by_course[(int) $course->id] ?? [] );
            if ( ! $course_translation_access && $course_translation_languages && class_exists( 'IARF_LMS_Translation_Access' ) ) {
                foreach ( $course_translation_languages as $code ) {
                    $answer = IARF_LMS_Translation_Access::access( (int) $user_id, (int) $course->id, (string) $code, $course );
                    $course_translation_access[ $code ] = array(
                        'read' => (bool) $answer['read'],
                        'can_translate' => 'all' === $answer['save'] || ( is_array( $answer['save'] ) && [] !== $answer['save'] ),
                        'can_submit_review' => 'all' === $answer['submit'] || ( is_array( $answer['submit'] ) && [] !== $answer['submit'] ),
                        'can_approve' => 'all' === $answer['approve'] || ( is_array( $answer['approve'] ) && [] !== $answer['approve'] ),
                        'editable' => $answer['save'],
                        'read_entities' => $answer['read_entities'],
                        'submittable' => $answer['submit'],
                        'approvable' => $answer['approve'],
                    );
                }
            }
            $can_translate = false;
            $can_submit_review = false;
            $can_approve_any = false;
            foreach ( $course_translation_access as $slim ) {
                $can_translate = $can_translate || ! empty( $slim['can_translate'] );
                $can_submit_review = $can_submit_review || ! empty( $slim['can_submit_review'] );
                $can_approve_any = $can_approve_any || ! empty( $slim['can_approve'] );
            }
            $translation_workspace = 'translations' === $scope && $can_translate;
            // A published course without a published revision is not published, so a reader who may not manage it leaves it out.
            if ( 'published' === (string) $course->status && empty( $course->published_revision_id ) && ! IARF_LMS_Access_Policy::can_manage( $course, $user_id ) && ! $translation_workspace ) {
                continue;
            }
            if ( ! IARF_LMS_Access_Policy::can_manage( $course, $user_id ) && ! $translation_workspace && ! empty( $course->published_revision_id ) && class_exists( 'IARF_LMS_Publication_Service' ) ) {
                if ( null === $published_snapshots ) {
                    $published_snapshots = $this->load_published_snapshots( $courses, $snapshot_course_ids, $card_mode );
                }
                $snapshot = $published_snapshots[(int) $course->id] ?? null;
                if ( ! empty( $snapshot['course'] ) ) {
                    foreach ( [ 'title', 'description', 'type', 'access_mode', 'units_open', 'requires_enrollment', 'public_preview', 'image_url', 'image_attachment_id', 'image_thumbnail_path', 'catalogue_image_url', 'catalogue_image_attachment_id', 'catalogue_image_thumbnail_path', 'timezone', 'source_language' ] as $field ) {
                        if ( array_key_exists( $field, $snapshot['course'] ) ) $course->{$field} = $snapshot['course'][$field];
                    }
                    $course->cover_mode = ( $snapshot['course']['cover_mode'] ?? 'fixed' ) === 'schedule' ? 'schedule' : 'fixed';
                    $course->header_layout = ( $snapshot['course']['header_layout'] ?? 'immersive' ) === 'split' ? 'split' : 'immersive';
                    $course->header_image_fit = ( $snapshot['course']['header_image_fit'] ?? 'contain' ) === 'cover' ? 'cover' : 'contain';
                    foreach ( [ 'image_position_x', 'image_position_y' ] as $field ) {
                        $course->{$field} = array_key_exists( $field, $snapshot['course'] )
                            ? $snapshot['course'][$field]
                            : 50;
                    }
                    // Snapshots published before the catalogue-image scope
                    // carry no catalogue crop. They default from their own
                    // legacy cover crop, never from the working draft.
                    foreach ( [ 'x', 'y' ] as $axis ) {
                        $catalogue_field = 'catalogue_image_position_' . $axis;
                        if ( array_key_exists( $catalogue_field, $snapshot['course'] ) ) {
                            $course->{$catalogue_field} = $snapshot['course'][$catalogue_field];
                        } elseif ( array_key_exists( 'image_position_' . $axis, $snapshot['course'] ) ) {
                            $course->{$catalogue_field} = $snapshot['course']['image_position_' . $axis];
                        } else {
                            $course->{$catalogue_field} = 50;
                        }
                    }
                    $syllabus_rows = array_values( (array) ( $snapshot['syllabus'] ?? [] ) );
                    $syllabus_rows_for_upcoming = $syllabus_rows;
                    $cover_syllabus_rows = $syllabus_rows;
                    $dates = array_values( array_filter( array_map( function( $row ) { return $row['start_date'] ?? null; }, $syllabus_rows ) ) );
                    sort( $dates );
                    $future_rows = array_values( array_filter( $syllabus_rows, function( $row ) {
                        return ! empty( $row['start_date'] ) && strtotime( $row['start_date'] . ' UTC' ) > time();
                    } ) );
                    usort( $future_rows, static function( $left, $right ) {
                        $left_ts = strtotime( (string) ( $left['start_date'] ?? '' ) . ' UTC' ) ?: PHP_INT_MAX;
                        $right_ts = strtotime( (string) ( $right['start_date'] ?? '' ) . ' UTC' ) ?: PHP_INT_MAX;
                        if ( $left_ts !== $right_ts ) return $left_ts <=> $right_ts;
                        $left_occurrence = ! empty( $left['parent_id'] ) ? 0 : 1;
                        $right_occurrence = ! empty( $right['parent_id'] ) ? 0 : 1;
                        if ( $left_occurrence !== $right_occurrence ) return $left_occurrence <=> $right_occurrence;
                        return (int) ( $left['id'] ?? 0 ) <=> (int) ( $right['id'] ?? 0 );
                    } );
                    $next_row = $future_rows ? reset( $future_rows ) : null;
                    $course->first_session_date = $dates ? reset( $dates ) : null;
                    $course->last_session_date = $dates ? end( $dates ) : null;
                    $course->next_session_date = $next_row['start_date'] ?? null;
                    $course->next_session_id = (int) ( $next_row['id'] ?? 0 );
                    $course->next_session_title = sanitize_text_field( (string) ( $next_row['title'] ?? '' ) );
                    $course->next_session_duration_minutes = (int) ( $next_row['duration_minutes'] ?? 0 );
                    $course->_iarf_published_languages = (array) ( $snapshot['languages'] ?? [] );
                    $course->_iarf_published_localizations = (array) ( $snapshot['localizations'] ?? [] );
                    $course->_iarf_published_media_tracks = (array) ( $snapshot['media_tracks'] ?? [] );
                    $course->_iarf_published_syllabus = (array) ( $snapshot['syllabus'] ?? [] );
                    $course->_iarf_published_relationships = (array) ( $snapshot['course_relationships'] ?? [] );
                    $course->units_open = IARF_LMS_Unit_Progression::normalize_units_open( $snapshot['course']['units_open'] ?? null );
                    // Locked units lose their public tracks here too, so the
                    // catalogue list never carries a playable source for one.
                    $list_facts = IARF_LMS_Unit_Progression::course_facts( $snapshot['course'] );
                    // A card carries no media tracks, so there is nothing for the lock check to filter.
                    if (
                        $user_id
                        && ! $card_mode
                        && 'all' !== IARF_LMS_Unit_Progression::effective_mode( $list_facts['type'], $list_facts['units_open'] )
                        && ! IARF_LMS_Unit_Progression::viewer_bypasses( (object) $snapshot['course'], $user_id )
                    ) {
                        $list_units = IARF_LMS_Unit_Progression::snapshot_units( $snapshot );
                        $list_locks = IARF_LMS_Unit_Progression::evaluate(
                            $list_facts['type'],
                            $list_facts['units_open'],
                            $list_units,
                            IARF_LMS_Unit_Progression::ticked_ids_for( (int) $course->id, $user_id )
                        );
                        $attachment_syllabus = array();
                        foreach ( (array) ( $snapshot['attachments'] ?? [] ) as $attachment_row ) {
                            $attachment_row = (array) $attachment_row;
                            if ( (int) ( $attachment_row['id'] ?? 0 ) > 0 ) $attachment_syllabus[ (int) $attachment_row['id'] ] = (int) ( $attachment_row['syllabus_id'] ?? 0 );
                        }
                        $course->_iarf_published_media_tracks = IARF_LMS_Unit_Progression::filter_media_tracks(
                            $course->_iarf_published_media_tracks,
                            IARF_LMS_Unit_Progression::unit_map( (array) ( $snapshot['syllabus'] ?? [] ) ),
                            $list_locks['locks'],
                            $attachment_syllabus
                        );
                    }
                } elseif ( 'published' === (string) $course->status ) {
                    // Without its snapshot a published course would show its working draft, so the row is left out.
                    continue;
                } else {
                    // No immutable cover payload is available for this reader.
                    $course->cover_mode = 'fixed';
                    $course->header_layout = 'immersive';
                    $course->header_image_fit = 'contain';
                    $cover_syllabus_rows = [];
                }
            }
            if ( ! IARF_LMS_Access_Policy::can_manage( $course, $user_id ) && ! $translation_workspace ) {
                if ( is_array( $snapshot['course'] ?? null ) && array_key_exists( 'recording_plan', $snapshot['course'] ) ) {
                    $course->recording_plan = $snapshot['course']['recording_plan'];
                } else {
                    // Never expose a working-draft value to public catalogue readers.
                    unset( $course->recording_plan );
                }
                $course->recording_plan = IARF_LMS_Recording_Plan::course_plan( $course );
            }
            $is_enrolled = in_array( (int) $course->id, $enrolled_course_ids, true );
            $course->permalink = IARF_LMS_Permalink_Service::course_url( $course );
            $course->access_mode = IARF_LMS_Access_Policy::normalize_access_mode( $course );
            $course->requires_enrollment = $course->access_mode === IARF_LMS_Access_Policy::ACCESS_ENROLLMENT ? 1 : 0;
            $course->units_open = IARF_LMS_Unit_Progression::normalize_units_open( $course->units_open ?? null );
            // Sites without the column yet read the switch as off, its default.
            $course->hour_before_reminder = ! empty( $course->hour_before_reminder ) ? 1 : 0;
            $course->is_enrolled = $is_enrolled;
            $course->is_instructor = IARF_LMS_Access_Policy::is_course_instructor( $course, $user_id );
            $course->is_manager = IARF_LMS_Access_Policy::is_course_manager( $course, $user_id );
            $course->capabilities = IARF_LMS_Access_Policy::capabilities(
                $course,
                $user_id,
                $is_enrolled,
                $enrollment_status_by_course[ (int) $course->id ] ?? ''
            );
            $course->capabilities['can_translate'] = $can_translate;
            $course->capabilities['can_submit_review'] = $can_submit_review;
            $course->capabilities['can_approve'] = $can_approve_any;
            $course->capabilities['can_approve_translations'] = $can_approve_any;
            $course->capabilities['translation_access'] = $course_translation_access;
            $course->capabilities['assigned_translation_languages'] = $course_translation_languages;
            if ( $course_translation_languages && empty( $course->capabilities['can_manage_course'] ) ) {
                unset( $course->manager_user_id, $course->library_item_id, $course->library_sync_mode, $course->library_sync_error );
            }
            // Anonymous catalogue visibility is evaluated from the immutable
            // published snapshot, not mutable working access fields used by an
            // editor preparing the next revision.
            if ( 'translations' === $scope && empty( $course_translation_languages ) ) {
                continue;
            }
            if ( ! $is_network_member && ! current_user_can( 'manage_options' ) && ! IARF_LMS_Access_Policy::can_view_overview( $course, $user_id ) ) {
                continue;
            }
            $this->hydrate_course_image( $course, $cover_syllabus_rows );
            $course->first_session_time = IARF_LMS_Syllabus_Contract::database_datetime_to_iso( $course->first_session_date ?? null );
            $course->last_session_time = IARF_LMS_Syllabus_Contract::database_datetime_to_iso( $course->last_session_date ?? null );
            $course->next_session_time = IARF_LMS_Syllabus_Contract::database_datetime_to_iso( $course->next_session_date ?? null );
            $course->next_session_id = (int) ( $course->next_session_id ?? 0 );
            $course->next_session_title = sanitize_text_field( (string) ( $course->next_session_title ?? '' ) );
            $course->next_session_duration_minutes = (int) ( $course->next_session_duration_minutes ?? 0 );
            $course->upcoming_sessions = $this->project_upcoming_sessions( $syllabus_rows_for_upcoming );
            if ( $catalogue_calendar ) {
                $calendar_snapshot = null;
                if ( 'published' === (string) ( $course->status ?? '' ) && in_array( (int) $course->id, $snapshot_course_ids, true ) && class_exists( 'IARF_LMS_Publication_Service' ) ) {
                    if ( null === $published_snapshots ) {
                        $published_snapshots = $this->load_published_snapshots( $courses, $snapshot_course_ids, $card_mode );
                    }
                    $calendar_snapshot = $published_snapshots[(int) $course->id] ?? null;
                }
                $course->upcoming_occurrences = $this->project_upcoming_occurrences( $course, $calendar_snapshot );
                if ( $course->upcoming_occurrences ) {
                    $course->_iarf_occurrence_localizations = (array) ( $calendar_snapshot['localizations'] ?? [] );
                }
            }
            $this->add_course_time_contract( $course );
            if ( empty( $course->capabilities['can_view_content'] ) ) {
                unset( $course->library_item_id );
                unset( $course->library_sync_mode );
                unset( $course->library_sync_error );
            }
            $visible_courses[] = $course;
            if ( null !== $course_records ) $course_records[(int) $course->id] = $course_record;
        }
        $visible_courses = ( new IARF_LMS_Contributor_Service() )->attach_to_courses( $visible_courses, $user_id );
        if ( 'translations' === $scope ) {
            foreach ( $visible_courses as $course ) {
                if ( ! empty( $course->capabilities['can_translate'] ) && empty( $course->capabilities['can_manage_course'] ) ) {
                    // Run after contributor hydration so it cannot reintroduce
                    // IDs, bios, access grants, or notification preferences.
                    $this->project_translator_course_card( $course );
                }
            }
        }
        return $visible_courses;
    }

    /**
     * The published snapshot of each candidate, or its card for a card read.
     * Both answer the reads the list makes of a snapshot.
     */
    private function load_published_snapshots( array $courses, array $snapshot_course_ids, bool $card_mode ): array {
        if ( ! $card_mode ) {
            return ( new IARF_LMS_Publication_Service() )->get_published_snapshots( $snapshot_course_ids );
        }
        $candidates = array_filter( $courses, static function ( $course ) use ( $snapshot_course_ids ) {
            return in_array( (int) $course->id, $snapshot_course_ids, true );
        } );
        return IARF_LMS_Course_Card::for_courses( $candidates );
    }

    /**
     * Project one catalogue entry per parent session. Repeated sessions use the
     * earliest upcoming occurrence for timing, while retaining the parent
     * session title and identity for editorial display.
     */
    private function project_upcoming_sessions( $rows ) {
        $parents = [];
        $children = [];
        foreach ( (array) $rows as $row ) {
            $row = (array) $row;
            $id = (int) ( $row['id'] ?? 0 );
            if ( $id <= 0 ) continue;
            $parent_id = (int) ( $row['parent_id'] ?? 0 );
            if ( $parent_id > 0 ) {
                $children[$parent_id][] = $row;
            } else {
                $parents[$id] = $row;
            }
        }

        $now = time();
        $sessions = [];
        foreach ( $parents as $session_id => $parent ) {
            $occurrences = (array) ( $children[$session_id] ?? [] );
            $timing_row = null;
            $timing_ts = PHP_INT_MAX;
            $occurrence_id = 0;

            if ( $occurrences ) {
                foreach ( $occurrences as $occurrence ) {
                    $start_date = (string) ( $occurrence['start_date'] ?? '' );
                    $ts = $start_date ? strtotime( $start_date . ' UTC' ) : false;
                    if ( ! $ts || $ts <= $now ) continue;
                    if ( $ts < $timing_ts || ( $ts === $timing_ts && (int) ( $occurrence['id'] ?? 0 ) < $occurrence_id ) ) {
                        $timing_row = $occurrence;
                        $timing_ts = $ts;
                        $occurrence_id = (int) ( $occurrence['id'] ?? 0 );
                    }
                }
                if ( ! $timing_row ) continue;
            } else {
                $start_date = (string) ( $parent['start_date'] ?? '' );
                $ts = $start_date ? strtotime( $start_date . ' UTC' ) : false;
                if ( ! $ts || $ts <= $now ) continue;
                $timing_row = $parent;
                $timing_ts = $ts;
            }

            $start_date = (string) ( $timing_row['start_date'] ?? '' );
            $start_time = IARF_LMS_Syllabus_Contract::database_datetime_to_iso( $start_date );
            if ( ! $start_time ) continue;
            $duration_minutes = (int) ( $timing_row['duration_minutes'] ?? 0 );
            if ( $duration_minutes <= 0 ) $duration_minutes = (int) ( $parent['duration_minutes'] ?? 0 );

            $sessions[] = [
                'session_id'       => (int) $session_id,
                'occurrence_id'    => max( 0, $occurrence_id ),
                'title'            => sanitize_text_field( (string) ( $parent['title'] ?? '' ) ) ?: 'Session',
                'start_date'       => $start_date,
                'start_time'       => $start_time,
                'duration_minutes' => max( 0, $duration_minutes ),
                '_sort_timestamp'  => $timing_ts,
            ];
        }

        usort( $sessions, static function( $left, $right ) {
            $comparison = (int) $left['_sort_timestamp'] <=> (int) $right['_sort_timestamp'];
            return 0 !== $comparison ? $comparison : (int) $left['session_id'] <=> (int) $right['session_id'];
        } );
        foreach ( $sessions as &$session ) unset( $session['_sort_timestamp'] );
        unset( $session );
        return $sessions;
    }

    /**
     * Project every upcoming time slot of a published course for the
     * catalogue calendar: one entry per leaf row of the published snapshot
     * (an occurrence of a repeated session, or a single session), from slots
     * still running now to twelve months ahead, capped at 100 per course.
     * Sessions without a time are left out. The entry is allow-listed: the
     * snapshot also carries provider fields such as Zoom links, which never
     * leave this method.
     *
     * @param object     $course   Catalogue course (for its permalink).
     * @param array|null $snapshot Decoded published snapshot, or null.
     * @return array<int,array>
     */
    private function project_upcoming_occurrences( $course, $snapshot ) {
        if ( ! is_array( $snapshot ) ) return [];
        $now = time();
        $horizon = ( new DateTimeImmutable( '@' . $now ) )->modify( '+12 months' )->getTimestamp();
        $rows_by_id = [];
        foreach ( (array) ( $snapshot['syllabus'] ?? [] ) as $row ) {
            if ( is_array( $row ) && (int) ( $row['id'] ?? 0 ) > 0 ) $rows_by_id[(int) $row['id']] = $row;
        }

        $occurrences = [];
        foreach ( IARF_LMS_Published_Snapshot_Reader::leaf_rows( $snapshot ) as $row ) {
            $start = IARF_LMS_Published_Snapshot_Reader::start_timestamp( $row['start_date'] ?? null );
            $leaf_id = (int) $row['id'];
            $parent_id = (int) ( $row['parent_id'] ?? 0 );
            $parent = $parent_id > 0 ? ( $rows_by_id[$parent_id] ?? null ) : null;
            $duration = (int) ( $row['duration_minutes'] ?? 0 );
            if ( $duration <= 0 && $parent ) $duration = (int) ( $parent['duration_minutes'] ?? 0 );
            $length = $duration > 0 ? $duration : 60;
            if ( $start + $length * 60 <= $now || $start > $horizon ) continue;

            $session_title = sanitize_text_field( (string) ( ( $parent ?? $row )['title'] ?? '' ) );
            $title = sanitize_text_field( (string) ( $row['title'] ?? '' ) );
            $slug = (string) ( $row['slug'] ?? '' );
            $occurrences[] = [
                'session_id'       => $parent ? $parent_id : $leaf_id,
                'occurrence_id'    => $parent ? $leaf_id : 0,
                'title'            => '' !== $title ? $title : ( '' !== $session_title ? $session_title : 'Session' ),
                'session_title'    => '' !== $session_title ? $session_title : ( '' !== $title ? $title : 'Session' ),
                'start_time'       => IARF_LMS_Syllabus_Contract::database_datetime_to_iso( (string) $row['start_date'] ),
                'duration_minutes' => max( 0, $duration ),
                'permalink'        => IARF_LMS_Permalink_Service::course_url( $course, 'content', '' !== $slug ? $slug : (string) $leaf_id ),
                '_sort'            => [ $start, $leaf_id ],
            ];
        }
        usort( $occurrences, static function( $left, $right ) {
            return $left['_sort'] <=> $right['_sort'];
        } );
        $occurrences = array_slice( $occurrences, 0, 100 );
        foreach ( $occurrences as &$occurrence ) unset( $occurrence['_sort'] );
        unset( $occurrence );
        return $occurrences;
    }

    /**
     * Translation discovery must not inherit every operational column selected
     * from the courses table. Keep the compact card contract allow-listed so
     * newly added provider, enrollment, or projection fields remain private.
     */
    private function project_translator_course_card( $course ) {
        $display_contributors = static function( $rows ) {
            return array_values( array_map( static function( $row ) {
                $row = (array) $row;
                return [
                    'role' => (string) ( $row['role'] ?? '' ),
                    'display_name' => (string) ( $row['display_name'] ?? $row['name'] ?? '' ),
                    'name' => (string) ( $row['name'] ?? $row['display_name'] ?? '' ),
                    'photo_url' => (string) ( $row['photo_url'] ?? '' ),
                ];
            }, (array) $rows ) );
        };
        $course->contributors = $display_contributors( $course->contributors ?? [] );
        $course->organisers = $display_contributors( $course->organisers ?? [] );
        $allowed = [
            'id', 'slug', 'title', 'description', 'type', 'status', 'image_url',
            'cover_mode', 'header_layout', 'header_image_fit', 'hero_image',
            'recording_plan',
            'image_position',
            'image_original_url', 'image_srcset', 'image_sizes', 'image_width',
            'image_height', 'image_alt',
            'catalogue_image_url', 'catalogue_image_uses_cover',
            'catalogue_image_position',
            'catalogue_image_original_url', 'catalogue_image_srcset',
            'catalogue_image_sizes', 'catalogue_image_width',
            'catalogue_image_height', 'catalogue_image_alt',
            'timezone', 'source_language', 'units_open', 'content_revision',
            'published_revision_id', 'publication_state', 'sync_state',
            'created_at', 'updated_at', 'permalink',
            'first_session_date', 'last_session_date', 'next_session_date',
            'first_session_time', 'last_session_time', 'next_session_time',
            'next_session_id', 'next_session_title', 'next_session_duration_minutes',
            'upcoming_sessions',
            'is_completed', 'contributors', 'organisers', 'capabilities',
        ];
        foreach ( array_keys( get_object_vars( $course ) ) as $field ) {
            if ( ! in_array( $field, $allowed, true ) ) unset( $course->{$field} );
        }
    }

    public function get_course( $course_identifier, $user_id, $view = '', $language = '', $with_share_links = false ) {
        global $wpdb;
        $course = IARF_LMS_Permalink_Service::resolve_course( $course_identifier );

        if ( ! $course ) return null;
        $course_id = (int) $course->id;
        $read_source = $this->resolve_read_source( $course, $user_id, $view );
        if ( null === $read_source || is_wp_error( $read_source ) ) return $read_source;
        $preview_state = $read_source['preview'];
        $can_translate = $read_source['can_translate'];
        $can_read_working = $read_source['can_read_working'];
        $translation_access = $read_source['translation_access'];
        $translation_languages = $read_source['translation_languages'];
        $translation_grant_capabilities = $read_source['translation_grant_capabilities'];
        $published_snapshot = $read_source['published_snapshot'];
        $course->permalink = IARF_LMS_Permalink_Service::course_url( $course );

        $course->access_mode = IARF_LMS_Access_Policy::normalize_access_mode( $course );
        $course->requires_enrollment = $course->access_mode === IARF_LMS_Access_Policy::ACCESS_ENROLLMENT ? 1 : 0;

        if ( null !== $published_snapshot ) {
            if ( ! empty( $published_snapshot['course'] ) ) {
                $working_state = [
                    'published_revision_id' => (int) $course->published_revision_id,
                    'publication_state' => $course->publication_state,
                    'sync_state' => $course->sync_state,
                ];
                $course = (object) $published_snapshot['course'];
                $course->status = 'published';
                foreach ( $working_state as $field => $value ) $course->{$field} = $value;
                $course->permalink = IARF_LMS_Permalink_Service::course_url( $course );
                $course->access_mode = IARF_LMS_Access_Policy::normalize_access_mode( $course );
                $course->requires_enrollment = $course->access_mode === IARF_LMS_Access_Policy::ACCESS_ENROLLMENT ? 1 : 0;
            }
        }
        // Old snapshots and pre-migration rows carry no mode; reads always do.
        $course->units_open = IARF_LMS_Unit_Progression::normalize_units_open( $course->units_open ?? null );

        // Old published snapshots carry no hour-before key; reads report the
        // switch as off, its default, on both the working and snapshot paths.
        $course->hour_before_reminder = ! empty( $course->hour_before_reminder ) ? 1 : 0;

        if ( ! $preview_state['use_draft'] && ! $can_read_working && ! IARF_LMS_Access_Policy::can_view_overview( $course, $user_id ) ) {
            return null;
        }

        // Enrollment check
        $is_enrolled = false;
        $enrollment = null;
        if ( IARF_LMS_Access_Policy::is_network_member( $user_id ) ) {
            $enrollment = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_lms_enrollment WHERE user_id = %d AND course_id = %d", $user_id, $course_id));
            if ($enrollment && in_array( $enrollment->status, [ 'active', 'completed' ], true )) {
                $is_enrolled = true;
            }
        }

        $is_instructor = IARF_LMS_Access_Policy::is_course_instructor( $course, $user_id );
        $enrollment_count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_enrollment WHERE course_id = %d AND status IN ('active', 'completed')", $course_id));
        $course->enrollment_count = (int)$enrollment_count;
        $course->max_enrollment = (int)$course->max_enrollment;
        $course->is_full = ($course->max_enrollment > 0 && $course->enrollment_count >= $course->max_enrollment);
        $capabilities = IARF_LMS_Access_Policy::capabilities( $course, $user_id, $is_enrolled, (string) ( $enrollment->status ?? '' ) );
        if ( $can_read_working ) $capabilities['can_view_content'] = true;
        $can_manage_preview = IARF_LMS_Access_Policy::can_manage( $course, $user_id );
        if ( $preview_state['is_preview'] ) {
            // Preview intent was explicitly authorized above. The grant alone
            // confers no other capability: force content visibility on this
            // response only, without touching the global policy gate.
            $capabilities['can_view_content'] = true;
            $capabilities['can_preview_draft'] = true;
        }
        $can_view_content = ! empty( $capabilities['can_view_content'] );
        // Only a page read asks for share links: user 0 elsewhere means "the public".
        $share = $with_share_links && ! $can_view_content
            ? IARF_LMS_Share_Access::grant_for( $course_id, $published_snapshot )
            : null;
        $members_only = array();

		$media_tracks  = array();
		$working_media = $can_view_content && ! $published_snapshot && ( $can_manage_preview || $can_read_working || $preview_state['use_draft'] );
		if ( $can_view_content && $published_snapshot ) {
			$media_tracks = $published_snapshot['media_tracks'];
		} elseif ( $share ) {
			$media_tracks = array_values( array_filter( (array) ( $published_snapshot['media_tracks'] ?? array() ), array( $share, 'opens_track' ) ) );
			$members_only = IARF_LMS_Share_Access::members_only_versions( $media_tracks );
		} elseif ( $working_media ) {
			try {
				$media_tracks = ( new IARF_LMS_Media_Track_Reader() )->get_media_tracks( $course_id, true );
			} catch ( Throwable $error ) {
				return $this->course_media_unavailable();
			}
			if ( is_wp_error( $media_tracks ) || ! empty( $wpdb->last_error ) || ! is_array( $media_tracks ) || ! array_is_list( $media_tracks ) ) {
				return $this->course_media_unavailable();
			}
			foreach ( $media_tracks as $track ) {
				if ( ! is_array( $track ) || ! is_array( $track['sources'] ?? null ) || ! array_is_list( $track['sources'] ) ) {
					return $this->course_media_unavailable();
				}
			}
		}
		$tracks_by_entity = array();
		foreach ( $media_tracks as $track ) {
			if ( ! is_array( $track ) || $this->published_positive_id( $track['course_id'] ?? null ) !== $course_id ) {
				continue;
			}
			$entity_type = $track['entity_type'] ?? null;
			$entity_id   = $this->published_positive_id( $track['entity_id'] ?? null );
			if ( $entity_id > 0 && in_array( $entity_type, array( 'syllabus', 'attachment' ), true ) ) {
				$tracks_by_entity[ $entity_type ][ $entity_id ][] = $track;
			}
		}

        // Fetch Syllabus
        $syllabus = $published_snapshot
            ? array_map( function( $row ) { return (object) $row; }, (array) ( $published_snapshot['syllabus'] ?? [] ) )
            : $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d ORDER BY parent_id ASC, sort_order ASC, id ASC", $course_id));
        $contributor_service = new IARF_LMS_Contributor_Service();
        $course_relationships = $published_snapshot && isset( $published_snapshot['course_relationships'] )
            ? IARF_Profile_Public_Biography::refresh_lists( (array) $published_snapshot['course_relationships'] )
            : $contributor_service->get_for_course( $course_id );
        $session_relationships = $published_snapshot && isset( $published_snapshot['syllabus_relationships'] )
            ? IARF_Profile_Public_Biography::refresh_lists( (array) $published_snapshot['syllabus_relationships'] )
            : $contributor_service->get_for_syllabus_ids( $course_id, wp_list_pluck( $syllabus, 'id' ) );

        // Fetch Global Course Materials
        $snapshot_attachments = $published_snapshot ? array_map( function( $row ) { return (object) $row; }, (array) ( $published_snapshot['attachments'] ?? [] ) ) : null;
        $course_materials = $published_snapshot
            ? array_values( array_filter( $snapshot_attachments, function( $row ) { return empty( $row->syllabus_id ); } ) )
            : $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_lms_attachments WHERE course_id = %d AND syllabus_id = 0 ORDER BY sort_order ASC, id ASC",
                $course_id
            ));

        // Fetch Attachments
        $syllabus_ids = wp_list_pluck($syllabus, 'id');
        $attachments_map = [];
        $attachments_raw = [];

        if (!empty($syllabus_ids)) {
            $attachments_raw = $published_snapshot
                ? array_values( array_filter( $snapshot_attachments, function( $row ) use ( $syllabus_ids ) { return in_array( (int) $row->syllabus_id, array_map( 'intval', $syllabus_ids ), true ); } ) )
                : $wpdb->get_results($wpdb->prepare(
                    sprintf( "SELECT * FROM {$wpdb->prefix}iarf_lms_attachments WHERE syllabus_id IN (%s) ORDER BY syllabus_id ASC, sort_order ASC, id ASC", implode( ',', array_fill( 0, count( $syllabus_ids ), '%d' ) ) ),
                    $syllabus_ids
                ));
        }

		$version_ids = array();
		if ( $can_view_content || $share ) {
			foreach ( array_merge( $course_materials, $attachments_raw ) as $attachment ) {
				$attachment_id = (int) $attachment->id;
				$version_ids[] = IARF_LMS_Attachment_Download_Source::version_id( $attachment_id, $tracks_by_entity['attachment'][ $attachment_id ] ?? array() );
			}
			foreach ( $syllabus as $item ) {
				$entity_tracks = $tracks_by_entity['syllabus'][ (int) $item->id ] ?? array();
				foreach ( array( 'media', 'subtitle' ) as $kind ) {
					$version_ids[] = IARF_LMS_Syllabus_Download_Source::version_id( $course_id, (int) $item->id, $kind, $entity_tracks );
				}
			}
		}
		$library_versions = $this->library_versions_for_ids( $version_ids );
		if ( is_wp_error( $library_versions ) ) {
			return $library_versions;
		}

		if ( $share && $members_only ) {
			// A members-only work is still listed, with a way to sign in for it.
			foreach ( array_merge( $course_materials, $attachments_raw ) as $attachment ) {
				$attachment_id = (int) $attachment->id;
				if ( in_array( IARF_LMS_Attachment_Download_Source::version_id( $attachment_id, $tracks_by_entity['attachment'][ $attachment_id ] ?? array() ), $members_only, true ) ) {
					$attachment->members_only = true;
				}
			}
		}

		$library_titles = self::library_titles( array_merge( $course_materials, $attachments_raw ) );
		foreach ( $course_materials as $att ) {
			$att = $this->enrich_attachment_file_data( $att, $library_versions, $course_id, $tracks_by_entity['attachment'][ (int) $att->id ] ?? array() );
			if ( ! empty( $att->custom_title ) ) {
				$att->title = $att->custom_title;
			} elseif ( ! empty( $att->library_item_id ) ) {
				$att->title = $library_titles[ (int) $att->library_item_id ] ?? '';
			}
		}

		foreach ( $attachments_raw as $att ) {
			$att = $this->enrich_attachment_file_data( $att, $library_versions, $course_id, $tracks_by_entity['attachment'][ (int) $att->id ] ?? array() );
			if ( ! empty( $att->custom_title ) ) {
				$att->title = $att->custom_title;
			} elseif ( ! empty( $att->library_item_id ) ) {
				$att->title = $library_titles[ (int) $att->library_item_id ] ?? '';
			}

			$attachments_map[ $att->syllabus_id ][] = $att;
		}

        $calendar_start_dates = [];
        if ( class_exists( 'IARF_Events_Repository' ) ) {
            $calendar_event_ids = [];
            foreach ( $syllabus as $item ) {
                if ( empty( $item->start_date ) && ! empty( $item->calendar_event_id ) ) {
                    $calendar_event_ids[] = (int) $item->calendar_event_id;
                }
            }
            $calendar_start_dates = IARF_Events_Repository::event_start_dates( $calendar_event_ids );
        }

        // Build Tree
        $syllabus_tree = [];
        $syllabus_lookup = [];
        // A session's recording counts as released from the published copy, the
        // same way for everyone who may watch it: see recording_released_in_copy().
        $release_tracks = [];
        foreach ( (array) ( $published_snapshot['media_tracks'] ?? [] ) as $track ) {
            if ( ! is_array( $track ) || 'syllabus' !== ( $track['entity_type'] ?? null ) ) continue;
            if ( $this->published_positive_id( $track['course_id'] ?? null ) !== $course_id ) continue;
            $release_tracks[ $this->published_positive_id( $track['entity_id'] ?? null ) ][] = $track;
        }
        $recording_released = [];
        $released_now = time();

        foreach ($syllabus as $item) {
            $this->hydrate_syllabus_image( $item );
            $item->zoom_mode = in_array( $item->zoom_mode ?? '', [ 'none', 'generated', 'manual' ], true ) ? $item->zoom_mode : ( ! empty( $item->zoom_meeting_id ) ? 'generated' : ( ! empty( $item->zoom_join_url ) ? 'manual' : 'none' ) );
            $item->generate_zoom = $item->zoom_mode === 'generated';
            $item->manual_zoom_url = $item->zoom_mode === 'manual' ? (string) $item->zoom_join_url : '';
            $item->manual_zoom_passcode = $item->zoom_mode === 'manual' ? (string) $item->zoom_passcode : '';
            $item->contributors = $session_relationships[(int) $item->id] ?? [];
            $item->has_explicit_contributors = ! empty( $item->contributors );
            $item->attachments = isset($attachments_map[$item->id]) ? $attachments_map[$item->id] : [];

			$entity_tracks           = $tracks_by_entity['syllabus'][ (int) $item->id ] ?? array();
			$media_version_id        = IARF_LMS_Syllabus_Download_Source::version_id( $course_id, (int) $item->id, 'media', $entity_tracks );
			$subtitle_version_id     = IARF_LMS_Syllabus_Download_Source::version_id( $course_id, (int) $item->id, 'subtitle', $entity_tracks );
			$item->original_filename = $library_versions[ $media_version_id ]->original_filename ?? '';
			$item->subtitle_filename = $library_versions[ $subtitle_version_id ]->original_filename ?? '';
			unset( $item->file_version_id, $item->subtitle_version_id, $item->media_url, $item->subtitle_url, $item->youtube_id, $item->gdrive_file_id, $item->subtitle_gdrive_id, $item->is_encrypted, $item->subtitle_language );

            // Hydrate Live Session Data from Calendar if missing in DB
            if ( empty($item->start_date) && !empty($item->calendar_event_id) ) {
                // Calendar start_date is also stored in UTC; event_timezone is display metadata.
                $item->start_date = $calendar_start_dates[ (int) $item->calendar_event_id ] ?? '';
            }
            $item->start_time = IARF_LMS_Syllabus_Contract::database_datetime_to_iso( $item->start_date );
            $item->start_time_local = IARF_LMS_Syllabus_Contract::database_datetime_to_local_iso( $item->start_date, $course->timezone );

            // Access Control for Content
            $recording_released[ (int) $item->id ] = $this->recording_released_in_copy( $item, $release_tracks[ (int) $item->id ] ?? [], $released_now );
            if ( ! $can_view_content && ! ( $share && $share->opens_row( $item->id ) ) ) {
                // The reader may not open the recording, but may be told one exists.
                $item->recording_released = $recording_released[ (int) $item->id ];
                IARF_LMS_Unit_Progression::strip_item_content( $item );
            } elseif ( $share && ! $share->opens_live( $item->id ) ) {
                foreach ( IARF_LMS_Share_Grant::LIVE_FIELDS as $field ) unset( $item->{$field} );
            }

            $item->occurrences = [];
            $syllabus_lookup[$item->id] = $item;
        }

        foreach ($syllabus_lookup as $id => $item) {
            if ($item->parent_id > 0 && isset($syllabus_lookup[$item->parent_id])) {
                $syllabus_lookup[$item->parent_id]->occurrences[] = $item;
            } elseif ($item->parent_id == 0) {
                $syllabus_tree[] = $item;
            }
        }

        // Exact session assignments are exposed separately from the effective
        // public display. Empty legacy assignments inherit the parent session,
        // then the complete course roster.
        foreach ( $syllabus_tree as $item ) {
            $item->permalink = IARF_LMS_Permalink_Service::course_url( $course, 'content', $item );
            $item->effective_contributors = ! empty( $item->contributors ) ? $item->contributors : $course_relationships['contributors'];
            foreach ( $item->occurrences as $occurrence ) {
                $this->hydrate_syllabus_image( $occurrence, $item );
                $occurrence->permalink = IARF_LMS_Permalink_Service::course_url( $course, 'content', $occurrence );
                $occurrence->effective_contributors = ! empty( $occurrence->contributors )
                    ? $occurrence->contributors
                    : $item->effective_contributors;
            }
        }

        $course->syllabus = $syllabus_tree;

        // A published legacy row without a usable immutable snapshot has no
        // safe item-policy source. Keep its recording display on the explicit
        // legacy course map instead of exposing working syllabus values.
        if ( ! $preview_state['use_draft'] && ! $can_read_working && ! IARF_LMS_Access_Policy::can_manage( $course, $user_id ) && null === $published_snapshot ) {
            unset( $course->recording_plan );
            foreach ( $syllabus_tree as $item ) {
                $item->recording_plan = IARF_LMS_Recording_Plan::ITEM_INHERIT;
                foreach ( (array) ( $item->occurrences ?? [] ) as $occurrence ) {
                    $occurrence->recording_plan = IARF_LMS_Recording_Plan::ITEM_INHERIT;
                }
            }
        }

        // User Progress
        $user_progress = [];
        if ($is_enrolled) {
            $enrollment = $wpdb->get_row($wpdb->prepare("SELECT progress FROM {$wpdb->prefix}iarf_lms_enrollment WHERE user_id = %d AND course_id = %d", $user_id, $course_id));
            if ($enrollment && !empty($enrollment->progress)) {
                $user_progress = json_decode($enrollment->progress, true);
            }
        }

        $course->course_materials = $can_view_content || ( $share && $share->opens_whole() ) ? $course_materials : [];
        if ( ! $can_view_content ) {
            unset( $course->library_item_id );
            unset( $course->library_sync_mode );
            unset( $course->library_sync_error );
        }
        $course->is_enrolled = $is_enrolled;
        $course->is_instructor = $is_instructor;
        $course->is_manager = IARF_LMS_Access_Policy::is_course_manager( $course, $user_id );
        $course->user_progress = $user_progress;

        // Unit progression (P10): one lock decision for this viewer, from the
        // same ordered units the tree was built from. Locked units lose the
        // non-viewer fields and carry their lock; titles, dates and lengths
        // stay. Managers, staff, translators and preview grantees bypass.
        $progression_units = IARF_LMS_Unit_Progression::units_from_syllabus_rows(
            $syllabus,
            $published_snapshot
                ? IARF_LMS_Unit_Progression::available_map_from_list( $published_snapshot['structure']['available_at'] ?? array() )
                : IARF_LMS_Unit_Progression::available_map_working( $course_id )
        );
        // The same viewers IARF_LMS_Unit_Progression::viewer_bypasses() lets through
        // downloads and ticks: any course staff, not only those who may edit.
        $progression_bypass = $can_manage_preview
            || $can_read_working
            || ! empty( $preview_state['is_preview'] )
            || ( $user_id && IARF_LMS_Access_Policy::is_course_staff( $course, $user_id ) );
        $progression_assess = IARF_LMS_Unit_Progression::evaluate(
            (string) ( $course->type ?? '' ),
            $course->units_open,
            $progression_units,
            IARF_LMS_Unit_Progression::ticked_ids_from_progress( $user_progress ),
            $progression_bypass
        );
        if ( $share ) {
            foreach ( $progression_assess['locks'] as $unit_id => $lock ) {
                if ( $share->lifts_lock( $unit_id, $lock ) ) $progression_assess['locks'][ $unit_id ] = null;
            }
            $course->share_access = $share->facts();
            $course->_iarf_share_grant = $share;
        }
        IARF_LMS_Unit_Progression::apply_locks_to_tree( (array) $course->syllabus, $progression_assess['locks'] );
        // A locked unit loses its recording as a non-viewer does, so it says the same.
        foreach ( (array) $course->syllabus as $unit_item ) {
            foreach ( array_merge( [ $unit_item ], (array) ( $unit_item->occurrences ?? [] ) ) as $row_item ) {
                if ( null !== ( $row_item->lock ?? null ) ) $row_item->recording_released = $recording_released[ (int) $row_item->id ] ?? false;
            }
        }
        $course->progression = $progression_assess['progression'];
        $course->capabilities = $capabilities;
        $course->capabilities['can_translate'] = $can_translate;
        $course->capabilities['can_submit_review'] = false;
        $course->capabilities['can_approve'] = false;
        foreach ( $translation_access as $slim ) {
            $course->capabilities['can_submit_review'] = $course->capabilities['can_submit_review'] || ! empty( $slim['can_submit_review'] );
            $course->capabilities['can_approve'] = $course->capabilities['can_approve'] || ! empty( $slim['can_approve'] );
        }
        $course->capabilities['can_approve_translations'] = $course->capabilities['can_approve'];
        $course->capabilities['translation_access'] = $translation_access;
        $course->capabilities['assigned_translation_languages'] = $translation_languages;
        $course->capabilities['translation_grant_capabilities'] = $translation_grant_capabilities;
        $grant_can_edit_source_subtitles = (bool) array_filter( $translation_grant_capabilities, static function( $capabilities ) {
            return in_array( IARF_LMS_Translation_Invitation_Service::CAPABILITY_SOURCE_SUBTITLES, (array) $capabilities, true );
        } );
        $source_subtitle_projection = [ 'available' => false, 'target_languages' => [], 'tracks' => [] ];
        if ( class_exists( 'IARF_LMS_Source_Subtitle_Revision_Service' ) && ( $grant_can_edit_source_subtitles || ! empty( $capabilities['can_manage_course'] ) ) ) {
            $source_subtitle_projection = ( new IARF_LMS_Source_Subtitle_Revision_Service() )->projection_for_actor(
                $course_id,
                $user_id,
                ! empty( $capabilities['can_manage_course'] )
            );
        }
        // The capability is deliberately narrower than generic media authoring:
        // it means the actor may replace only the fenced source-subtitle rows
        // listed below for the exact granted target-language(s).
        $course->capabilities['source_subtitle_invites_available'] = ! empty( $source_subtitle_projection['available'] );
        $course->capabilities['source_subtitle_target_languages'] = array_values( (array) ( $source_subtitle_projection['target_languages'] ?? [] ) );
        $course->capabilities['can_edit_source_subtitles'] = ! empty( $source_subtitle_projection['tracks'] )
            && ( $grant_can_edit_source_subtitles || ! empty( $capabilities['can_manage_course'] ) );
        $course->source_subtitle_revisions = array_values( (array) ( $source_subtitle_projection['tracks'] ?? [] ) );
        $course->capabilities['can_approve'] = $course->capabilities['can_approve'] || IARF_LMS_Access_Policy::can_manage( $course, $user_id );
        $course->capabilities['can_approve_translations'] = $course->capabilities['can_approve'];
        $course->capabilities['can_publish'] = IARF_LMS_Access_Policy::can_manage( $course, $user_id );
        if ( $can_read_working && ! $course->capabilities['can_approve'] ) {
            unset( $course->manager_user_id, $course->library_sync_error, $course->library_sync_mode );
        }
        if ( $published_snapshot ) {
            $course->_iarf_published_languages = (array) ( $published_snapshot['languages'] ?? [] );
            $course->_iarf_published_localizations = (array) ( $published_snapshot['localizations'] ?? [] );
            $course->_iarf_published_media_tracks = $share ? $media_tracks : (array) ( $published_snapshot['media_tracks'] ?? [] );
            $course->_iarf_published_syllabus = (array) ( $published_snapshot['syllabus'] ?? [] );
            if ( ! $progression_bypass ) {
                $attachment_syllabus = array();
                foreach ( (array) ( $published_snapshot['attachments'] ?? [] ) as $attachment_row ) {
                    $attachment_row = (array) $attachment_row;
                    if ( (int) ( $attachment_row['id'] ?? 0 ) > 0 ) $attachment_syllabus[ (int) $attachment_row['id'] ] = (int) ( $attachment_row['syllabus_id'] ?? 0 );
                }
                $course->_iarf_published_media_tracks = IARF_LMS_Unit_Progression::filter_media_tracks(
                    $course->_iarf_published_media_tracks,
                    IARF_LMS_Unit_Progression::unit_map( $syllabus ),
                    $progression_assess['locks'],
                    $attachment_syllabus
                );
            }
        }
        $this->hydrate_course_image( $course, $syllabus );
        $this->add_course_time_contract( $course );

        $contributor_service->attach_to_course( $course, $user_id, $course_relationships );
        if ( $can_read_working && empty( $course->capabilities['can_manage_course'] ) ) {
            $this->project_translator_source_workspace( $course );
        }

        $course->is_draft_preview = (bool) ( $preview_state['is_preview'] && $preview_state['use_draft'] );
        $course->read_only_preview = (bool) ( $course->is_draft_preview && ! $can_manage_preview );
        if ( $course->is_draft_preview && class_exists( 'IARF_LMS_Course_Preview_Service' ) ) {
            $preview_helper = new IARF_LMS_Course_Preview_Service();
            $preview_helper->decorate_preview_urls( $course );
            if ( ! $can_manage_preview ) {
                $preview_helper->redact_grantee_preview( $course );
            }
        }

		if ( $working_media ) {
			$course->_iarf_working_media_tracks = $media_tracks;
		}

		// Course texts sit beside the items, never inside one: published readers
		// get the snapshot's list (titles in the language they asked for when a
		// translation is published), working readers the working rows.
		if ( class_exists( 'IARF_LMS_Page_Service' ) ) {
			$course->structure = ( new IARF_LMS_Page_Service() )->structure_for_read(
				$course,
				$published_snapshot,
				null === $published_snapshot && ( $preview_state['use_draft'] || $can_read_working || $can_manage_preview ),
				$can_manage_preview,
				(string) $language
			);
		}

		// Resolve the complete syllabus tree only after all read-model overlays
		// and translator allow-list projection have been applied. This lets each
		// occurrence inherit the nearest explicit session/occurrence policy.
		$course = IARF_LMS_Recording_Plan::annotate( $course );

        return $course;
    }

	/**
	 * Decide what a course read serves: the published snapshot or working content.
	 *
	 * The one place the draft-or-published rule lives; the course read and the
	 * text read both call it. Non-editors read the immutable last-known-good
	 * revision of a published course; managers, assigned translators and an
	 * authorised explicit `view=working_draft` preview read the working draft.
	 *
	 * @param object $course  Working course row.
	 * @param int    $user_id Reader.
	 * @param mixed  $view    '' or working_draft (raw request value).
	 * @return array{preview:array{is_preview:bool,use_draft:bool},can_translate:bool,can_read_working:bool,translation_languages:string[],target_translation_languages:string[],translation_access:array,translation_grant_capabilities:array,published_snapshot:array|null}|WP_Error|null
	 *         Null when the reader may not see the course at all.
	 */
	public function resolve_read_source( $course, $user_id, $view = '' ) {
		global $wpdb;
		$course_id     = (int) $course->id;
		$preview_state = array( 'is_preview' => false, 'use_draft' => false );
		if ( class_exists( 'IARF_LMS_Course_Preview_Service' ) ) {
			$preview_service = new IARF_LMS_Course_Preview_Service();
			$normalized_view = $preview_service->normalize_view( $view );
			if ( is_wp_error( $normalized_view ) ) return $normalized_view;
			if ( $preview_service->is_preview_request( $normalized_view ) ) {
				$resolved = $preview_service->resolve_for_read( $course, $user_id, $normalized_view );
				if ( is_wp_error( $resolved['error'] ) ) return $resolved['error'];
				$preview_state = array( 'is_preview' => true, 'use_draft' => $resolved['use_draft'] );
			}
		} elseif ( is_string( $view ) && '' !== trim( $view ) ) {
			return new WP_Error( 'invalid_view', 'Unknown course view.', array( 'status' => 400 ) );
		}
		$translation_access             = array();
		$translation_languages          = array();
		$target_languages               = array();
		if ( $user_id && class_exists( 'IARF_LMS_Translation_Access' ) ) {
			foreach ( IARF_LMS_Translation_Access::target_languages( $course_id ) as $code ) {
				$answer = IARF_LMS_Translation_Access::access( (int) $user_id, $course_id, $code, $course );
				if ( ! $answer['read'] ) continue;
				$translation_languages[] = $code;
				$can_save = 'all' === $answer['save'] || ( is_array( $answer['save'] ) && [] !== $answer['save'] );
				$can_submit = 'all' === $answer['submit'] || ( is_array( $answer['submit'] ) && [] !== $answer['submit'] );
				$can_approve = 'all' === $answer['approve'] || ( is_array( $answer['approve'] ) && [] !== $answer['approve'] );
				if ( $can_save ) $target_languages[] = $code;
				$translation_access[ $code ] = array(
					'read' => true,
					'can_translate' => $can_save,
					'can_submit_review' => $can_submit,
					'can_approve' => $can_approve,
					'editable' => $answer['save'],
					'read_entities' => $answer['read_entities'],
					'submittable' => $answer['submit'],
					'approvable' => $answer['approve'],
				);
			}
		}
		$translation_grant_capabilities = array();
		$can_read_working               = ! empty( $translation_languages );
		$can_translate                  = ! empty( $target_languages );
		if ( $user_id && $translation_languages && class_exists( 'IARF_LMS_Translation_Invitation_Service' ) ) {
			$invites = new IARF_LMS_Translation_Invitation_Service();
			foreach ( $translation_languages as $language ) {
				$capabilities = (array) $invites->capabilities_for_user( $course_id, (string) $language, $user_id );
				if ( $capabilities ) {
					$translation_grant_capabilities[ $language ] = $capabilities;
				}
			}
		}

		// Non-editors always read the immutable last-known-good revision. The
		// working tables can continue accepting drafts without leaking them to
		// an already-published course. An authorized explicit draft preview
		// bypasses the snapshot overlay and reads the working draft instead.
		$published_snapshot = null;
		if ( ! $preview_state['use_draft'] && ! IARF_LMS_Access_Policy::can_manage( $course, $user_id ) && ! $can_read_working && IARF_LMS_Access_Policy::is_published_lifecycle( $course ) && ! empty( $course->published_revision_id ) ) {
			$published_snapshot = $this->published_snapshot_for_read( $course_id );
			if ( null === $published_snapshot ) {
				if ( ! IARF_LMS_Access_Policy::can_view_overview( $course, $user_id ) ) {
					return null;
				}
				return new WP_Error( 'published_snapshot_unavailable', __( 'Published course content is temporarily unavailable.', 'iarf-network' ), array( 'status' => 503 ) );
			}
		}

		return array(
			'preview'                        => $preview_state,
			'can_translate'                  => $can_translate,
			'can_read_working'               => $can_read_working,
			'translation_languages'          => $translation_languages,
			'target_translation_languages'   => $target_languages,
			'translation_access'             => $translation_access,
			'translation_grant_capabilities' => $translation_grant_capabilities,
			'published_snapshot'             => $published_snapshot,
		);
	}

	/**
	 * Languages in which this user may read the working text, from the one
	 * translation-access service: staff and managers, the assigned
	 * translator, the declared reviewer, an in-date bound invitation, or a
	 * shared grant covering the course or one of its sessions.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   User ID.
	 * @return string[] Sorted, normalised language codes.
	 */
	public function working_read_languages( $course_id, $user_id ) {
		if ( ! class_exists( 'IARF_LMS_Translation_Access' ) ) return array();
		return IARF_LMS_Translation_Access::read_languages( (int) $course_id, (int) $user_id );
	}

	/**
	 * Languages this user may translate texts into, from the same service:
	 * where saving some entity is allowed. Sorted and normalised.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   User ID.
	 * @return string[]
	 */
	public function translation_target_languages( $course_id, $user_id ) {
		if ( ! class_exists( 'IARF_LMS_Translation_Access' ) ) return array();
		return IARF_LMS_Translation_Access::save_languages( (int) $course_id, (int) $user_id );
	}

	/**
	 * Read a required immutable snapshot without substituting working content.
	 *
	 * @param int $course_id Exact course identifier.
	 * @return array|null Validated snapshot, or null when it cannot be used.
	 */
	private function published_snapshot_for_read( int $course_id ): ?array {
		global $wpdb;
		if ( ! class_exists( 'IARF_LMS_Publication_Service' ) ) {
			return null;
		}
		try {
			$snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( $course_id );
		} catch ( Throwable $error ) {
			return null;
		}
		if ( ! empty( $wpdb->last_error ) || ! is_array( $snapshot ) || ! is_array( $snapshot['course'] ?? null )
			|| $this->published_positive_id( $snapshot['course']['id'] ?? null ) !== $course_id ) {
			return null;
		}
		foreach ( array( 'syllabus', 'attachments' ) as $section ) {
			if ( ! isset( $snapshot[ $section ] ) || ! is_array( $snapshot[ $section ] ) || ! array_is_list( $snapshot[ $section ] ) ) {
				return null;
			}
			foreach ( $snapshot[ $section ] as $row ) {
				if ( ! is_array( $row ) || 0 === $this->published_positive_id( $row['id'] ?? null )
					|| $this->published_positive_id( $row['course_id'] ?? null ) !== $course_id ) {
					return null;
				}
			}
		}
		if ( array_key_exists( 'media_tracks', $snapshot ) && ( ! is_array( $snapshot['media_tracks'] ) || ! array_is_list( $snapshot['media_tracks'] ) ) ) {
			return null;
		}
		// Missing canonical tracks cannot restore obsolete flat media pointers.
		if ( ! array_key_exists( 'media_tracks', $snapshot ) ) {
			$snapshot['media_tracks'] = array();
		}
		return $snapshot;
	}

	/**
	 * Parse an exact positive integer or serialized decimal identifier.
	 *
	 * @param mixed $value Candidate snapshot identifier.
	 * @return int Positive identifier, or zero for an invalid value.
	 */
	private function published_positive_id( $value ): int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		if ( ! is_string( $value ) || '' === $value || ! ctype_digit( $value ) ) {
			return 0;
		}
		$normalized = ltrim( $value, '0' );
		$id         = (int) $value;
		return $id > 0 && (string) $id === $normalized ? $id : 0;
	}

	/**
	 * Whether a session's recording is released in the published copy.
	 *
	 * Released means the session is not upcoming and has a recording link, or a
	 * track that plays, which is what the course player of a reader who may watch
	 * the session counts (isPlayableRecordingTrack in recordingPlan.ts).
	 *
	 * @param object $item   Syllabus row of the published copy, its calendar start filled in.
	 * @param array  $tracks Published media tracks of the session.
	 * @param int    $now    Current Unix time.
	 * @return bool
	 */
	private function recording_released_in_copy( $item, array $tracks, int $now ): bool {
		$start    = (string) ( $item->start_date ?? '' );
		$start_at = '' === $start ? false : strtotime( $start . ' UTC' );
		if ( false !== $start_at && $start_at > $now ) return false;
		$link = (string) ( $item->recording_url ?? '' );
		if ( '' !== $link && '0' !== $link ) return true;
		foreach ( $tracks as $track ) {
			if ( $this->recording_track_plays( $track ) ) return true;
		}
		return false;
	}

	/**
	 * Whether a published track plays in a course player.
	 *
	 * The track must be ready, a main recording or a separate-video dub, with a
	 * ready source that the public read gives a player address: a YouTube id, or
	 * a library version of the course. This follows format_public_media_track().
	 *
	 * @param array $track Published track row.
	 * @return bool
	 */
	private function recording_track_plays( array $track ): bool {
		if ( 'ready' !== (string) ( $track['readiness_status'] ?? '' ) ) return false;
		$role = sanitize_key( $track['role'] ?? '' );
		if ( 'main' !== $role && ! ( 'dub' === $role && 'separate_video' === sanitize_key( $track['dub_mode'] ?? '' ) ) ) return false;
		foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
			$source = (array) $source;
			if ( 'ready' !== (string) ( $source['readiness_status'] ?? '' ) ) continue;
			if ( 'youtube' === sanitize_key( $source['provider'] ?? '' ) ) {
				if ( 1 === preg_match( '/^[A-Za-z0-9_-]{11}$/D', sanitize_text_field( $source['provider_ref'] ?? '' ) ) ) return true;
			} elseif ( (int) ( $source['library_version_id'] ?? 0 ) > 0 && (int) ( $track['course_id'] ?? 0 ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Load selected filename metadata in one exact, checked Library batch.
	 *
	 * @param array $ids Selected canonical version identifiers.
	 * @return array<int,object>|WP_Error Exact metadata or finite unavailability.
	 */
	private function library_versions_for_ids( array $ids ) {
		global $wpdb;
		$version_ids = array();
		foreach ( $ids as $candidate ) {
			$id = $this->published_positive_id( $candidate );
			if ( $id > 0 ) {
				$version_ids[ $id ] = $id;
			}
		}
		$version_ids = array_values( $version_ids );
		if ( ! $version_ids ) {
			return array();
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One fresh filename batch for the invocation's authorized canonical pins.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					sprintf( "SELECT id, original_filename FROM {$wpdb->prefix}free_library_item_versions WHERE id IN (%s)", implode( ',', array_fill( 0, count( $version_ids ), '%d' ) ) ),
					$version_ids
				)
			);
		} catch ( Throwable $error ) {
			return $this->course_media_unavailable();
		}
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) || ! array_is_list( $rows ) ) {
			return $this->course_media_unavailable();
		}
		$versions = array();
		foreach ( $rows as $version ) {
			if ( ! is_object( $version ) || ! property_exists( $version, 'original_filename' )
				|| ( null !== $version->original_filename && ! is_string( $version->original_filename ) ) ) {
				return $this->course_media_unavailable();
			}
			$id = $this->published_positive_id( $version->id ?? null );
			if ( $id < 1 || ! in_array( $id, $version_ids, true ) || isset( $versions[ $id ] ) ) {
				return $this->course_media_unavailable();
			}
			$version->original_filename = $version->original_filename ?? '';
			$versions[ $id ]            = $version;
		}
		return $versions;
	}

	/**
	 * Return the finite detail media-read failure.
	 *
	 * @return WP_Error Temporarily unavailable content.
	 */
	private function course_media_unavailable(): WP_Error {
		return new WP_Error( 'course_media_unavailable', __( 'Course content is temporarily unavailable.', 'iarf-network' ), array( 'status' => 503 ) );
	}

	/**
	 * What the Library calls the files that have no name of their own on the course.
	 *
	 * @param object[] $attachments Attachment rows.
	 * @return array<int,string> Title by Library item id.
	 */
	public static function library_titles( array $attachments ) {
		global $wpdb;
		$ids = array();
		foreach ( $attachments as $attachment ) {
			if ( empty( $attachment->custom_title ) && ! empty( $attachment->library_item_id ) ) {
				$ids[] = (int) $attachment->library_item_id;
			}
		}
		if ( ! $ids ) return array();
		$places = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d for each id, all bound by prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, title FROM %i WHERE id IN ({$places})", array_merge( array( $wpdb->prefix . 'free_library_items' ), $ids ) ), ARRAY_A );
		return array_column( is_array( $rows ) ? $rows : array(), 'title', 'id' );
	}

	/**
	 * Derive attachment filenames and delivery only from its canonical source.
	 *
	 * @param object $item Attachment response row.
	 * @param array  $library_versions Exact preloaded filename metadata.
	 * @param int    $course_id Authorized course identifier.
	 * @param array  $entity_tracks Ordered canonical attachment tracks.
	 * @return object Enriched attachment.
	 */
	private function enrich_attachment_file_data( $item, array $library_versions, $course_id, array $entity_tracks ) {
		$attachment_id = (int) ( $item->id ?? 0 );
		$stored_url    = (string) ( $item->url ?? '' );
		unset( $item->file_version_id, $item->media_url, $item->download_url, $item->gdrive_file_id, $item->subtitle_version_id, $item->subtitle_filename, $item->subtitle_url, $item->subtitle_gdrive_id, $item->subtitle_language, $item->is_encrypted, $item->youtube_id );
		if ( $stored_url && $this->is_derived_attachment_download_url( $stored_url, $course_id, $attachment_id ) ) {
			$item->url = '';
		}
		$version_id              = IARF_LMS_Attachment_Download_Source::version_id( $attachment_id, $entity_tracks );
		$item->original_filename = $library_versions[ $version_id ]->original_filename ?? '';
		if ( $version_id > 0 && 'link' !== sanitize_key( (string) ( $item->context ?? 'resource' ) ) ) {
			$item->url          = $this->authenticated_rest_url( "iarf-lms/v1/courses/{$course_id}/attachments/{$attachment_id}/download" );
			$item->download_url = rest_url( "iarf-lms/v1/courses/{$course_id}/attachments/{$attachment_id}/download" );
		}
		return $item;
	}

    /**
     * Assigned translators need the mutable source text and stable structure,
     * not the operational credentials that happen to live on the same rows.
     * Keep this as an allow-list so future provider fields are fail-closed.
     */
    private function project_translator_source_workspace( $course ) {
        $course_id = (int) ( $course->id ?? 0 );
        $display_contributors = static function( $rows ) {
            return array_values( array_map( static function( $row ) {
                $row = (array) $row;
                return [
                    'role' => (string) ( $row['role'] ?? '' ),
                    'display_name' => (string) ( $row['display_name'] ?? $row['name'] ?? '' ),
                    'name' => (string) ( $row['name'] ?? $row['display_name'] ?? '' ),
                    'photo_url' => (string) ( $row['photo_url'] ?? '' ),
                ];
            }, (array) $rows ) );
        };
        $project_material = function( $material ) use ( $course_id ) {
            $material = (object) $material;
            $material_id = (int) ( $material->id ?? 0 );
            return (object) [
                'id' => $material_id,
                'syllabus_id' => (int) ( $material->syllabus_id ?? 0 ),
                'title' => (string) ( $material->title ?? $material->custom_title ?? $material->original_filename ?? '' ),
                'description' => (string) ( $material->description ?? '' ),
                'original_filename' => (string) ( $material->original_filename ?? '' ),
                'sort_order' => (int) ( $material->sort_order ?? 0 ),
                // Translators get the course-authorized proxy only. Raw
                // Library/version/Drive identities remain outside this view.
				'download_url'      => $material_id > 0 && ! empty( $material->download_url )
                    ? $this->authenticated_rest_url( "iarf-lms/v1/courses/{$course_id}/attachments/{$material_id}/download" )
                    : '',
            ];
        };
        $project_syllabus = function( $item ) use ( &$project_syllabus, $project_material, $display_contributors ) {
            $item = (object) $item;
            $recording_plan = IARF_LMS_Recording_Plan::item_plan( $item->recording_plan ?? null );
            return (object) [
                'id' => (int) ( $item->id ?? 0 ),
                'parent_id' => (int) ( $item->parent_id ?? 0 ),
                'slug' => (string) ( $item->slug ?? '' ),
                'title' => (string) ( $item->title ?? '' ),
                'description' => (string) ( $item->description ?? '' ),
                'sort_order' => (int) ( $item->sort_order ?? 0 ),
                'start_date' => $item->start_date ?? null,
                'start_time' => $item->start_time ?? null,
                'start_time_local' => $item->start_time_local ?? null,
                'duration_minutes' => (int) ( $item->duration_minutes ?? 0 ),
                'recording_plan' => $recording_plan,
                'image_url' => (string) ( $item->image_url ?? '' ),
                'image_original_url' => (string) ( $item->image_original_url ?? '' ),
                'image_srcset' => (string) ( $item->image_srcset ?? '' ),
                'image_sizes' => (string) ( $item->image_sizes ?? '' ),
                'image_width' => (int) ( $item->image_width ?? 0 ),
                'image_height' => (int) ( $item->image_height ?? 0 ),
                'image_alt' => (string) ( $item->image_alt ?? '' ),
                'image_position' => (array) ( $item->image_position ?? [ 'x' => 50.0, 'y' => 50.0 ] ),
                'permalink' => (string) ( $item->permalink ?? '' ),
                'lock' => $item->lock ?? null,
                'contributors' => $display_contributors( $item->contributors ?? [] ),
                'effective_contributors' => $display_contributors( $item->effective_contributors ?? [] ),
                'attachments' => array_values( array_map( $project_material, (array) ( $item->attachments ?? [] ) ) ),
                'occurrences' => array_values( array_map( $project_syllabus, (array) ( $item->occurrences ?? [] ) ) ),
            ];
        };

        $course->syllabus = array_values( array_map( $project_syllabus, (array) ( $course->syllabus ?? [] ) ) );
        $course->course_materials = array_values( array_map( $project_material, (array) ( $course->course_materials ?? [] ) ) );
        $course->contributors = $display_contributors( $course->contributors ?? [] );
        $course->organisers = $display_contributors( $course->organisers ?? [] );

        $allowed = [
            'id', 'slug', 'title', 'description', 'type', 'status', 'image_url',
            'cover_mode', 'header_layout', 'header_image_fit', 'hero_image',
            'recording_plan',
            'image_position',
            'image_original_url', 'image_srcset', 'image_sizes', 'image_width',
            'image_height', 'image_alt',
            'catalogue_image_url', 'catalogue_image_uses_cover',
            'catalogue_image_position',
            'catalogue_image_original_url', 'catalogue_image_srcset',
            'catalogue_image_sizes', 'catalogue_image_width',
            'catalogue_image_height', 'catalogue_image_alt',
            'timezone', 'source_language', 'units_open', 'progression', 'content_revision',
            'published_revision_id', 'publication_state', 'sync_state',
            'created_at', 'updated_at', 'permalink', 'syllabus',
            'course_materials', 'contributors', 'organisers', 'capabilities', 'source_subtitle_revisions',
        ];
        foreach ( array_keys( get_object_vars( $course ) ) as $field ) {
            if ( ! in_array( $field, $allowed, true ) ) unset( $course->{$field} );
        }
    }

    /**
     * Resolve course images from their durable source on every read.
     *
     * Media-library attachment IDs and Library storage paths are
     * canonical. image_url remains a compatibility/cache field and may point
     * at a generated size that was later regenerated or removed.
     */
    private function hydrate_course_image( $course, $syllabus_rows = [] ) {
        if ( ! is_object( $course ) ) return $course;

        $image_position = [];
        foreach ( [ 'x', 'y' ] as $axis ) {
            $column = 'image_position_' . $axis;
            $value = $course->{$column} ?? 50;
            $value = is_bool( $value ) || null === $value || ! is_numeric( $value ) ? 50.0 : (float) $value;
            if ( ! is_finite( $value ) ) $value = 50.0;
            $image_position[$axis] = round( min( 100.0, max( 0.0, $value ) ), 2 );
        }
        $course->image_position = $image_position;

        $course->image_srcset = '';
        $course->image_sizes = '';
        $course->image_original_url = '';
        $course->image_width = 0;
        $course->image_height = 0;
        $course->image_alt = '';

        $cover = $this->resolve_course_image_delivery(
            absint( $course->image_attachment_id ?? 0 ),
            trim( (string) ( $course->image_thumbnail_path ?? '' ) ),
            (string) ( $course->image_url ?? '' ),
            (string) ( $course->title ?? '' ),
            (int) ( $course->library_item_id ?? 0 )
        );
        $course->image_attachment_id = $cover['attachment_id'];
        $course->image_url = $cover['url'];
        $course->image_original_url = $cover['original_url'];
        $course->image_srcset = $cover['srcset'];
        $course->image_sizes = $cover['sizes'];
        $course->image_width = $cover['width'];
        $course->image_height = $cover['height'];
        $course->image_alt = $cover['alt'];
        $course->cover_mode = (string) ( $course->cover_mode ?? 'fixed' ) === 'schedule' ? 'schedule' : 'fixed';
        $course->header_layout = (string) ( $course->header_layout ?? 'immersive' ) === 'split' ? 'split' : 'immersive';
        $course->header_image_fit = (string) ( $course->header_image_fit ?? 'contain' ) === 'cover' ? 'cover' : 'contain';
        $hero = array_merge( $cover, [
            'position' => $course->image_position,
            'source' => 'item',
            'image_fit' => null,
            'effective_image_fit' => $course->header_image_fit,
            'header_layout' => null,
            'session_id' => 0,
            'session_title' => '',
            'phase' => 'fixed',
            'changes_at' => null,
        ] );
        if ( 'schedule' === $course->cover_mode || '' === $cover['url'] ) {
            $rows = array_map( static function( $row ) { return (array) $row; }, (array) $syllabus_rows );
            $selection = IARF_LMS_Course_Cover_Service::select_session( $rows, time() );
            $hero['changes_at'] = $selection['changes_at'];
            if ( is_array( $selection['session'] ) ) {
                $session = $selection['session'];
                if ( (int) ( $session['parent_id'] ?? 0 ) > 0 ) {
                    $hero['session_id'] = (int) ( $session['id'] ?? 0 );
                    $hero['session_title'] = (string) ( $session['title'] ?? '' );
                    $hero['phase'] = $selection['phase'];
                }
                $image_row = $session;
                if ( (int) ( $session['parent_id'] ?? 0 ) > 0 ) {
                    $image_row = null;
                    foreach ( $rows as $candidate ) {
                        if ( (int) ( $candidate['id'] ?? 0 ) === (int) $session['parent_id'] ) {
                            $image_row = $candidate;
                            break;
                        }
                    }
                }
                $id = is_array( $image_row ) ? (int) ( $image_row['image_attachment_id'] ?? 0 ) : 0;
                if ( $id > 0 ) {
                    $resolved = $this->resolve_course_image_delivery( $id, '', '', (string) ( $session['title'] ?? '' ), 0 );
                    if ( '' !== $resolved['url'] ) {
                        $hero = array_merge( $resolved, [
                            'position' => $this->course_image_position( $image_row ),
                            'source' => 'session',
                            'image_fit' => IARF_LMS_Syllabus_Contract::normalize_image_fit( $image_row['image_fit'] ?? null ),
                            'effective_image_fit' => IARF_LMS_Syllabus_Contract::normalize_image_fit( $image_row['image_fit'] ?? null ) ?? $course->header_image_fit,
                            'header_layout' => IARF_LMS_Syllabus_Contract::normalize_header_layout( $image_row['header_layout'] ?? null ),
                            'session_id' => (int) $session['id'],
                            'session_title' => (string) ( $session['title'] ?? '' ),
                            'phase' => $selection['phase'],
                            'changes_at' => $selection['changes_at'],
                        ] );
                    }
                }
            }
        }
        $course->hero_image = $hero;
        $this->hydrate_course_catalogue_image( $course, $hero );
        return $course;
    }

    private function course_image_position( $row ) {
        $row = (array) $row;
        $position = [];
        foreach ( [ 'x', 'y' ] as $axis ) {
            $value = $row['image_position_' . $axis] ?? 50;
            $value = is_numeric( $value ) && is_finite( (float) $value ) ? (float) $value : 50.0;
            $position[$axis] = round( min( 100.0, max( 0.0, $value ) ), 2 );
        }
        return $position;
    }

    private function hydrate_syllabus_image( $item, $image_owner = null ) {
        if ( ! is_object( $item ) ) return;
        $parent_id = (int) ( $item->parent_id ?? 0 );
        if ( $parent_id > 0 ) {
            if ( ! is_object( $image_owner ) || (int) ( $image_owner->id ?? 0 ) !== $parent_id ) {
                $item->image_attachment_id = 0;
                $item->image_fit = null;
                $item->header_layout = null;
                $item->image_thumbnail_path = '';
                $item->image_position_x = 50;
                $item->image_position_y = 50;
                $empty = $this->resolve_course_image_delivery( 0, '', '', '', 0 );
                foreach ( [ 'url', 'original_url', 'srcset', 'sizes', 'width', 'height', 'alt' ] as $field ) {
                    $item->{'image_' . $field} = $empty[$field];
                }
                $item->image_position = [ 'x' => 50.0, 'y' => 50.0 ];
                return;
            }

            $item->image_attachment_id = (int) ( $image_owner->image_attachment_id ?? 0 );
            $item->image_fit = IARF_LMS_Syllabus_Contract::normalize_image_fit( $image_owner->image_fit ?? null );
            $item->header_layout = IARF_LMS_Syllabus_Contract::normalize_header_layout( $image_owner->header_layout ?? null );
            $item->image_thumbnail_path = (string) ( $image_owner->image_thumbnail_path ?? '' );
            $item->image_position_x = $image_owner->image_position_x ?? 50;
            $item->image_position_y = $image_owner->image_position_y ?? 50;
            $item->image_position = (array) ( $image_owner->image_position ?? $this->course_image_position( $image_owner ) );
            foreach ( [ 'image_url', 'image_original_url', 'image_srcset', 'image_sizes', 'image_width', 'image_height', 'image_alt' ] as $field ) {
                $item->{$field} = $image_owner->{$field} ?? '';
            }
            return;
        }

        $item->image_fit = IARF_LMS_Syllabus_Contract::normalize_image_fit( $item->image_fit ?? null );
        $item->header_layout = IARF_LMS_Syllabus_Contract::normalize_header_layout( $item->header_layout ?? null );
        $id = (int) ( $item->image_attachment_id ?? 0 );
        $delivery = $this->resolve_course_image_delivery( $id, '', '', (string) ( $item->title ?? '' ), 0 );
        foreach ( [ 'url', 'original_url', 'srcset', 'sizes', 'width', 'height', 'alt' ] as $field ) {
            $item->{'image_' . $field} = $delivery[$field];
        }
        $item->image_position = $this->course_image_position( $item );
    }

    /**
     * Project the independent catalogue-card image.
     *
     * An unset catalogue identity reuses the cover delivery output while
     * keeping its own stored crop. A set but undeliverable catalogue image
     * (missing or unauthorized attachment) also falls back to the cover
     * rather than exposing a broken or protected URL.
     */
    private function hydrate_course_catalogue_image( $course, array $cover ) {
        $catalogue_position = [];
        foreach ( [ 'x', 'y' ] as $axis ) {
            $column = 'catalogue_image_position_' . $axis;
            $stored = $course->{$column} ?? null;
            if ( null === $stored ) {
                // Pre-scope rows without stored catalogue crops retain the
                // shared cover appearance instead of jumping to centered.
                $stored = $course->image_position[$axis] ?? 50;
            }
            $value = is_bool( $stored ) || ! is_numeric( $stored ) ? 50.0 : (float) $stored;
            if ( ! is_finite( $value ) ) $value = 50.0;
            $catalogue_position[$axis] = round( min( 100.0, max( 0.0, $value ) ), 2 );
        }
        $course->catalogue_image_position = $catalogue_position;

        $attachment_id = absint( $course->catalogue_image_attachment_id ?? 0 );
        $thumbnail_path = trim( (string) ( $course->catalogue_image_thumbnail_path ?? '' ) );
        $image_url = (string) ( $course->catalogue_image_url ?? '' );
        $uses_cover = $attachment_id < 1 && '' === $thumbnail_path && '' === trim( $image_url );
        if ( $uses_cover ) {
            $delivery = $cover;
        } else {
            $resolved = $this->resolve_course_image_delivery(
                $attachment_id,
                $thumbnail_path,
                $image_url,
                (string) ( $course->title ?? '' ),
                (int) ( $course->library_item_id ?? 0 )
            );
            // Never project a broken catalogue delivery. The cover fallback
            // keeps catalogue cards renderable when a custom image is
            // missing or not authorized for the current viewer.
            $delivery = '' !== $resolved['url'] ? $resolved : $cover;
        }

        // An unset catalogue identity reuses the cover image; the flag tells
        // editors and cards that no separate catalogue image is stored.
        $course->catalogue_image_uses_cover = $uses_cover;
        $course->catalogue_image_attachment_id = $delivery['attachment_id'];
        $course->catalogue_image_url = $delivery['url'];
        $course->catalogue_image_original_url = $delivery['original_url'];
        $course->catalogue_image_srcset = $delivery['srcset'];
        $course->catalogue_image_sizes = $delivery['sizes'];
        $course->catalogue_image_width = $delivery['width'];
        $course->catalogue_image_height = $delivery['height'];
        $course->catalogue_image_alt = $delivery['alt'];
    }

    /**
     * Resolve browser-safe image delivery from one identity triple.
     *
     * Media-library attachment IDs and Library storage paths are
     * canonical. image_url remains a compatibility/cache field and may point
     * at a generated size that was later regenerated or removed.
     */
    private function resolve_course_image_delivery( $attachment_id, $thumbnail_path, $image_url, $title, $library_item_id ) {
        $delivery = [
            'attachment_id' => absint( $attachment_id ),
            'url'           => '',
            'original_url'  => '',
            'srcset'        => '',
            'sizes'         => '',
            'width'         => 0,
            'height'        => 0,
            'alt'           => (string) $title,
        ];

        $attachment_id = $delivery['attachment_id'];
        if ( $attachment_id < 1 && '' !== trim( $image_url ) ) {
            $attachment_id = $this->course_image_attachment_id_from_url( (string) $image_url );
        }

        if ( $attachment_id > 0 ) {
            if ( ! array_key_exists( $attachment_id, $this->course_image_cache ) ) {
                $resolved = null;
                $mime_type = (string) get_post_mime_type( $attachment_id );
                if ( 'attachment' === get_post_type( $attachment_id )
                    && str_starts_with( $mime_type, 'image/' )
                    && class_exists( 'IARF_LMS_Course_Image_Media_Service' )
                ) {
                    $resolved = IARF_LMS_Course_Image_Media_Service::delivery_fields( $attachment_id );
                }
                $this->course_image_cache[ $attachment_id ] = $resolved;
            }

            $resolved = $this->course_image_cache[ $attachment_id ];
            if ( is_array( $resolved ) ) {
                $delivery['attachment_id'] = $attachment_id;
                $delivery['url'] = $resolved['url'];
                $delivery['original_url'] = $resolved['original_url'];
                $delivery['srcset'] = $resolved['srcset'];
                $delivery['sizes'] = $resolved['sizes'];
                $delivery['width'] = $resolved['width'];
                $delivery['height'] = $resolved['height'];
                $delivery['alt'] = $resolved['alt'] ?: (string) $title;
                return $delivery;
            }
            if ( class_exists( 'IARF_LMS_Course_Image_Media_Service' )
                && IARF_LMS_Course_Image_Media_Service::is_network_attachment( $attachment_id )
            ) {
                // Never expose a protected app-media upload path as a broken
                // public fallback. A canonical authorized URL is required.
                // Thumbnail and upload-path fallbacks below may still apply.
                $delivery['url'] = '';
                $delivery['original_url'] = '';
                $image_url = '';
            }
        }

        $thumbnail_path = trim( (string) $thumbnail_path );
        if ( $thumbnail_path !== '' && function_exists( 'free_library_get_thumbnail_image_data' ) ) {
            $image_data = (array) free_library_get_thumbnail_image_data( (object) [
                'id'                  => (int) $library_item_id,
                'visibility'          => 'public',
                'thumbnail_path'      => $thumbnail_path,
                'thumbnail_id'        => 0,
                'thumbnail_gdrive_id' => '',
            ], 'large', '(max-width: 1024px) 100vw, 1024px' );
            if ( ! empty( $image_data['src'] ) ) {
                $delivery['url'] = (string) $image_data['src'];
                $delivery['original_url'] = (string) ( $image_data['original_src'] ?? $image_data['src'] );
                $delivery['srcset'] = (string) ( $image_data['srcset'] ?? '' );
                $delivery['sizes'] = (string) ( $image_data['sizes'] ?? '' );
                $delivery['width'] = (int) ( $image_data['width'] ?? 0 );
                $delivery['height'] = (int) ( $image_data['height'] ?? 0 );
                $delivery['alt'] = (string) $title;
                return $delivery;
            }
        }

        if ( $thumbnail_path !== '' ) {
            $fallback_url = $this->course_image_url_from_upload_path( $thumbnail_path );
            if ( $fallback_url !== '' ) $image_url = $fallback_url;
        }

        $delivery['url'] = esc_url_raw( (string) $image_url, [ 'http', 'https' ] );
        $delivery['original_url'] = $delivery['url'];
        $delivery['alt'] = (string) $title;
        return $delivery;
    }

    private function course_image_attachment_id_from_url( $image_url ) {
        $image_url = esc_url_raw( trim( (string) $image_url ), [ 'http', 'https' ] );
        if ( $image_url === '' ) return 0;

        $attachment_id = (int) attachment_url_to_postid( $image_url );
        if ( $attachment_id > 0 ) return $attachment_id;

        // WordPress does not consistently resolve stored intermediate-size
        // URLs. Retry the canonical filename without a -WIDTHxHEIGHT suffix.
        $canonical_url = preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+(?:\?.*)?$)/i', '', $image_url );
        return $canonical_url && $canonical_url !== $image_url
            ? (int) attachment_url_to_postid( $canonical_url )
            : 0;
    }

    private function course_image_url_from_upload_path( $thumbnail_path ) {
        $path = trim( wp_normalize_path( (string) $thumbnail_path ), '/' );
        if ( $path === '' || str_contains( $path, '..' ) || preg_match( '/^[a-z]:/i', $path ) ) return '';

        $uploads = wp_upload_dir();
        if ( ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) ) return '';
        $encoded_path = implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
        return esc_url_raw( trailingslashit( $uploads['baseurl'] ) . $encoded_path, [ 'http', 'https' ] );
    }
    private function add_course_time_contract( $course ) {
        $course->time_contract = IARF_LMS_Syllabus_Contract::response_time_contract( $course->timezone ?? 'UTC' );
    }

    /** Derived LMS download URLs may carry a short-lived user REST nonce. */
    private function is_derived_attachment_download_url( $url, $course_id, $attachment_id ) {
        return IARF_LMS_Attachment_Download_Source::is_derived_url( $url, $course_id, $attachment_id );
    }

    /** Native media/track requests cannot attach X-WP-Nonce headers. */
    private function authenticated_rest_url( $path ) {
        $url = rest_url( ltrim( (string) $path, '/' ) );
        return is_user_logged_in()
            ? add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), $url )
            : $url;
    }
}
