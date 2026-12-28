<?php

declare(strict_types=1);

// The course discussion feed: a page says whether another page exists even when the reader may not
// see some of its posts, and Announcements are asked of the server with their own tag condition.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

function feed_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS course discussion feed test failed: {$message}\n" );
        exit( 1 );
    }
}

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
    }
}
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
final class WP_REST_Response {
    public array $headers = [];
    public function __construct( private array $data ) {}
    public function header( string $name, string $value ): void { $this->headers[ $name ] = $value; }
    public function get_data(): array { return $this->data; }
}
function get_current_user_id(): int { return 3; }
function user_can( $user, $capability ): bool { return true; }
function current_user_can( $capability ): bool { return true; }
function get_userdata( $id ) { return false; }
function bp_activity_get_meta( $activity_id, $key, $single = true ) { return ''; }
function bp_activity_get_user_favorites( $user_id ) { return []; }
function iarf_activity_liker_identities_visible( $activity, $user_id ) { return false; }
function iarf_get_activity_attachments( $activity_id ) { return []; }
function iarf_user_can_view_activity( $activity, $user_id ) {
    return ! in_array( (int) $activity->id, $GLOBALS['feed_hidden'], true );
}
function bp_activity_get( array $args ): array {
    $GLOBALS['feed_query'] = $args;
    return $GLOBALS['feed_page'];
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

/** The request as the route gives it: the course id in the path, and query parameters. */
final class Discussion_Feed_Request implements ArrayAccess {
    public function __construct( private array $params ) {}
    public function get_param( $name ) { return $this->params[ $name ] ?? null; }
    public function offsetExists( $offset ): bool { return isset( $this->params[ $offset ] ); }
    public function offsetGet( $offset ): mixed { return $this->params[ $offset ]; }
    public function offsetSet( $offset, $value ): void { $this->params[ $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->params[ $offset ] ); }
}

/** A course the reader may read: it is found by its id, and the reader is an administrator here. */
final class Discussion_Feed_Course_Service {
    public function get_course_record( $course_id ) {
        return (object) [ 'id' => (int) $course_id, 'status' => 'published', 'access_mode' => 'members' ];
    }
}

$controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
$course_service = new ReflectionProperty( IARF_LMS_API_Controller::class, 'course_service' );
$course_service->setValue( $controller, new Discussion_Feed_Course_Service() );

/** A post as BuddyPress returns it. */
function feed_post( int $id ): stdClass {
    return (object) [
        'id' => $id,
        'type' => 'activity_update',
        'user_id' => 0,
        'component' => 'activity',
        'action' => 'Posted in the course',
        'content' => 'Post ' . $id,
        'title' => '',
        'date_recorded' => '2026-12-01 10:00:00',
        'children' => [],
    ];
}

/** A page of posts, of which some are hidden from this reader, and whether BuddyPress saw more. */
function feed_page( array $ids, array $hidden, bool $has_more ): array {
    $GLOBALS['feed_hidden'] = $hidden;
    return [
        'activities' => array_map( 'feed_post', $ids ),
        'has_more_items' => $has_more,
    ];
}

/** The page the route answers for a request. */
function feed_answer( IARF_LMS_API_Controller $controller, array $params ) {
    return $controller->get_course_activity( new Discussion_Feed_Request( $params + [ 'id' => 7 ] ) );
}

// A page of twenty posts, three of them hidden from this reader, with more posts after it.
$GLOBALS['feed_page'] = feed_page( range( 1, 20 ), [ 3, 9, 15 ], true );
$answer = feed_answer( $controller, [ 'page' => 1, 'per_page' => 20 ] );
feed_assert( array_is_list( $answer->get_data() ), 'the feed answers with a plain list of its posts, as an app window opened earlier expects' );
feed_assert( count( $answer->get_data() ) === 17, 'the reader sees the seventeen posts that are visible to them' );
feed_assert( $answer->headers['X-IARF-Has-More'] === 'true', 'the page reports a next page although three posts were dropped' );

// The last page: no more posts, and nothing hidden.
$GLOBALS['feed_page'] = feed_page( range( 21, 25 ), [], false );
$answer = feed_answer( $controller, [ 'page' => 2, 'per_page' => 20 ] );
feed_assert( count( $answer->get_data() ) === 5, 'the last page keeps all of its posts' );
feed_assert( $answer->headers['X-IARF-Has-More'] === 'false', 'the last page reports no next page' );

// Ordinary discussions ask for the course's own tag only.
$GLOBALS['feed_page'] = feed_page( range( 1, 2 ), [], false );
feed_answer( $controller, [ 'page' => 1, 'per_page' => 20 ] );
$clauses = $GLOBALS['feed_query']['meta_query'];
feed_assert( count( $clauses ) === 1, 'an ordinary discussion asks for the course tag alone' );
feed_assert( preg_match( '/' . str_replace( '/', '\/', $clauses[0]['value'] ) . '/', 'type:discussion,course-7' ) === 1, 'the course tag matches a post of the course' );
feed_assert( preg_match( '/' . str_replace( '/', '\/', $clauses[0]['value'] ) . '/', 'course-70,type:discussion' ) === 0, 'course 7 does not match course 70' );

// Announcements add the announcement tag as a second condition, and match only that tag.
feed_answer( $controller, [ 'page' => 1, 'per_page' => 20, 'type' => 'announcement' ] );
$clauses = $GLOBALS['feed_query']['meta_query'];
feed_assert( count( $clauses ) === 2, 'announcements keep the course tag and add the announcement tag' );
$announcement = '/' . str_replace( '/', '\/', $clauses[1]['value'] ) . '/';
feed_assert( preg_match( $announcement, 'course-7,type:announcement,type:discussion' ) === 1, 'an announcement matches its tag' );
feed_assert( preg_match( $announcement, 'course-7,type:discussion' ) === 0, 'a discussion post does not match the announcement tag' );
feed_assert( preg_match( $announcement, 'course-7,type:announcement-draft' ) === 0, 'a longer tag does not match the announcement tag' );

echo "LMS course discussion feed test passed\n";
