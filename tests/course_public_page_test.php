<?php
/** A course page without JavaScript carries the course in full, and a course address that answers nothing gets a 404 page. */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function apply_filters( $tag, $value, ...$args ) { return $value; }
function __( string $text, string $domain = '' ): string { return $text; }
function esc_html__( string $text, string $domain = '' ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_attr( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_url( $url ): string { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function esc_url_raw( $url ): string { return (string) $url; }
function home_url( $path = '/' ): string { return 'https://iarf.test' . $path; }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function strip_shortcodes( $text ): string { return preg_replace( '/\[[^\]]+\]/', '', (string) $text ); }
function wp_strip_all_tags( $text, $remove_breaks = false ): string { return strip_tags( (string) $text ); }
function wp_html_excerpt( $text, $length, $more = '' ): string { return strlen( $text ) > $length ? substr( $text, 0, $length ) . $more : $text; }
function wp_date( $format, $timestamp = null, $timezone = null ): string {
    return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone )->format( $format );
}
function get_bloginfo( $show = '' ): string { return 'IARF'; }
function get_option( $name, $default = false ) { return $default; }

/** The contributors the public read gives a course: one person with a profile, one organisation without. */
final class IARF_LMS_Contributor_Service {
    public function get_for_course( $course_id ): array {
        return array( 'contributors' => array(
            array( 'name' => 'Ada Example', 'entity_type' => 'person', 'profile_url' => 'https://iarf.test/people/ada/' ),
            array( 'name' => 'Example Foundation', 'entity_type' => 'corporate' ),
        ) );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/seo-handler.php';

function course_page_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$course = (object) array(
    'id'          => 7,
    'title'       => 'Religious freedom in practice',
    'slug'        => 'religious-freedom-in-practice',
    'description' => '<p>' . str_repeat( 'This course looks at law, practice and the lives of believers. ', 4 ) . 'It ends with a reading list for teachers.</p>[gallery ids="1,2"]',
    'timezone'    => 'Europe/Warsaw',
    'image_url'   => 'https://iarf.test/cover.jpg',
    'syllabus'    => array(
        (object) array( 'title' => 'Week one', 'slug' => 'week-one', 'start_date' => '2027-03-01 08:00:00', 'occurrences' => array(), 'description' => 'staff only: not yet agreed for publication' ),
        (object) array( 'title' => 'Week two', 'slug' => 'week-two', 'start_date' => null, 'occurrences' => array(
            (object) array( 'title' => 'Tuesday', 'slug' => 'week-two-tuesday', 'start_date' => '2027-03-09 17:30:00', 'description' => 'internal room booking note' ),
        ) ),
        (object) array( 'title' => 'Undated', 'slug' => 'undated', 'start_date' => null, 'occurrences' => array() ),
    ),
);

$html = iarf_lms_course_article_html( $course );
course_page_check( str_contains( $html, 'It ends with a reading list for teachers.' ), 'the course page prints the whole description, not the search cut' );
course_page_check( ! str_contains( $html, 'gallery' ), 'shortcodes are not printed' );
course_page_check( str_contains( $html, "<a href='https://iarf.test/people/ada/'>Ada Example</a>" ), 'the course page names its teachers, linked where they have a profile' );
course_page_check( str_contains( $html, '<li>Example Foundation</li>' ), 'the course page names an organisation that teaches without a link' );
course_page_check( str_contains( $html, '1 March 2027, 09:00' ), 'a session shows its start in the course timezone' );
course_page_check( str_contains( $html, '9 March 2027, 18:30' ), 'a time slot of a session is listed with its own start' );
course_page_check( str_contains( $html, 'Tuesday' ) && str_contains( $html, 'Week one' ), 'the session titles are listed' );
course_page_check( ! str_contains( $html, 'Undated' ), 'a session without a date is not listed as when the course meets' );
course_page_check( ! str_contains( $html, 'staff only' ) && ! str_contains( $html, 'internal room booking note' ), 'session text other than the title and start stays out of the page' );

$search_text = iarf_lms_seo_description( $course );
course_page_check( strlen( $search_text ) <= 170 && str_contains( $search_text, 'This course looks at law' ), 'the search description keeps its 170 character cut' );

course_page_check( iarf_lms_course_address_is_missing( null, '/network/courses/no-such-course/' ), 'a course that does not resolve, missing or private, answers 404' );
course_page_check( iarf_lms_course_address_is_missing( null, '/de/network/courses/no-such-course/content/week-one/' ), 'a course address under a language prefix answers 404 when no course resolves' );
course_page_check( ! iarf_lms_course_address_is_missing( $course, '/network/courses/religious-freedom-in-practice/' ), 'a public course answers' );
course_page_check( ! iarf_lms_course_address_is_missing( $course, '/network/courses/religious-freedom-in-practice/content/week-one/' ), 'a session that exists answers' );
course_page_check( ! iarf_lms_course_address_is_missing( $course, '/de/network/courses/religious-freedom-in-practice/content/week-two-tuesday/' ), 'a time slot address answers' );
course_page_check( iarf_lms_course_address_is_missing( $course, '/network/courses/religious-freedom-in-practice/content/no-such-session/' ), 'an unknown session answers 404' );
course_page_check( ! iarf_lms_course_address_is_missing( $course, '/network/courses/religious-freedom-in-practice/join/' ), 'other pages of a public course are not judged here' );
course_page_check( ! iarf_lms_course_address_is_missing( null, '/network/courses/' ), 'the catalogue is not a course address' );
course_page_check( ! iarf_lms_course_address_is_missing( null, '/network/courses/create/' ), 'the page for a new course asks for a sign-in, not for another address' );
course_page_check( ! iarf_lms_course_address_is_missing( $course, '/network/courses/religious-freedom-in-practice/content/materials/' ), 'the materials page of a public course was answered as missing' );
course_page_check( ! iarf_lms_course_address_is_missing( null, '/network/calendar/' ), 'a page outside the courses is not a course address' );

$not_found = iarf_lms_course_not_found_html( 'https://iarf.test/network/courses/', 'https://iarf.test/login/' );
course_page_check( str_contains( $not_found, 'Course not found' ), 'the 404 page says the course was not found' );
course_page_check( str_contains( $not_found, "href='https://iarf.test/network/courses/'" ) && str_contains( $not_found, "href='https://iarf.test/login/'" ), 'the 404 page links to the catalogue and to sign-in' );

echo "Course public page tests passed.\n";
