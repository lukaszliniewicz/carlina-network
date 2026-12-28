<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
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
if ( ! function_exists( 'maybe_serialize' ) ) {
	function maybe_serialize( mixed $data ): mixed { return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data; }
}
if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( mixed $data ): mixed {
		if ( is_string( $data ) && 'b:0;' !== $data && false === @unserialize( $data ) ) {
			return $data;
		}
		return is_string( $data ) ? unserialize( $data ) : $data;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['privacy_test_options'][ $name ] ?? $default; }
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $name, mixed $value, mixed $autoload = null ): bool { $GLOBALS['privacy_test_options'][ $name ] = $value; return true; }
}
if ( ! function_exists( 'bp_get_membership_requests_required' ) ) {
	function bp_get_membership_requests_required(): bool { return (bool) ( $GLOBALS['privacy_test_bp_membership_requests'] ?? false ); }
}
if ( ! class_exists( 'WP_CLI' ) ) {
	final class WP_CLI {
		/** @var string[] */
		public static array $lines = [];
		public static function log( string $message ): void { self::$lines[] = $message; }
	}
}
if ( ! function_exists( 'buddypress' ) ) {
	function buddypress(): object { return (object) [ 'profile' => $GLOBALS['privacy_test_profile'] ?? null ]; }
}
$GLOBALS['privacy_test_options'] = [];

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-privacy.php';

function privacy_test_now(): int {
	return gmmktime( 12, 0, 0, 12, 25, 2026 );
}

const PRIVACY_TEST_ATTEMPT_A = 'aa00000000000000000000000000000000000000000000000000000000000001';
const PRIVACY_TEST_ATTEMPT_B = 'bb00000000000000000000000000000000000000000000000000000000000002';
const PRIVACY_TEST_ATTEMPT_C = 'cc00000000000000000000000000000000000000000000000000000000000003';
const PRIVACY_TEST_ATTEMPT_D = 'dd00000000000000000000000000000000000000000000000000000000000004';
const PRIVACY_TEST_ATTEMPT_F = 'ff00000000000000000000000000000000000000000000000000000000000006';
const PRIVACY_TEST_REVISION = 'ee00000000000000000000000000000000000000000000000000000000000005';
const PRIVACY_TEST_PASSWORD_HASH = '$P$BsyntheticHashForTheTest0123456789';

/** SQLite behind the wpdb calls the privacy class makes, so the real SQL runs. */
final class PrivacyTestDatabase {
	public string $prefix = '';
	public string $base_prefix = '';
	public string $signups = 'signups';
	public string $users = 'users';
	public string $last_error = '';
	public PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE signups (signup_id INTEGER PRIMARY KEY, domain TEXT, path TEXT, title TEXT, user_login TEXT, user_email TEXT, registered TEXT, activated TEXT, active INTEGER, activation_key TEXT, meta TEXT)' );
		$this->pdo->exec( 'CREATE TABLE iarf_registration_attempts (key_hash TEXT PRIMARY KEY, payload_hash TEXT, schema_revision TEXT, state TEXT, signup_id INTEGER, user_id INTEGER, created_at TEXT, updated_at TEXT)' );
		$this->pdo->exec( 'CREATE TABLE users (ID INTEGER PRIMARY KEY, user_login TEXT, user_email TEXT)' );
		$this->pdo->exec( 'CREATE TABLE profile_fields (id INTEGER PRIMARY KEY)' );
		$this->pdo->exec( 'CREATE TABLE profile_data (id INTEGER PRIMARY KEY, field_id INTEGER, user_id INTEGER, value TEXT)' );
	}

	public function prepare( string $query, mixed ...$args ): string {
		$index = 0;
		return preg_replace_callback( '/%[sd]/', function ( array $match ) use ( &$index, $args ): string {
			$value = $args[ $index++ ];
			return is_int( $value ) ? (string) $value : $this->pdo->quote( (string) $value );
		}, $query ) ?? '';
	}

	public function get_results( string $query, string $output = ARRAY_A ): array {
		return $this->pdo->query( $query )->fetchAll( PDO::FETCH_ASSOC );
	}

	public function query( string $query ): int {
		return $this->pdo->exec( $query );
	}

	public function count( string $table ): int {
		return (int) $this->pdo->query( 'SELECT COUNT(*) FROM ' . $table )->fetchColumn();
	}

	public function signup( int $id ): ?array {
		$row = $this->pdo->query( 'SELECT * FROM signups WHERE signup_id = ' . $id )->fetch( PDO::FETCH_ASSOC );
		return false === $row ? null : $row;
	}

	public function meta( int $id ): array {
		return maybe_unserialize( $this->signup( $id )['meta'] ?? null ) ?: [];
	}

	public function journal( string $key ): ?array {
		$row = $this->pdo->query( "SELECT * FROM iarf_registration_attempts WHERE key_hash = '" . $key . "'" )->fetch( PDO::FETCH_ASSOC );
		return false === $row ? null : $row;
	}
}

