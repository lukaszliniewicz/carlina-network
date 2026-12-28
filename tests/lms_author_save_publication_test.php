<?php
declare(strict_types=1);

/**
 * Saving a Library author refreshes the feed card and the calendar from each course's published revision.
 *
 * The real author hook and the real calendar payload run. A course with pending edits sends its published
 * organisers and speakers, with the current profile details of the same people, and never its working
 * speakers. A course without a published revision is not touched. The database, the publication service, the
 * course service and the events dispatch are stubbed at their edges.
 */

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct( public string $code, public string $message = '' ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = '' ) { return $text; }
function _x( $text, $context = '', $domain = '' ) { return $text; }
function sanitize_key( $key ) { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ); }
function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); }
function esc_url_raw( $url ) { return (string) $url; }
function home_url( $path = '' ) { return 'https://iarf.test' . $path; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_kses_post( $html ) { return (string) $html; }
function get_userdata( $id ) { return false; }
function free_library_get_local_file_url( $path ) { return 'https://iarf.test/uploads/' . $path; }
function free_library_get_author_permalink( $slug ) { return 'https://iarf.test/library/authors/' . $slug . '/'; }

// The Library is active: without it no roster row is read.
final class Free_Library {}

final class Author_Save_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    /** @var int[] Courses the saved author works on. */
    public array $author_courses = [];
    /** @var array<int, array> Working sessions with a calendar event, by course. */
    public array $sessions = [];
    /** @var array<int, array> Working contributor rows, by course. */
    public array $live = [];

    public function prepare( $query, ...$args ) {
        $values = ( 1 === count( $args ) && is_array( $args[0] ) ) ? $args[0] : $args;
        return (string) preg_replace_callback( '/%[ds]/', static function () use ( &$values ) {
            return (string) array_shift( $values );
        }, $query );
    }

    public function get_col( $query ) {
        return str_contains( $query, 'SELECT DISTINCT course_id' ) ? $this->author_courses : [];
    }

    public function get_results( $query ) {
        if ( str_contains( $query, 'iarf_lms_syllabus WHERE course_id' ) ) {
            preg_match( '/course_id = (\d+)/', $query, $match );
            return array_map( static fn( array $row ) => (object) $row, $this->sessions[ (int) ( $match[1] ?? 0 ) ] ?? [] );
        }
        if ( str_contains( $query, 'free_library_authors' ) ) {
            preg_match( '/course_id IN \(([\d,\s]+)\)/', $query, $match );
            $ids = array_map( 'intval', explode( ',', $match[1] ?? '' ) );
            $rows = [];
            foreach ( $ids as $id ) {
                foreach ( $this->live[ $id ] ?? [] as $row ) {
                    $rows[] = (object) $row;
                }
            }
            return $rows;
        }
        return [];
    }
}

function contributor_row( int $course_id, int $author_id, string $role, string $name, string $bio, string $photo_path = '' ): array {
    return [
        'id' => $author_id * 10 + $course_id,
        'course_id' => $course_id,
        'library_author_id' => $author_id,
        'role' => $role,
        'sort_order' => $author_id,
        'name' => $name,
        'display_name' => '',
        'slug' => 'author-' . $author_id,
        'author_type' => 'library',
        'entity_type' => 'person',
        'network_user_id' => 0,
        'bio' => $bio,
        'override_bio' => 0,
        'photo_path' => $photo_path,
        'override_photo' => 0,
    ];
}

final class IARF_LMS_Publication_Service {
    /** @var array<int, array|null> Last published snapshot by course. */
    public static array $published = [];
    public function get_published_snapshot( $course_id ) {
        return self::$published[ (int) $course_id ] ?? null;
    }
}

/** Records the calls the author hook makes on the course service's card and calendar. */
final class IARF_Course_Service {
    public static array $calls = [];
    public function sync_publication_activity( $course_id, $published_snapshot = null ) {
        self::$calls[] = [ 'sync', (int) $course_id, $published_snapshot ];
        return 0;
    }
    public function resync_calendar_snapshots( $course_id, $published_snapshot = null ) {
        self::$calls[] = [ 'resync', (int) $course_id, $published_snapshot ];
        return [];
    }
}

final class WP_REST_Request {
    public array $body = [];
    public function __construct( public string $method, public string $route ) {}
    public function set_body_params( array $params ) { $this->body = $params; }
}
final class Events_Dispatch_Response {
    public function is_error() { return false; }
    public function get_data() { return []; }
}
final class IARF_Events_Service {
    /** @var array<int, array{route: string, body: array}> */
    public static array $puts = [];
    public static function dispatch_request( $request ) {
        self::$puts[] = [ 'route' => $request->route, 'body' => $request->body ];
        return new Events_Dispatch_Response();
    }
}

