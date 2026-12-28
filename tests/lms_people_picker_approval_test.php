<?php
/**
 * People pickers for course teams and translators offer approved accounts only.
 *
 * The course-team search returned every matching account with its e-mail
 * address, applicants and suspended members included. It now needs three
 * characters, offers approved accounts only, matches an address only when it is
 * typed in full, and never returns an address. The translator and reviewer
 * picker searches approved names, 20 at a time, and keeps the person already
 * chosen in the list. The real service and controller run over
 * a small account table; the database double evaluates the query shape they build.
 *
 *   php tests/lms_people_picker_approval_test.php   (from the repository root)
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT' ) ) define( 'OBJECT', 'OBJECT' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function absint( $value ): int { return abs( (int) $value ); }
function current_user_can( $capability ): bool { return false; }
function get_current_user_id(): int { return 7; }
function get_option( $name, $default = false ) { return $GLOBALS['pp_options'][ $name ] ?? $default; }
function __( $text, $domain = 'default' ) { return $text; }

$GLOBALS['pp_options'] = [
    'iarf_lms_localization_editor_enabled' => '1',
    'iarf_lms_localization_migration_pending' => '0',
    'iarf_lms_db_version' => '1.11.1',
];

/** Accounts 2 and 3 are suspended and pending; 1, 4 and 5 are approved. Anna Approved and Anna Two share a name. */
$GLOBALS['pp_accounts'] = [
    1 => [ 'display_name' => 'Anna Approved', 'email' => 'anna@example.test', 'slug' => 'anna-approved', 'login' => 'anna' ],
    2 => [ 'display_name' => 'Anna Suspended', 'email' => 'suspended@example.test', 'slug' => 'anna-suspended', 'login' => 'annas' ],
    3 => [ 'display_name' => 'Anna Pending', 'email' => 'pending@example.test', 'slug' => 'anna-pending', 'login' => 'annap' ],
    4 => [ 'display_name' => 'Ben Approved', 'email' => 'ben@example.test', 'slug' => 'ben-approved', 'login' => 'ben' ],
    5 => [ 'display_name' => 'Anna Two', 'email' => 'two@example.test', 'slug' => 'anna-two', 'login' => 'annat' ],
];
$GLOBALS['pp_unapproved'] = [ 2, 3 ];

/** The approval decision the plugin shares: false stands for a failed lookup. */
function iarf_unapproved_user_ids(): array|false { return $GLOBALS['pp_unapproved']; }

/** The user query the translator picker makes: honours the exclusions, inclusions, search columns and number it passes. */
function get_users( array $args ): array {
    $excluded = array_map( 'intval', (array) ( $args['exclude'] ?? [] ) );
    $included = array_map( 'intval', (array) ( $args['include'] ?? [] ) );
    $term     = trim( (string) ( $args['search'] ?? '' ), '*' );
    $columns  = (array) ( $args['search_columns'] ?? [ 'user_login', 'user_email', 'user_nicename', 'display_name' ] );
    $rows     = [];
    foreach ( $GLOBALS['pp_accounts'] as $id => $account ) {
        if ( in_array( $id, $excluded, true ) ) continue;
        if ( $included && ! in_array( $id, $included, true ) ) continue;
        if ( '' !== $term ) {
            $values = [
                'display_name'  => $account['display_name'],
                'user_email'    => $account['email'],
                'user_login'    => $account['login'],
                'user_nicename' => $account['slug'],
            ];
            $hit = false;
            foreach ( $columns as $column ) {
                if ( isset( $values[ $column ] ) && false !== stripos( $values[ $column ], $term ) ) $hit = true;
            }
            if ( ! $hit ) continue;
        }
        $rows[] = (object) [ 'ID' => $id, 'display_name' => $account['display_name'], 'user_login' => $account['login'] ];
    }
    usort( $rows, static fn( $a, $b ) => strcmp( $a->display_name, $b->display_name ) );
    return array_slice( $rows, 0, (int) ( $args['number'] ?? count( $rows ) ) );
}

