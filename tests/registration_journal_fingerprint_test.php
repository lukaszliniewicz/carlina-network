<?php

declare(strict_types=1);

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): mixed { return $this->data; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
}

const JOURNAL_TEST_SALT = 'journal-test-salt-0123456789abcdefghijklmnop';
const JOURNAL_TEST_KEY = 'journal-test-key-0001';
const JOURNAL_TEST_REVISION = 'abababababababababababababababababababababababababababababababab';
const JOURNAL_TEST_PASSWORD = 'Pass-one-123!';

function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['registration_test_options'][ $name ] ?? $default; }
function wp_salt( string $scheme = 'auth' ): string { return JOURNAL_TEST_SALT; }
function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
function get_current_user_id(): int { return 0; }
function get_transient( string $key ): false { return false; }
function set_transient( string $key, mixed $value, int $expiration ): bool { return true; }
function sanitize_text_field( string $value ): string { return $value; }
function wp_unslash( string $value ): string { return $value; }
function iarf_rate_limit_identity( ...$arguments ): bool { return false; }
function has_filter( $hook ) { return false; }
function apply_filters( $tag, $value, ...$arguments ) { return $value; }
function username_exists( string $username ): bool { return false; }
function email_exists( string $email ): bool { return false; }
function get_user_meta( int $user_id, string $key, bool $single = true ): mixed {
	return $GLOBALS['journal_test_user_meta'][ $user_id ][ $key ] ?? '';
}
function update_user_meta( int $user_id, string $key, mixed $value ): bool {
	$GLOBALS['journal_test_user_meta'][ $user_id ][ $key ] = $value;
	return true;
}

function journal_test_context(): array {
	return [
		'schema' => [
			'revision' => JOURNAL_TEST_REVISION,
			'sections' => [ [ 'items' => [
				[ 'id' => 'item-username', 'kind' => 'account', 'key' => 'username' ],
				[ 'id' => 'item-email', 'kind' => 'account', 'key' => 'email' ],
				[ 'id' => 'item-password', 'kind' => 'account', 'key' => 'password' ],
				[ 'id' => 'item-confirm', 'kind' => 'account', 'key' => 'confirm_password' ],
			] ] ],
		],
		'catalogue' => [ 'fields' => [], 'native_signature' => 'native-signature' ],
		'profile_outputs' => [],
		'configuration_revision' => 'configuration-1',
	];
}

final class IARF_Registration_Form_Service {
	public function read_submission_context(): array {
		return journal_test_context();
	}
}

final class IARF_Registration_Answer_Validator {
	public function validate( array $schema, array $catalogue, array $answers ): array {
		$keys = [];
		foreach ( $schema['sections'] as $section ) {
			foreach ( $section['items'] as $item ) {
				$keys[ $item['id'] ] = $item['key'];
			}
		}
		$account = [];
		foreach ( $answers as $item_id => $value ) {
			$account[ $keys[ $item_id ] ] = $value;
		}
		return [
			'account' => [ 'username' => $account['username'], 'email' => $account['email'], 'password' => $account['password'] ],
			'profiles' => [], 'controls' => [], 'consents' => [], 'answers' => $answers,
		];
	}
}

final class IARF_Profile_Value_Validator {
	public function validate_values( array $fields, array $values, string $context, array $required_keys = [] ): array {
		return $values;
	}
}

final class IARF_BuddyPress_Field_Adapter {}

/** Stands in for the native adapter: the sign-up step fails, so the journal row stays where the test put it. */
final class IARF_Registration_Native_Adapter {
	public function preflight(): true {
		return true;
	}

	public function create_signup( array $account, array $native_values, array $consents, string $attempt_hash, string $schema_revision ): WP_Error {
		$GLOBALS['journal_test_calls'][] = 'create_signup';
		return new WP_Error( 'registration_native_unavailable', 'Registration is unavailable. Please try again.', [ 'status' => 503 ] );
	}

	public function find_owned_signup( array $account, string $attempt_hash, string $schema_revision ): int|WP_Error {
		return new WP_Error( 'registration_native_unavailable', 'Registration is unavailable. Please try again.', [ 'status' => 503 ] );
	}

