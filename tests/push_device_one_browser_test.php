<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
}
function esc_url_raw( string $url, array $protocols = [] ): string { return $url; }
function wp_parse_url( string $url, int $component = -1 ): mixed { return parse_url( $url, $component ); }
function sanitize_text_field( string $value ): string { return trim( $value ); }
function current_time( string $type, bool $gmt = false ): string { return gmdate( 'Y-m-d H:i:s' ); }
function maybe_serialize( mixed $data ): mixed { return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data; }
function maybe_unserialize( mixed $data ): mixed {
	return is_string( $data ) && 'b:0;' !== $data && false === @unserialize( $data ) ? $data : ( is_string( $data ) ? unserialize( $data ) : $data );
}

/** Usermeta in SQLite, so the holder lookup runs real SQL with LIKE. */
final class PushTestDatabase {
	public string $usermeta = 'wp_usermeta';
	public PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE wp_usermeta (umeta_id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, meta_key TEXT, meta_value TEXT)' );
	}

	public function prepare( string $query, mixed ...$args ): string {
		$index = 0;
		return preg_replace_callback( '/%[sd]/', function ( array $match ) use ( &$index, $args ): string {
			$value = $args[ $index++ ];
			return is_int( $value ) ? (string) $value : $this->pdo->quote( (string) $value );
		}, $query ) ?? '';
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function get_col( string $query ): array {
		return array_map( 'strval', $this->pdo->query( $query )->fetchAll( PDO::FETCH_COLUMN ) );
	}
}

$GLOBALS['wpdb'] = new PushTestDatabase();

function get_user_meta( int $user_id, string $key, bool $single = true ): mixed {
	$statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT meta_value FROM wp_usermeta WHERE user_id = ? AND meta_key = ?' );
	$statement->execute( [ $user_id, $key ] );
	$value = $statement->fetchColumn();
	return false === $value ? '' : maybe_unserialize( $value );
}

function update_user_meta( int $user_id, string $key, mixed $value ): bool {
	$pdo = $GLOBALS['wpdb']->pdo;
	$pdo->prepare( 'DELETE FROM wp_usermeta WHERE user_id = ? AND meta_key = ?' )->execute( [ $user_id, $key ] );
	$pdo->prepare( 'INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (?, ?, ?)' )->execute( [ $user_id, $key, maybe_serialize( $value ) ] );
	return true;
}

function delete_user_meta( int $user_id, string $key ): bool {
	$GLOBALS['wpdb']->pdo->prepare( 'DELETE FROM wp_usermeta WHERE user_id = ? AND meta_key = ?' )->execute( [ $user_id, $key ] );
	return true;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-push-device-service.php';

function push_test_assert( bool $condition, string $message ): void {
	$GLOBALS['push_test_assertions'] = ( $GLOBALS['push_test_assertions'] ?? 0 ) + 1;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function push_test_payload( string $endpoint ): array {
	return [
		'endpoint' => $endpoint,
		'keys' => [ 'p256dh' => str_repeat( 'B', 87 ), 'auth' => 'AuthKey1' ],
		'contentEncoding' => 'aes128gcm',
		'device_name' => 'Browser',
	];
}

/** The endpoints a person's account lists as devices. */
function push_test_endpoints( IARF_Push_Device_Service $service, int $user_id ): array {
	return array_values( array_map( static fn( array $device ): string => $device['provider'] . '|' . $device['id'], $service->list_devices( $user_id ) ) );
}

$service = new IARF_Push_Device_Service();
$browser = 'https://push.example.test/browser-one';
$other_browser = 'https://push.example.test/browser-two';
$third_browser = 'https://push.example.test/browser-three';

$first = $service->subscribe( 7, push_test_payload( $browser ) );
push_test_assert( is_array( $first ) && true === $first['success'], 'A member can register a browser.' );
$service->subscribe( 7, push_test_payload( $other_browser ) );
push_test_assert( 2 === count( $service->list_devices( 7 ) ), 'One member can register two browsers.' );

$taken = $service->subscribe( 8, push_test_payload( $browser ) );
push_test_assert( is_array( $taken ) && true === $taken['success'], 'A second member can register a browser that the first one used.' );
push_test_assert( 1 === count( $service->list_devices( 8 ) ), 'The second member has the shared browser.' );
push_test_assert( 1 === count( $service->list_devices( 7 ) ) && ! in_array( 'push.example.test|' . $service->list_devices( 8 )[0]['id'], push_test_endpoints( $service, 7 ), true ), 'The first member no longer receives alerts on the shared browser.' );
push_test_assert( 1 === count( $service->list_devices( 7 ) ) && substr( hash( 'sha256', $other_browser ), 0, 24 ) === $service->list_devices( 7 )[0]['id'], 'The first member keeps their other browser.' );

$service->subscribe( 8, push_test_payload( $third_browser ) );
push_test_assert( 1 === count( $service->list_devices( 7 ) ), 'A new browser of the second member does not touch the first member.' );

$service->subscribe( 7, push_test_payload( $other_browser ) );
push_test_assert( 1 === count( $service->list_devices( 7 ) ) && 2 === count( $service->list_devices( 8 ) ), 'Registering the same browser again on the same account keeps one device, and the other account keeps its two.' );

$third_account = $service->subscribe( 9, push_test_payload( $browser ) );
push_test_assert( is_array( $third_account ) && 1 === count( $service->list_devices( 9 ) ) && 1 === count( $service->list_devices( 8 ) ), 'Each later account takes the shared browser from the one before.' );

echo 'push_device_one_browser_test: passed ' . ( $GLOBALS['push_test_assertions'] ?? 0 ) . " assertions\n";