/**
 * Database double for the staff candidate search. prepare() records the query and its
 * arguments; get_results() answers the query shape the service builds: name or slug
 * containing the term, an address equal to the term, minus excluded ids, by name, limited.
 */
final class Pp_Wpdb {
    public string $prefix = 'wp_';
    public string $users = 'wp_users';
    /** @var array<int,array{0:string,1:array}> */
    public array $prepared = [];

    public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }

    public function prepare( string $query, ...$args ): string {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $this->prepared[] = [ $query, array_values( $args ) ];
        return 'PREPARED:' . ( count( $this->prepared ) - 1 );
    }

    public function get_results( string $sql, $output = OBJECT ): array {
        if ( ! str_starts_with( $sql, 'PREPARED:' ) ) throw new RuntimeException( 'The service ran an unprepared query.' );
        [ $query, $args ] = $this->prepared[ (int) substr( $sql, strlen( 'PREPARED:' ) ) ];
        $term     = strtolower( trim( (string) $args[0], '%' ) );
        $address  = strtolower( (string) $args[2] );
        $excluded = str_contains( $query, 'NOT IN' ) ? array_map( 'intval', array_slice( $args, 3, -1 ) ) : [];
        $limit    = (int) end( $args );
        $found    = [];
        foreach ( $GLOBALS['pp_accounts'] as $id => $account ) {
            if ( in_array( $id, $excluded, true ) ) continue;
            $by_name    = str_contains( strtolower( $account['display_name'] ), $term ) || str_contains( $account['slug'], $term );
            $by_address = strtolower( $account['email'] ) === $address;
            if ( ! $by_name && ! $by_address ) continue;
            $found[] = [ 'ID' => $id, 'display_name' => $account['display_name'], 'user_email' => $account['email'], 'user_nicename' => $account['slug'] ];
        }
        usort( $found, static fn( $a, $b ) => strcmp( $a['display_name'], $b['display_name'] ) );
        return array_slice( $found, 0, $limit );
    }
}
$GLOBALS['wpdb'] = new Pp_Wpdb();
$GLOBALS['wpdb']->users = 'wp_users';

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/staff/class-course-staff-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

final class Pp_Request implements ArrayAccess {
    public function __construct( private int $course_id, private array $params = [] ) {}
    public function get_param( string $name ): mixed { return $this->params[ $name ] ?? null; }
    public function offsetExists( mixed $offset ): bool { return 'id' === $offset; }
    public function offsetGet( mixed $offset ): mixed { return 'id' === $offset ? $this->course_id : null; }
    public function offsetSet( mixed $offset, mixed $value ): void {}
    public function offsetUnset( mixed $offset ): void {}
}

$passes = 0;
function pp_assert( bool $condition, string $message ): void {
    global $passes;
    if ( ! $condition ) {
        fwrite( STDERR, "LMS people picker approval test failed: {$message}\n" );
        exit( 1 );
    }
    $passes++;
}

function pp_candidates( string $term, int $limit = 20 ): array {
    $service = ( new ReflectionClass( IARF_LMS_Course_Staff_Service::class ) )->newInstanceWithoutConstructor();
    $found   = $service->search_candidates( $term, $limit );
    pp_assert( is_array( $found ), 'The candidate search did not return a list.' );
    return $found;
}

function pp_ids( array $rows ): array {
    return array_values( array_map( static fn( $row ) => $row['id'], $rows ) );
}

// 1. A term shorter than three characters finds nobody, though names match it.
pp_assert( [] === pp_candidates( 'An' ), 'A two-character search returned accounts.' );
pp_assert( [] === pp_candidates( '  a ' ), 'A search trimmed to one character returned accounts.' );

