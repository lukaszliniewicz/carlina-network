<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['author_courses_options'] = [];
$GLOBALS['author_courses_courses'] = [];
$GLOBALS['author_courses_snapshots'] = [];
$GLOBALS['author_courses_transients'] = [];
$GLOBALS['author_courses_last_snapshots'] = [];
$GLOBALS['author_courses_overview_denied'] = [];
$GLOBALS['author_courses_get_col_calls'] = 0;
$GLOBALS['author_courses_snapshot_calls'] = 0;
$GLOBALS['author_courses_queries'] = [];

function absint( $value ): int { return abs( (int) $value ); }
function get_current_user_id(): int { return 99; }
function get_option( string $name, $default = false ) { return $GLOBALS['author_courses_options'][ $name ] ?? $default; }
function update_option( string $name, $value, $autoload = null ): bool { unset( $autoload ); $GLOBALS['author_courses_options'][ $name ] = $value; return true; }
function get_transient( string $name ) { return $GLOBALS['author_courses_transients'][ $name ] ?? false; }
function set_transient( string $name, $value, int $expiration = 0 ): bool { unset( $expiration ); $GLOBALS['author_courses_transients'][ $name ] = $value; return true; }

final class IARF_LMS_DB_Installer {
    public static function db_version() { return '1.13.5'; }
}

final class Author_Courses_Test_DB {
    public string $prefix = 'wp_';
    public array $tables = [];
    public $last_error = '';

    public function prepare( $query, ...$args ) {
        foreach ( $args as $argument ) {
            $replacement = is_int( $argument ) ? (string) $argument : "'" . addslashes( (string) $argument ) . "'";
            $query = preg_replace( '/%[ds]/', $replacement, $query, 1 );
        }
        return $query;
    }

    public function get_var( $query ) {
        $GLOBALS['author_courses_queries'][] = $query;
        if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $query, $match ) ) {
            return ! empty( $this->tables[ $match[1] ] ) ? $match[1] : null;
        }
        return null;
    }

    public function get_col( $query ) {
        $GLOBALS['author_courses_get_col_calls']++;
        $GLOBALS['author_courses_queries'][] = $query;
        if ( ! empty( $GLOBALS['author_courses_force_get_col_failure'] ) ) {
            return false;
        }
        if ( ! empty( $GLOBALS['author_courses_stick_cursor'] ) ) {
            $stuck = [];
            for ( $i = 0; $i < 200; $i++ ) {
                $stuck[] = 50001;
            }
            return $stuck;
        }
        $last_id = 0;
        $limit = 200;
        if ( preg_match( '/id > (\d+).*LIMIT (\d+)/s', (string) $query, $match ) ) {
            $last_id = (int) $match[1];
            $limit = (int) $match[2];
        }
        $ids = [];
        foreach ( $GLOBALS['author_courses_courses'] as $id => $course ) {
            $course = (object) $course;
            if ( (int) $id <= $last_id ) continue;
            if ( ! in_array( (string) ( $course->status ?? '' ), [ 'published', 'archived' ], true ) ) continue;
            if ( (int) ( $course->published_revision_id ?? 0 ) < 1 ) continue;
            $ids[] = (int) $id;
        }
        sort( $ids );
        return array_slice( $ids, 0, $limit );
    }
}

final class IARF_LMS_Access_Policy {
    public static array $overview_actor = [];
    public static array $course_calls = [];

    public static function course( $course_id ) {
        $course_id = abs( (int) $course_id );
        self::$course_calls[] = $course_id;
        if ( ! isset( $GLOBALS['author_courses_courses'][ $course_id ] ) ) return null;
        $row = $GLOBALS['author_courses_courses'][ $course_id ];
        if ( isset( $row['__flap_revisions'] ) && is_array( $row['__flap_revisions'] ) && $row['__flap_revisions'] ) {
            $calls = count( array_keys( self::$course_calls, $course_id ) );
            $revisions = array_values( $row['__flap_revisions'] );
            $row['published_revision_id'] = $revisions[ ( $calls - 1 ) % count( $revisions ) ];
        }
        unset( $row['__flap_revisions'] );
        return (object) $row;
    }

