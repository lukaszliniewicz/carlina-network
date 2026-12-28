<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

// Reading a conversation. The thread GET marks it read only when it is not asked not to, and the
// read route marks it for a participant who has it in view. The real service and controller run
// over a small wpdb and WordPress stand-in.

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
	public function __construct(
		private string $code,
		private string $message,
		private array $data = []
	) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_data(): array { return $this->data; }
}

function current_time( string $type, bool $gmt = false ): string {
	return $GLOBALS['thread_read_now'];
}
function get_current_user_id(): int {
	return $GLOBALS['thread_read_actor'];
}
function delete_user_meta( int $user_id, string $key ): bool {
	$GLOBALS['thread_read_meta_deleted'][] = $user_id . ':' . $key;
	return true;
}
function iarf_publish_socket_event( string $event, array $payload ): void {
	$GLOBALS['thread_read_events'][] = [ $event, $payload ];
}
function iarf_chat_user_can_access_thread( int $user_id, int $thread_id ): bool {
	return isset( $GLOBALS['thread_read_participants'][ $thread_id ][ $user_id ] );
}
function apply_filters( string $tag, $value ) {
	return $value;
}
function get_userdata( int $id ) {
	return (object) [ 'ID' => $id, 'display_name' => 'Member ' . $id, 'user_nicename' => 'member-' . $id ];
}
function get_avatar_url( int $id ): string {
	if ( [] === IARF_User_Avatar_Media_Service::$primed ) {
		$GLOBALS['unprimed_avatar_reads'][] = $id;
	}
	return 'https://example.test/avatar-' . $id . '.png';
}
/** Records each pass that primes the pictures of a set of members, as the media service does. */
final class IARF_User_Avatar_Media_Service {
	public static array $primed = [];
	public static function prime_user_avatars( $user_ids, $profiles = [ 'thumb' ] ): void {
		self::$primed[] = array_values( array_map( 'intval', (array) $user_ids ) );
	}
}

final class Thread_Read_Query {
	public function __construct( public string $sql, public array $args ) {}
}

final class Thread_Read_WPDB {
	public string $prefix = 'wp_';

	public function prepare( string $sql, ...$args ): Thread_Read_Query {
		return new Thread_Read_Query( $sql, $args );
	}

	public function get_var( $query ) {
		if ( str_contains( $query->sql, 'SELECT unread_count' ) ) {
			[ $thread_id, $user_id ] = $query->args;
			return $GLOBALS['thread_read_participants'][ $thread_id ][ $user_id ]['unread_count'] ?? null;
		}
		return null;
	}

	public function get_results( $query ): array {
		if ( str_contains( $query->sql, 'SELECT user_id, last_read_at' ) ) {
			$thread_id = (int) $query->args[0];
			$rows      = [];
			foreach ( $GLOBALS['thread_read_participants'][ $thread_id ] ?? [] as $user_id => $row ) {
				$rows[] = (object) [ 'user_id' => $user_id, 'last_read_at' => $row['last_read_at'] ];
			}
			return $rows;
		}
		return [];
	}

	public function get_row( $query ) {
		if ( str_contains( $query->sql, 'SELECT subject, type' ) ) {
			return (object) [ 'subject' => 'Plans', 'type' => 'private' ];
		}
		return null;
	}

	public function update( string $table, array $data, array $where ): int {
		if ( ! str_contains( $table, 'iarf_chat_participants' ) ) {
			return 0;
		}
		$thread_id = (int) $where['thread_id'];
		$user_id   = (int) $where['user_id'];
		$GLOBALS['thread_read_participants'][ $thread_id ][ $user_id ] = array_merge(
			$GLOBALS['thread_read_participants'][ $thread_id ][ $user_id ] ?? [],
			$data
		);
		return 1;
	}
}

final class Thread_Read_Request implements ArrayAccess {
	public function __construct( private array $params ) {}
	public function get_param( string $name ) {
		return $this->params[ $name ] ?? null;
	}
	public function offsetExists( mixed $offset ): bool { return isset( $this->params[ $offset ] ); }
	public function offsetGet( mixed $offset ): mixed { return $this->params[ $offset ] ?? null; }
	public function offsetSet( mixed $offset, mixed $value ): void {}
	public function offsetUnset( mixed $offset ): void {}
}

