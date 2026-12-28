<?php
/**
 * The upgrade fills the course publication settings once, from the seed a site supplies. It uses a seed entry only where
 * the category or organiser type it names exists, never changes a setting that is stored, and leaves a new calendar
 * alone. The real calendar database class runs over small stand-ins for WordPress and its tables.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['calendar_options'] = [];
$GLOBALS['course_seed'] = [];

function get_option( $key, $default = false ) {
	return $GLOBALS['calendar_options'][ $key ] ?? $default;
}

function update_option( $key, $value ): bool {
	$GLOBALS['calendar_options'][ $key ] = $value;
	return true;
}

function apply_filters( $tag, $value, ...$args ) {
	return 'iarf_cal_course_publication_seed' === $tag ? $GLOBALS['course_seed'] : $value;
}

function sanitize_text_field( $value ): string {
	return trim( (string) $value );
}

function add_action( ...$args ): bool {
	return true;
}

function add_filter( ...$args ): bool {
	return true;
}

/** The calendar tables the course settings read: category ids and organiser type slugs. */
final class Course_Settings_Calendar_Stand_In {
	public string $prefix = 'wp_';

	/** @var int[] */
	public array $category_ids = [];

	/** @var string[] */
	public array $type_slugs = [];

	public function get_col( string $query ): array {
		if ( str_contains( $query, 'iarf_cal_categories' ) ) {
			return $this->category_ids;
		}
		if ( str_contains( $query, 'iarf_cal_organiser_types' ) ) {
			return $this->type_slugs;
		}
		throw new RuntimeException( 'Unexpected query: ' . $query );
	}

	public function get_var( $query ) {
		return null;
	}

	public function get_results( $query ) {
		return [];
	}

	public function prepare( string $sql, ...$args ): string {
		return $sql;
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

$assertions = 0;
function course_upgrade_assert( bool $condition, string $name ): void {
	global $assertions;
	$assertions++;
	if ( ! $condition ) {
		throw new RuntimeException( $name );
	}
}

/** Starts a case: the calendar's categories and organiser types, and the seed the site supplies. */
function course_upgrade_case( array $category_ids, array $type_slugs, array $seed ): Course_Settings_Calendar_Stand_In {
	$GLOBALS['calendar_options'] = [];
	$GLOBALS['course_seed'] = $seed;
	$table = new Course_Settings_Calendar_Stand_In();
	$table->category_ids = $category_ids;
	$table->type_slugs = $type_slugs;
	$GLOBALS['wpdb'] = $table;
	return $table;
}

$categories_option = IARF_LMS_Course_Publication_Integration_Service::CALENDAR_CATEGORIES_OPTION;
$organisers_option = IARF_LMS_Course_Publication_Integration_Service::CALENDAR_ORGANISERS_OPTION;
$seed = [
	'categories' => [ 'session' => 2, 'webinar' => 3 ],
	'organisers' => [ 'Example Institute' => 'example_institute' ],
];

// The seed is written where its numbers and types exist.
course_upgrade_case( [ 1, 2, 3 ], [ 'other', 'example_institute' ], $seed );
IARF_Cal_Database::migrate_course_publication_settings( '1.3.33' );
course_upgrade_assert( [ 'session' => 2, 'webinar' => 3 ] === ( $GLOBALS['calendar_options'][ $categories_option ] ?? null ), 'the upgrade fills the session and webinar categories from the seed' );
course_upgrade_assert( [ 'Example Institute' => 'example_institute' ] === ( $GLOBALS['calendar_options'][ $organisers_option ] ?? null ), 'the upgrade maps the seeded organiser to its type' );

// A seeded category that no longer exists is not used, and neither is a seeded type that is missing.
course_upgrade_case( [ 1, 2 ], [ 'other' ], $seed );
IARF_Cal_Database::migrate_course_publication_settings( '1.3.33' );
course_upgrade_assert( [ 'session' => 2, 'webinar' => 0 ] === ( $GLOBALS['calendar_options'][ $categories_option ] ?? null ), 'a missing webinar category is recorded as none' );
course_upgrade_assert( ! array_key_exists( $organisers_option, $GLOBALS['calendar_options'] ), 'a mapping to a type the calendar lacks is not written' );

// A calendar with none of the seeded numbers gets no settings.
course_upgrade_case( [ 1 ], [ 'other' ], $seed );
IARF_Cal_Database::migrate_course_publication_settings( '1.3.33' );
course_upgrade_assert( ! array_key_exists( IARF_Cal_Database::COURSE_CATEGORIES_OPTION, $GLOBALS['calendar_options'] ) && ! array_key_exists( IARF_Cal_Database::COURSE_ORGANISER_TYPES_OPTION, $GLOBALS['calendar_options'] ), 'a calendar with none of the seeded numbers gets no settings' );

// A setting already stored is kept.
course_upgrade_case( [ 2, 3 ], [ 'example_institute' ], $seed );
$GLOBALS['calendar_options'][ $categories_option ] = [ 'session' => 5, 'webinar' => 6 ];
IARF_Cal_Database::migrate_course_publication_settings( '1.3.33' );
course_upgrade_assert( [ 'session' => 5, 'webinar' => 6 ] === $GLOBALS['calendar_options'][ $categories_option ], 'a stored category setting is never overwritten' );

// A new calendar, and a site that supplies no seed, are left alone.
course_upgrade_case( [ 2, 3 ], [ 'example_institute' ], $seed );
IARF_Cal_Database::migrate_course_publication_settings( '0.0.0' );
course_upgrade_assert( ! array_key_exists( IARF_Cal_Database::COURSE_CATEGORIES_OPTION, $GLOBALS['calendar_options'] ) && ! array_key_exists( IARF_Cal_Database::COURSE_ORGANISER_TYPES_OPTION, $GLOBALS['calendar_options'] ), 'a new calendar gets no course settings from the upgrade' );
course_upgrade_case( [ 2, 3 ], [ 'example_institute' ], [] );
IARF_Cal_Database::migrate_course_publication_settings( '1.3.33' );
course_upgrade_assert( ! array_key_exists( IARF_Cal_Database::COURSE_CATEGORIES_OPTION, $GLOBALS['calendar_options'] ) && ! array_key_exists( IARF_Cal_Database::COURSE_ORGANISER_TYPES_OPTION, $GLOBALS['calendar_options'] ), 'a site that supplies no seed gets no course settings' );

// The upgrade writes the options the publication service reads.
course_upgrade_assert( 'iarf_cal_course_categories' === $categories_option && 'iarf_cal_course_organiser_types' === $organisers_option, 'the upgrade and the publication service agree on the option names' );
course_upgrade_assert( IARF_Cal_Database::COURSE_CATEGORIES_OPTION === $categories_option && IARF_Cal_Database::COURSE_ORGANISER_TYPES_OPTION === $organisers_option, 'the calendar and the publication service name the same settings' );

echo "Calendar course settings upgrade test passed ({$assertions} assertions).\n";
