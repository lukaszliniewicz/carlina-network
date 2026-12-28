<?php
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $message;
		private $data;
		public function __construct( string $code = '', string $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $value, $flags, $depth ); }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int { return (int) ( $GLOBALS['directory_settings_actor_id'] ?? 25 ); }
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $name, $default = false ) { return $GLOBALS['directory_settings_options'][ $name ] ?? $default; }
}
if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( string $tag, $callback = false ) { return empty( $GLOBALS['directory_settings_filters'][ $tag ] ) ? false : 10; }
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $tag, $callback, int $priority = 10, int $accepted_args = 1 ): bool { $GLOBALS['directory_settings_filters'][ $tag ][] = $callback; return true; }
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $tag, $value, ...$args ) { foreach ( $GLOBALS['directory_settings_filters'][ $tag ] ?? [] as $callback ) { $value = $callback( $value, ...$args ); } return $value; }
}
if ( ! function_exists( 'bp_get_member_types' ) ) {
	function bp_get_member_types( array $args = [], string $output = 'names' ) { return $GLOBALS['directory_settings_native_types'] ?? []; }
}

require_once dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/directory/class-directory-configuration.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/directory/class-directory-schema.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-presets.php';
require_once __DIR__ . '/example-profile-preset.php';
add_filter( IARF_Profile_Presets::FILTER, [ Example_Profile_Preset::class, 'answer' ], 10, 2 );
require_once dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/services/class-request-idempotency-store.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/directory/class-directory-settings-service.php';

final class Directory_Settings_Config_Store_Fixture {
	public array $configuration;
	public int $write_count = 0;
	public int $read_count = 0;
	public bool $write_fails_before_effect = false;
	public bool $write_fails_after_effect = false;
	public bool $read_fails_after_write = false;

	public function __construct( array $configuration ) { $this->configuration = $configuration; }

	public function read(): array {
		++$this->read_count;
		if ( $this->read_fails_after_write && $this->write_count > 0 ) {
			return [ 'ok' => false, 'status' => 503, 'error_code' => 'fixture_read_failed' ];
		}
		$raw = json_encode( $this->configuration, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$raw = is_string( $raw ) ? $raw : '';
		return [
			'ok' => true,
			'exists' => true,
			'raw' => $raw,
			'configuration' => $this->configuration,
			'revision' => hash( 'sha256', $raw ),
			'status' => 200,
			'errors' => [],
			'error_code' => null,
		];
	}

	public function validate( array $configuration ): array {
		return 3 === ( $configuration['schema_version'] ?? null ) && isset( $configuration['registration'] ) ? [] : [ 'configuration' => 'invalid' ];
	}

	public function write( array $snapshot, array $configuration ): array {
		$current = $this->read();
		if ( empty( $current['ok'] ) || ! hash_equals( $snapshot['revision'], $current['revision'] ) ) {
			return [ 'ok' => false, 'status' => 409, 'error_code' => 'fixture_conflict', 'snapshot' => null ];
		}
		if ( $this->write_fails_before_effect ) {
			return [ 'ok' => false, 'status' => 503, 'error_code' => 'fixture_write_failed', 'snapshot' => null ];
		}
		$this->configuration = $configuration;
		++$this->write_count;
		if ( $this->write_fails_after_effect ) {
			return [ 'ok' => false, 'status' => 503, 'error_code' => 'fixture_write_uncertain', 'snapshot' => null ];
		}
		return [ 'ok' => true, 'status' => 200, 'snapshot' => $this->read() ];
	}
}

final class Directory_Settings_Catalogue_Fixture {
	private Directory_Settings_Config_Store_Fixture $store;
	public array $fields;
	public string $native_signature;
	public string $catalogue_revision;
	public function __construct( Directory_Settings_Config_Store_Fixture $store, array $fields = [] ) {
		$this->store = $store;
		$this->fields = $fields;
		$this->native_signature = hash( 'sha256', 'directory-settings-native' );
		$this->catalogue_revision = hash( 'sha256', 'directory-settings-catalogue' );
	}
	public function snapshot(): array {
		$stored = $this->store->read();
		return [
			'configuration_revision' => $stored['revision'],
			'native_signature' => $this->native_signature,
			'catalogue_revision' => $this->catalogue_revision,
			'fields' => $this->fields,
		];
	}
}

final class Directory_Settings_Idempotency_Store_Fixture {
	private array $records = [];
	private int $next_id = 1;
	public int $release_count = 0;
	public int $ambiguous_count = 0;
	public bool $complete_fails = false;
	public bool $checkpoint_fails = false;