$GLOBALS['wpdb'] = new Thread_Read_WPDB();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-messaging-controller.php';

$assertions = 0;
function assert_same( $expected, $actual, string $message ): void {
	global $assertions;
	$assertions++;
	if ( $expected !== $actual ) {
		fwrite( STDERR, 'FAIL: ' . $message . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ")\n" );
		exit( 1 );
	}
}

function reset_read_state( int $actor ): void {
	$GLOBALS['thread_read_now']         = '2026-12-25 10:00:00';
	$GLOBALS['thread_read_actor']       = $actor;
	$GLOBALS['thread_read_events']      = [];
	$GLOBALS['thread_read_meta_deleted'] = [];
	$GLOBALS['thread_read_participants'] = [
		12 => [
			7 => [ 'unread_count' => 2, 'last_read_at' => '2026-12-24 08:00:00', 'is_deleted' => 0 ],
			8 => [ 'unread_count' => 0, 'last_read_at' => '2026-12-25 09:00:00', 'is_deleted' => 0 ],
		],
	];
}

function participant( int $thread_id, int $user_id ): array {
	return $GLOBALS['thread_read_participants'][ $thread_id ][ $user_id ];
}

$service    = new IARF_Messaging_Service();
$controller = new IARF_Messaging_Controller( $service );

// 1. The app's GET with mark_read=0 reads the thread and leaves it unread for its member.
reset_read_state( 7 );
$thread = $controller->get_single_thread( new Thread_Read_Request( [ 'id' => 12, 'mark_read' => '0' ] ) );
assert_same( 12, $thread['id'], 'the thread still loads when it is not marked read' );
assert_same( 2, participant( 12, 7 )['unread_count'], 'a GET with mark_read=0 keeps the unread count' );
assert_same( '2026-12-24 08:00:00', participant( 12, 7 )['last_read_at'], 'a GET with mark_read=0 keeps the read time' );
assert_same( [], $GLOBALS['thread_read_events'], 'a GET with mark_read=0 sends no read receipt' );
assert_same( [], $GLOBALS['thread_read_meta_deleted'], 'a GET with mark_read=0 keeps the email cooldown' );

// 2. Without the argument (older tabs and the MCP tool) the GET still marks the thread read.
reset_read_state( 7 );
$controller->get_single_thread( new Thread_Read_Request( [ 'id' => 12 ] ) );
assert_same( 0, participant( 12, 7 )['unread_count'], 'a GET without the argument clears the unread count' );
assert_same( '2026-12-25 10:00:00', participant( 12, 7 )['last_read_at'], 'a GET without the argument sets the read time' );
assert_same( [ [ 'message_read', [ 'thread_id' => 12, 'user_id' => 7, 'time' => $GLOBALS['thread_read_events'][0][1]['time'], 'recipients' => [ 7 ] ] ] ], $GLOBALS['thread_read_events'], 'a GET without the argument sends one read receipt' );
assert_same( [ '7:iarf_chat_cooldown_12', '7:iarf_chat_last_notified_msg_12' ], $GLOBALS['thread_read_meta_deleted'], 'a GET without the argument clears the email cooldown' );

// 3. An older page never marks anything read, whatever the argument says.
reset_read_state( 7 );
$controller->get_single_thread( new Thread_Read_Request( [ 'id' => 12, 'before_id' => 20 ] ) );
assert_same( 2, participant( 12, 7 )['unread_count'], 'an older page leaves the unread count alone' );

// 4. The read route marks the conversation read for a participant who has it in view.
reset_read_state( 7 );
assert_same( true, method_exists( $controller, 'mark_thread_read' ), 'the controller has a read route callback' );
$result = $controller->mark_thread_read( new Thread_Read_Request( [ 'id' => 12 ] ) );
assert_same( [ 'success' => true, 'thread_id' => 12 ], $result, 'the read route confirms the thread' );
assert_same( 0, participant( 12, 7 )['unread_count'], 'the read route clears the unread count' );
assert_same( '2026-12-25 10:00:00', participant( 12, 7 )['last_read_at'], 'the read route sets the read time' );
assert_same( 1, count( $GLOBALS['thread_read_events'] ), 'the read route sends one read receipt' );

