<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function sanitize_title( $value ) {
    $value = strtolower( trim( (string) $value ) );
    $value = preg_replace( '/[^a-z0-9]+/', '-', $value );
    return trim( (string) $value, '-' );
}
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . '/'; }
function home_url( $path = '' ) { return 'https://example.test' . ( '/' === substr( (string) $path, 0, 1 ) ? $path : '/' . $path ); }

class LMS_Permalink_Test_DB {
    public string $prefix = 'wp_';
    public array $course_slugs = [ 'discussion-series' => 41 ];
    public array $session_slugs = [ 41 => [ 'opening-session' => 101 ] ];

    public function prepare( $query, ...$args ) {
        foreach ( $args as $arg ) {
            $replacement = is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
            $query = preg_replace( '/%[ds]/', $replacement, $query, 1 );
        }
        return $query;
    }

    public function get_var( $query ) {
        if ( preg_match( "/iarf_lms_courses WHERE slug = '([^']+)'/", $query, $match ) ) {
            return $this->course_slugs[ $match[1] ] ?? null;
        }
        if ( preg_match( "/course_id = (\\d+) AND slug = '([^']+)'/", $query, $match ) ) {
            return $this->session_slugs[ (int) $match[1] ][ $match[2] ] ?? null;
        }
        return null;
    }
}

$GLOBALS['wpdb'] = new LMS_Permalink_Test_DB();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-permalink-service.php';

function assert_permalink( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS permalink test failed: {$message}\n" );
        exit( 1 );
    }
}

assert_permalink(
    IARF_LMS_Permalink_Service::base_slug( 'A Look at Freedom' ) === 'a-look-at-freedom',
    'titles must become readable slugs'
);
assert_permalink(
    IARF_LMS_Permalink_Service::base_slug( '123', 'course' ) === 'course-123',
    'numeric titles must never overlap legacy ID routes'
);
assert_permalink(
    IARF_LMS_Permalink_Service::unique_course_slug( 'Discussion Series' ) === 'discussion-series-2',
    'course collisions must receive a deterministic suffix'
);
assert_permalink(
    IARF_LMS_Permalink_Service::unique_course_slug( 'Create' ) === 'course-create',
    'reserved application routes must not become course slugs'
);
assert_permalink(
    IARF_LMS_Permalink_Service::unique_syllabus_slug( 41, 'Opening Session' ) === 'opening-session-2',
    'session collisions must be unique within their course'
);
assert_permalink(
    IARF_LMS_Permalink_Service::unique_syllabus_slug( 41, 'Materials' ) === 'session-materials',
    'the shared-materials route must remain reserved'
);

$course = (object) [ 'id' => 41, 'slug' => 'discussion-series' ];
$session = (object) [ 'id' => 101, 'slug' => 'opening-session' ];
assert_permalink(
    IARF_LMS_Permalink_Service::course_path( $course ) === '/network/courses/discussion-series/',
    'course paths must be canonical and trailing-slashed'
);
assert_permalink(
    IARF_LMS_Permalink_Service::course_path( $course, 'content', $session ) === '/network/courses/discussion-series/content/opening-session/',
    'session paths must include both stable slugs'
);
assert_permalink(
    IARF_LMS_Permalink_Service::course_path( $course, 'content', 'globals' ) === '/network/courses/discussion-series/content/materials/',
    'shared course materials must use their readable reserved route'
);

// WordPress stores non-Latin slugs percent-encoded; paths encode them once.
$japanese = (object) [ 'id' => 42, 'slug' => '%e6%97%a5%e6%9c%ac' ];
$japanese_session = (object) [ 'id' => 102, 'slug' => '%e5%85%a5%e9%96%80' ];
assert_permalink(
    IARF_LMS_Permalink_Service::course_path( $japanese ) === '/network/courses/%E6%97%A5%E6%9C%AC/',
    'a stored percent-encoded course slug must be encoded once, never as %25'
);
assert_permalink(
    IARF_LMS_Permalink_Service::course_path( $japanese, 'content', $japanese_session ) === '/network/courses/%E6%97%A5%E6%9C%AC/content/%E5%85%A5%E9%96%80/',
    'a stored percent-encoded session slug must be encoded once'
);
assert_permalink(
    rawurldecode( IARF_LMS_Permalink_Service::course_path( $japanese ) ) === '/network/courses/日本/',
    'one decode must give the readable path'
);
assert_permalink(
    IARF_LMS_Permalink_Service::path_segment( 'discussion-series' ) === 'discussion-series',
    'ASCII slugs must be unchanged'
);

echo "LMS permalink service test passed.\n";
