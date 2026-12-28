<?php
/**
 * A category's kind is read only once the calendar records the release that adds its column. The upgrade creates the
 * column before it records that release, so a query that runs before the upgrade (or while its retry waits) reads no
 * kind and does not fail.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['calendar_options'] = array();

function get_option( $key, $default = false ) {
	return $GLOBALS['calendar_options'][ $key ] ?? $default;
}

function update_option( $key, $value, $autoload = null ): bool {
	$GLOBALS['calendar_options'][ $key ] = $value;
	return true;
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

function apply_filters( $tag, $value, ...$args ) {
	return $value;
}

$plugin_dir = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar';
require_once $plugin_dir . '/includes/class-iarf-cal-database.php';

$assertions = 0;
function kind_gate_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// 1. The expression follows the recorded version.
kind_gate_assert( "''" === IARF_Cal_Database::category_kind_sql(), 'with no version recorded no query selects the kind column' );
$GLOBALS['calendar_options']['iarf_cal_version'] = '1.3.33';
kind_gate_assert( "''" === IARF_Cal_Database::category_kind_sql(), 'a site recorded at 1.3.33 has no kind column yet, so nothing selects it' );
$GLOBALS['calendar_options']['iarf_cal_version'] = '1.3.34';
kind_gate_assert( "COALESCE(c.kind, '')" === IARF_Cal_Database::category_kind_sql(), 'a site recorded at the release that adds the column reads it' );

// 2. The release is 1.3.34, and within the upgrade the column is created before the kind step and before the release is recorded.
$calendar = (string) file_get_contents( $plugin_dir . '/iarf-cal.php' );
preg_match( "/define\\('IARF_CAL_VERSION', '([^']+)'\\);/", $calendar, $version_match );
kind_gate_assert( isset( $version_match[1] ) && version_compare( $version_match[1], '1.3.34', '>=' ), 'the calendar version constant is the release that adds the kind column, or a later one' );
$run    = strpos( $calendar, 'function iarf_cal_run_upgrade(' );
$create = strpos( $calendar, 'IARF_Cal_Database::create_tables();', (int) $run );
$kinds  = strpos( $calendar, 'IARF_Cal_Database::migrate_category_kinds(', (int) $run );
$record = strpos( $calendar, "update_option('iarf_cal_version', IARF_CAL_VERSION);", (int) $run );
kind_gate_assert( false !== $run && false !== $create && false !== $kinds && false !== $record, 'the upgrade contains the column, kind and version steps' );
kind_gate_assert( $create < $kinds && $kinds < $record, 'the column is created before the kind step and before the release is recorded' );

// 3. The upgrade records the release only when the kind column is present, so the gate never reads a missing column.
$presence = strpos( $calendar, 'function iarf_cal_schema_is_present(' );
$kind_check = strpos( $calendar, "iarf_cal_column_exists(\$wpdb->prefix . 'iarf_cal_categories', 'kind')", (int) $presence );
kind_gate_assert( false !== $presence && false !== $kind_check, 'the schema check requires the category kind column' );

// 4. Only the gate reads the kind column, and both event queries go through it.
$database = (string) file_get_contents( $plugin_dir . '/includes/class-iarf-cal-database.php' );
kind_gate_assert( 1 === substr_count( $database, 'COALESCE(c.kind' ), 'only the gate expression reads the kind column' );
kind_gate_assert( 2 === substr_count( $database, '{$kind_sql} as category_kind' ), 'both event queries read the kind through the gate' );
kind_gate_assert( false !== strpos( $database, "kind varchar(20) NOT NULL DEFAULT ''" ), 'the categories table defines the kind column' );

echo "Calendar category kind gate test passed ({$assertions} assertions).\n";
