<?php
declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function __( string $text, string $domain = '' ): string { return $text; }

$GLOBALS['identity_privacy_hooks'] = [];
$GLOBALS['identity_privacy_users'] = [];
$GLOBALS['identity_privacy_lookups'] = [];
$GLOBALS['identity_privacy_meta'] = [];
$GLOBALS['identity_privacy_meta_deletes'] = [];
$GLOBALS['identity_privacy_option_reads'] = [];
$GLOBALS['identity_privacy_http_calls'] = 0;

function add_filter( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['identity_privacy_hooks'][ $tag ][ $priority ][] = [ $callback, $accepted_args ];
	return true;
}
function add_action( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}
function get_user_by( string $field, string $value ): object|false {
	$GLOBALS['identity_privacy_lookups'][] = [ $field, $value ];
	return 'email' === $field ? ( $GLOBALS['identity_privacy_users'][ $value ] ?? false ) : false;
}
function get_user_meta( int $owner, string $key, bool $single = true ): mixed {
	return $GLOBALS['identity_privacy_meta'][ $owner ][ $key ] ?? '';
}
function delete_user_meta( int $owner, string $key ): bool {
	$GLOBALS['identity_privacy_meta_deletes'][] = [ $owner, $key ];
	unset( $GLOBALS['identity_privacy_meta'][ $owner ][ $key ] );
	return true;
}
function get_option( string $name, mixed $default = false ): mixed {
	$GLOBALS['identity_privacy_option_reads'][] = $name;
	return 'google_identity_settings' === $name ? [ 'enabled' => false ] : $default;
}
function wp_remote_get( mixed ...$args ): array {
	$GLOBALS['identity_privacy_http_calls']++;
	return [];
}
function wp_remote_post( mixed ...$args ): array {
	$GLOBALS['identity_privacy_http_calls']++;
	return [];
}

final class Identity_Privacy_DB_Double {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public bool $is_suppressing = false;
	public array $suppression_changes = [];
	public bool $table_exists = true;
	public mixed $table_result_override = null;
	public bool $override_table_result = false;
	public string $query_error = '';
	public bool $throw_on_lookup = false;
	public array $queries = [];

	public function suppress_errors( bool $suppress = true ): bool {
		$previous = $this->is_suppressing;
		$this->is_suppressing = $suppress;
		$this->suppression_changes[] = $suppress;
		return $previous;
	}
	public function prepare( string $query, mixed ...$values ): string {
		$this->queries[] = [ 'prepare', $query, $values ];
		return $query . ' [' . implode( ',', array_map( 'strval', $values ) ) . ']';
	}
	public function esc_like( string $value ): string { return addcslashes( $value, '_%\\' ); }
	public function get_var( string $query ): mixed {
		$this->queries[] = [ 'get_var', $query ];
		if ( $this->throw_on_lookup ) { throw new RuntimeException( 'private database exception sentinel' ); }
		if ( '' !== $this->query_error ) {
			$this->last_error = $this->query_error;
			return null;
		}
		if ( $this->override_table_result ) { return $this->table_result_override; }
		return $this->table_exists ? $this->prefix . 'iarf_external_identities' : null;
	}
}

final class IARF_Profile_Completion_Service {
	public const MARKER = '_iarf_profile_completion_required';
}

final class IARF_Profile_Completion_Gate {
	public static array $cleared = [];
	public static function clear_decision( int $owner ): void { self::$cleared[] = $owner; }
}

/** Contract double: each read is owner scoped and unlink is owner + subject scoped. */
final class IARF_External_Identity_Repository {
	public const GOOGLE_ISSUER = 'https://accounts.google.com';
	public static array $bindings = [];
	public static array $reads = [];
	public static array $unlinks = [];
	public static int $schema_calls = 0;
	public static ?WP_Error $unlink_error = null;

	public function __construct() {}
	public function ensure_schema(): true|WP_Error {
		self::$schema_calls++;
		return true;
	}
	public function for_user( int $owner_id, string $issuer = self::GOOGLE_ISSUER ): array|null|WP_Error {
		self::$reads[] = [ $owner_id, $issuer ];
		if ( self::GOOGLE_ISSUER !== $issuer ) { return new WP_Error( 'repository_scope_error', 'private repository detail' ); }
		return self::$bindings[ $owner_id ] ?? null;
	}
	public function unlink( int $owner_id, string $subject ): true|WP_Error {
		self::$unlinks[] = [ $owner_id, $subject ];
		if ( self::$unlink_error instanceof WP_Error ) { return self::$unlink_error; }
		if ( isset( self::$bindings[ $owner_id ] ) && $subject === ( self::$bindings[ $owner_id ]['subject'] ?? null ) ) {
			unset( self::$bindings[ $owner_id ] );
		}
		return true;
	}
}

