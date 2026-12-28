<?php

declare(strict_types=1);

// The calendar's default categories. A fresh calendar gets Deadline and the names a meeting, talk, workshop or social
// event is filed under. A calendar that has been set up keeps the categories it has, and gets Deadline only where it
// is missing, as before. The real database class runs over an in-memory categories table.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['calendar_options'] = [];

function get_option( $key, $default = false ) { return $GLOBALS['calendar_options'][ $key ] ?? $default; }
function update_option( $key, $value ): bool { $GLOBALS['calendar_options'][ $key ] = $value; return true; }
function sanitize_text_field( $value ): string { return trim( (string) $value ); }
function add_action( ...$args ): bool { return true; }
function add_filter( ...$args ): bool { return true; }
function apply_filters( $tag, $value, ...$args ) { return $value; }

final class Calendar_Category_Table_Stand_In {
    public string $prefix = 'wp_';
    /** @var array<int,array{id:int,category_name:string,category_order:int}> */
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

    public function insert( string $table, array $data ): int {
        if ( str_contains( $table, 'organiser_types' ) ) {
            return 1;
        }
        $this->rows[] = [ 'id' => ++$this->last_id ] + $data;
        return 1;
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

function calendar_categories_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Calendar default categories test failed: {$message}\n" );
        exit( 1 );
    }
}

/** The category names in their display order. */
function calendar_category_names( Calendar_Category_Table_Stand_In $table ): array {
    $rows = $table->rows;
    usort( $rows, static fn( array $a, array $b ): int => $a['category_order'] <=> $b['category_order'] );
    return array_column( $rows, 'category_name' );
}

/** Starts a case with the given stored calendar version and categories, in that order. */
function calendar_case( ?string $version, array $names ): Calendar_Category_Table_Stand_In {
    $GLOBALS['calendar_options'] = null === $version ? [] : [ 'iarf_cal_version' => $version ];
    $table = new Calendar_Category_Table_Stand_In();
    foreach ( $names as $name ) {
        $table->insert( 'wp_iarf_cal_categories', [ 'category_name' => $name, 'category_order' => count( $table->rows ) ] );
    }
    $GLOBALS['wpdb'] = $table;
    return $table;
}

$fresh = calendar_case( null, [] );
IARF_Cal_Database::insert_default_data();
calendar_categories_assert(
    calendar_category_names( $fresh ) === [ 'Deadline', 'Meeting', 'Talk', 'Workshop', 'Social' ],
    'a fresh calendar is filed under Deadline and the four neutral names, in that order'
);
IARF_Cal_Database::insert_default_data();
calendar_categories_assert(
    calendar_category_names( $fresh ) === [ 'Deadline', 'Meeting', 'Talk', 'Workshop', 'Social' ],
    'running the defaults again adds nothing'
);

$emptied = calendar_case( '1.3.15', [] );
IARF_Cal_Database::insert_default_data();
calendar_categories_assert(
    calendar_category_names( $emptied ) === [ 'Deadline' ],
    'a set-up calendar whose categories were all removed gets Deadline only, as before'
);

$own = calendar_case( null, [ 'Retreat' ] );
IARF_Cal_Database::insert_default_data();
calendar_categories_assert(
    calendar_category_names( $own ) === [ 'Retreat', 'Deadline' ],
    'a fresh calendar with a category of its own gets Deadline and no other default names'
);

$established = calendar_case( '1.3.15', [ 'Retreat', 'Deadline' ] );
IARF_Cal_Database::insert_default_data();
calendar_categories_assert(
    calendar_category_names( $established ) === [ 'Retreat', 'Deadline' ],
    'a set-up calendar keeps its categories unchanged'
);

echo "Calendar default categories test passed.\n";
