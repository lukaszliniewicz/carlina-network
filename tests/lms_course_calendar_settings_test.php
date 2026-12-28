<?php
/**
 * The calendar category of a course session or webinar, and the organiser type of a course, come from the course
 * publication settings. A site that has set none publishes with no category and with the other organiser type. The real
 * publication service reads the settings through WordPress options, which here are a small stand-in.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['course_options'] = [];

function get_option( $key, $default = false ) {
	return $GLOBALS['course_options'][ $key ] ?? $default;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php';

$assertions = 0;
function course_settings_assert( bool $condition, string $name ): void {
	global $assertions;
	$assertions++;
	if ( ! $condition ) {
		throw new RuntimeException( $name );
	}
}

$service = IARF_LMS_Course_Publication_Integration_Service::class;

// No settings: nothing is invented.
course_settings_assert( 0 === $service::calendar_category_id( 'course' ), 'a course session has no category until the site sets one' );
course_settings_assert( 0 === $service::calendar_category_id( 'webinar' ), 'a webinar has no category until the site sets one' );
course_settings_assert( 'other' === $service::calendar_organiser_type( [ 'Example Body' ] ), 'a course with no mapping gets the other organiser type' );

// Categories: a course session and a webinar each take their own category.
$GLOBALS['course_options'][ IARF_LMS_Course_Publication_Integration_Service::CALENDAR_CATEGORIES_OPTION ] = [ 'session' => 7, 'webinar' => 9 ];
course_settings_assert( 7 === $service::calendar_category_id( 'course' ), 'a course session takes the session category' );
course_settings_assert( 9 === $service::calendar_category_id( 'webinar' ), 'a webinar takes the webinar category' );
course_settings_assert( 7 === $service::calendar_category_id( 'anything else' ), 'any type that is not a webinar takes the session category' );

// Organisers: the first organiser the site maps gives the type; a course that matches none is other.
$GLOBALS['course_options'][ IARF_LMS_Course_Publication_Integration_Service::CALENDAR_ORGANISERS_OPTION ] = [ 'Example Institute' => 'example_institute' ];
course_settings_assert( 'example_institute' === $service::calendar_organiser_type( [ 'Example Body', 'Example Institute' ] ), 'a mapped organiser gives its type' );
course_settings_assert( 'other' === $service::calendar_organiser_type( [ 'Example Body' ] ), 'an organiser that is not mapped gives the other type' );
course_settings_assert( 'other' === $service::calendar_organiser_type( [] ), 'a course with no organiser is other' );
course_settings_assert( 'other' === $service::calendar_organiser_type( [ 'example institute' ] ), 'organiser names match exactly' );

// A stored value that is not a list of settings is treated as unset.
$GLOBALS['course_options'][ IARF_LMS_Course_Publication_Integration_Service::CALENDAR_CATEGORIES_OPTION ] = 'not a list';
$GLOBALS['course_options'][ IARF_LMS_Course_Publication_Integration_Service::CALENDAR_ORGANISERS_OPTION ] = 'not a list';
course_settings_assert( 0 === $service::calendar_category_id( 'course' ), 'a malformed category setting gives no category' );
course_settings_assert( 'other' === $service::calendar_organiser_type( [ 'Example Institute' ] ), 'a malformed organiser setting gives other' );

echo "LMS course calendar settings test passed ({$assertions} assertions).\n";
