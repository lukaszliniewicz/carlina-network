<?php

declare(strict_types=1);

// A category's kind (deadline, course or none) is stored with it. A fresh calendar gives Deadline the deadline kind. The
// upgrade gives each category without a kind the kind its name had before kinds existed, once: a name that is exactly
// "deadline" is a deadline, and a name containing "course" is a course. After that, names decide nothing. The real
// database class runs over an in-memory categories table.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['calendar_options'] = [];

function get_option( $key, $default = false ) { return $GLOBALS['calendar_options'][ $key ] ?? $default; }
function update_option( $key, $value ): bool { $GLOBALS['calendar_options'][ $key ] = $value; return true; }
function sanitize_text_field( $value ): string { return trim( (string) $value ); }
function add_action( ...$args ): bool { return true; }
function add_filter( ...$args ): bool { return true; }
function apply_filters( $tag, $value, ...$args ) { return $value; }

final class Calendar_Kind_Table_Stand_In {
	public string $prefix = 'wp_';
	/** @var array<int,array{id:int,category_name:string,category_order:int,kind:string}> */
	public array $rows = [];
	private int $last_id = 0;

	public function prepare( string $sql, ...$args ): array {
		return [ 'sql' => $sql, 'args' => $args ];
	}

	public function get_var( $query ) {
		if ( is_array( $query ) ) {
			// Organiser types are a table of their own and are tested in calendar_default_organiser_types_test.php.
			if ( str_contains( $query['sql'], 'slug = %s' ) ) {
				return null;
			}
			$name = strtolower( (string) $query['args'][0] );
			foreach ( $this->rows as $row ) {
				if ( strtolower( $row['category_name'] ) === $name ) {
					return $row['id'];
				}
			}
			return null;
		}
		if ( str_contains( $query, 'COUNT(*)' ) ) {
			return count( $this->rows );
		}
		if ( str_contains( $query, 'MAX(category_order)' ) ) {
			return $this->rows ? max( array_column( $this->rows, 'category_order' ) ) : null;
		}
		throw new RuntimeException( 'Unexpected query: ' . $query );
	}

	/** The categories that have no kind yet, as the upgrade reads them. */
	public function get_results( string $query ): array {
		if ( ! str_contains( $query, "kind = ''" ) ) {
			throw new RuntimeException( 'Unexpected query: ' . $query );
		}
		$found = [];
		foreach ( $this->rows as $row ) {
			if ( '' === $row['kind'] ) {
				$found[] = (object) [ 'id' => $row['id'], 'category_name' => $row['category_name'] ];
			}
		}
		return $found;
	}

	public function update( string $table, array $data, array $where ): int {
		foreach ( $this->rows as $index => $row ) {
			if ( $row['id'] === $where['id'] ) {
				$this->rows[ $index ] = array_merge( $row, $data );
			}
		}
		return 1;
	}

	public function insert( string $table, array $data ): int {
		if ( str_contains( $table, 'organiser_types' ) ) {
			return 1;
		}
		$this->rows[] = array_merge( [ 'id' => ++$this->last_id, 'kind' => '' ], $data );
		return 1;
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

function calendar_kind_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Calendar category kind test failed: {$message}\n" );
		exit( 1 );
	}
}

/** The kinds by name, in the calendar's display order. */
function calendar_kinds( Calendar_Kind_Table_Stand_In $table ): array {
	$rows = $table->rows;
	usort( $rows, static fn( array $a, array $b ): int => $a['category_order'] <=> $b['category_order'] );
	return array_map( static fn( array $row ): array => [ $row['category_name'], $row['kind'] ], $rows );
}

/** Starts a case with the given stored calendar version and categories, each as [name, kind]. */
function calendar_kind_case( ?string $version, array $categories ): Calendar_Kind_Table_Stand_In {
	$GLOBALS['calendar_options'] = null === $version ? [] : [ 'iarf_cal_version' => $version ];
	$table = new Calendar_Kind_Table_Stand_In();
	foreach ( $categories as $order => [ $name, $kind ] ) {
		$table->insert( 'wp_iarf_cal_categories', [ 'category_name' => $name, 'category_order' => $order, 'kind' => $kind ] );
	}
	$GLOBALS['wpdb'] = $table;
	return $table;
}

// A fresh calendar: Deadline is a deadline, and the neutral names have no kind.
$fresh = calendar_kind_case( null, [] );
IARF_Cal_Database::insert_default_data();
calendar_kind_assert(
	calendar_kinds( $fresh ) === [ [ 'Deadline', 'deadline' ], [ 'Meeting', '' ], [ 'Talk', '' ], [ 'Workshop', '' ], [ 'Social', '' ] ],
	'a fresh calendar gives Deadline the deadline kind and the neutral names none'
);

// The upgrade reads the names the calendar had: exact "deadline" and any name containing "course".
$set_up = calendar_kind_case( '1.3.33', [
	[ 'Deadline', '' ],
	[ ' deadline ', '' ],
	[ 'Course Sessions', '' ],
	[ 'webinar COURSE', '' ],
	[ 'Deadline course', '' ],
	[ 'Meeting', '' ],
	[ 'Retreat', 'course' ],
	[ 'Course', 'deadline' ],
] );
IARF_Cal_Database::migrate_category_kinds( '1.3.33' );
calendar_kind_assert(
	calendar_kinds( $set_up ) === [
		[ 'Deadline', 'deadline' ],
		[ ' deadline ', 'deadline' ],
		[ 'Course Sessions', 'course' ],
		[ 'webinar COURSE', 'course' ],
		[ 'Deadline course', 'course' ],
		[ 'Meeting', '' ],
		[ 'Retreat', 'course' ],
		[ 'Course', 'deadline' ],
	],
	'the upgrade sets the kind once from the names, and leaves a category that already has a kind alone'
);

// Running it again changes nothing that already has a kind; the upgrade version gate keeps it to one run.
$before = calendar_kinds( $set_up );
IARF_Cal_Database::migrate_category_kinds( '1.3.33' );
calendar_kind_assert( calendar_kinds( $set_up ) === $before, 'running the upgrade again changes nothing' );

// A new calendar has no categories of its own to read, so the upgrade leaves it alone.
$untouched = calendar_kind_case( '0.0.0', [ [ 'Course', '' ] ] );
IARF_Cal_Database::migrate_category_kinds( '0.0.0' );
calendar_kind_assert( calendar_kinds( $untouched ) === [ [ 'Course', '' ] ], 'a new calendar is not read by the upgrade' );

echo "Calendar category kind test passed.\n";