    public static function can_view_overview( $course, $user_id ) {
        self::$overview_actor[] = (int) $user_id;
        $id = (int) ( $course->id ?? 0 );
        if ( in_array( $id, (array) $GLOBALS['author_courses_overview_denied'], true ) ) return false;
        return true;
    }

    public static function can_view_content( $course, $user_id ) { return true; }
}

final class IARF_LMS_Publication_Service {
    public function get_published_snapshot( $course_id ) {
        $GLOBALS['author_courses_snapshot_calls']++;
        $course_id = (int) $course_id;
        return $GLOBALS['author_courses_snapshots'][ $course_id ] ?? null;
    }

    public function get_last_published_snapshot( $course_id ) {
        $GLOBALS['author_courses_snapshot_calls']++;
        $course_id = (int) $course_id;
        return $GLOBALS['author_courses_last_snapshots'][ $course_id ]
            ?? $GLOBALS['author_courses_snapshots'][ $course_id ]
            ?? null;
    }
}

final class IARF_LMS_Permalink_Service {
    public static array $url_actor = [];

    public static function course_url( $course ) {
        $id = (int) ( is_object( $course ) ? ( $course->id ?? 0 ) : 0 );
        return 'https://example.test/network/courses/course-' . $id . '/';
    }
}

function assert_author_courses( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "public_author_courses test failed: {$message}\n" );
        exit( 1 );
    }
}

function reset_author_courses(): void {
    foreach ( [ 'IARF_LMS_Library_Gateway' ] as $class ) {
        if ( ! class_exists( $class, false ) ) continue;
        $reflection = new ReflectionClass( $class );
        foreach ( [ 'readiness_cache', 'public_author_courses_cache' ] as $property_name ) {
            if ( ! $reflection->hasProperty( $property_name ) ) continue;
            $property = $reflection->getProperty( $property_name );
            $property->setAccessible( true );
            $property->setValue( null, $property_name === 'public_author_courses_cache' ? [] : null );
        }
        if ( $reflection->hasProperty( 'public_author_scan_max_pages' ) ) {
            $property = $reflection->getProperty( 'public_author_scan_max_pages' );
            $property->setAccessible( true );
            $property->setValue( null, 10000 );
        }
    }

    $GLOBALS['author_courses_options'] = [
        'iarf_lms_db_version' => '1.13.5',
        'iarf_lms_localization_migration_pending' => '0',
        'iarf_lms_state_migration_pending' => '0',
        'iarf_lms_learning_migration_pending' => '0',
    ];
    $GLOBALS['author_courses_courses'] = [];
    $GLOBALS['author_courses_snapshots'] = [];
    $GLOBALS['author_courses_transients'] = [];
    $GLOBALS['author_courses_last_snapshots'] = [];
    $GLOBALS['author_courses_overview_denied'] = [];
    $GLOBALS['author_courses_get_col_calls'] = 0;
    $GLOBALS['author_courses_snapshot_calls'] = 0;
    $GLOBALS['author_courses_queries'] = [];
    $GLOBALS['author_courses_force_get_col_failure'] = false;
    $GLOBALS['author_courses_stick_cursor'] = false;
    IARF_LMS_Access_Policy::$overview_actor = [];
    IARF_LMS_Access_Policy::$course_calls = [];    $GLOBALS['wpdb'] = new Author_Courses_Test_DB();
    foreach ( [ 'iarf_lms_courses', 'iarf_lms_course_revisions', 'iarf_lms_enrollment', 'iarf_lms_course_languages', 'iarf_lms_course_staff' ] as $table ) {
        $GLOBALS['wpdb']->tables[ 'wp_' . $table ] = true;
    }
}

function make_course( int $id, string $status, int $revision, int $show_in_library = 1 ): array {
    return [
        'id' => $id,
        'status' => $status,
        'published_revision_id' => $revision,
        'show_in_library' => $show_in_library,
        'access_mode' => 'members',
        'slug' => 'course-' . $id,
    ];
}

