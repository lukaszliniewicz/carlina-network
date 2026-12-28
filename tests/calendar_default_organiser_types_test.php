<?php

declare(strict_types=1);

// The calendar's generic organiser types. A fresh calendar gets member group, chapter, region and other, in that
// order. A calendar that has been set up keeps the types it has and gets no new ones. The real database class runs
// over an in-memory stand-in for the calendar tables.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['calendar_options'] = [];

function get_option( $key, $default = false ) { return $GLOBALS['calendar_options'][ $key ] ?? $default; }
function update_option( $key, $value ): bool { $GLOBALS['calendar_options'][ $key ] = $value; return true; }
function sanitize_text_field( $value ): string { return trim( (string) $value ); }
function add_action( ...$args ): bool { return true; }
function add_filter( ...$args ): bool { return true; }
function apply_filters( $tag, $value, ...$args ) { return $value; }

final class Calendar_Seed_Table_Stand_In {
	public string $prefix = 'wp_';
	/** @var array<string,array<int,array<string,mixed>>> */
	public array $tables = [ 'wp_iarf_cal_categories' => [], 'wp_iarf_cal_organiser_types' => [] ];
	private int $last_id = 0;

	public function prepare( string $sql, ...$args ): array {
		return [ 'sql' => $sql, 'args' => $args ];
	}

	public function get_var( $query ) {
		if ( is_array( $query ) ) {
			if ( str_contains( $query['sql'], 'LOWER(category_name)' ) ) {
				$name = strtolower( (string) $query['args'][0] );
				foreach ( $this->tables['wp_iarf_cal_categories'] as $row ) {
					if ( strtolower( $row['category_name'] ) === $name ) {
						return $row['id'];
					}
				}
				return null;
			}
			if ( str_contains( $query['sql'], 'slug = %s' ) ) {
				foreach ( $this->tables['wp_iarf_cal_organiser_types'] as $row ) {
					if ( $row['slug'] === $query['args'][0] ) {
						return $row['id'];
					}
				}
				return null;
			}
			throw new RuntimeException( 'Unexpected prepared query: ' . $query['sql'] );
		}
		if ( str_contains( $query, 'COUNT(*)' ) ) {
			return count( $this->tables['wp_iarf_cal_categories'] );
		}
		if ( str_contains( $query, 'MAX(category_order)' ) ) {
			return $this->tables['wp_iarf_cal_categories'] ? max( array_column( $this->tables['wp_iarf_cal_categories'], 'category_order' ) ) : null;
		}
		throw new RuntimeException( 'Unexpected query: ' . $query );
	}

	public function get_results( string $query ): array {
		return array_values( $this->tables['wp_iarf_cal_organiser_types'] );
	}

	public function insert( string $table, array $data ): int {
		$this->tables[ $table ][] = [ 'id' => ++$this->last_id ] + $data;
		return 1;
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

function calendar_types_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Calendar default organiser types test failed: {$message}\n" );
		exit( 1 );
	}
}

/** The organiser types as the calendar lists them: slug and name, in their display order. */
function calendar_organiser_types( Calendar_Seed_Table_Stand_In $table ): array {
	$rows = $table->tables['wp_iarf_cal_organiser_types'];
	usort( $rows, static fn( array $a, array $b ): int => $a['type_order'] <=> $b['type_order'] );
	return array_map( static fn( array $row ): array => [ $row['slug'], $row['name'] ], $rows );
}

/** Starts a case with the given stored calendar version and organiser types, in that order. */
function calendar_seed_case( ?string $version, array $types ): Calendar_Seed_Table_Stand_In {
	$GLOBALS['calendar_options'] = null === $version ? [] : [ 'iarf_cal_version' => $version ];
	$table = new Calendar_Seed_Table_Stand_In();
	foreach ( $types as $order => [ $slug, $name ] ) {
		$table->insert( 'wp_iarf_cal_organiser_types', [ 'slug' => $slug, 'name' => $name, 'type_order' => $order ] );
	}
	$GLOBALS['wpdb'] = $table;
	return $table;
}

$generic = [
	[ 'member_group', 'Member Group' ],
	[ 'chapter', 'Chapter' ],
	[ 'region', 'Region' ],
	[ 'other', 'Other' ],
];

$fresh = calendar_seed_case( null, [] );
IARF_Cal_Database::insert_default_data();
calendar_types_assert( calendar_organiser_types( $fresh ) === $generic, 'a fresh calendar gets the four generic organiser types in order' );
IARF_Cal_Database::insert_default_data();
calendar_types_assert( calendar_organiser_types( $fresh ) === $generic, 'running the defaults again adds no organiser type' );

$set_up = calendar_seed_case( '1.3.15', [] );
IARF_Cal_Database::insert_default_data();
calendar_types_assert( calendar_organiser_types( $set_up ) === [], 'a set-up calendar with no organiser types gets none' );

$own = calendar_seed_case( null, [ [ 'chapter', 'Local Chapter' ] ] );
IARF_Cal_Database::insert_default_data();
calendar_types_assert(
	calendar_organiser_types( $own ) === [ [ 'chapter', 'Local Chapter' ], [ 'member_group', 'Member Group' ], [ 'region', 'Region' ], [ 'other', 'Other' ] ],
	'a fresh calendar keeps a chapter type it already has, under its own name, and adds only the missing ones'
);

echo "Calendar default organiser types test passed.\n";
