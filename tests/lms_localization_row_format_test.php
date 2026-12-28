<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class IARF_Localization_Row_Format_Test_DB {
    public string $prefix = 'wp_';
    public bool $empty_registry = false;
    public array $registry_queries = [];
    public array $prepared = [];
    public array $localization_queries = [];
    public ?array $localization_rows = null;

    public function prepare( string $query, ...$args ): string {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        if ( preg_match_all( '/%[ds]/', $query ) !== count( $args ) ) throw new RuntimeException( 'Prepared SQL binding count mismatch.' );
        $this->prepared[] = [ $query, $args ];
        foreach ( $args as $arg ) {
            $query = (string) preg_replace_callback(
                '/%[ds]/',
                static function ( array $match ) use ( $arg ): string {
                    return '%d' === $match[0]
                        ? (string) (int) $arg
                        : "'" . str_replace( "'", "''", (string) $arg ) . "'";
                },
                $query,
                1
            );
        }
        return $query;
    }

    public function get_results( string $query, $format ): array {
        if ( false !== strpos( $query, 'iarf_content_languages' ) ) {
            if ( ARRAY_A !== $format ) throw new RuntimeException( 'Registry rows must use ARRAY_A.' );
            $this->registry_queries[] = $query;
            if ( $this->empty_registry ) return [];
            $rows = [ [
                'language_code' => 'pl',
                'english_name' => 'Polish',
                'native_name' => 'Polski',
                'text_direction' => 'ltr',
                'youtube_code' => 'pl',
                'enabled' => '1',
                'is_default' => '0',
                'sort_order' => '7',
            ], [
                'language_code' => 'ar', 'english_name' => 'Arabic', 'native_name' => 'العربية',
                'text_direction' => 'rtl', 'youtube_code' => 'ar',
                'enabled' => '0', 'is_default' => '0', 'sort_order' => '9',
            ] ];
            return false !== strpos( $query, 'WHERE enabled = 1' ) ? [ $rows[0] ] : $rows;
        }

        if ( ARRAY_A !== $format ) throw new RuntimeException( 'Localization rows must use ARRAY_A.' );
        $this->localization_queries[] = $query;
        if ( null !== $this->localization_rows ) return $this->localization_rows;
        return [ [
            'id' => '11',
            'course_id' => '73',
            'entity_type' => 'course',
            'entity_id' => '73',
            'language_code' => 'pl',
            'title' => 'Tytuł',
            'description' => 'Opis',
            'workflow_status' => 'approved',
            'source_hash' => str_repeat( 'a', 64 ),
            'is_stale' => '0',
            'revision' => '3',
            'translator_user_id' => '8',
            'reviewer_user_id' => '9',
        ] ];
    }

    public function get_var( string $query ) {
        $this->registry_queries[] = $query;
        $counts = [
            "SELECT COUNT(*) FROM wp_iarf_content_languages WHERE language_code = 'pl' AND enabled = 1" => '1',
            "SELECT COUNT(*) FROM wp_iarf_content_languages WHERE language_code = 'ar' AND enabled = 1" => '0',
            "SELECT COUNT(*) FROM wp_iarf_content_languages WHERE language_code = 'ar'" => '1',
            "SELECT COUNT(*) FROM wp_iarf_content_languages WHERE language_code = 'nl' AND enabled = 1" => '1',
        ];
        if ( ! array_key_exists( $query, $counts ) ) throw new RuntimeException( 'Unexpected registry existence query.' );
        return $counts[$query];
    }
}

function assert_localization_row_format( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS localization row formatting test failed: {$message}\n" );
        exit( 1 );
    }
}