// 2. Names match by part, approved accounts only; the answer carries no address.
$anna = pp_candidates( 'Ann' );
pp_assert( [ 1, 5 ] === pp_ids( $anna ), 'Name search offered a suspended or pending account, or missed an approved one.' );
pp_assert( [ 'id', 'display_name', 'slug', 'avatar_url' ] === array_keys( $anna[0] ), 'A candidate carried fields beyond id, name, slug and picture.' );
pp_assert( 'anna-approved' === $anna[0]['slug'] && 'anna-two' === $anna[1]['slug'], 'Two people with the same name were not told apart by slug.' );
pp_assert( ! str_contains( json_encode( $anna ), '@' ), 'A name search returned an e-mail address.' );

// 3. A slug matches too.
pp_assert( [ 5 ] === pp_ids( pp_candidates( 'anna-two' ) ), 'A slug search did not find its approved account.' );

// 4. An address matches only in full, and the answer does not carry it.
$by_address = pp_candidates( 'anna@example.test' );
pp_assert( [ 1 ] === pp_ids( $by_address ), 'A full address did not find its approved account.' );
pp_assert( ! str_contains( json_encode( $by_address ), 'anna@example.test' ), 'The matched address was returned in the answer.' );
pp_assert( [] === pp_candidates( 'ben@example' ), 'A part of an address matched an account.' );
pp_assert( [] === pp_candidates( 'example.test' ), 'A part of an address matched accounts.' );

// 5. A suspended account cannot be found, even by its full address.
pp_assert( [] === pp_candidates( 'suspended@example.test' ), 'A suspended account was found by its address.' );
pp_assert( [] === pp_candidates( 'Anna Suspended' ), 'A suspended account was found by its name.' );

// 6. The limit still applies, and a failed approval lookup offers nobody.
pp_assert( 1 === count( pp_candidates( 'Ann', 1 ) ), 'The result limit was not applied.' );
$GLOBALS['pp_unapproved'] = false;
pp_assert( [] === pp_candidates( 'Ann' ), 'A failed approval lookup still offered accounts.' );
$GLOBALS['pp_unapproved'] = [ 2, 3 ];

// 7. The translator and reviewer picker lists approved accounts only.
$controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
$assignees  = $controller->get_translation_assignees( new Pp_Request( 41 ) );
pp_assert( ! is_wp_error( $assignees ), 'The translator picker failed for an enabled course.' );
$assignee_ids = array_map( static fn( $user ) => $user['id'], $assignees['users'] );
sort( $assignee_ids );
pp_assert( [ 1, 4, 5 ] === $assignee_ids, 'The translator picker did not list exactly the approved accounts: ' . json_encode( $assignee_ids ) . '.' );
pp_assert( ! str_contains( json_encode( $assignees ), '@' ), 'The translator picker returned an e-mail address.' );

$GLOBALS['pp_unapproved'] = false;
$assignees = $controller->get_translation_assignees( new Pp_Request( 41 ) );
pp_assert( [] === $assignees['users'], 'A failed approval lookup still listed translators.' );

// 8. The translator picker searches approved names, 20 at a time, and keeps the person already chosen in the list.
$GLOBALS['pp_unapproved'] = [ 2, 3 ];
for ( $n = 1; $n <= 20; $n++ ) {
    $GLOBALS['pp_accounts'][ 100 + $n ] = [
        'display_name' => sprintf( 'Aaron %02d', $n ),
        'email'        => sprintf( 'aaron%02d@example.test', $n ),
        'slug'         => sprintf( 'aaron-%02d', $n ),
        'login'        => sprintf( 'aaron%02d', $n ),
    ];
}
$picker = static function ( array $params ) use ( $controller ): array {
    $response = $controller->get_translation_assignees( new Pp_Request( 41, $params ) );
    pp_assert( ! is_wp_error( $response ), 'The translator picker failed for an enabled course.' );
    pp_assert( ! str_contains( json_encode( $response ), '@' ), 'The translator picker returned an e-mail address.' );
    return $response;
};
$picker_ids = static fn( array $response ): array => array_map( static fn( $user ) => $user['id'], $response['users'] );