	public function claim( $actor_id, $operation, $key, array $payload ) {
		$identity = (int) $actor_id . '|' . (string) $operation . '|' . hash( 'sha256', (string) $key );
		$payload_hash = IARF_Request_Idempotency_Store::payload_hash( $payload );
		if ( isset( $this->records[ $identity ] ) ) {
			$record = $this->records[ $identity ];
			if ( ! hash_equals( $record['payload_hash'], $payload_hash ) ) {
				return new WP_Error( 'idempotency_conflict', 'This idempotency key was already used with different input.', [ 'status' => 409 ] );
			}
			if ( 'completed' === $record['state'] ) {
				return new IARF_Request_Idempotency_Claim( $record['id'], $actor_id, $operation, hash( 'sha256', (string) $key ), '', false, $record['response'], 200, 'completed' );
			}
			return new WP_Error( 'idempotency_in_progress', 'Equivalent request is in progress.', [ 'status' => 409 ] );
		}
		$id = $this->next_id++;
		$this->records[ $identity ] = [ 'id' => $id, 'payload_hash' => $payload_hash, 'state' => 'processing', 'response' => null ];
		return new IARF_Request_Idempotency_Claim( $id, $actor_id, $operation, hash( 'sha256', (string) $key ), 'fixture-token-' . $id, true );
	}

	public function complete( IARF_Request_Idempotency_Claim $claim, array $response, $http_status = 200 ): bool {
		if ( $this->complete_fails ) return false;
		$record = $this->record_by_id( $claim->id() );
		if ( null === $record ) return false;
		$record['state'] = 'completed';
		$record['response'] = $response;
		$this->save_record( $claim->id(), $record );
		return true;
	}

	public function checkpoint( IARF_Request_Idempotency_Claim $claim, array $response, $http_status = 200 ): bool {
		if ( $this->checkpoint_fails ) return false;
		return true;
	}

	public function replay( IARF_Request_Idempotency_Claim $claim ): array {
		$response = (array) $claim->response();
		$response['idempotency_replay'] = true;
		$response['replayed'] = true;
		return $response;
	}

	public function release_without_effects( IARF_Request_Idempotency_Claim $claim ): bool {
		++$this->release_count;
		$this->delete_record( $claim->id() );
		return true;
	}

	public function release( IARF_Request_Idempotency_Claim $claim ): bool { return $this->release_without_effects( $claim ); }
	public function mark_ambiguous( IARF_Request_Idempotency_Claim $claim ): bool { ++$this->ambiguous_count; return true; }
	public function record_state_for_latest(): ?string { $record = end( $this->records ); return is_array( $record ) ? $record['state'] : null; }

	private function record_by_id( int $id ): ?array {
		foreach ( $this->records as $record ) if ( $record['id'] === $id ) return $record;
		return null;
	}
	private function save_record( int $id, array $updated ): void {
		foreach ( $this->records as $identity => $record ) if ( $record['id'] === $id ) $this->records[ $identity ] = $updated;
	}
	private function delete_record( int $id ): void {
		foreach ( $this->records as $identity => $record ) if ( $record['id'] === $id ) unset( $this->records[ $identity ] );
	}
}

function directory_settings_test_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL directory settings service: {$message}\n" );
		exit( 1 );
	}
}

function directory_settings_test_error( $result, string $expected_code, string $message ): void {
	directory_settings_test_check( is_wp_error( $result ), $message . ' (expected WP_Error)' );
	directory_settings_test_check( $expected_code === $result->get_error_code(), $message . ' (unexpected error code)' );
}

function directory_settings_test_field( string $key = 'profile.country', string $role = 'country' ): array {
	return [
		'field_key' => $key,
		'name' => 'Country',
		'kind' => 'single_choice',
		'choices' => [ [ 'value' => 'PL', 'label' => 'Poland' ], [ 'value' => 'NL', 'label' => 'Netherlands' ] ],
		'policy' => [ 'enabled' => true, 'archived' => false, 'retired_choices' => [] ],
		'visibility' => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
		'member_types' => [],
		'source' => [ 'provider' => 'buddypress', 'field_id' => 101 ],
		'semantic_role' => $role,
	];
}

function directory_settings_test_configuration(): array {
	return [
		'schema_version' => 2,
		'bindings' => [],
		'policies' => [],
		'registration' => [ 'draft' => null, 'active_revision' => null, 'enabled' => false ],
	];
}

function directory_settings_test_service( ?array $configuration = null, ?Directory_Settings_Config_Store_Fixture &$store = null, ?Directory_Settings_Catalogue_Fixture &$catalogue = null, ?Directory_Settings_Idempotency_Store_Fixture &$idempotency = null, array $fields = [] ): IARF_Directory_Settings_Service {
	$store = new Directory_Settings_Config_Store_Fixture( $configuration ?? directory_settings_test_configuration() );
	$catalogue = new Directory_Settings_Catalogue_Fixture( $store, $fields );
	$idempotency = new Directory_Settings_Idempotency_Store_Fixture();
	return new IARF_Directory_Settings_Service( $store, $catalogue, [], $idempotency );
}
