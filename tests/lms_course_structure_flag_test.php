<?php
/**
 * The course read's `course_structure` feature flag (lessons plan P4).
 *
 * The flag is the pair the text routes already use: the course-structure switch for this
 * course, and the pages tables of the migration. The editor screen reads the flag from the
 * course read, so a course whose texts are switched off (or whose tables are missing) must not
 * offer the editor.
 *
 * This test loads the real gate and schema classes and runs the flag expression taken from
 * `IARF_LMS_API_Controller::course_feature_flags()` itself, in every switch and table state,
 * and pins the TypeScript type the front end reads it through.
 *
 *   php ../tests/lms_course_structure_flag_test.php     (from frontend/)
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['flag_options'] = array();

function get_option( $name, $default = false ) {
	return $GLOBALS['flag_options'][ $name ] ?? $default;
}

function absint( $value ) {
	return abs( (int) $value );
}

/** A wpdb that knows which tables exist, by prefix. */
final class Flag_Database {
	public $prefix;
	/** @var array<int,string> */
	private $tables;

	public function __construct( string $prefix, array $tables ) {
		$this->prefix = $prefix;
		$this->tables = $tables;
	}

	public function prepare( $query, ...$args ) {
		return $query . ' ' . implode( ',', array_map( 'strval', $args ) );
	}

	public function get_var( $query ) {
		foreach ( $this->tables as $table ) {
			if ( false !== strpos( (string) $query, $table ) ) return $table;
		}
		return null;
	}
}

require_once ABSPATH . 'wp-content/plugins/iarf-network/inc/lms/services/class-course-structure-gate.php';
require_once ABSPATH . 'wp-content/plugins/iarf-network/inc/lms/services/class-course-structure-schema.php';

$failures = 0;
function check( bool $condition, string $message ): void {
	global $failures;
	if ( $condition ) return;
	++$failures;
	fwrite( STDERR, "Course structure flag test failed: {$message}\n" );
}

/* ------------------------------------------------------------------ */
/* The expression the controller actually computes                     */
/* ------------------------------------------------------------------ */

$controller = ABSPATH . 'wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';
$source     = (string) file_get_contents( $controller );
check( '' !== $source, 'the controller source is readable' );

$expression = null;
if ( preg_match( "/^\s*'course_structure'\s*=>\s*(.+)$/m", $source, $matches ) ) {
	$expression = rtrim( trim( (string) $matches[1] ), ',' );
}
check( null !== $expression, "course_feature_flags() declares 'course_structure'" );

// The two guards, named, so a rewrite that drops one is not silently accepted.
check( null !== $expression && str_contains( $expression, 'IARF_LMS_Course_Structure_Gate::enabled' ), 'the flag asks the course-structure switch' );
check( null !== $expression && str_contains( $expression, 'IARF_LMS_Course_Structure_Schema::pages_ready' ), 'the flag asks whether the pages tables exist' );
check( null !== $expression && str_contains( $expression, 'class_exists' ), 'the flag survives the classes being absent' );

/** The controller's own expression, as a callable. */
$flag = static function ( int $course_id ) use ( $expression ): bool {
	// phpcs:ignore Squiz.PHP.Eval.Discouraged -- The controller's own expression, under test.
	return (bool) eval( 'return ' . $expression . ';' );
};

/* ------------------------------------------------------------------ */
/* Every switch and table state                                        */
/* ------------------------------------------------------------------ */

$ready   = new Flag_Database( 'wp_', array( 'wp_iarf_lms_pages', 'wp_iarf_lms_page_versions' ) );
$missing = new Flag_Database( 'wp_old_', array( 'wp_old_iarf_lms_pages' ) );
$GLOBALS['wpdb'] = $ready;

$GLOBALS['flag_options'] = array(
	IARF_LMS_Course_Structure_Gate::ENABLED_OPTION => '0',
	IARF_LMS_Course_Structure_Gate::CANARY_OPTION => array( 12 ),
);
check( false === $flag( 0 ), 'off by default, globally' );
check( false === $flag( 11 ), 'off for a course outside the canary list' );
check( true === $flag( 12 ), 'on for a canary course' );

$GLOBALS['flag_options'][ IARF_LMS_Course_Structure_Gate::ENABLED_OPTION ] = '1';
check( true === $flag( 11 ), 'on for every course once the switch is on' );

$GLOBALS['wpdb'] = $missing;
check( false === $flag( 12 ), 'off while the pages tables are missing, canary or not' );
$GLOBALS['wpdb'] = $ready;
check( true === $flag( 12 ), 'on again once the tables are there' );

/* ------------------------------------------------------------------ */
/* The type the front end reads it through                             */
/* ------------------------------------------------------------------ */

$types = (string) file_get_contents( ABSPATH . 'frontend/src/types/index.ts' );
check(
	(bool) preg_match( '/feature_flags\?: \{.*?course_structure\?: boolean;/s', $types ),
	'the course feature_flags type carries course_structure'
);

if ( $failures > 0 ) {
	fwrite( STDERR, "Course structure flag test: {$failures} failure(s).\n" );
	exit( 1 );
}

fwrite( STDOUT, "Course structure flag test passed.\n" );
