<?php
/**
 * The course categories the calendar's settings page saves: a chosen category is kept only when the calendar has it, and
 * a course kind with no category reads back as 0. The calendar and the publication service name the same options.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['calendar_options'] = [];

function get_option( $key, $default = false ) {
	return $GLOBALS['calendar_options'][ $key ] ?? $default;
}

function update_option( $key, $value ): bool {
	$GLOBALS['calendar_options'][ $key ] = $value;
	return true;
}

function apply_filters( $tag, $value, ...$args ) {
	return $value;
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

/** The calendar's categories, as the categories table holds them. */
final class Course_Category_Table {
	public string $prefix = 'wp_';

	/** @var object[] */
	public array $rows = [];

	public function get_results( $query, $output = null ) {
		if ( false === strpos( $query, 'wp_iarf_cal_categories' ) ) {
			throw new RuntimeException( 'Unexpected query: ' . $query );
		}
		return $this->rows;
	}

	public function get_col( $query ): array {
		return [];
	}

	public function get_var( $query ) {
		return null;
	}

	public function prepare( string $sql, ...$args ): string {
		return $sql;
	}
}

$table       = new Course_Category_Table();
$table->rows = [
	(object) [ 'id' => 5, 'category_name' => 'Dated tasks', 'category_order' => 0, 'kind' => 'deadline' ],
	(object) [ 'id' => 7, 'category_name' => 'Lectures', 'category_order' => 1, 'kind' => 'course' ],
	(object) [ 'id' => 9, 'category_name' => 'Webinars', 'category_order' => 2, 'kind' => '' ],
];
$GLOBALS['wpdb'] = $table;

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

$assertions = 0;
function course_category_assert( bool $condition, string $name ): void {
	global $assertions;
	$assertions++;
	if ( ! $condition ) {
		throw new RuntimeException( $name );
	}
}

// A chosen category that the calendar has is kept, for each kind of course.
course_category_assert( [ 'session' => 7, 'webinar' => 9 ] === IARF_Cal_Database::course_category_settings( 7, 9 ), 'the chosen session and webinar categories are kept' );

// A category the calendar does not have, a negative id and a non-number are stored as none.
course_category_assert( [ 'session' => 0, 'webinar' => 0 ] === IARF_Cal_Database::course_category_settings( 99, -3 ), 'a category the calendar lacks is stored as none' );
course_category_assert( [ 'session' => 0, 'webinar' => 9 ] === IARF_Cal_Database::course_category_settings( 'abc', 9 ), 'a non-numeric choice is stored as none' );

// What is saved reads back, and a setting that was never saved reads as none.
course_category_assert( [ 'session' => 0, 'webinar' => 0 ] === IARF_Cal_Database::course_categories(), 'a calendar with no saved settings has no course category' );
update_option( IARF_Cal_Database::COURSE_CATEGORIES_OPTION, IARF_Cal_Database::course_category_settings( 7, 99 ) );
course_category_assert( [ 'session' => 7, 'webinar' => 0 ] === IARF_Cal_Database::course_categories(), 'a saved setting reads back, with a missing category as none' );

// A stored value that is not a list of settings is read as none.
update_option( IARF_Cal_Database::COURSE_CATEGORIES_OPTION, 'not a list' );
course_category_assert( [ 'session' => 0, 'webinar' => 0 ] === IARF_Cal_Database::course_categories(), 'a malformed stored value reads as no category' );

// The calendar names the settings the publication service reads.
course_category_assert( 'iarf_cal_course_categories' === IARF_Cal_Database::COURSE_CATEGORIES_OPTION, 'the category setting has its calendar name' );
course_category_assert( 'iarf_cal_course_organiser_types' === IARF_Cal_Database::COURSE_ORGANISER_TYPES_OPTION, 'the organiser setting has its calendar name' );

echo "Calendar course category settings test passed ({$assertions} assertions).\n";