final class Identity_Privacy_DB_Double_Global {
	public static ?Identity_Privacy_DB_Double $instance = null;
}

global $wpdb;
$wpdb = new Identity_Privacy_DB_Double();
Identity_Privacy_DB_Double_Global::$instance = $wpdb;

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/identity/class-identity-privacy.php';

$identity_privacy_assertions = 0;
function identity_privacy_assert( bool $condition, string $message ): void {
	global $identity_privacy_assertions;
	$identity_privacy_assertions++;
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}
function identity_privacy_reset(): void {
	global $wpdb;
	$GLOBALS['identity_privacy_hooks'] = [];
	$GLOBALS['identity_privacy_users'] = [];
	$GLOBALS['identity_privacy_lookups'] = [];
	$GLOBALS['identity_privacy_meta'] = [];
	$GLOBALS['identity_privacy_meta_deletes'] = [];
	$GLOBALS['identity_privacy_option_reads'] = [];
	$GLOBALS['identity_privacy_http_calls'] = 0;
	IARF_External_Identity_Repository::$bindings = [];
	IARF_External_Identity_Repository::$reads = [];
	IARF_External_Identity_Repository::$unlinks = [];
	IARF_External_Identity_Repository::$schema_calls = 0;
	IARF_External_Identity_Repository::$unlink_error = null;
	IARF_Profile_Completion_Gate::$cleared = [];
	$wpdb = new Identity_Privacy_DB_Double();
	Identity_Privacy_DB_Double_Global::$instance = $wpdb;
}
function identity_privacy_has_private_text( mixed $value ): bool {
	$encoded = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	return false !== strpos( (string) $encoded, 'private SQL detail' )
		|| false !== strpos( (string) $encoded, 'private database exception sentinel' )
		|| false !== strpos( (string) $encoded, 'secret-access-token' )
		|| false !== strpos( (string) $encoded, 'secret-refresh-token' );
}

// WordPress privacy callbacks are registered using the native exporter/eraser and deletion hooks.
identity_privacy_reset();
IARF_Identity_Privacy::register_hooks();
$export_hooks = $GLOBALS['identity_privacy_hooks']['wp_privacy_personal_data_exporters'][10] ?? [];
$erase_hooks = $GLOBALS['identity_privacy_hooks']['wp_privacy_personal_data_erasers'][10] ?? [];
identity_privacy_assert( 1 === count( $export_hooks ) && 1 === count( $erase_hooks ), 'Native WordPress privacy exporter and eraser filters are registered.' );
$exporters = $export_hooks[0][0]( [] );
$erasers = $erase_hooks[0][0]( [] );
identity_privacy_assert( [ IARF_Identity_Privacy::class, 'export' ] === ( $exporters['network-connected-sign-in']['callback'] ?? null ), 'Exporter filter exposes the class export callback.' );
identity_privacy_assert( [ IARF_Identity_Privacy::class, 'erase' ] === ( $erasers['network-connected-sign-in']['callback'] ?? null ), 'Eraser filter exposes the class erase callback.' );
identity_privacy_assert( isset( $GLOBALS['identity_privacy_hooks']['deleted_user'][10][0], $GLOBALS['identity_privacy_hooks']['wpmu_delete_user'][10][0] ), 'Both WordPress user deletion hooks are registered.' );
identity_privacy_assert( [ IARF_Identity_Privacy::class, 'on_user_deleted' ] === $GLOBALS['identity_privacy_hooks']['deleted_user'][10][0][0] && [ IARF_Identity_Privacy::class, 'on_user_deleted' ] === $GLOBALS['identity_privacy_hooks']['wpmu_delete_user'][10][0][0], 'Deletion hooks use the owner-scoped unlink callback.' );