function privacy_test_assert( bool $condition, string $message ): void {
	$GLOBALS['privacy_test_assertions'] = ( $GLOBALS['privacy_test_assertions'] ?? 0 ) + 1;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function privacy_test_signup( PrivacyTestDatabase $db, int $id, string $login, string $email, bool $active, string $registered, string $attempt, string $field ): void {
	$meta = [
		'password' => PRIVACY_TEST_PASSWORD_HASH,
		'sent_date' => '0000-00-00 00:00:00',
		'count_sent' => 0,
		'iarf_registration_attempt' => $attempt,
		'iarf_registration_schema_revision' => PRIVACY_TEST_REVISION,
		'iarf_registration_consents' => [ 'newsletter' => true, 'privacy' => true ],
		'iarf_registration_policy' => [ 'schema_version' => 1, 'approval_mode' => 'automatic', 'notifications' => 'none', 'newsletter_integration' => true ],
		'iarf_registration_recorded_at' => '2026-11-01T10:00:00Z',
		'iarf_newsletter_registration_consent' => [ 'subscribed' => true, 'version' => 1 ],
		'profile_field_ids' => '3',
		'field_3' => $field,
		'field_3_visibility' => 'public',
	];
	$statement = $db->pdo->prepare( 'INSERT INTO signups VALUES (?, \'\', \'\', \'\', ?, ?, ?, ?, ?, ?, ?)' );
	$statement->execute( [ $id, $login, $email, $registered, '0000-00-00 00:00:00', $active ? 1 : 0, 'activation-' . $id, serialize( $meta ) ] );
}

function privacy_test_journal( PrivacyTestDatabase $db, string $key, string $state, int $signup_id, int $user_id, string $created ): void {
	$statement = $db->pdo->prepare( 'INSERT INTO iarf_registration_attempts VALUES (?, ?, ?, ?, ?, ?, ?, ?)' );
	$statement->execute( [ $key, str_repeat( 'p', 64 ), PRIVACY_TEST_REVISION, $state, $signup_id, $user_id, $created, $created ] );
}

/** Two active members, one recent member, two never-activated applicants and one recent applicant. */
function privacy_test_seed( PrivacyTestDatabase $db ): void {
	privacy_test_signup( $db, 1, 'member-a', 'member-a@example.test', true, '2026-11-01 10:00:00', PRIVACY_TEST_ATTEMPT_A, 'Ada Member' );
	privacy_test_signup( $db, 2, 'member-b', 'member-b@example.test', true, '2026-11-01 10:00:00', PRIVACY_TEST_ATTEMPT_B, 'Bo Member' );
	privacy_test_signup( $db, 3, 'pending-c', 'pending-c@example.test', false, '2026-11-02 10:00:00', PRIVACY_TEST_ATTEMPT_C, 'Cy Pending' );
	privacy_test_signup( $db, 4, 'pending-d', 'pending-d@example.test', false, '2026-12-24 10:00:00', PRIVACY_TEST_ATTEMPT_D, 'Di Pending' );
	privacy_test_signup( $db, 5, 'member-f', 'member-f@example.test', true, '2026-12-20 10:00:00', PRIVACY_TEST_ATTEMPT_F, 'Fi Member' );
	privacy_test_journal( $db, PRIVACY_TEST_ATTEMPT_A, 'completed', 1, 7, '2026-11-01 10:00:00' );
	privacy_test_journal( $db, PRIVACY_TEST_ATTEMPT_B, 'completed', 2, 8, '2026-11-01 10:00:00' );
	privacy_test_journal( $db, PRIVACY_TEST_ATTEMPT_C, 'signup_created', 3, 0, '2026-11-02 10:00:00' );
	privacy_test_journal( $db, PRIVACY_TEST_ATTEMPT_D, 'claimed', 0, 0, '2026-12-24 10:00:00' );
	privacy_test_journal( $db, PRIVACY_TEST_ATTEMPT_F, 'completed', 5, 10, '2026-12-20 10:00:00' );
}

function privacy_test_database( bool $seed = true ): PrivacyTestDatabase {
	$db = new PrivacyTestDatabase();
	$GLOBALS['wpdb'] = $db;
	if ( $seed ) {
		privacy_test_seed( $db );
	}
	return $db;
}

$GLOBALS['privacy_test_assertions'] = 0;

// Export: the person's own rows, without the password hash, the attempt key or any other digest.
$db = privacy_test_database();
$export = ( new IARF_Registration_Privacy() )->export( 7, 'member-a@example.test' );
privacy_test_assert( 1 === count( $export['signups'] ) && 1 === (int) $export['signups'][0]['signup_id'], 'Export lists the sign-up of this person only.' );
privacy_test_assert( 'Ada Member' === $export['signups'][0]['meta']['field_3'], 'Export keeps the answers the person gave.' );
privacy_test_assert( ! array_key_exists( 'password', $export['signups'][0]['meta'] ) && ! array_key_exists( 'iarf_registration_attempt', $export['signups'][0]['meta'] ), 'Export leaves out the password hash and the attempt key.' );
privacy_test_assert( 1 === count( $export['registration_attempts'] ) && ! array_key_exists( 'payload_hash', $export['registration_attempts'][0] ) && ! array_key_exists( 'key_hash', $export['registration_attempts'][0] ), 'Export lists the journal row without its digests.' );
privacy_test_assert( ! str_contains( json_encode( $export ) ?: '', PRIVACY_TEST_PASSWORD_HASH ) && ! str_contains( json_encode( $export ) ?: '', PRIVACY_TEST_ATTEMPT_A ), 'No hash appears anywhere in the export.' );
privacy_test_assert( [] === ( new IARF_Registration_Privacy() )->export( 0, '' )['signups'], 'An empty person exports nothing.' );

// Strip: a completed sign-up keeps its consent record and policy, and loses the password and answers.
$db = privacy_test_database();
$stripper = new IARF_Registration_Privacy();
privacy_test_assert( true === $stripper->strip_completed( 1, PRIVACY_TEST_ATTEMPT_A, PRIVACY_TEST_REVISION ), 'A completed sign-up can be stripped.' );
$meta = $db->meta( 1 );
privacy_test_assert( ! isset( $meta['password'] ) && ! isset( $meta['field_3'] ) && ! isset( $meta['field_3_visibility'] ), 'The password and every answer leave the sign-up.' );
privacy_test_assert( isset( $meta['iarf_registration_policy'], $meta['iarf_registration_consents'], $meta['iarf_newsletter_registration_consent'], $meta['iarf_registration_attempt'], $meta['iarf_registration_schema_revision'] ), 'Policy, consent records and the recovery markers stay.' );
privacy_test_assert( true === $stripper->strip_completed( 1, PRIVACY_TEST_ATTEMPT_A, PRIVACY_TEST_REVISION ), 'Stripping twice is harmless.' );
privacy_test_assert( is_wp_error( $stripper->strip_completed( 2, PRIVACY_TEST_ATTEMPT_A, PRIVACY_TEST_REVISION ) ), 'A key that is not this sign-up cannot strip another person.' );
privacy_test_assert( isset( $db->meta( 2 )['password'] ), 'The other sign-up keeps its password after a refused strip.' );
privacy_test_assert( is_wp_error( $stripper->strip_completed( 3, PRIVACY_TEST_ATTEMPT_C, PRIVACY_TEST_REVISION ) ), 'A sign-up never activated is not stripped as completed.' );

// Erase: one person's sign-up and journal rows, nobody else's; a missing person removes nothing.
$db = privacy_test_database();
$eraser = new IARF_Registration_Privacy();
privacy_test_assert( 0 === $eraser->erase( 0, '' ), 'A missing id and an empty e-mail erase nothing.' );
privacy_test_assert( 5 === $db->count( 'signups' ) && 5 === $db->count( 'iarf_registration_attempts' ), 'Nothing was removed by the empty erase.' );
$removed = $eraser->erase( 7, 'member-a@example.test' );
privacy_test_assert( $removed >= 2 && null === $db->signup( 1 ) && null === $db->journal( PRIVACY_TEST_ATTEMPT_A ), 'Erasing a person removes their sign-up and journal row.' );
privacy_test_assert( null !== $db->signup( 2 ) && null !== $db->journal( PRIVACY_TEST_ATTEMPT_B ), 'Erasing one person leaves another person untouched.' );
privacy_test_assert( 2 === $eraser->erase( 0, 'pending-c@example.test' ) && null === $db->signup( 3 ) && null === $db->journal( PRIVACY_TEST_ATTEMPT_C ), 'An applicant erased by e-mail takes the journal row linked to the sign-up.' );

// Deleted account: the hook erases what the person left behind, by the user id and e-mail WordPress passes.
$db = privacy_test_database();
$user = (object) [ 'user_email' => 'member-b@example.test' ];
IARF_Registration_Privacy::on_user_deleted( 8, null, $user );
privacy_test_assert( null === $db->signup( 2 ) && null === $db->journal( PRIVACY_TEST_ATTEMPT_B ), 'A deleted account takes its sign-up and journal row with it.' );

// Daily clean-up: counts first, then applied; members stay, old applicants and old journal rows go.
$db = privacy_test_database();
$purger = new IARF_Registration_Privacy();
$counted = $purger->purge( privacy_test_now(), false );
privacy_test_assert( [ 'completed_signups_to_strip' => 3, 'completed_signups_without_journal_to_strip' => 0, 'signups_never_activated' => 1, 'signups_held_for_membership_requests' => 0, 'journal_rows_past_retention' => 3 ] === $counted, 'The count reports what the clean-up would change.' );
privacy_test_assert( 5 === $db->count( 'signups' ) && 5 === $db->count( 'iarf_registration_attempts' ) && isset( $db->meta( 1 )['password'] ), 'A count changes nothing.' );
$applied = $purger->purge( privacy_test_now(), true );
privacy_test_assert( $counted === $applied, 'Applying the clean-up does what the count said.' );
privacy_test_assert( null === $db->signup( 3 ) && null !== $db->signup( 4 ), 'Old applicants that were never activated go; recent ones stay.' );
privacy_test_assert( null !== $db->signup( 1 ) && null !== $db->signup( 2 ) && null !== $db->signup( 5 ), 'Active accounts keep their consent record.' );
privacy_test_assert( ! isset( $db->meta( 1 )['password'] ) && ! isset( $db->meta( 5 )['field_3'] ), 'Completed sign-ups are stripped, the recent one too.' );
privacy_test_assert( null === $db->journal( PRIVACY_TEST_ATTEMPT_A ) && null !== $db->journal( PRIVACY_TEST_ATTEMPT_F ) && null !== $db->journal( PRIVACY_TEST_ATTEMPT_D ), 'Journal rows older than the retention period go; recent ones stay.' );
privacy_test_assert( 0 === array_sum( $purger->purge( privacy_test_now(), true ) ), 'A second run has nothing left to do.' );

// Daily clean-up moment: the first run only records it; later runs change only rows made after it.
$db = privacy_test_database();
IARF_Registration_Privacy::run_daily( privacy_test_now() );
privacy_test_assert( privacy_test_now() === $GLOBALS['privacy_test_options'][ IARF_Registration_Privacy::SINCE_OPTION ], 'The first daily run stores the moment it ran.' );
privacy_test_assert( 5 === $db->count( 'signups' ) && 5 === $db->count( 'iarf_registration_attempts' ) && isset( $db->meta( 1 )['password'] ), 'The first daily run removes and strips nothing.' );

$GLOBALS['privacy_test_options'][ IARF_Registration_Privacy::SINCE_OPTION ] = gmmktime( 0, 0, 0, 12, 1, 2026 );
$db = privacy_test_database();
IARF_Registration_Privacy::run_daily( privacy_test_now() );
privacy_test_assert( isset( $db->meta( 1 )['password'], $db->meta( 2 )['password'] ) && null !== $db->signup( 3 ) && null !== $db->journal( PRIVACY_TEST_ATTEMPT_A ), 'The daily job leaves rows made before its moment alone.' );
privacy_test_assert( ! isset( $db->meta( 5 )['password'] ) && ! isset( $db->meta( 5 )['field_3'] ), 'The daily job strips a completed sign-up made after its moment.' );

// WP-CLI: counts first and changes nothing; --apply changes every row and moves the moment to zero.
$db = privacy_test_database();
WP_CLI::$lines = [];
IARF_Registration_Privacy::cli_cleanup( [], [], privacy_test_now() );
privacy_test_assert( str_contains( implode( "\n", WP_CLI::$lines ), 'The daily job covers 1 of these 7 changes' ), 'Count mode says how many of the changes the daily job covers.' );
privacy_test_assert( 5 === $db->count( 'signups' ) && isset( $db->meta( 1 )['password'] ), 'Count mode changes nothing.' );
IARF_Registration_Privacy::cli_cleanup( [], [ 'apply' => true ], privacy_test_now() );
privacy_test_assert( 0 === $GLOBALS['privacy_test_options'][ IARF_Registration_Privacy::SINCE_OPTION ], 'Applying the clean-up moves the daily moment to zero.' );
privacy_test_assert( null === $db->signup( 3 ) && null === $db->journal( PRIVACY_TEST_ATTEMPT_A ) && ! isset( $db->meta( 1 )['password'] ), 'Applying the clean-up also reaches rows made before the moment.' );

// BuddyPress membership requests: an inactive sign-up waits for an administrator, and its journal row stays with it.
$GLOBALS['privacy_test_bp_membership_requests'] = true;
$db = privacy_test_database();
$held = ( new IARF_Registration_Privacy() )->purge( privacy_test_now(), true );
privacy_test_assert( [ 'completed_signups_to_strip' => 3, 'completed_signups_without_journal_to_strip' => 0, 'signups_never_activated' => 0, 'signups_held_for_membership_requests' => 1, 'journal_rows_past_retention' => 2 ] === $held, 'With membership requests, the clean-up holds the inactive sign-up.' );
privacy_test_assert( null !== $db->signup( 3 ) && null !== $db->journal( PRIVACY_TEST_ATTEMPT_C ) && null === $db->journal( PRIVACY_TEST_ATTEMPT_A ), 'The held sign-up and its journal row stay; old journal rows of members still go.' );
$GLOBALS['privacy_test_bp_membership_requests'] = false;

// Finished sign-ups without a journal row: the password goes, and every answer the account holds itself.
$answers = static fn( array $fields ): array => [ 'password' => PRIVACY_TEST_PASSWORD_HASH, 'iarf_registration_consents' => [ 'privacy' => true ], 'profile_field_ids' => '3,4,5' ] + $fields;
$old_signup = static function ( PrivacyTestDatabase $db, int $id, string $name, int $active, array $meta ): void {
	$db->pdo->prepare( "INSERT INTO signups VALUES (?, '', '', '', ?, ?, '2025-05-01 10:00:00', '2025-05-01 10:00:00', ?, ?, ?)" )
		->execute( [ $id, $name, $name . '@example.test', $active, 'activation-' . $id, serialize( $meta ) ] );
};
$privacy_test_old_signups = static function () use ( $answers, $old_signup ): PrivacyTestDatabase {
	$db = privacy_test_database( false );
	$db->pdo->exec( "INSERT INTO users VALUES (21, 'kept', 'kept@example.test'), (22, 'moved', 'new-address@example.test'), (24, 'first', 'first-old@example.test'), (25, 'second', 'first@example.test')" );
	$db->pdo->exec( 'INSERT INTO profile_fields VALUES (3), (4)' );
	$db->pdo->exec( "INSERT INTO profile_data (field_id, user_id, value) VALUES (3, 21, 'Kim'), (4, 21, ''), (3, 22, 'Mo'), (4, 22, 'Oslo'), (3, 24, 'Fay'), (4, 24, 'Bergen'), (3, 25, 'Fay')" );
	$old_signup( $db, 31, 'kept', 1, $answers( [ 'field_3' => 'Kim', 'field_3_visibility' => 'public', 'field_4' => 'Only here', 'field_4_visibility' => 'friends', 'field_5' => 'Of a field that is gone' ] ) );
	$old_signup( $db, 32, 'moved', 1, $answers( [ 'field_3' => 'Mo', 'field_4' => [ 'Oslo' ] ] ) );
	$old_signup( $db, 33, 'gone', 1, $answers( [ 'field_3' => 'Left the site' ] ) );
	$old_signup( $db, 35, 'first', 1, $answers( [ 'field_3' => 'Fay', 'field_4' => 'Not in the second account' ] ) );
	$old_signup( $db, 34, 'waiting', 0, $answers( [ 'field_3' => 'Still waiting' ] ) );
	return $db;
};
$GLOBALS['privacy_test_profile'] = (object) [ 'table_name_data' => 'profile_data', 'table_name_fields' => 'profile_fields' ];
$GLOBALS['privacy_test_bp_membership_requests'] = true;
$db = $privacy_test_old_signups();
$old = new IARF_Registration_Privacy();
privacy_test_assert( 4 === $old->purge( privacy_test_now(), false )['completed_signups_without_journal_to_strip'] && isset( $db->meta( 33 )['password'] ), 'Finished sign-ups without a journal row are counted, and a count changes nothing.' );
privacy_test_assert( 0 === $old->purge( privacy_test_now(), true, gmmktime( 0, 0, 0, 1, 1, 2026 ) )['completed_signups_without_journal_to_strip'] && isset( $db->meta( 33 )['password'] ), 'The daily job leaves those made before its moment alone.' );
$old->purge( privacy_test_now(), true );
privacy_test_assert( [ 'iarf_registration_consents', 'profile_field_ids', 'field_4', 'field_4_visibility' ] === array_keys( $db->meta( 31 ) ) && 'Only here' === $db->meta( 31 )['field_4'], 'Only the answer that the account lacks stays, with its visibility.' );
privacy_test_assert( [ 'iarf_registration_consents', 'profile_field_ids' ] === array_keys( $db->meta( 32 ) ), 'An account that changed its address is found by its login name.' );
privacy_test_assert( [ 'iarf_registration_consents', 'profile_field_ids', 'field_4' ] === array_keys( $db->meta( 35 ) ), 'Where the login name and the address lead to two accounts, an answer that one of them lacks stays.' );
privacy_test_assert( [ 'iarf_registration_consents', 'profile_field_ids' ] === array_keys( $db->meta( 33 ) ), 'A sign-up whose account is gone keeps no answers.' );
privacy_test_assert( isset( $db->meta( 34 )['password'], $db->meta( 34 )['field_3'] ), 'A sign-up that waits for an administrator is not touched.' );
privacy_test_assert( 0 === $old->purge( privacy_test_now(), true )['completed_signups_without_journal_to_strip'], 'A second run finds nothing, also where an answer stayed.' );
$GLOBALS['privacy_test_profile'] = null;
$db = $privacy_test_old_signups();
$old->purge( privacy_test_now(), true );
privacy_test_assert( ! isset( $db->meta( 31 )['password'] ) && isset( $db->meta( 31 )['field_3'], $db->meta( 31 )['field_5'] ), 'Where profiles cannot be read, the password goes and the answers stay.' );
$GLOBALS['privacy_test_bp_membership_requests'] = false;

echo 'registration_privacy_test: passed ' . $GLOBALS['privacy_test_assertions'] . " assertions\n";