$found = $picker( [ 'search' => ' Ann ' ] );
pp_assert( [ 1, 5 ] === $picker_ids( $found ), 'A name search did not find exactly the approved matches: ' . json_encode( $picker_ids( $found ) ) . '.' );
pp_assert( false === $found['truncated'], 'A short result was marked as truncated.' );
pp_assert( [] === $picker_ids( $picker( [ 'search' => 'anna@example.test' ] ) ), 'The picker matched an account by its e-mail address.' );
pp_assert( [] === $picker_ids( $picker( [ 'search' => 'Anna Suspended' ] ) ), 'The picker found a suspended account by name.' );

$first = $picker( [] );
pp_assert( 20 === count( $first['users'] ) && true === $first['truncated'], 'The list was not limited to 20 people at a time.' );
pp_assert( ! in_array( 4, $picker_ids( $first ), true ), 'An approved person beyond the first 20 was listed without a search.' );

$kept = $picker( [ 'include' => '4,2,3' ] );
pp_assert( in_array( 4, $picker_ids( $kept ), true ), 'The person already chosen was not kept in the list.' );
pp_assert( [] === array_values( array_intersect( [ 2, 3 ], $picker_ids( $kept ) ) ), 'A suspended or pending account was kept in the list.' );
pp_assert( count( $picker_ids( $kept ) ) === count( array_unique( $picker_ids( $kept ) ) ), 'A kept person was listed twice.' );

pp_assert( 20 === count( $picker( [ 'search' => 'aaron' ] )['users'] ) && false === $picker( [ 'search' => 'aaron' ] )['truncated'], 'Exactly 20 matches were marked as truncated.' );
$many = $picker( [ 'search' => 'a' ] );
pp_assert( 20 === count( $many['users'] ) && true === $many['truncated'], 'More matches than the page size were not marked as truncated.' );

$GLOBALS['pp_unapproved'] = false;
$none = $picker( [ 'search' => 'Ann' ] );
pp_assert( [] === $none['users'] && false === $none['truncated'], 'A failed approval lookup still offered accounts to search.' );
$GLOBALS['pp_unapproved'] = [ 2, 3 ];

// The team's own list carries no address: naming somebody on the team would otherwise be a way to read it.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/staff/class-course-staff-repository.php';
$GLOBALS['wpdb'] = new class() {
    public string $prefix = 'wp_';
    public string $users = 'wp_users';
    public string $last_error = '';
    public function prepare( string $query, ...$args ): string { return str_contains( $query, 'SHOW TABLES' ) ? (string) $args[0] : $query; }
    public function get_var( string $table ): string { return $table; }
    /** Answers with the account columns the query asks for. */
    public function get_results( string $query, $output = OBJECT ): array {
        $account = [ 'display_name' => 'Anna', 'user_nicename' => 'anna', 'user_email' => 'anna@example.test' ];
        return [ [ 'id' => 1, 'user_id' => 1, 'role' => 'analyst', 'status' => 'active' ] + array_filter( $account, static fn( $column ) => str_contains( $query, 'u.' . $column ), ARRAY_FILTER_USE_KEY ) ];
    }
};
$team = ( new IARF_LMS_Course_Staff_Repository() )->list_for_course( 7, true );
pp_assert( 'Anna' === $team[0]['display_name'] && ! str_contains( json_encode( $team ), '@' ), 'The course team list returned an e-mail address.' );
function sanitize_key( $key ) { return strtolower( (string) $key ); }
function current_time( $type, $gmt = 0 ) { return '2026-12-28 10:00:00'; }
// Nor does the list of certificates, which stays when somebody's enrolment has been erased.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/certificates/class-certificate-repository.php';
$awards = ( new IARF_LMS_Certificate_Repository() )->list_awards( 7, [] );
pp_assert( 'Anna' === $awards[0]['display_name'] && ! str_contains( json_encode( $awards ), '@' ), 'The certificate list returned an e-mail address.' );

fwrite( STDOUT, "LMS people picker approval tests passed ({$passes} assertions).\n" );
