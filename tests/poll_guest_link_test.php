<?php
/**
 * A guest's link to a poll works by its token alone. The words before the token are decoration: ASCII
 * letters and digits, short, and 'poll' when nothing is left. The lookup runs the real service code over a
 * SQLite copy of the poll table; the access check is stood in for, as it is not what this is about.
 */

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ );
}

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function __( string $text, string $domain = 'default' ): string {
    return $text;
}

function sanitize_text_field( $value ): string {
    return trim( strip_tags( (string) $value ) );
}

// The approximations WordPress's own functions are not under test for: the decoration only needs ASCII input here.
function sanitize_title( $title ): string {
    return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $title ) ), '-' );
}

function remove_accents( string $text ): string {
    return $text;
}

function get_current_user_id(): int {
    return 0;
}

function iarf_is_valid_iana_timezone( $timezone ): bool {
    return in_array( $timezone, DateTimeZone::listIdentifiers(), true );
}

function wp_kses_post( $value ): string {
    return (string) $value;
}

/** The fake $wpdb: the poll lookup, over SQLite. */
final class GuestLinkTestDb {
    public string $prefix = 'wp_';
    public PDO $pdo;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:' );
        $this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_polls (poll_id INTEGER PRIMARY KEY, title TEXT NOT NULL, slug TEXT NOT NULL, token TEXT NOT NULL)' );
    }

    /** Fills the %s and %d placeholders in order, as wpdb::prepare() does, quoting the values. */
    public function prepare( string $query, ...$args ): string {
        $position = 0;
        return preg_replace_callback(
            '/%([sd])/',
            function ( array $match ) use ( &$position, $args ): string {
                $value = $args[ $position++ ];
                return 'd' === $match[1] ? (string) (int) $value : $this->pdo->quote( (string) $value );
            },
            $query
        );
    }

    public function get_row( string $sql ) {
        $row = $this->pdo->query( $sql )->fetch( PDO::FETCH_OBJ );
        return false === $row ? null : $row;
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-polls-service.php';

/** The service with the access check stood in for: a poll found by its token is reported as found. */
final class GuestLinkTestService extends IARF_Polls_Service {
    public function get_scheduler_poll( $poll_id, $user_id = null, $participant_key = '', $public_token = '' ) {
        return [ 'poll_id' => (int) $poll_id ];
    }
}

$GLOBALS['guest_link_failures'] = [];
$GLOBALS['guest_link_checks'] = 0;

function guest_link_expect( bool $condition, string $label ): void {
    $GLOBALS['guest_link_checks']++;
    if ( ! $condition ) {
        $GLOBALS['guest_link_failures'][] = $label;
    }
}

/** The decoration for a title, or a marker when the service has no such rule, so that a check reports rather than stops. */
function slug_for_title( string $title ): string {
    return method_exists( IARF_Polls_Service::class, 'guest_slug_for_title' )
        ? IARF_Polls_Service::guest_slug_for_title( $title )
        : 'no decoration rule';
}

$db = new GuestLinkTestDb();
$GLOBALS['wpdb'] = $db;
$service = new GuestLinkTestService();

// The decoration: ASCII words joined by hyphens, 'poll' when no ASCII is left, and at most 60 characters.
guest_link_expect( 'board-dinner' === slug_for_title( 'Board dinner' ), 'a Latin title gives its words' );
guest_link_expect( 'poll' === slug_for_title( 'Ужин в субботу' ), 'a title in another script gives poll' );
guest_link_expect( '2027-dinner' === slug_for_title( 'Ужин 2027 dinner' ), 'ASCII words in a mixed title are kept' );
guest_link_expect( 'poll' === slug_for_title( '   ' ), 'a blank title gives poll' );
$long = slug_for_title( str_repeat( 'a very long title about the spring trip ', 5 ) );
guest_link_expect( strlen( $long ) <= 60 && 1 === preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $long ), 'a long title is short and has no stray hyphen' );

// A poll made with a meeting keeps to the same rule: a long title in another script fits the stored address.
$prepared = $service->prepare_scheduler_poll_data( [
    'title' => str_repeat( 'Встреча экуменического совета ', 4 ),
    'poll_options' => [ [ 'value' => '2027-02-01 10:00' ] ],
    'settings' => [ 'timezone' => 'Europe/Warsaw' ],
] );
guest_link_expect( ! is_wp_error( $prepared ) && 'poll' === $prepared['slug'], 'a poll made with a meeting has the same short decoration' );

// The token alone finds the poll, whatever the link says before it.
$db->pdo->exec( "INSERT INTO wp_iarf_polls (poll_id, title, slug, token) VALUES (5, 'Board dinner', 'board-dinner', 'Tok3nAlpha32')" );
$found = $service->get_public_scheduler_poll( 'anything-else', 'Tok3nAlpha32' );
guest_link_expect( ! is_wp_error( $found ) && 5 === $found['poll_id'], 'a guest link finds the poll by its token, whatever the decoration' );

// A link sent before the title changed still works after it.
$db->pdo->exec( "UPDATE wp_iarf_polls SET title = 'Spring trip', slug = 'spring-trip' WHERE poll_id = 5" );
$found = $service->get_public_scheduler_poll( 'board-dinner', 'Tok3nAlpha32' );
guest_link_expect( ! is_wp_error( $found ) && 5 === $found['poll_id'], 'a link sent before the title changed still works' );

$refused = $service->get_public_scheduler_poll( 'spring-trip', 'wrong-token' );
guest_link_expect( is_wp_error( $refused ) && 'poll_not_found' === $refused->get_error_code(), 'a wrong token finds nothing' );
$refused = $service->get_public_scheduler_poll( 'spring-trip', '' );
guest_link_expect( is_wp_error( $refused ) && 'poll_not_found' === $refused->get_error_code(), 'an empty token finds nothing' );

if ( ! empty( $GLOBALS['guest_link_failures'] ) ) {
    foreach ( $GLOBALS['guest_link_failures'] as $failure ) {
        fwrite( STDERR, "FAIL: {$failure}\n" );
    }
    exit( 1 );
}

echo "Poll guest link checks passed ({$GLOBALS['guest_link_checks']} assertions).\n";
