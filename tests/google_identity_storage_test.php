<?php
declare( strict_types = 1 );

/** Synthetic SQL/CAS/crypto and fixed-provider boundary witnesses; no network/mail. */
final class WP_Error {
	public function __construct( private string $code, private string $message, private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
}
define( 'ARRAY_A', 'ARRAY_A' );
function dbDelta( $sql ): void { $GLOBALS['identity_schema_sql'] = $sql; }
function wp_cache_delete( $name, $group ): void {}
function get_option( string $name, $default = false ) { return $GLOBALS['identity_options'][ $name ] ?? $default; }
function update_option( string $name, $value, $autoload = null ): bool { $GLOBALS['identity_options'][ $name ] = $value; return true; }
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! function_exists( 'iarf_network_name' ) ) { eval( "function iarf_network_name(): string { return 'IARF Network'; }" ); }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-schema-version.php';
if ( ! function_exists( 'wp_salt' ) ) { function wp_salt( $scheme ): string { return str_repeat( 'synthetic-salt-', 8 ); } }
$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/';
foreach ( [ 'google-identity-configuration', 'google-identity-transaction-store', 'external-identity-repository', 'google-oauth-provider', 'google-email-challenge-limiter', 'google-identity-issuance-limiter' ] as $file ) { require $root . 'class-' . $file . '.php'; }
$passes = 0;
function identity_assert( bool $ok, string $message ): void { global $passes; if ( ! $ok ) { throw new RuntimeException( $message ); } ++$passes; }
function identity_error( mixed $result, string $code ): bool { return $result instanceof WP_Error && $result->get_error_code() === $code; }
final class IdentityOptionsFixture {
	public string $options = 'wp_options'; public string $prefix = 'wp_'; public string $last_error = ''; public array $rows = []; public array $bindings = []; public array $autoload = []; public bool $suppressed = false; public int $calls = 0; public $before_cas = null; public bool $fail_readback = false; public string $engine = 'InnoDB'; public string $subject_type = 'varbinary(255)'; public bool $unique_indexes = true;
	public static array $held_locks = [];
	private static int $next_connection = 100;
	public int $connection_id;
	public bool $deny_locks = false;
	public bool $unsupported_locks = false; public bool $single_lock_engine = false;
	public bool $fail_release = false;
	public array $lock_events = [];
	public $after_get_lock = null;
	public function __construct() { $this->connection_id = ++self::$next_connection; }
	public function prepare( string $sql, ...$args ): string { return json_encode( [ $sql, $args ], JSON_THROW_ON_ERROR ); }
	public function suppress_errors( bool $next ): bool { $old = $this->suppressed; $this->suppressed = $next; return $old; }
	public function get_var( string $prepared ): mixed {
		++$this->calls;
		if ( 'SELECT CONNECTION_ID()' === $prepared ) { return $this->connection_id; }
		[ $sql, $args ] = json_decode( $prepared, true );
		if ( str_contains( $sql, 'GET_LOCK' ) ) {
			$this->lock_events[] = [ 'acquire', $args[0] ];
			if ( $this->unsupported_locks ) { $this->last_error = 'synthetic unavailable lock'; return null; }
			if ( $this->deny_locks || ( isset( self::$held_locks[ $args[0] ] ) && self::$held_locks[ $args[0] ] !== $this->connection_id ) ) { return 0; }
			if ( $this->single_lock_engine ) { foreach ( self::$held_locks as $key => $owner ) { if ( $owner === $this->connection_id ) { unset( self::$held_locks[ $key ] ); } } }
			self::$held_locks[ $args[0] ] = $this->connection_id;
			if ( null !== $this->after_get_lock && ! str_starts_with( $args[0], 'iarf_gid_probe_' ) ) { $callback = $this->after_get_lock; $this->after_get_lock = null; $callback(); }
			return 1;
		}
		if ( str_contains( $sql, 'IS_USED_LOCK' ) ) { return self::$held_locks[ $args[0] ] ?? null; }
		if ( str_contains( $sql, 'RELEASE_LOCK' ) ) { $this->lock_events[] = [ 'release', $args[0] ]; if ( $this->fail_release || ( self::$held_locks[ $args[0] ] ?? null ) !== $this->connection_id ) { return 0; } unset( self::$held_locks[ $args[0] ] ); return 1; }
		if ( $this->fail_readback ) { $this->fail_readback = false; $this->last_error = 'synthetic failure'; return null; }
		return $this->rows[ $args[0] ] ?? null;
	}
	public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4'; }
	public function get_row( string $prepared, $output = null ): array { ++$this->calls; return [ 'Engine' => $this->engine ]; }
	public function get_results( string $prepared, $output = null ): array {
		if ( str_starts_with( $prepared, 'SHOW FULL COLUMNS' ) ) { ++$this->calls; $types = [ 'user_id' => 'bigint(20) unsigned', 'issuer' => 'varbinary(255)', 'subject' => $this->subject_type, 'linked_at' => 'datetime', 'email_authority' => 'varchar(24)' ]; $rows = []; foreach ( $types as $field => $type ) { $rows[] = [ 'Field' => $field, 'Type' => $type ]; } return $rows; }
		if ( str_starts_with( $prepared, 'SHOW INDEX' ) ) { ++$this->calls; $rows = []; foreach ( [ 'issuer_subject' => [ 'issuer', 'subject' ], 'user_issuer' => [ 'user_id', 'issuer' ] ] as $key => $columns ) { foreach ( $columns as $i => $column ) { $rows[] = [ 'Non_unique' => $this->unique_indexes ? 0 : 1, 'Sub_part' => null, 'Key_name' => $key, 'Seq_in_index' => $i + 1, 'Column_name' => $column ]; } } return $rows; }
		++$this->calls; [ $sql, $args ] = json_decode( $prepared, true );
		if ( str_contains( $sql, 'external_identities' ) ) { return array_values( array_filter( $this->bindings, static fn( $row ) => str_contains( $sql, 'WHERE user_id' ) ? $row['user_id'] === $args[0] && $row['issuer'] === $args[1] : $row['issuer'] === $args[0] && $row['subject'] === $args[1] ) ); }
		$rows = []; $names = array_keys( $this->rows ); sort( $names ); foreach ( $names as $name ) { if ( $name > $args[1] && ( str_contains( $sql, 'REGEXP' ) ? 1 === preg_match( '/' . $args[0] . '/D', $name ) : str_starts_with( $name, 'iarf_google_tx_v1_' ) ) && count( $rows ) < $args[2] ) { $rows[] = [ 'option_name' => $name, 'option_value' => $this->rows[ $name ] ]; } } return $rows;
	}
	public function esc_like( string $value ): string { return $value; }
	public function query( string $prepared ): int|false {
		++$this->calls; [ $sql, $a ] = json_decode( $prepared, true );
		if ( str_contains( $sql, 'external_identities' ) ) {
			if ( str_starts_with( $sql, 'INSERT' ) ) { foreach ( $this->bindings as $row ) { if ( $row['issuer'] === $a[1] && ( $row['subject'] === $a[2] || $row['user_id'] === $a[0] ) ) { return 0; } } $this->bindings[] = [ 'user_id' => $a[0], 'issuer' => $a[1], 'subject' => $a[2], 'linked_at' => $a[3], 'email_authority' => $a[4] ]; return 1; }
			$count = count( $this->bindings ); $this->bindings = array_values( array_filter( $this->bindings, static fn( $r ) => ! ( $r['user_id'] === $a[0] && $r['issuer'] === $a[1] && $r['subject'] === $a[2] ) ) ); return $count - count( $this->bindings );
		}
		if ( str_starts_with( $sql, 'INSERT' ) ) { if ( isset( $this->rows[ $a[0] ] ) ) { return 0; } $this->rows[ $a[0] ] = $a[1]; $this->autoload[ $a[0] ] = 'no'; return 1; }
		if ( null !== $this->before_cas ) { $callback = $this->before_cas; $this->before_cas = null; $callback( $this ); }
		if ( str_starts_with( $sql, 'UPDATE' ) ) { if ( ( $this->rows[ $a[1] ] ?? null ) !== $a[2] ) { return 0; } $this->rows[ $a[1] ] = $a[0]; return 1; }
		if ( ( $this->rows[ $a[0] ] ?? null ) !== $a[1] ) { return 0; } unset( $this->rows[ $a[0] ] ); return 1;
	}
}
$settings = IARF_Google_Identity_Configuration::defaults();
$credentials = [ 'client_id' => 'synthetic-client', 'client_secret' => 'synthetic-private-secret' ];
$urls = [ 'site' => 'https://example.test/', 'start' => 'https://example.test/wp-json/iarf/v1/identity/google/start', 'callback' => 'https://example.test/wp-json/iarf/v1/identity/google/callback' ];
$config = new IARF_Google_Identity_Configuration( static fn() => $GLOBALS['settings'], static fn() => $GLOBALS['credentials'], static fn() => $GLOBALS['urls'], static fn() => '' );
identity_assert( ! $config->read()['enabled'] && $config->read()['configured'], 'Existing installations remain disabled even with credentials.' );
identity_assert( ! str_contains( json_encode( $config->read() ), $credentials['client_secret'] ), 'Public status excludes client secret.' );
$settings['enabled'] = true; identity_assert( $config->read()['enabled'], 'Configured HTTPS can opt in.' );
$urls['callback'] = 'https://elsewhere.test/callback'; identity_assert( ! $config->read()['enabled'], 'Cross-origin callback cannot enable provider.' );
$urls = array_map( static fn( $s ) => str_replace( 'https://example.test', 'http://example.test', $s ), $urls ); $urls['callback'] = 'http://example.test/callback'; identity_assert( ! $config->read()['enabled'], 'Remote HTTP cannot enable provider.' );
$urls = array_map( static fn( $s ) => str_replace( 'http://example.test', 'http://localhost', $s ), $urls ); identity_assert( $config->read()['enabled'], 'Literal localhost development exception.' );
$urls = [ 'site' => 'https://example.test/', 'start' => 'https://example.test/start', 'callback' => 'https://example.test/callback' ];
$settings['required_fields'] = [ 'profile.name', 'profile.name' ]; identity_assert( $config->read() instanceof WP_Error, 'Duplicate required keys fail closed.' ); $settings['required_fields'] = [];
identity_assert( IARF_Google_Identity_Configuration::validate_settings( $settings ) === $settings && IARF_Google_Identity_Configuration::validate_settings( $settings + [ 'secret' => 'forged' ] ) instanceof WP_Error, 'Pure exact-option validation excludes credential and unknown fields.' );
$json_config = new IARF_Google_Identity_Configuration( static fn() => json_encode( $GLOBALS['settings'] ), static fn() => $GLOBALS['credentials'], static fn() => $GLOBALS['urls'], static fn() => '' );
identity_assert( $json_config->read() === $config->read(), 'JSON public option reads match legacy arrays without migration.' );
$db = new IdentityOptionsFixture(); $now = 1000; $secret = IARF_Google_Identity_Transaction_Store::random();
$store = new IARF_Google_Identity_Transaction_Store( $db, static fn() => str_repeat( 'fixture-salt-', 8 ), static fn() => $GLOBALS['now'] );
identity_assert( 0 === $db->calls, 'Transaction construction performs no I/O.' );
$payload = [ 'phase' => 'authorization', 'browser_secret_hash' => hash( 'sha256', $secret ), 'verifier' => 'PRIVATE-VERIFIER', 'password' => 'PRIVATE-PASSWORD', 'nonce' => 'PRIVATE-NONCE' ];
$tx = $store->create( $payload, 600 ); identity_assert( is_array( $tx ), 'Create encrypted state.' );
$name = array_key_first( $db->rows ); $raw = $db->rows[ $name ];
identity_assert( ! str_contains( $name, $tx['id'] ) && ! str_contains( $raw, 'PRIVATE' ) && 'no' === $db->autoload[ $name ], 'Private values encrypted, handle hash only, non-autoloaded.' );
identity_assert( $store->read( $tx['id'], $secret )['verifier'] === 'PRIVATE-VERIFIER', 'Bound ciphertext round trip.' );
identity_assert( identity_error( $store->read( $tx['id'], IARF_Google_Identity_Transaction_Store::random() ), 'google_identity_transaction_invalid' ), 'Wrong browser rejected.' );
$payload['phase'] = 'exchanging'; $next = $store->replace( $tx['id'], $secret, $tx['revision'], $payload, 600 );
identity_assert( is_array( $next ) && $next['revision'] !== $tx['revision'], 'CAS creates fresh revision.' );
identity_assert( identity_error( $store->replace( $tx['id'], $secret, $tx['revision'], $payload, 600 ), 'google_identity_conflict' ), 'Callback replay cannot reacquire exchange phase.' );
$db->before_cas = static function( $db ) use ( $name ) { $db->rows[ $name ] .= 'tampered'; };
identity_assert( identity_error( $store->replace( $tx['id'], $secret, $next['revision'], $payload, 600 ), 'google_identity_conflict' ), 'Raw-value race rejects before write.' );
identity_assert( identity_error( $store->read( $tx['id'], $secret ), 'google_identity_transaction_invalid' ), 'Ciphertext tamper rejected.' );
$db->rows[ $name ] = $raw; $now = 1600; identity_assert( identity_error( $store->read( $tx['id'], $secret ), 'google_identity_transaction_invalid' ), 'Exact expiry rejected.' );
$purged = $store->purge_expired(); identity_assert( 1 === $purged['deleted'] && [] === $db->rows, 'Bounded maintenance deletes expired authenticated row.' );
$now = 2000; $tx = $store->create( $payload, 600 ); identity_assert( true === $store->delete( $tx['id'], $secret, $tx['revision'] ), 'Bound CAS deletion/readback.' );
identity_assert( false === $db->suppressed, 'SQL diagnostics scope restored.' );
// Actual transaction-store maintenance under salt rotation and invalid ciphertext.
$rotation_db = new IdentityOptionsFixture(); $identity_cleanup_now = 123456; $identity_cleanup_salt = 'A';
$rotation_salt = static fn() => str_repeat( 'synthetic-cleanup-salt-' . $GLOBALS['identity_cleanup_salt'], 4 );
$rotation_store = new IARF_Google_Identity_Transaction_Store( $rotation_db, $rotation_salt, static fn() => $GLOBALS['identity_cleanup_now'] );
$rotation_secret = IARF_Google_Identity_Transaction_Store::random();
$rotation_payload = [ 'phase' => 'authorization', 'browser_secret_hash' => hash( 'sha256', $rotation_secret ), 'nonce' => 'synthetic-private-nonce' ];
$old_rotation = $rotation_store->create( $rotation_payload, 600 );
identity_assert( is_array( $old_rotation ) && is_array( $rotation_store->read( $old_rotation['id'], $rotation_secret ) ), 'Salt A creates an actually authenticated transaction.' );
$identity_cleanup_salt = 'B';
identity_assert( identity_error( $rotation_store->read( $old_rotation['id'], $rotation_secret ), 'google_identity_transaction_invalid' ), 'Changing to salt B makes the salt-A transaction unreadable.' );
$fresh_rotation = $rotation_store->create( $rotation_payload, 600 );
$fresh_rotation_name = 'iarf_google_tx_v1_' . hash( 'sha256', $fresh_rotation['id'] );
$corrupt_rotation_name = 'iarf_google_tx_v1_' . str_repeat( '0', 64 ); $rotation_db->rows[ $corrupt_rotation_name ] = 'corrupt-unusable-raw';
$rotation_cleanup = $rotation_store->purge_expired();
identity_assert( is_array( $rotation_cleanup ) && 2 === $rotation_cleanup['deleted'] && 1 === count( $rotation_db->rows ) && isset( $rotation_db->rows[ $fresh_rotation_name ] ) && is_array( $rotation_store->read( $fresh_rotation['id'], $rotation_secret ) ), 'Maintenance removes salt-A unreadable and corrupt rows while preserving fresh authenticated salt-B state.' );
$rotation_race_db = new IdentityOptionsFixture(); $rotation_race_store = new IARF_Google_Identity_Transaction_Store( $rotation_race_db, $rotation_salt, static fn() => $GLOBALS['identity_cleanup_now'] );
$rotation_race_tx = $rotation_race_store->create( $rotation_payload, 600 ); $rotation_race_name = 'iarf_google_tx_v1_' . hash( 'sha256', $rotation_race_tx['id'] ); $rotation_race_fresh = $rotation_race_db->rows[ $rotation_race_name ];
$rotation_race_db->rows[ $rotation_race_name ] = 'corrupt-before-cas';
$rotation_race_db->before_cas = static function( $database ) use ( $rotation_race_name, $rotation_race_fresh ) { $database->rows[ $rotation_race_name ] = $rotation_race_fresh; };
$rotation_race_cleanup = $rotation_race_store->purge_expired();
identity_assert( is_array( $rotation_race_cleanup ) && 0 === $rotation_race_cleanup['deleted'] && is_array( $rotation_race_store->read( $rotation_race_tx['id'], $rotation_secret ) ), 'Invalid-cipher cleanup CAS cannot delete a concurrent authenticated replacement.' );
$rotation_bounded_db = new IdentityOptionsFixture();
for ( $i = 0; $i < 70; ++$i ) { $rotation_bounded_db->rows[ 'iarf_google_tx_v1_' . str_pad( dechex( $i ), 64, '0', STR_PAD_LEFT ) ] = 'unreadable-bounded-record'; }
$rotation_bounded_store = new IARF_Google_Identity_Transaction_Store( $rotation_bounded_db, $rotation_salt, static fn() => $GLOBALS['identity_cleanup_now'] );
$rotation_first_batch = $rotation_bounded_store->purge_expired( '', 100 ); $rotation_second_batch = $rotation_bounded_store->purge_expired( $rotation_first_batch['cursor'], 50 );
identity_assert( 50 === $rotation_first_batch['deleted'] && '' !== $rotation_first_batch['cursor'] && 20 === $rotation_second_batch['deleted'] && '' === $rotation_second_batch['cursor'] && [] === $rotation_bounded_db->rows, 'Unreadable-state cleanup keeps the bound50 and ordered cursor semantics.' );
identity_assert( identity_error( $rotation_bounded_store->purge_expired( 'foreign-cursor' ), 'google_identity_transaction_invalid' ), 'Invalid transaction cleanup cursor behavior remains unchanged.' );
$unavailable_rotation_db = new IdentityOptionsFixture(); $unavailable_rotation_db->rows[ $corrupt_rotation_name ] = 'corrupt-but-crypto-unavailable';
$unavailable_rotation_store = new IARF_Google_Identity_Transaction_Store( $unavailable_rotation_db, static function() { throw new RuntimeException( 'synthetic unavailable cryptographic key' ); }, static fn() => $GLOBALS['identity_cleanup_now'] );
$unavailable_rotation = $unavailable_rotation_store->purge_expired();
identity_assert( identity_error( $unavailable_rotation, 'google_identity_unavailable' ) && isset( $unavailable_rotation_db->rows[ $corrupt_rotation_name ] ) && ! $unavailable_rotation_db->suppressed && ! isset( $unavailable_rotation->get_error_data()['cursor'] ), 'Unavailable crypto fails closed without deleting malformed rows or advancing the cursor.' );