function make_snapshot( int $id, array $contributors = [], array $organisers = [], array $sessions = [], array $overrides = [] ): array {
    $base = [
        'course' => array_merge( [
            'id' => $id,
            'title' => 'Course ' . $id,
            'description' => 'Description ' . $id,
            'type' => 'course',
            'library_item_id' => 900 + $id,
            'access_mode' => 'members',
            'show_in_library' => 1,
        ], $overrides ),
        'course_relationships' => [
            'contributors' => $contributors,
            'organisers' => $organisers,
        ],
        'syllabus_relationships' => $sessions,
    ];
    return $base;
}

function contributor_row( int $author_id, string $role = 'instructor' ): array {
    return [ 'library_author_id' => $author_id, 'role' => $role, 'display_name' => '' ];
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-library-gateway.php';

$reflection = new ReflectionClass( IARF_LMS_Library_Gateway::class );
assert_author_courses( $reflection->isFinal(), 'gateway must remain final' );
assert_author_courses( 1 === IARF_LMS_Library_Gateway::CONTRACT_VERSION, 'contract version must stay 1' );
assert_author_courses( $reflection->hasMethod( 'public_author_courses' ), 'public_author_courses missing' );
$method = $reflection->getMethod( 'public_author_courses' );
assert_author_courses( $method->isPublic() && $method->isStatic(), 'public_author_courses must be public static' );

// 1. Listed + unlisted included, drafts excluded, unknown author excluded.
reset_author_courses();
$GLOBALS['author_courses_courses'] = [
    11 => make_course( 11, 'published', 101, 1 ),
    12 => make_course( 12, 'published', 102, 0 ),
    13 => [ 'id' => 13, 'status' => 'draft', 'published_revision_id' => 0, 'access_mode' => 'members', 'slug' => 'course-13' ],
    14 => make_course( 14, 'published', 104, 1 ),
];
$GLOBALS['author_courses_snapshots'] = [
    11 => make_snapshot( 11, [ contributor_row( 5 ) ] ),
    12 => make_snapshot( 12, [ contributor_row( 5 ) ], [], [], [ 'show_in_library' => 0 ] ),
    14 => make_snapshot( 14, [ contributor_row( 6 ) ] ),
];
$result = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( true === $result['ready'] && 'ready' === $result['reason'], 'listed+unlisted should be ready' );
assert_author_courses( 5 === $result['author_id'] && 1 === $result['contract_version'], 'envelope mismatch' );
$ids = array_column( $result['courses'], 'course_id' );
assert_author_courses( [ 11, 12 ] === $ids, 'unlisted published must be included, drafts/others excluded' );
foreach ( $result['courses'] as $card ) {
    assert_author_courses( [ 'course_id', 'published_revision_id', 'library_item_id', 'title', 'description', 'type', 'url' ] === array_keys( $card ), 'DTO whitelist violated' );
    assert_author_courses( str_starts_with( (string) $card['url'], 'https://' ), 'URL must be absolute https' );
    assert_author_courses( '' !== (string) $card['title'], 'title mandatory' );
}
assert_author_courses( IARF_LMS_Access_Policy::$overview_actor !== [] && min( IARF_LMS_Access_Policy::$overview_actor ) === 0 && max( IARF_LMS_Access_Policy::$overview_actor ) === 0, 'must use actor 0 even though current user is 99' );
foreach ( $GLOBALS['author_courses_queries'] as $query ) {
    assert_author_courses( false === strpos( (string) $query, 'iarf_lms_course_contributors' ), 'working contributor tables must not filter candidates' );
    assert_author_courses( false === strpos( (string) $query, 'iarf_lms_syllabus_contributors' ), 'working session tables must not filter candidates' );
    assert_author_courses( false === strpos( (string) $query, 'free_library_' ), 'no Library reads allowed' );
}

// 2. Corporate/org author works the same as an individual.
reset_author_courses();
$GLOBALS['author_courses_courses'] = [ 15 => make_course( 15, 'published', 105, 1 ) ];
$GLOBALS['author_courses_snapshots'] = [ 15 => make_snapshot( 15, [], [ contributor_row( 61, 'organiser' ) ] ) ];
$org = IARF_LMS_Library_Gateway::public_author_courses( 61 );
assert_author_courses( true === $org['ready'] && [ 15 ] === array_column( $org['courses'], 'course_id' ), 'organiser-only corporate credit must match' );

// 3. Session/occurrence credit without course-level credit still matches.
reset_author_courses();
$GLOBALS['author_courses_courses'] = [ 16 => make_course( 16, 'published', 106, 1 ) ];
$GLOBALS['author_courses_snapshots'] = [
    16 => make_snapshot( 16, [ contributor_row( 9 ) ], [], [ 101 => [ contributor_row( 5, 'speaker' ) ], 102 => [ contributor_row( 5, 'host' ) ] ] ),
];
$session = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( [ 16 ] === array_column( $session['courses'], 'course_id' ), 'session/occurrence credit must match' );

// 4. Duplicate roles collapse to one card.
reset_author_courses();
$GLOBALS['author_courses_courses'] = [ 17 => make_course( 17, 'published', 107, 1 ) ];
$GLOBALS['author_courses_snapshots'] = [
    17 => make_snapshot( 17, [ contributor_row( 5, 'instructor' ), contributor_row( 5, 'speaker' ) ], [], [ 103 => [ contributor_row( 5, 'host' ) ] ] ),
];
$dup = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( [ 17 ] === array_column( $dup['courses'], 'course_id' ), 'duplicate roles must yield one card' );

// 5. Archived allowed; formerly-published draft excluded.
reset_author_courses();
$GLOBALS['author_courses_courses'] = [
    18 => make_course( 18, 'archived', 108, 0 ),
    19 => [ 'id' => 19, 'status' => 'draft', 'published_revision_id' => 109, 'access_mode' => 'members', 'slug' => 'course-19' ],
];
$GLOBALS['author_courses_snapshots'][18] = make_snapshot( 18, [ contributor_row( 5 ) ] );
$GLOBALS['author_courses_last_snapshots'][18] = make_snapshot( 18, [ contributor_row( 5 ) ] );
$GLOBALS['author_courses_snapshots'][19] = make_snapshot( 19, [ contributor_row( 5 ) ] );
$archived = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( [ 18 ] === array_column( $archived['courses'], 'course_id' ), 'archived allowed, draft with old revision excluded' );

// 6. Working-only credit must not leak; snapshot removal must not erase via working fallback.
reset_author_courses();
$GLOBALS['author_courses_courses'] = [ 20 => make_course( 20, 'published', 110, 1 ) ];
$GLOBALS['author_courses_snapshots'] = [ 20 => make_snapshot( 20, [ contributor_row( 8 ) ] ) ];
$working_only = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( [] === $working_only['courses'] && 'no_courses' === $working_only['reason'], 'working-only credit must not appear' );

// 7. Missing/corrupt/mismatch/deny excluded.
reset_author_courses();
$GLOBALS['author_courses_courses'] = [
    21 => make_course( 21, 'published', 111, 1 ),
    22 => make_course( 22, 'published', 112, 1 ),
    23 => make_course( 23, 'published', 113, 1 ),
    24 => make_course( 24, 'published', 114, 1 ),
];
$GLOBALS['author_courses_snapshots'] = [
    21 => null,
    22 => make_snapshot( 999, [ contributor_row( 5 ) ] ),
    23 => make_snapshot( 23, [ contributor_row( 5 ) ] ),
    24 => make_snapshot( 24, [ contributor_row( 5 ) ] ),
];
$GLOBALS['author_courses_overview_denied'] = [ 24 ];
$excluded = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( [ 23 ] === array_column( $excluded['courses'], 'course_id' ), 'only healthy allowed snapshot included' );

// 8. Description bounds, title/url mandatory, library_item_id from snapshot.
reset_author_courses();
$long = trim( str_repeat( 'word ', 100 ) . ' <b>html</b> <a href="https://evil.test">x</a>' );
$GLOBALS['author_courses_courses'] = [
    25 => make_course( 25, 'published', 115, 1 ),
    26 => make_course( 26, 'published', 116, 1 ),
];
$GLOBALS['author_courses_snapshots'] = [
    25 => make_snapshot( 25, [ contributor_row( 5 ) ], [], [], [ 'title' => '  Titled 25  ', 'description' => $long, 'library_item_id' => '42', 'type' => 'Webinar' ] ),
    26 => make_snapshot( 26, [ contributor_row( 5 ) ], [], [], [ 'title' => '   ', 'description' => 'ok' ] ),
];
$bounds = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( [ 25 ] === array_column( $bounds['courses'], 'course_id' ), 'blank title must be excluded' );
$card = $bounds['courses'][0];
assert_author_courses( 42 === $card['library_item_id'], 'library_item_id must come from snapshot and normalize' );
assert_author_courses( 'Titled 25' === $card['title'] && 'webinar' === $card['type'], 'title plain/type key mismatch' );
assert_author_courses( false !== strpos( $card['description'], 'word' ) && false === strpos( $card['description'], '<' ), 'description must be plain text' );
assert_author_courses( count( preg_split( '/\s+/u', $card['description'], -1, PREG_SPLIT_NO_EMPTY ) ) <= 45, 'description word bound violated' );
assert_author_courses( ( function_exists( 'mb_strlen' ) ? mb_strlen( $card['description'], 'UTF-8' ) : strlen( $card['description'] ) ) <= 280, 'description char bound violated' );

// 9. Invalid/unknown authors => ready true empty.
reset_author_courses();
$invalid = IARF_LMS_Library_Gateway::public_author_courses( 0 );
assert_author_courses( true === $invalid['ready'] && [] === $invalid['courses'] && 0 === $invalid['author_id'], 'invalid author must be ready empty' );
$unknown = IARF_LMS_Library_Gateway::public_author_courses( 999 );
assert_author_courses( true === $unknown['ready'] && [] === $unknown['courses'] && 'no_courses' === $unknown['reason'], 'unknown author must be ready empty' );

// 10. Unhealthy gateway/db => ready false empty.
reset_author_courses();
$GLOBALS['author_courses_options']['iarf_lms_state_migration_pending'] = '1';
$migration = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( false === $migration['ready'] && [] === $migration['courses'], 'migration must fail closed' );

reset_author_courses();
unset( $GLOBALS['wpdb']->tables['wp_iarf_lms_course_revisions'] );
$schema = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( false === $schema['ready'] && [] === $schema['courses'], 'schema gap must fail closed' );

reset_author_courses();
$GLOBALS['author_courses_courses'] = [ 11 => make_course( 11, 'published', 101, 1 ) ];
$GLOBALS['author_courses_snapshots'] = [ 11 => make_snapshot( 11, [ contributor_row( 5 ) ] ) ];
$GLOBALS['author_courses_force_get_col_failure'] = true;
$db_error = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( false === $db_error['ready'] && [] === $db_error['courses'], 'db error must fail closed' );

// 11. Batch continuation past 100/200 without silent cap + request cache.
reset_author_courses();
for ( $id = 1001; $id <= 1250; $id++ ) {
    $GLOBALS['author_courses_courses'][ $id ] = make_course( $id, 'published', 5000 + $id, 0 );
    $GLOBALS['author_courses_snapshots'][ $id ] = make_snapshot( $id, [ contributor_row( 7 ) ] );
}
$many = IARF_LMS_Library_Gateway::public_author_courses( 7 );
assert_author_courses( 250 === count( $many['courses'] ), 'must return all 250 without silent cap' );
assert_author_courses( $GLOBALS['author_courses_get_col_calls'] >= 2, 'must paginate with bounded keyset batches' );
$before = $GLOBALS['author_courses_snapshot_calls'];
$again = IARF_LMS_Library_Gateway::public_author_courses( 7 );
assert_author_courses( 250 === count( $again['courses'] ), 'cached repeat must match' );
assert_author_courses( $before === $GLOBALS['author_courses_snapshot_calls'], 'same-author repeat must use request cache' );

// 12. Strict author guard: negatives/malformed must not absint into another author.
reset_author_courses();
$GLOBALS['author_courses_courses'] = [ 11 => make_course( 11, 'published', 101, 1 ) ];
$GLOBALS['author_courses_snapshots'] = [ 11 => make_snapshot( 11, [ contributor_row( 5 ) ] ) ];
foreach ( [ -5, '-5', '5abc', '', '  ', null, 0, '0', 5.5, [ 5 ], '99999999999999999999999' ] as $bad ) {
    $rejected = IARF_LMS_Library_Gateway::public_author_courses( $bad );
    assert_author_courses( true === $rejected['ready'] && [] === $rejected['courses'] && 0 === $rejected['author_id'] && 'invalid_author' === $rejected['reason'], 'malformed author must be invalid_author empty' );
}
assert_author_courses( 0 === $GLOBALS['author_courses_get_col_calls'], 'invalid authors must not scan courses' );
$string_ok = IARF_LMS_Library_Gateway::public_author_courses( '5' );
assert_author_courses( true === $string_ok['ready'] && [ 11 ] === array_column( $string_ok['courses'], 'course_id' ), 'decimal numeric string must resolve' );
$zero_padded = IARF_LMS_Library_Gateway::public_author_courses( '005' );
assert_author_courses( [ 11 ] === array_column( $zero_padded['courses'], 'course_id' ), 'zero-padded numeric string must resolve' );

// 13. Linked roots surface library_item_id 0; owned/legacy keep the snapshot root.
reset_author_courses();
$GLOBALS['author_courses_courses'] = [
    32 => make_course( 32, 'published', 120, 1 ),
    33 => make_course( 33, 'published', 121, 1 ),
];
$GLOBALS['author_courses_snapshots'] = [
    32 => make_snapshot( 32, [ contributor_row( 5 ) ], [], [], [ 'library_item_id' => 977, 'library_sync_mode' => 'linked' ] ),
    33 => make_snapshot( 33, [ contributor_row( 5 ) ], [], [], [ 'library_item_id' => 978, 'library_sync_mode' => 'owned' ] ),
];
$modes = IARF_LMS_Library_Gateway::public_author_courses( 5 );
$by_id = [];
foreach ( $modes['courses'] as $card ) $by_id[ $card['course_id'] ] = $card;
assert_author_courses( isset( $by_id[32], $by_id[33] ), 'linked and owned matches must both list' );
assert_author_courses( 0 === $by_id[32]['library_item_id'], 'linked root must be 0, never de-dupeable' );
assert_author_courses( 978 === $by_id[33]['library_item_id'], 'owned root must keep snapshot value' );

// 14. Revision race across independent reads excludes the card.
reset_author_courses();
$GLOBALS['author_courses_courses'] = [
    30 => array_merge( make_course( 30, 'published', 200, 1 ), [ '__flap_revisions' => [ 200, 201 ] ] ),
];
$GLOBALS['author_courses_snapshots'] = [ 30 => make_snapshot( 30, [ contributor_row( 5 ) ] ) ];
$race = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( [] === $race['courses'] && 'no_courses' === $race['reason'], 'revision disagreement must exclude the card' );

// 15. Scan page exhaustion fails closed instead of returning a partial list.
reset_author_courses();
for ( $id = 2001; $id <= 2400; $id++ ) {
    $GLOBALS['author_courses_courses'][ $id ] = make_course( $id, 'published', 6000 + $id, 1 );
    $GLOBALS['author_courses_snapshots'][ $id ] = make_snapshot( $id, [ contributor_row( 7 ) ] );
}
$scan_reflection = new ReflectionClass( IARF_LMS_Library_Gateway::class );
$scan_property = $scan_reflection->getProperty( 'public_author_scan_max_pages' );
$scan_property->setAccessible( true );
$scan_property->setValue( null, 1 );
$exhausted = IARF_LMS_Library_Gateway::public_author_courses( 7 );
assert_author_courses( false === $exhausted['ready'] && [] === $exhausted['courses'] && 'scan_limit_exceeded' === $exhausted['reason'], 'page exhaustion must fail closed' );

// 16. Non-advancing cursor fails closed instead of looping corrupt IDs.
reset_author_courses();
$GLOBALS['author_courses_stick_cursor'] = true;
$stalled = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( false === $stalled['ready'] && [] === $stalled['courses'] && 'scan_cursor_stalled' === $stalled['reason'], 'stalled cursor must fail closed' );

// 17. Unrelated courses skip authority: cheap snapshot match first, final anon authority kept.
reset_author_courses();
$GLOBALS['author_courses_courses'] = [
    41 => make_course( 41, 'published', 301, 1 ),
    42 => make_course( 42, 'published', 302, 1 ),
    43 => make_course( 43, 'published', 303, 1 ),
];
$GLOBALS['author_courses_snapshots'] = [
    41 => make_snapshot( 41, [ contributor_row( 8 ) ] ),
    42 => make_snapshot( 42, [ contributor_row( 8 ) ] ),
    43 => make_snapshot( 43, [ contributor_row( 8 ) ] ),
];
$unrelated = IARF_LMS_Library_Gateway::public_author_courses( 5 );
assert_author_courses( [] === $unrelated['courses'], 'unrelated courses must not match' );
assert_author_courses( 3 === $GLOBALS['author_courses_snapshot_calls'], 'snapshots are the cheap pre-filter' );
assert_author_courses( [] === IARF_LMS_Access_Policy::$overview_actor, 'unrelated courses must not reach overview authority' );

// --- A stored author map answers a later request until a publication change forgets it. ---
reset_author_courses();
for ( $k = 1; $k <= 12; $k++ ) {
	$course_id                                         = 4000 + $k;
	$GLOBALS['author_courses_courses'][ $course_id ]   = make_course( $course_id, 'published', 5000 + $k );
	$GLOBALS['author_courses_snapshots'][ $course_id ] = make_snapshot( $course_id, [ contributor_row( 0 === $k % 4 ? 17 : 18 ) ] );
}
$forget_static = static function () {
	$property = new ReflectionProperty( 'IARF_LMS_Library_Gateway', 'public_author_courses_cache' );
	$property->setAccessible( true );
	$property->setValue( null, [] );
};
$GLOBALS['author_courses_get_col_calls'] = 0;
$first                                   = IARF_LMS_Library_Gateway::public_author_courses( 17 );
assert_author_courses( true === $first['ready'] && 3 === count( $first['courses'] ), 'a cold author map should list the three courses that credit the author' );
assert_author_courses( 1 === $GLOBALS['author_courses_get_col_calls'], 'a cold author map should scan the published courses once' );

$forget_static();
$GLOBALS['author_courses_get_col_calls'] = 0;
$later                                   = IARF_LMS_Library_Gateway::public_author_courses( 17 );
assert_author_courses( $later === $first, 'a later request should read the stored author map unchanged' );
assert_author_courses( 0 === $GLOBALS['author_courses_get_col_calls'], 'a later request should not scan the courses again while the stored map is current' );

$GLOBALS['author_courses_courses'][4004]['status'] = 'draft';
IARF_LMS_Library_Gateway::forget_public_author_courses();
$forget_static();
$GLOBALS['author_courses_get_col_calls'] = 0;
$after_withdrawal                        = IARF_LMS_Library_Gateway::public_author_courses( 17 );
assert_author_courses( 2 === count( $after_withdrawal['courses'] ), 'a withdrawn course should leave the author list once the stored map is forgotten' );
assert_author_courses( 1 === $GLOBALS['author_courses_get_col_calls'], 'forgetting the stored map should make the next read scan again' );

IARF_LMS_Library_Gateway::forget_public_author_courses();
$GLOBALS['author_courses_force_get_col_failure'] = true;
$forget_static();
$failed = IARF_LMS_Library_Gateway::public_author_courses( 18 );
assert_author_courses( false === $failed['ready'], 'a failed scan should report the author map as unavailable' );
unset( $GLOBALS['author_courses_force_get_col_failure'] );
$forget_static();
$GLOBALS['author_courses_get_col_calls'] = 0;
$recovered                               = IARF_LMS_Library_Gateway::public_author_courses( 18 );
assert_author_courses( true === $recovered['ready'] && 1 === $GLOBALS['author_courses_get_col_calls'], 'a failed author map should not be stored, so the next read scans again' );

echo "LMS library gateway public_author_courses test passed.\n";