function sanitize_key( $value ): string {
    return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

$GLOBALS['wpdb'] = new IARF_Localization_Row_Format_Test_DB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

$service = new IARF_LMS_Localization_Service();
$rows = $service->get_localizations( 73, [], true );
$row = $rows[0] ?? [];
assert_localization_row_format( 'approved' === ( $row['status'] ?? '' ), 'workflow_status was not projected to status' );
assert_localization_row_format( 'pl' === ( $row['language'] ?? '' ), 'language_code was not projected to language' );
assert_localization_row_format( 11 === ( $row['id'] ?? null ) && 73 === ( $row['course_id'] ?? null ), 'stable identities were not returned as integers' );
assert_localization_row_format( false === ( $row['is_stale'] ?? null ), 'is_stale was not returned as a boolean' );

// Golden predicate/binding pairs cover every indexed filter combination and
// both visibility modes; no sentinel OR predicates or extra reads are allowed.
$query_cases = [
    [ [], '', [] ],
    [ [ 'entity_type' => ' SyLLaBus! ' ], ' AND entity_type = %s', [ 'syllabus' ] ],
    [ [ 'entity_id' => '42' ], ' AND entity_id = %d', [ 42 ] ],
    [ [ 'language' => ' DU ' ], ' AND language_code = %s', [ 'nl' ] ],
    [ [ 'entity_type' => ' SyLLaBus! ', 'entity_id' => '42' ], ' AND entity_type = %s AND entity_id = %d', [ 'syllabus', 42 ] ],
    [ [ 'entity_type' => ' SyLLaBus! ', 'language' => ' DU ' ], ' AND entity_type = %s AND language_code = %s', [ 'syllabus', 'nl' ] ],
    [ [ 'entity_id' => '42', 'language' => ' DU ' ], ' AND entity_id = %d AND language_code = %s', [ 42, 'nl' ] ],
    [ [ 'entity_type' => ' SyLLaBus! ', 'entity_id' => '42', 'language' => ' DU ' ], ' AND entity_type = %s AND entity_id = %d AND language_code = %s', [ 'syllabus', 42, 'nl' ] ],
];
foreach ( [ false, true ] as $include_working ) {
    foreach ( $query_cases as [ $filters, $predicate, $bindings ] ) {
        $GLOBALS['wpdb']->prepared = [];
        $GLOBALS['wpdb']->localization_queries = [];
        $actual = $service->get_localizations( '73', $filters, $include_working );
        $expected_sql = 'SELECT * FROM wp_iarf_lms_localizations WHERE course_id = %d' . $predicate
            . ( $include_working ? '' : " AND workflow_status = 'published'" )
            . ' ORDER BY language_code ASC, entity_type ASC, entity_id ASC';
        assert_localization_row_format( [ [ $expected_sql, [ 73, ...$bindings ] ] ] === $GLOBALS['wpdb']->prepared, 'localization query shape, binding order or count changed' );
        assert_localization_row_format( 1 === count( $GLOBALS['wpdb']->localization_queries ) && [ $row ] === $actual, 'localization filtering added reads or changed row formatting' );
    }
}

// Presence semantics matter for zero IDs and invalid-but-supplied values.
foreach ( [
    [ [ 'entity_type' => null, 'entity_id' => '', 'language' => null ], '', [] ],
    [ [ 'entity_id' => 0 ], ' AND entity_id = %d', [ 0 ] ],
    [ [ 'entity_id' => false ], ' AND entity_id = %d', [ 0 ] ],
    [ [ 'language' => 'en--GB' ], ' AND language_code = %s', [ '' ] ],
    [ [ 'entity_type' => false ], ' AND entity_type = %s', [ '' ] ],
    [ [ 'language' => '' ], '', [] ],
    [ [ 'ignored' => 'value' ], '', [] ],
] as [ $filters, $predicate, $bindings ] ) {
    $GLOBALS['wpdb']->prepared = [];
    $service->get_localizations( 73, $filters, true );
    assert_localization_row_format( [ [ 'SELECT * FROM wp_iarf_lms_localizations WHERE course_id = %d' . $predicate . ' ORDER BY language_code ASC, entity_type ASC, entity_id ASC', [ 73, ...$bindings ] ] ] === $GLOBALS['wpdb']->prepared, 'filter presence or invalid-value semantics changed' );
}
$GLOBALS['wpdb']->localization_rows = [ array_replace( $row, [ 'title' => 'Later title', 'is_stale' => '1' ] ) ];
$later = $service->get_localizations( 73, [], true );
assert_localization_row_format( 'Later title' === $later[0]['title'] && true === $later[0]['is_stale'], 'later row state was cached or formatted incorrectly' );
$GLOBALS['wpdb']->localization_rows = [];
assert_localization_row_format( [] === $service->get_localizations( 73, [], true ), 'an empty read reused earlier rows' );

$languages = $service->get_languages();
$language = $languages[0] ?? [];
assert_localization_row_format( true === ( $language['enabled'] ?? null ), 'enabled was not returned as a boolean' );
assert_localization_row_format( false === ( $language['is_default'] ?? null ), 'is_default was not returned as a boolean' );
assert_localization_row_format( 7 === ( $language['sort_order'] ?? null ), 'language sort_order was not returned as an integer' );
assert_localization_row_format( 1 === count( $languages ), 'enabled-only registry reads included a disabled language' );
$all_languages = $service->get_languages( false );
assert_localization_row_format( [ 'pl', 'ar' ] === array_column( $all_languages, 'language_code' ), 'all-language reads lost order or disabled rows' );
assert_localization_row_format( false === $all_languages[1]['enabled'] && 9 === $all_languages[1]['sort_order'] && 'rtl' === $all_languages[1]['text_direction'], 'disabled registry fields lost their public types or direction' );
$GLOBALS['wpdb']->empty_registry = true;
assert_localization_row_format( [] === $service->get_languages(), 'a later empty registry read reused earlier rows' );
$GLOBALS['wpdb']->empty_registry = false;
assert_localization_row_format( 1 === count( $service->get_languages() ) && 4 === count( $GLOBALS['wpdb']->registry_queries ), 'registry reads were cached across calls' );

$GLOBALS['wpdb']->registry_queries = [];
$GLOBALS['wpdb']->prepared = [];
assert_localization_row_format( false === $service->language_exists( 'en--GB' ) && [] === $GLOBALS['wpdb']->registry_queries && [] === $GLOBALS['wpdb']->prepared, 'invalid language input reached the database' );
assert_localization_row_format( true === $service->language_exists( ' PL ' ), 'canonical enabled existence lookup failed' );
assert_localization_row_format( false === $service->language_exists( 'ar' ), 'disabled language was reported enabled' );
assert_localization_row_format( true === $service->language_exists( 'ar', false ), 'include-disabled existence lookup failed' );
assert_localization_row_format( true === $service->language_exists( 'DU' ), 'legacy alias was not canonicalized before existence lookup' );
assert_localization_row_format( [ [ 'pl' ], [ 'ar' ], [ 'ar' ], [ 'nl' ] ] === array_column( $GLOBALS['wpdb']->prepared, 1 ), 'existence lookup bindings or query count changed' );

echo "LMS localization row formatting test passed.\n";