function author_save_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
}

$GLOBALS['wpdb'] = new Author_Save_DB();

if ( ! function_exists( 'get_option' ) ) {
	/** Course publication settings are unset in this test, so each read returns its default. */
	function get_option( $key, $default = false ) {
		return $default;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php';

// The published revision of course 10: one speaker and one organiser, with the sessions it holds.
$published_10 = [
    'course' => [ 'id' => 10, 'status' => 'published', 'description' => '<p>Published text</p>' ],
    'syllabus' => [ [ 'id' => 501, 'title' => 'Session one' ] ],
    'course_relationships' => [
        'contributors' => [ [ 'library_author_id' => 301, 'role' => 'speaker', 'name' => 'Ada (published)', 'photo_url' => '', 'bio' => 'Old bio', 'profile_url' => '', 'network_profile_url' => '' ] ],
        'organisers' => [ [ 'library_author_id' => 300, 'role' => 'organiser', 'name' => 'Organisers (published)', 'photo_url' => '', 'bio' => '', 'profile_url' => '', 'network_profile_url' => '' ] ],
    ],
    'syllabus_relationships' => [
        501 => [ [ 'library_author_id' => 301, 'role' => 'speaker', 'name' => 'Ada (published)', 'photo_url' => '', 'bio' => 'Old bio', 'profile_url' => '', 'network_profile_url' => '' ] ],
    ],
];
IARF_LMS_Publication_Service::$published = [ 10 => $published_10, 11 => null ];

// The Library now: the organiser is renamed, Ada has a photo and a new bio, and Grace Hopper is a speaker in the
// working course only. Nothing of that is published yet.
$GLOBALS['wpdb']->live = [
    10 => [
        contributor_row( 10, 300, 'organiser', 'Organisers (renamed)', '' ),
        contributor_row( 10, 301, 'speaker', 'Ada Lovelace', 'New bio', 'authors/ada.jpg' ),
        contributor_row( 10, 302, 'speaker', 'Grace Hopper (working only)', 'Not yet published' ),
    ],
];
$GLOBALS['wpdb']->sessions = [
    10 => [ [ 'id' => 501, 'calendar_event_id' => 9001 ] ],
    11 => [ [ 'id' => 601, 'calendar_event_id' => 9101 ] ],
];

// Part 1: the author hook hands each course's published snapshot to the card and the calendar.
$GLOBALS['wpdb']->author_courses = [ 10, 11 ];
IARF_LMS_Contributor_Service::resync_author_courses( 5 );
$calls = IARF_Course_Service::$calls;
author_save_assert( [ 'sync', 10, $published_10 ] === $calls[0], 'the card of a published course is not refreshed from its published revision' );
author_save_assert( [ 'resync', 10, $published_10 ] === $calls[1], 'the calendar of a published course is not refreshed from its published revision' );
author_save_assert( [ 'sync', 11, null ] === $calls[2], 'a course without a published revision is handed a snapshot' );
author_save_assert( 3 === count( $calls ), 'a course without a published revision had its calendar refreshed' );

// Part 2: the calendar carries the published people, with current profile details, and not the working speakers.
$course_reader = static fn( $course_id ) => (object) [ 'id' => (int) $course_id, 'status' => 'published' ];
$integration = new IARF_LMS_Course_Publication_Integration_Service( $course_reader );
$warnings = $integration->resync_calendar_snapshots( 10 );
author_save_assert( [] === $warnings, 'the calendar refresh of course 10 reported a warning' );
$puts = IARF_Events_Service::$puts;
author_save_assert( 1 === count( $puts ) && '/iarf-cal/v1/events/9001' === $puts[0]['route'], 'the calendar was not refreshed for exactly the published session' );
$body = $puts[0]['body'];
author_save_assert( [ 'Organisers (renamed)' ] === ( $body['organisers'] ?? null ), 'the organiser name did not follow the Library' );
author_save_assert( 1 === count( $body['contributors'] ) && 301 === $body['contributors'][0]['library_author_id'], 'a speaker who is only in the working course reached the calendar' );
author_save_assert( 'Ada Lovelace' === $body['contributors'][0]['name'], 'the published speaker did not take the current name' );
author_save_assert( 'New bio' === $body['contributors'][0]['bio'], 'the published speaker did not take the current bio' );
author_save_assert( 'https://iarf.test/uploads/authors/ada.jpg' === $body['contributors'][0]['photo_url'], 'the published speaker did not take the current photo' );

// Part 3: a course without a published revision is left alone.
$integration->resync_calendar_snapshots( 11 );
author_save_assert( 1 === count( IARF_Events_Service::$puts ), 'the calendar of a course without a published revision was written' );

echo "LMS author save publication test passed.\n";