// Provider-disabled install with no identity table is read/erase safe and never initializes schema.
identity_privacy_reset();
$GLOBALS['identity_privacy_users']['disabled@example.test'] = (object) [ 'ID' => 21, 'user_email' => 'disabled@example.test' ];
$GLOBALS['identity_privacy_meta'][21][ IARF_Profile_Completion_Service::MARKER ] = '1';
$wpdb->table_exists = false;
$export = IARF_Identity_Privacy::export( 'disabled@example.test' );
$erase = IARF_Identity_Privacy::erase( 'disabled@example.test' );
identity_privacy_assert( [ 'data' => [], 'done' => true ] === $export, 'Missing table yields an empty completed export.' );
identity_privacy_assert( true === $erase['done'] && false === $erase['items_removed'] && false === $erase['items_retained'], 'Missing table erasure completes without claiming a stored binding was removed.' );
identity_privacy_assert( [] === IARF_External_Identity_Repository::$reads && [] === IARF_External_Identity_Repository::$unlinks && 0 === IARF_External_Identity_Repository::$schema_calls, 'Absent identity table does not query a repository binding, unlink data, or create schema.' );
identity_privacy_assert( [] === $GLOBALS['identity_privacy_option_reads'] && 0 === $GLOBALS['identity_privacy_http_calls'], 'Privacy export and erasure do not read provider configuration or make HTTP/provider calls.' );
identity_privacy_assert( false === $wpdb->is_suppressing, 'Database error-suppression state is restored after missing-table discovery.' );

// Email lookup selects exactly one WordPress owner; serialized data is allowlisted even if a bad repository row has extras.
identity_privacy_reset();
$GLOBALS['identity_privacy_users']['owner@example.test'] = (object) [ 'ID' => 31, 'user_email' => 'owner@example.test' ];
IARF_External_Identity_Repository::$bindings = [
	31 => [ 'user_id' => 31, 'issuer' => IARF_External_Identity_Repository::GOOGLE_ISSUER, 'subject' => 'subject-owner', 'linked_at' => '2026-10-13 10:00:00', 'email_authority' => 'email_challenge', 'access_token' => 'secret-access-token', 'refresh_token' => 'secret-refresh-token', 'other_owner' => 'subject-other' ],
	32 => [ 'user_id' => 32, 'issuer' => IARF_External_Identity_Repository::GOOGLE_ISSUER, 'subject' => 'subject-other', 'linked_at' => '2026-10-12 10:00:00', 'email_authority' => 'google_authoritative' ],
];
$export = IARF_Identity_Privacy::export( 'owner@example.test' );
$export_data = $export['data'][0]['data'] ?? [];
$export_names = array_column( $export_data, 'name' );
identity_privacy_assert( [ [ 'email', 'owner@example.test' ] ] === $GLOBALS['identity_privacy_lookups'], 'Exporter resolves the supplied verified WordPress email through get_user_by(email).' );
identity_privacy_assert( [ [ 31, IARF_External_Identity_Repository::GOOGLE_ISSUER ] ] === IARF_External_Identity_Repository::$reads, 'Binding lookup is scoped to the resolved WordPress user only.' );
identity_privacy_assert( [ 'Provider', 'Identity subject', 'Connected on', 'Email proof' ] === $export_names, 'Export contains only the four approved identity fields.' );
identity_privacy_assert( 'subject-owner' === ( $export_data[1]['value'] ?? null ) && '2026-10-13 10:00:00' === ( $export_data[2]['value'] ?? null ) && 'email_challenge' === ( $export_data[3]['value'] ?? null ), 'Export values come from the selected owner binding.' );
identity_privacy_assert( ! identity_privacy_has_private_text( $export ), 'Export excludes credential/token fields and other-owner data.' );