// 5. A member who is not in the conversation is refused, and nothing changes.
reset_read_state( 99 );
$refused = $controller->mark_thread_read( new Thread_Read_Request( [ 'id' => 12 ] ) );
assert_same( true, $refused instanceof WP_Error, 'the read route refuses a non-participant' );
assert_same( [ 'status' => 404 ], $refused->get_error_data(), 'the refusal is the same 404 the thread GET gives' );
assert_same( 2, participant( 12, 7 )['unread_count'], 'a refused read leaves the participant unread count alone' );
assert_same( [], $GLOBALS['thread_read_events'], 'a refused read sends no receipt' );

// 6. Read receipts. A read time reaches a member only when both members send receipts; a member who sends none sees none.
// The stub stands in for the preference, which is read from the member's stored record.
function iarf_member_sends_read_receipts( int $user_id ): bool {
	return ! in_array( $user_id, $GLOBALS['thread_read_receipts_off'] ?? [], true );
}
function receipt_for( array $thread, int $user_id ): ?string {
	foreach ( $thread['recipients'] as $recipient ) {
		if ( (int) $recipient['user_id'] === $user_id ) return $recipient['last_read_at'];
	}
	return null;
}
$not_read = '1970-01-01T00:00:00Z';
$member_eight_read = gmdate( 'c', strtotime( '2026-12-25 09:00:00' ) );
$member_seven_read = gmdate( 'c', strtotime( '2026-12-24 08:00:00' ) );

$GLOBALS['thread_read_receipts_off'] = [];
reset_read_state( 7 );
$thread = $controller->get_single_thread( new Thread_Read_Request( [ 'id' => 12, 'mark_read' => '0' ] ) );
assert_same( $member_eight_read, receipt_for( $thread, 8 ), 'with both members sending receipts the reader sees the other member\'s read time' );

$GLOBALS['thread_read_receipts_off'] = [ 8 ];
reset_read_state( 7 );
$thread = $controller->get_single_thread( new Thread_Read_Request( [ 'id' => 12, 'mark_read' => '0' ] ) );
assert_same( $not_read, receipt_for( $thread, 8 ), 'a member who turned receipts off does not give the reader their read time' );

$GLOBALS['thread_read_receipts_off'] = [ 7 ];
reset_read_state( 7 );
$thread = $controller->get_single_thread( new Thread_Read_Request( [ 'id' => 12, 'mark_read' => '0' ] ) );
assert_same( $not_read, receipt_for( $thread, 8 ), 'a reader who sends no receipts sees none of the others\' read times' );
assert_same( $member_seven_read, receipt_for( $thread, 7 ), 'a reader who sends no receipts still gets their own read time' );

reset_read_state( 7 );
$controller->get_single_thread( new Thread_Read_Request( [ 'id' => 12 ] ) );
assert_same( 0, participant( 12, 7 )['unread_count'], 'with receipts off a member\'s own unread count still clears when they read' );

$GLOBALS['thread_read_receipts_off'] = [];

// 9. The open thread primes every member's picture in one pass, before any picture is read.
IARF_User_Avatar_Media_Service::$primed = [];
$GLOBALS['unprimed_avatar_reads'] = [];
$thread = $controller->get_single_thread( new Thread_Read_Request( [ 'id' => 12, 'mark_read' => '0' ] ) );
assert_same( [ array_column( $thread['recipients'], 'user_id' ) ], IARF_User_Avatar_Media_Service::$primed, 'the open thread primes the pictures of all its members in one pass' );
assert_same( [], $GLOBALS['unprimed_avatar_reads'], 'no picture of the open thread is read before the pass' );

echo 'messaging thread read: ' . $assertions . " assertions passed\n";
