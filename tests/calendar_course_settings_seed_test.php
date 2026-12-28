<?php
/**
 * The course publication seed can be filled after the upgrade. A pending seed is kept while a setting was never stored,
 * is tried at most hourly, costs no query on an ordinary request, and never overwrites a stored setting. A new calendar
 * takes no seed. The WP-CLI command counts by default and stores only with --apply.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['opts']     = array();
$GLOBALS['autoload'] = array();
$GLOBALS['seed']    = array();
$GLOBALS['queries'] = 0;
$GLOBALS['cli']     = array( 'log' => array(), 'success' => array(), 'warning' => array() );

function get_option( $key, $default = false ) {
	return $GLOBALS['opts'][ $key ] ?? $default;
}

function update_option( $key, $value, $autoload = null ): bool {
	$GLOBALS['opts'][ $key ]     = $value;
	$GLOBALS['autoload'][ $key ] = $autoload;
	return true;
}

function apply_filters( $tag, $value, ...$args ) {
	return 'iarf_cal_course_publication_seed' === $tag ? $GLOBALS['seed'] : $value;
}

function add_action( ...$args ): bool {
	return true;
}

function add_filter( ...$args ): bool {
	return true;
}

function sanitize_text_field( $value ): string {
	return trim( (string) $value );
}

function wp_json_encode( $value ) {
	return json_encode( $value );
}

final class WP_CLI {
	public static function log( $message ) {
		$GLOBALS['cli']['log'][] = $message;
	}

	public static function success( $message ) {
		$GLOBALS['cli']['success'][] = $message;
	}

	public static function warning( $message ) {
		$GLOBALS['cli']['warning'][] = $message;
	}

	public static function error( $message ) {
		throw new RuntimeException( 'cli error: ' . $message );
	}
}

final class Seed_Db_Stand_In {
	public string $prefix = 'wp_';

	public function get_col( $sql ) {
		++$GLOBALS['queries'];
		if ( str_contains( $sql, 'iarf_cal_categories' ) ) {
			return array( 2, 3 );
		}
		if ( str_contains( $sql, 'iarf_cal_organiser_types' ) ) {
			return array( 'other', 'iarf_fri' );
		}
		throw new RuntimeException( 'unexpected query: ' . $sql );
	}
}

$GLOBALS['wpdb'] = new Seed_Db_Stand_In();

$plugin_dir = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar';
require_once $plugin_dir . '/includes/class-iarf-cal-database.php';
require_once $plugin_dir . '/includes/class-iarf-cal-course-settings-command.php';

$assertions = 0;
function seed_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$CATEGORIES = IARF_Cal_Database::COURSE_CATEGORIES_OPTION;
$ORGANISERS = IARF_Cal_Database::COURSE_ORGANISER_TYPES_OPTION;
$MARKER     = IARF_Cal_Database::COURSE_SEED_PENDING_OPTION;
$SEED       = array(
	'categories' => array( 'session' => 2, 'webinar' => 3 ),
	'organisers' => array( 'IARF Free Religion Institute' => 'iarf_fri' ),
);
$STORED     = array( 'session' => 2, 'webinar' => 3 );

// 1. The upgrade runs without the adapter: nothing is stored, and the seed stays pending.
$GLOBALS['opts'] = array();
IARF_Cal_Database::migrate_course_publication_settings( '1.3.33' );
seed_assert( false === get_option( $CATEGORIES, false ) && false === get_option( $ORGANISERS, false ), 'without a seed the upgrade stores no course setting' );
seed_assert( $GLOBALS['opts'][ $MARKER ] >= time() - 5 && true === ( $GLOBALS['autoload'][ $MARKER ] ?? null ), 'the pending marker is set and autoloaded' );

// 2. A later request, before the next attempt is due, reads the marker and runs no query, even with the seed supplied.
$GLOBALS['seed'] = $SEED;
$GLOBALS['opts'][ $MARKER ] = time() + 600;
$GLOBALS['queries'] = 0;
IARF_Cal_Database::complete_course_publication_seed();
seed_assert( 0 === $GLOBALS['queries'], 'a request before the next attempt runs no query' );
seed_assert( false === get_option( $CATEGORIES, false ), 'a request before the next attempt stores nothing' );

// 3. The attempt is due and the adapter supplies the seed: both settings are stored, and the marker is cleared.
$GLOBALS['opts'][ $MARKER ] = time() - 1;
IARF_Cal_Database::complete_course_publication_seed();
seed_assert( $STORED === get_option( $CATEGORIES ), 'the due attempt stores the course and webinar categories' );
seed_assert( array( 'IARF Free Religion Institute' => 'iarf_fri' ) === get_option( $ORGANISERS ), 'the due attempt stores the institute as its organiser type' );
seed_assert( 0 === (int) $GLOBALS['opts'][ $MARKER ], 'once both settings are stored nothing is pending' );

// 4. An ordinary request afterwards costs no query.
$GLOBALS['queries'] = 0;
IARF_Cal_Database::complete_course_publication_seed();
seed_assert( 0 === $GLOBALS['queries'], 'an ordinary request after the seed runs no query' );

// 5. A stored setting is never overwritten by a later attempt.
$GLOBALS['opts'] = array( 'iarf_cal_version' => '1.3.34', $CATEGORIES => array( 'session' => 0, 'webinar' => 0 ), $MARKER => time() - 1 );
IARF_Cal_Database::complete_course_publication_seed();
seed_assert( array( 'session' => 0, 'webinar' => 0 ) === get_option( $CATEGORIES ), 'a stored category setting is left as it is' );
seed_assert( array( 'IARF Free Religion Institute' => 'iarf_fri' ) === get_option( $ORGANISERS ), 'the missing organiser setting is still filled' );

// 6. A pending seed with no supplier stays pending, and asks no question of the database.
$GLOBALS['opts'] = array( 'iarf_cal_version' => '1.3.33' );
$GLOBALS['seed'] = array();
IARF_Cal_Database::migrate_course_publication_settings( '1.3.33' );
$GLOBALS['opts'][ $MARKER ] = time() - 1;
$GLOBALS['queries'] = 0;
IARF_Cal_Database::complete_course_publication_seed();
seed_assert( 0 === $GLOBALS['queries'], 'a pending seed with no supplier runs no query' );
seed_assert( $GLOBALS['opts'][ $MARKER ] > time(), 'a seed still missing is tried again later' );

// 7. A new calendar takes no seed, even when one is supplied.
$GLOBALS['opts'] = array();
$GLOBALS['seed'] = $SEED;
IARF_Cal_Database::migrate_course_publication_settings( '0.0.0' );
seed_assert( false === get_option( $CATEGORIES, false ) && 0 === (int) get_option( $MARKER, 0 ), 'a new calendar takes no seed and nothing is pending' );

// 8. The WP-CLI command counts without --apply and stores with it.
$GLOBALS['opts'] = array( 'iarf_cal_version' => '1.3.33', $MARKER => time() + 600 );
$GLOBALS['seed'] = $SEED;
$command = new IARF_Cal_Course_Settings_Command();
$command->seed( array(), array() );
seed_assert( false === get_option( $CATEGORIES, false ), 'the command without --apply stores nothing' );
seed_assert( in_array( 'Nothing stored. Run with --apply to store.', $GLOBALS['cli']['log'], true ), 'the command without --apply says what it would store' );
$command->seed( array(), array( 'apply' => true ) );
seed_assert( $STORED === get_option( $CATEGORIES ), 'the command with --apply stores the categories' );
seed_assert( 1 === count( $GLOBALS['cli']['success'] ), 'the command with --apply reports success' );
$GLOBALS['opts']['iarf_cal_version'] = '0.0.0';
$refused = false;
try {
	$command->seed( array(), array( 'apply' => true ) );
} catch ( RuntimeException $error ) {
	$refused = str_contains( $error->getMessage(), 'new calendar' );
}
seed_assert( $refused, 'the command refuses a new calendar' );

echo "Calendar course settings seed test passed ({$assertions} assertions).\n";