// Successful email erasure unlinks only the resolved account, clears its completion marker/cache, and preserves account state.
identity_privacy_reset();
$GLOBALS['identity_privacy_users']['owner@example.test'] = (object) [ 'ID' => 41, 'user_email' => 'owner@example.test', 'user_pass' => 'password-hash-sentinel', 'roles' => [ 'administrator' ] ];
$GLOBALS['identity_privacy_meta'][41] = [ IARF_Profile_Completion_Service::MARKER => '1', 'iarf_approval_status' => 'approved', 'unrelated' => 'preserve-me' ];
$GLOBALS['identity_privacy_meta'][42] = [ IARF_Profile_Completion_Service::MARKER => '1', 'iarf_approval_status' => 'pending' ];
IARF_External_Identity_Repository::$bindings = [
	41 => [ 'user_id' => 41, 'issuer' => IARF_External_Identity_Repository::GOOGLE_ISSUER, 'subject' => 'subject-41', 'linked_at' => '2026-10-13 10:00:00', 'email_authority' => 'local_reauth' ],
	42 => [ 'user_id' => 42, 'issuer' => IARF_External_Identity_Repository::GOOGLE_ISSUER, 'subject' => 'subject-42', 'linked_at' => '2026-10-13 11:00:00', 'email_authority' => 'google_authoritative' ],
];
$erase = IARF_Identity_Privacy::erase( 'owner@example.test' );
identity_privacy_assert( true === $erase['done'] && true === $erase['items_removed'] && false === $erase['items_retained'], 'Successful erasure reports completion and removal.' );
identity_privacy_assert( [ [ 41, 'subject-41' ] ] === IARF_External_Identity_Repository::$unlinks && ! isset( IARF_External_Identity_Repository::$bindings[41] ) && isset( IARF_External_Identity_Repository::$bindings[42] ), 'Successful erasure unlinks the owner binding and leaves another owner intact.' );
identity_privacy_assert( ! isset( $GLOBALS['identity_privacy_meta'][41][ IARF_Profile_Completion_Service::MARKER ] ) && [ [ 41, IARF_Profile_Completion_Service::MARKER ] ] === $GLOBALS['identity_privacy_meta_deletes'], 'Successful erasure removes only the owner completion marker.' );
identity_privacy_assert( 'approved' === $GLOBALS['identity_privacy_meta'][41]['iarf_approval_status'] && 'preserve-me' === $GLOBALS['identity_privacy_meta'][41]['unrelated'] && 'pending' === $GLOBALS['identity_privacy_meta'][42]['iarf_approval_status'], 'Approval and unrelated metadata for both users remain unchanged.' );
identity_privacy_assert( 'password-hash-sentinel' === $GLOBALS['identity_privacy_users']['owner@example.test']->user_pass && [ 'administrator' ] === $GLOBALS['identity_privacy_users']['owner@example.test']->roles, 'WordPress credentials and roles remain unchanged.' );
identity_privacy_assert( [ 41 ] === IARF_Profile_Completion_Gate::$cleared, 'Successful erasure clears only the owner completion decision cache.' );

// WordPress's deleted_user callback performs the same scoped cleanup for the deleted owner.
identity_privacy_reset();
$GLOBALS['identity_privacy_meta'][51] = [ IARF_Profile_Completion_Service::MARKER => '1', 'iarf_approval_status' => 'approved' ];
$GLOBALS['identity_privacy_meta'][52] = [ IARF_Profile_Completion_Service::MARKER => '1', 'iarf_approval_status' => 'pending' ];
IARF_External_Identity_Repository::$bindings = [
	51 => [ 'user_id' => 51, 'issuer' => IARF_External_Identity_Repository::GOOGLE_ISSUER, 'subject' => 'deleted-owner', 'linked_at' => '2026-10-13 10:00:00', 'email_authority' => 'google_authoritative' ],
	52 => [ 'user_id' => 52, 'issuer' => IARF_External_Identity_Repository::GOOGLE_ISSUER, 'subject' => 'survivor', 'linked_at' => '2026-10-13 11:00:00', 'email_authority' => 'email_challenge' ],
];
IARF_Identity_Privacy::register_hooks();
$deleted_user_callback = $GLOBALS['identity_privacy_hooks']['deleted_user'][10][0][0];
$deleted_user_callback( 51 );
identity_privacy_assert( ! isset( IARF_External_Identity_Repository::$bindings[51] ) && isset( IARF_External_Identity_Repository::$bindings[52] ), 'Deleted-user hook removes only the deleted owner binding.' );
identity_privacy_assert( ! isset( $GLOBALS['identity_privacy_meta'][51][ IARF_Profile_Completion_Service::MARKER ] ) && 'approved' === $GLOBALS['identity_privacy_meta'][51]['iarf_approval_status'] && 'pending' === $GLOBALS['identity_privacy_meta'][52]['iarf_approval_status'], 'Deleted-user hook clears the owner marker and preserves approval metadata.' );
identity_privacy_assert( [ 51 ] === IARF_Profile_Completion_Gate::$cleared, 'Deleted-user hook clears the deleted owner cache.' );