	/** The real adapter answers a different password on a signup in progress with the conflict code. */
	public function read_owned_signup( int $signup_id, array $account, string $attempt_hash, string $schema_revision ): stdClass|WP_Error {
		$GLOBALS['journal_test_calls'][] = 'read_owned_signup';
		if ( $account['password'] !== JOURNAL_TEST_PASSWORD ) {
			return new WP_Error( 'registration_attempt_conflict', 'This registration request has changed. Reload the form before trying again.', [ 'status' => 409 ] );
		}
		return new WP_Error( 'registration_native_unavailable', 'Registration is unavailable. Please try again.', [ 'status' => 503 ] );
	}

	public function activate( int $signup_id, array $account, array $consents, string $attempt_hash, string $schema_revision, string $display_name = '' ): WP_Error {
		return new WP_Error( 'registration_native_unavailable', 'Registration is unavailable. Please try again.', [ 'status' => 503 ] );
	}

	public function owned_account( int $signup_id, array $account, string $attempt_hash, string $schema_revision ): WP_Error {
		return new WP_Error( 'registration_native_unavailable', 'Registration is unavailable. Please try again.', [ 'status' => 503 ] );
	}

	public function recorded_policy_for_signup( int $signup_id, string $attempt_hash, string $schema_revision ): array {
		return [ 'schema_version' => 1, 'approval_mode' => 'automatic', 'notifications' => 'none', 'newsletter_integration' => true ];
	}

	public function strip_completed_signup( int $signup_id, string $attempt_hash, string $schema_revision ): true {
		$GLOBALS['journal_test_strips'][] = [ $signup_id, $attempt_hash, $schema_revision ];
		return true;
	}

	public function approval_mode_for_user( int $user_id ): ?string {
		return null;
	}
}

/** Stands in for the journal table: rows keyed by their key hash, as the real store keys them. */
final class IARF_Registration_Attempt_Store {
	public function acquire(): true {
		return true;
	}

	public function acquire_identity( string $username, string $email ): true {
		return true;
	}

	public function release(): true {
		return true;
	}

	public function read( string $key_hash ): array|null {
		return $GLOBALS['journal_test_rows'][ $key_hash ] ?? null;
	}

	public function claim( string $key_hash, string $payload_hash, string $schema_revision ): array {
		$row = journal_test_row( $key_hash, $payload_hash, 'claimed' );
		$GLOBALS['journal_test_rows'][ $key_hash ] = $row;
		return [ 'fresh' => true, 'record' => $row ];
	}