$schema_db = new IdentityOptionsFixture(); $schema_repo = new IARF_External_Identity_Repository( $schema_db );
$GLOBALS['identity_options'] = [];
// An ordinary request reads only the stored version: with none stored it makes no statement and creates nothing.
identity_assert( identity_error( $schema_repo->ensure_schema(), 'google_identity_unavailable' ) && 0 === $schema_db->calls && ! isset( $GLOBALS['identity_schema_sql'] ), 'Ordinary request without a stored version: no statement and no table.' );
$schema_db->engine = 'MyISAM'; identity_assert( $schema_repo->install_schema() instanceof WP_Error && ! $schema_db->suppressed && ! isset( $GLOBALS['identity_options']['iarf_external_identity_db_version'] ), 'Unsupported binding storage engine fails closed and stores no version.' ); $schema_db->engine = 'InnoDB';
$schema_db->subject_type = 'varchar(255)'; identity_assert( $schema_repo->install_schema() instanceof WP_Error && ! isset( $GLOBALS['identity_options']['iarf_external_identity_db_version'] ), 'Nonbinary subject schema cannot conflate distinct subjects and stores no version.' ); $schema_db->subject_type = 'varbinary(255)';
$schema_db->unique_indexes = false; identity_assert( $schema_repo->install_schema() instanceof WP_Error && ! isset( $GLOBALS['identity_options']['iarf_external_identity_db_version'] ), 'Missing uniqueness schema fails closed and stores no version.' ); $schema_db->unique_indexes = true;
identity_assert( true === $schema_repo->install_schema() && str_contains( $GLOBALS['identity_schema_sql'], 'ENGINE=InnoDB' ) && str_contains( $GLOBALS['identity_schema_sql'], 'UNIQUE KEY issuer_subject (issuer,subject)' ), 'Binding schema installs as InnoDB with both uniqueness witnesses verified.' );
$calls_after_install = $schema_db->calls;
identity_assert( true === $schema_repo->ensure_schema() && $calls_after_install === $schema_db->calls, 'Once the version is stored, an ordinary request answers with no statement.' );
// A site that has the table from before the version option existed: the update verifies it and stores the version, and sign-in can answer.
unset( $GLOBALS['identity_options']['iarf_external_identity_db_version'] );
identity_assert( identity_error( $schema_repo->ensure_schema(), 'google_identity_unavailable' ) && true === $schema_repo->install_schema() && true === $schema_repo->ensure_schema(), 'A complete table without a stored version is verified and stamped, and then answers sign-in.' );
$repo = new IARF_External_Identity_Repository( $db ); $issuer = IARF_External_Identity_Repository::GOOGLE_ISSUER;
identity_assert( true === $repo->bind( 7, $issuer, 'subject-one', 'google_authoritative' ), 'Subject bound to owner.' );
identity_assert( true === $repo->bind( 7, $issuer, 'subject-one', 'email_challenge' ), 'Identical binding idempotent.' );
identity_assert( identity_error( $repo->bind( 8, $issuer, 'subject-one', 'google_authoritative' ), 'google_identity_binding_conflict' ), 'Subject ownership unique.' );
identity_assert( identity_error( $repo->bind( 7, $issuer, 'subject-two', 'google_authoritative' ), 'google_identity_binding_conflict' ), 'One issuer identity per owner.' );
identity_assert( true === $repo->unlink( 8, 'subject-one' ) && 7 === $repo->find( $issuer, 'subject-one' )['user_id'], 'Wrong-owner delete cannot remove binding.' );
$http_calls = []; $validator = new class { public function verify( $token, $nonce ): array|WP_Error { return 'fixture-token' === $token ? [ 'issuer' => 'https://accounts.google.com', 'subject' => 'synthetic', 'email' => 'synthetic@example.test', 'email_authoritative' => false, 'display_name' => '' ] : new WP_Error( 'private-error', 'PRIVATE ERROR' ); } };
$provider = new IARF_Google_OAuth_Provider( $config, $validator, static function( $url, $options ) { $GLOBALS['http_calls'][] = [ $url, $options ]; return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( [ 'id_token' => 'fixture-token', 'access_token' => 'PRIVATE ACCESS' ] ) ]; } );
$random = IARF_Google_Identity_Transaction_Store::random(); $auth = $provider->authorization_url( $random, $random, $random ); parse_str( parse_url( $auth, PHP_URL_QUERY ), $query );
identity_assert( str_starts_with( $auth, IARF_Google_OAuth_Provider::AUTHORIZATION_ENDPOINT ) && 'select_account' === $query['prompt'] && 'S256' === $query['code_challenge_method'] && ! isset( $query['access_type'] ), 'Fixed authorization endpoint, user selection, PKCE, no offline access.' );
identity_assert( $query['code_challenge'] === rtrim( strtr( base64_encode( hash( 'sha256', $random, true ) ), '+/', '-_' ), '=' ), 'PKCE challenge matches verifier.' );
$identity = $provider->exchange( 'fixture-code', $random, $random );
identity_assert( is_array( $identity ) && ! str_contains( json_encode( $identity ), 'PRIVATE' ), 'Only verified identity survives exchange.' );
identity_assert( 1 === count( $http_calls ) && $http_calls[0][0] === IARF_Google_OAuth_Provider::TOKEN_ENDPOINT && 10 === $http_calls[0][1]['timeout'] && 0 === $http_calls[0][1]['redirection'] && 65537 === $http_calls[0][1]['limit_response_size'], 'Token transport fixed and bounded.' );
foreach ( [ str_repeat( 'x', 65537 ), '{}', '{bad', json_encode( [ 'id_token' => 'bad-token' ] ) ] as $body ) { $bad = new IARF_Google_OAuth_Provider( $config, $validator, static fn() => [ 'response' => [ 'code' => 200 ], 'body' => $body ] ); identity_assert( $bad->exchange( 'code', $random, $random ) instanceof WP_Error, 'Malformed/large/unverified token fails.' ); }
$rate_db = new IdentityOptionsFixture(); $rate = new IARF_Google_Email_Challenge_Limiter( $rate_db, static fn() => $GLOBALS['now'] );
for ( $i = 0; $i < 5; ++$i ) { identity_assert( true === $rate->acquire( 'rate-private@example.test', '192.0.2.5' ), 'Production limiter acquires an atomic hourly email/IP slot.' ); }
identity_assert( identity_error( $rate->acquire( 'rate-private@example.test', '192.0.2.5' ), 'google_identity_rate_limited' ), 'Production limiter rejects sixth hourly challenge.' );
identity_assert( ! str_contains( json_encode( $rate_db->rows ), 'rate-private@example.test' ) && ! str_contains( json_encode( $rate_db->rows ), '192.0.2.5' ), 'Rate rows expose only keyed digests and bounded counters.' );
$now += 3600; identity_assert( true === $rate->acquire( 'rate-private@example.test', '192.0.2.5' ), 'Hourly rate window advances with CAS.' );
$rate_name = array_key_first( $rate_db->rows ); $rate_db->before_cas = static function( $db ) use ( $rate_name ) { $db->rows[ $rate_name ] = '9999:5'; };
identity_assert( identity_error( $rate->acquire( 'rate-private@example.test', '192.0.2.5' ), 'google_identity_rate_limited' ) && false === $rate_db->suppressed, 'Concurrent rate CAS fails closed and restores diagnostics.' );
$issue_db = new IdentityOptionsFixture(); $issue = new IARF_Google_Identity_Issuance_Limiter( $issue_db, static fn() => $GLOBALS['now'] );
$now = 3600 * intdiv( $now, 3600 ); $accepted = 0;
for ( $minute = 0; $minute < 4; ++$minute ) { for ( $i = 0; $i < 30; ++$i ) { if ( true === $issue->acquire( '192.0.2.45' ) ) { ++$accepted; } } if ( 0 === $minute ) { identity_assert( identity_error( $issue->acquire( '192.0.2.45' ), 'google_identity_rate_limited' ), 'Issuance rejects 31st start in a fixed minute.' ); } $now += 60; }
identity_assert( 120 === $accepted && identity_error( $issue->acquire( '192.0.2.45' ), 'google_identity_rate_limited' ), 'Issuance caps total at 120/hour even after minute reset.' );
identity_assert( count( $issue_db->rows ) === 2 && ! str_contains( json_encode( $issue_db->rows ), '192.0.2.45' ), 'Issuance retains only two keyed non-autoloaded counter rows per server address.' );
$now = 3600 * ( intdiv( $now, 3600 ) + 1 ); identity_assert( true === $issue->acquire( '192.0.2.45' ), 'Issuance fixed hour resets both budgets.' );
$minute_name = array_search( intdiv( $now, 60 ) . ':1', $issue_db->rows, true );
$issue_db->before_cas = static function( $db ) use ( $minute_name ) { $db->rows[ $minute_name ] = intdiv( $GLOBALS['now'], 60 ) . ':30'; };
identity_assert( identity_error( $issue->acquire( '192.0.2.45' ), 'google_identity_rate_limited' ), 'Concurrent issuance counter CAS fails closed.' );
$unknown_db = new IdentityOptionsFixture(); $unknown_issue = new IARF_Google_Identity_Issuance_Limiter( $unknown_db, static fn() => $GLOBALS['now'] );
$unknown_issue->acquire( '' ); $unknown_issue->acquire( 'not-an-address' ); identity_assert( count( $unknown_db->rows ) === 2 && in_array( intdiv( $now, 60 ) . ':2', $unknown_db->rows, true ), 'Missing/invalid server addresses share one unknown bucket.' );
$readback_db = new IdentityOptionsFixture(); $readback_db->fail_readback = true;
$readback_store = new IARF_Google_Identity_Transaction_Store( $readback_db, static fn() => str_repeat( 'fixture-salt-', 8 ), static fn() => $GLOBALS['now'] );
identity_assert( identity_error( $readback_store->create( $payload, 600 ), 'google_identity_unavailable' ) && 1 === count( $readback_db->rows ) && ! $readback_db->suppressed, 'Committed-but-unreadable create never claims success and retains expiration cleanup evidence.' );
identity_assert( $readback_store->create( $payload, 3601 ) instanceof WP_Error, 'Transaction TTL cannot exceed one hour.' );
$settings['enabled'] = false; identity_assert( $provider->authorization_url( $random, $random, $random ) instanceof WP_Error && 1 === count( $http_calls ), 'Disabled provider makes no exchange call.' );
printf( "Google identity storage/provider fixtures passed (%d assertions).\n", $passes );