// A failed unlink is generic and retains the completion marker/cache for a safe retry.
identity_privacy_reset();
$GLOBALS['identity_privacy_users']['failed@example.test'] = (object) [ 'ID' => 61, 'user_email' => 'failed@example.test' ];
$GLOBALS['identity_privacy_meta'][61] = [ IARF_Profile_Completion_Service::MARKER => '1', 'iarf_approval_status' => 'approved' ];
IARF_External_Identity_Repository::$bindings[61] = [ 'user_id' => 61, 'issuer' => IARF_External_Identity_Repository::GOOGLE_ISSUER, 'subject' => 'subject-61', 'linked_at' => '2026-10-13 10:00:00', 'email_authority' => 'local_reauth' ];
IARF_External_Identity_Repository::$unlink_error = new WP_Error( 'repository_write_failed', 'private SQL detail: row lock secret', [ 'status' => 503 ] );
$erase = IARF_Identity_Privacy::erase( 'failed@example.test' );
identity_privacy_assert( false === $erase['done'] && false === $erase['items_removed'] && true === $erase['items_retained'], 'Failed unlink is reported as retained and incomplete.' );
identity_privacy_assert( '1' === $GLOBALS['identity_privacy_meta'][61][ IARF_Profile_Completion_Service::MARKER ] && [] === IARF_Profile_Completion_Gate::$cleared, 'Failed unlink preserves the completion marker and decision cache.' );
identity_privacy_assert( isset( IARF_External_Identity_Repository::$bindings[61] ), 'Failed unlink leaves the binding available for retry.' );
identity_privacy_assert( ! identity_privacy_has_private_text( $erase ) && false === strpos( implode( ' ', $erase['messages'] ), 'database' ), 'Failed unlink exposes only a generic eraser message.' );

// Missing WordPress user is an already-completed no-op.
identity_privacy_reset();
$export = IARF_Identity_Privacy::export( 'absent@example.test' );
$erase = IARF_Identity_Privacy::erase( 'absent@example.test' );
identity_privacy_assert( [ 'data' => [], 'done' => true ] === $export && true === $erase['done'], 'Absent users are treated as completed export and erasure.' );
identity_privacy_assert( [] === IARF_External_Identity_Repository::$reads && [] === IARF_External_Identity_Repository::$unlinks, 'Absent user path never accesses repository records.' );

// Database errors, malformed table discovery, and thrown DB errors fail closed without exposing details.
identity_privacy_reset();
$GLOBALS['identity_privacy_users']['db@example.test'] = (object) [ 'ID' => 71, 'user_email' => 'db@example.test' ];
$wpdb->query_error = 'private SQL detail: table metadata leak';
$db_error = IARF_Identity_Privacy::export( 'db@example.test' );
identity_privacy_assert( is_wp_error( $db_error ) && 'identity_privacy_unavailable' === $db_error->get_error_code() && 503 === $db_error->get_error_data()['status'], 'Database discovery failure returns the generic privacy error.' );
identity_privacy_assert( ! identity_privacy_has_private_text( $db_error ) && false === $wpdb->is_suppressing && [ true, false ] === $wpdb->suppression_changes, 'Database failure does not leak SQL details and restores suppression.' );
$db_erase = IARF_Identity_Privacy::erase( 'db@example.test' );
identity_privacy_assert( false === $db_erase['done'] && true === $db_erase['items_retained'] && ! identity_privacy_has_private_text( $db_erase ), 'Database failure during erasure reports a generic retained result.' );

identity_privacy_reset();
$GLOBALS['identity_privacy_users']['malformed@example.test'] = (object) [ 'ID' => 72, 'user_email' => 'malformed@example.test' ];
$wpdb->override_table_result = true;
$wpdb->table_result_override = 'wp_unexpected_table';
$malformed = IARF_Identity_Privacy::export( 'malformed@example.test' );
identity_privacy_assert( is_wp_error( $malformed ) && 'identity_privacy_unavailable' === $malformed->get_error_code() && ! identity_privacy_has_private_text( $malformed ), 'Unexpected table discovery result fails generically.' );
identity_privacy_assert( [] === IARF_External_Identity_Repository::$reads, 'Malformed table discovery never delegates to the repository.' );

identity_privacy_reset();
$GLOBALS['identity_privacy_users']['throw@example.test'] = (object) [ 'ID' => 73, 'user_email' => 'throw@example.test' ];
$wpdb->throw_on_lookup = true;
$thrown = IARF_Identity_Privacy::export( 'throw@example.test' );
identity_privacy_assert( is_wp_error( $thrown ) && 'identity_privacy_unavailable' === $thrown->get_error_code() && ! identity_privacy_has_private_text( $thrown ), 'Thrown database exception is converted to the generic privacy error.' );
identity_privacy_assert( false === $wpdb->is_suppressing, 'Thrown database exception still restores error-suppression state.' );

printf( "Identity privacy boundary checks passed (%d assertions).\n", $identity_privacy_assertions );