	public function checkpoint( array $record, string $next_state, ?int $signup_id = null, ?int $user_id = null ): array {
		$row = $GLOBALS['journal_test_rows'][ $record['key_hash'] ];
		$row['state'] = $next_state;
		$row['signup_id'] = $signup_id ?? $row['signup_id'];
		$row['user_id'] = $user_id ?? $row['user_id'];
		$GLOBALS['journal_test_rows'][ $record['key_hash'] ] = $row;
		return $row;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-service.php';

function journal_test_assert( bool $condition, string $message ): void {
	$GLOBALS['journal_test_assertions'] = ( $GLOBALS['journal_test_assertions'] ?? 0 ) + 1;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function journal_test_row( string $key_hash, string $payload_hash, string $state, int $signup_id = 0, int $user_id = 0 ): array {
	return [
		'key_hash' => $key_hash, 'payload_hash' => $payload_hash, 'schema_revision' => JOURNAL_TEST_REVISION,
		'state' => $state, 'signup_id' => $signup_id, 'user_id' => $user_id,
		'created_at' => '2026-12-25 10:00:00', 'updated_at' => '2026-12-25 10:00:00',
	];
}

function journal_test_attempt_hash(): string {
	return hash_hmac( 'sha256', 'registration|' . JOURNAL_TEST_KEY, JOURNAL_TEST_SALT );
}

/** The journal fingerprint: schema, answers and (when present) locale, canonical JSON, HMAC with the auth salt. */
function journal_test_fingerprint( array $answers ): string {
	ksort( $answers, SORT_STRING );
	$payload = [ 'schema_revision' => JOURNAL_TEST_REVISION, 'answers' => $answers ];
	ksort( $payload, SORT_STRING );
	$json = json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
	return hash_hmac( 'sha256', (string) $json, JOURNAL_TEST_SALT );
}

function journal_test_answers( string $username = 'journal-member', string $password = JOURNAL_TEST_PASSWORD ): array {
	return [
		'item-username' => $username,
		'item-email' => 'journal-member@example.test',
		'item-password' => $password,
		'item-confirm' => $password,
	];
}

function journal_test_submit( array $answers ): array|WP_Error {
	$service = new IARF_Registration_Service(
		new IARF_Registration_Form_Service(),
		new IARF_Registration_Answer_Validator(),
		new IARF_Profile_Value_Validator(),
		new IARF_BuddyPress_Field_Adapter(),
		new IARF_Registration_Native_Adapter(),
		new IARF_Registration_Attempt_Store()
	);
	return $service->submit( $answers, JOURNAL_TEST_REVISION, JOURNAL_TEST_KEY, null );
}

function journal_test_reset(): void {
	$GLOBALS['journal_test_rows'] = [];
	$GLOBALS['journal_test_user_meta'] = [];
	$GLOBALS['journal_test_strips'] = [];
	$GLOBALS['journal_test_calls'] = [];
}

function journal_test_error_code( array|WP_Error $result ): string {
	return is_wp_error( $result ) ? $result->get_error_code() : 'success';
}

$key = journal_test_attempt_hash();
$password_free = journal_test_fingerprint( [ 'item-username' => 'journal-member', 'item-email' => 'journal-member@example.test' ] );

journal_test_reset();
$first = journal_test_submit( journal_test_answers() );
journal_test_assert( 'registration_native_unavailable' === journal_test_error_code( $first ), 'The first attempt reaches the sign-up step and stops there.' );
journal_test_assert( $password_free === $GLOBALS['journal_test_rows'][ $key ]['payload_hash'], 'The journal fingerprint is computed without the password or its repeat.' );

$retry_other_password = journal_test_submit( journal_test_answers( 'journal-member', 'Pass-two-456!' ) );
journal_test_assert( 'registration_native_unavailable' === journal_test_error_code( $retry_other_password ), 'A different password under the same key in progress is not a changed request before the signup exists.' );

$changed_answer = journal_test_submit( journal_test_answers( 'someone-else' ) );
journal_test_assert( 'registration_attempt_conflict' === journal_test_error_code( $changed_answer ), 'A changed answer under the same key is still a changed request.' );

journal_test_reset();
$legacy = journal_test_fingerprint( journal_test_answers() );
$GLOBALS['journal_test_rows'][ $key ] = journal_test_row( $key, $legacy, 'claimed' );
$replay = journal_test_submit( journal_test_answers() );
journal_test_assert( 'registration_native_unavailable' === journal_test_error_code( $replay ), 'A journal row written before the change, with the old fingerprint, still replays with the same request.' );

journal_test_reset();
$GLOBALS['journal_test_rows'][ $key ] = journal_test_row( $key, $password_free, 'signup_created', 7 );
$wrong_password = journal_test_submit( journal_test_answers( 'journal-member', 'Pass-two-456!' ) );
journal_test_assert( 'registration_attempt_conflict' === journal_test_error_code( $wrong_password ), 'A different password for a signup in progress is a changed request, not a failed account.' );
journal_test_assert( 'ambiguous' !== $GLOBALS['journal_test_rows'][ $key ]['state'], 'The attempt is not marked ambiguous, so the person can send the right password.' );
journal_test_assert( 'registration_attempt_conflict' !== journal_test_error_code( journal_test_submit( journal_test_answers() ) ), 'The right password continues the same attempt.' );

journal_test_reset();
$attempt = journal_test_attempt_hash();
$GLOBALS['journal_test_rows'][ $attempt ] = journal_test_row( $attempt, $password_free, 'profiles_saved', 7, 9 );
$GLOBALS['journal_test_user_meta'][9] = [ 'iarf_registration_attempt' => $attempt, 'iarf_registration_schema_revision' => JOURNAL_TEST_REVISION ];
$completed = journal_test_submit( journal_test_answers() );
journal_test_assert( is_array( $completed ) && true === ( $completed['success'] ?? null ), 'Completing an account that has its profile saved succeeds.' );
journal_test_assert( 'completed' === $GLOBALS['journal_test_rows'][ $attempt ]['state'], 'The journal records the completed account.' );
journal_test_assert( [ [ 7, $attempt, JOURNAL_TEST_REVISION ] ] === $GLOBALS['journal_test_strips'], 'Completion strips the password and answers of this sign-up, and only this one.' );

echo 'registration_journal_fingerprint_test: passed ' . ( $GLOBALS['journal_test_assertions'] ?? 0 ) . " assertions\n";
