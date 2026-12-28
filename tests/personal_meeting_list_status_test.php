<?php
/**
 * The private meeting list shows an invitee only the meetings the invitee may open: scheduled and completed ones,
 * as get() and can_view() decide. The owner still sees every meeting they made. The list runs the real service
 * query against SQLite tables with the production column names; the migration and WordPress helpers are small stand-ins.
 */
declare( strict_types=1 );

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function absint( mixed $value ): int { return abs( (int) $value ); }
function get_current_user_id(): int { return 0; }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }

final class IARF_Personal_Meetings_Migration {
    public static function schema_ready(): bool { return true; }
    public static function tables(): array {
        return [
            'meetings'     => 'wp_iarf_personal_meetings',
            'participants' => 'wp_iarf_personal_meeting_participants',
            'artifacts'    => 'wp_iarf_personal_meeting_artifacts',
            'zoom_cleanup' => 'wp_iarf_personal_meeting_zoom_cleanup',
        ];
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-meetings-service.php';

/** The two tables the list reads, in SQLite, behind the prepare() and get_results() calls the service makes. */
final class Personal_List_WPDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    private PDO $pdo;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:' );
        $this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_personal_meetings (id INTEGER PRIMARY KEY, owner_user_id INTEGER, title TEXT, description TEXT, agenda TEXT, status TEXT, start_at TEXT, timezone TEXT, duration_minutes INTEGER, zoom_meeting_id TEXT, zoom_join_url TEXT, zoom_passcode TEXT, zoom_start_url TEXT, zoom_created INTEGER, zoom_effect_key TEXT, created_at TEXT, updated_at TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_personal_meeting_participants (id INTEGER PRIMARY KEY, meeting_id INTEGER, user_id INTEGER, status TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_iarf_personal_meeting_artifacts (id INTEGER PRIMARY KEY, meeting_id INTEGER, kind TEXT, title TEXT, provider TEXT, url TEXT, sort_order INTEGER)' );
    }

    public function prepare( string $query, mixed ...$args ): string {
        $index = 0;
        return (string) preg_replace_callback( '/%[ds]/', function ( array $match ) use ( &$index, $args ): string {
            $value = $args[ $index++ ];
            return '%d' === $match[0] ? (string) (int) $value : $this->pdo->quote( (string) $value );
        }, $query );
    }

    public function get_results( string $sql ): array {
        return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_OBJ );
    }

    public function get_row( string $sql ): ?object {
        return $this->pdo->query( $sql )->fetch( PDO::FETCH_OBJ ) ?: null;
    }

    public function get_var( string $sql ): mixed {
        $row = $this->pdo->query( $sql )->fetch( PDO::FETCH_NUM );
        return false === $row ? null : $row[0];
    }

    public function exec( string $sql ): void {
        $this->pdo->exec( $sql );
    }

    public function quote( string $value ): string {
        return $this->pdo->quote( $value );
    }
}

function personal_list_assert( bool $condition, string $message ): void {
    if ( $condition ) return;
    fwrite( STDERR, "FAIL personal meeting list: {$message}\n" );
    exit( 1 );
}

$db = new Personal_List_WPDB();
$GLOBALS['wpdb'] = $db;

// One meeting for each state, all made by member 1. Member 2 is invited to every one of them.
$states = [
    1 => [ 'scheduled', 'invited' ],
    2 => [ 'completed', 'accepted' ],
    3 => [ 'creating', 'invited' ],
    4 => [ 'deleting', 'accepted' ],
    5 => [ 'cleanup_pending', 'active' ],
    6 => [ 'scheduled', 'declined' ],
];
$start = gmdate( 'Y-m-d H:i:s', time() + 7 * 86400 );
foreach ( $states as $id => [ $status, $invitee_status ] ) {
    $db->exec( sprintf(
        "INSERT INTO wp_iarf_personal_meetings (id, owner_user_id, title, description, agenda, status, start_at, timezone, duration_minutes, zoom_meeting_id, zoom_join_url, zoom_passcode, zoom_start_url, zoom_created, zoom_effect_key, created_at, updated_at) VALUES (%d, 1, 'Meeting %d', '', '', %s, '%s', 'UTC', 60, '', 'https://zoom.example/j/%d', 'pass%d', '', 0, NULL, '%s', '%s')",
        $id, $id, $db->quote( $status ), $start, $id, $id, $start, $start
    ) );
    $db->exec( sprintf(
        "INSERT INTO wp_iarf_personal_meeting_participants (meeting_id, user_id, status) VALUES (%d, 2, %s)",
        $id, $db->quote( $invitee_status )
    ) );
}

$service = new IARF_Personal_Meetings_Service();
$ids = static fn( array $rows ): array => array_map( static fn( array $row ): int => (int) $row['id'], $rows );

$invitee = $ids( $service->list_for_actor( 2 ) );
sort( $invitee );
personal_list_assert( [ 1, 2 ] === $invitee, 'an invitee sees only the scheduled and completed meetings, got ' . implode( ',', $invitee ) );

$owner = $ids( $service->list_for_actor( 1 ) );
sort( $owner );
personal_list_assert( [ 1, 2, 3, 4, 5, 6 ] === $owner, 'the owner still sees every meeting they made, got ' . implode( ',', $owner ) );

// The invitee's list and get() agree: a meeting the list hides is one get() refuses.
foreach ( [ 3, 4, 5, 6 ] as $hidden ) {
    $answer = $service->get( $hidden, 2 );
    personal_list_assert( is_wp_error( $answer ), "get() refuses meeting {$hidden} to the invitee, as the list does" );
}

echo "PASS personal meeting list status\n";
