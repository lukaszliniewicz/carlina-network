<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_option( $option, $value ) { return $value; }
function apply_filters( $tag, $value, ...$args ) { return $value; }
function do_action( $tag, ...$args ): void {
	$GLOBALS['profile_import_actions'][] = [ $tag, $args ];
}
function wp_cache_delete( $key, $group = '' ): bool {
	unset( $GLOBALS['profile_import_cache'][ (string) $group ][ $key ] );
	return true;
}
function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
	$group = (string) $group;
	$found = array_key_exists( $key, $GLOBALS['profile_import_cache'][ $group ] ?? [] );
	return $found ? $GLOBALS['profile_import_cache'][ $group ][ $key ] : false;
}
function wp_cache_add( $key, $value, $group = '', $expire = 0 ): bool {
	$group = (string) $group;
	$GLOBALS['profile_import_cache'][ $group ] ??= [];
	if ( array_key_exists( $key, $GLOBALS['profile_import_cache'][ $group ] ) ) {
		return false;
	}
	$GLOBALS['profile_import_cache'][ $group ][ $key ] = $value;
	return true;
}
function buddypress() { return $GLOBALS['bp']; }
function bp_xprofile_get_groups( array $args = [] ): array {
	++$GLOBALS['profile_import_native_reads'];
	return [ (object) [ 'id' => 4, 'name' => 'Profile', 'group_order' => 0 ] ];
}
function bp_xprofile_get_field_types(): array {
	return [ 'textbox' => new ProfileImportFieldType() ];
}
function bp_xprofile_update_meta_cache( array $args ): void {}
function bp_xprofile_get_meta( $object_id, $object_type, $meta_key, $single = true ) { return []; }
function xprofile_get_field( $field_id, $user_id = null, $get_data = true ) {
	$row = $GLOBALS['profile_import_field_rows'][ (int) $field_id ] ?? null;
	return is_object( $row ) ? new ProfileImportBPField( $row ) : false;
}
function xprofile_set_field_data( $field_id, $user_id, $value, $is_required = false ): bool {
	++$GLOBALS['profile_import_native_writes'];
	return true;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-policy.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/rules/class-registration-rule-engine.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-configuration-store.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-configuration-codec.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-buddypress-field-adapter.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-field-catalogue.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-form-compiler.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-configuration-importer.php';

$GLOBALS['profile_import_actions'] = [];
$GLOBALS['profile_import_cache'] = [];
$GLOBALS['profile_import_native_reads'] = 0;
$GLOBALS['profile_import_native_writes'] = 0;
$GLOBALS['profile_import_field_rows'] = [];
$GLOBALS['bp'] = (object) [ 'profile' => (object) [
	'table_name_groups' => 'bp_groups',
	'table_name_fields' => 'bp_fields',
	'table_name_meta'   => 'bp_field_meta',
] ];

$profile_import_assertions = 0;
function profile_import_assert( bool $condition, string $message ): void {
	global $profile_import_assertions;
	++$profile_import_assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "Profile configuration importer test failed: {$message}\n" );
		exit( 1 );
	}
}

function profile_import_error( $result, int $status, string $message ): void {
	profile_import_assert( is_wp_error( $result ), $message . ' returns WP_Error.' );
	profile_import_assert( $status === ( $result->get_error_data()['status'] ?? null ), $message . ' has expected status.' );
}

final class ProfileImportDatabase {
	public string $options = 'wp_options';
	public string $last_error = '';
	public string $engine = 'InnoDB';
	public bool $transaction_active = false;
	public bool $unknown_transaction_state = false;
	public bool $fail_rollback = false;
	public bool $fail_read_after_write = false;
	public string $commit_mode = 'ok';
	public int $transaction_starts = 0;
	public int $transaction_commits = 0;
	public int $transaction_rollbacks = 0;
	public int $write_count = 0;
	public int $read_count = 0;
	public array $queries = [];
	public array $lock_events = [];
	public array $native_fields = [];
	public array $definition_ids = [
		'bp_groups' => [ 4 ],
		'bp_fields' => [ 11, 77, 88 ],
		'bp_field_meta' => [],
	];
	private ?string $raw_option = null;
	private ?string $transaction_raw = null;
	private int $transaction_write_count = 0;
	private bool $errors_suppressed = false;
	private int $diagnostic_code = 1305;

	public function raw(): ?string { return $this->raw_option; }
	public function set_raw( ?string $raw ): void { $this->raw_option = $raw; }

	public function prepare( string $query, ...$args ): string {
		return (string) json_encode( [ 'query' => $query, 'args' => $args ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	public function get_var( string $query ) {
		if ( 'SELECT @@session.autocommit' === $query ) {
			$this->last_error = '';
			return $this->unknown_transaction_state ? null : 1;
		}
		$data = $this->unpack( $query );
		$this->queries[] = $data['query'];
		if ( str_contains( $data['query'], 'information_schema.TABLES' ) ) {
			return $this->engine;
		}
		$this->last_error = 'unexpected get_var';
		return null;
	}

	public function get_row( string $query, $output = null ) {
		if ( 'SHOW ERRORS LIMIT 1' === $query ) {
			$this->last_error = '';
			return [ 'Code' => $this->diagnostic_code ];
		}
		$data = $this->unpack( $query );
		$this->queries[] = $data['query'];
		if ( str_starts_with( $data['query'], 'SELECT option_value' ) ) {
			++$this->read_count;
			if ( $this->fail_read_after_write && $this->transaction_active && $this->write_count > $this->transaction_write_count ) {
				$this->last_error = 'synthetic readback failure';
				return false;
			}
			$this->last_error = '';
			return null === $this->raw_option ? null : (object) [ 'option_value' => $this->raw_option ];
		}
		$this->last_error = 'unexpected get_row';
		return false;
	}

	public function get_results( string $query ) {
		$data = $this->unpack( $query );
		$sql = $data['query'];
		$args = $data['args'];
		$this->queries[] = $sql;
		if ( str_starts_with( $sql, 'SELECT * FROM %i WHERE parent_id = 0 AND group_id IN (' ) ) {
			$group_ids = array_slice( $args, 1 );
			$rows = [];
			foreach ( $this->native_fields as $index => $field ) {
				if ( ! in_array( 4, $group_ids, true ) || ! isset( $field['source']['field_id'] ) ) {
					continue;
				}
				$id = $field['source']['field_id'];
				$row = (object) [
					'id' => $id,
					'group_id' => 4,
					'parent_id' => 0,
					'type' => $field['native_type'],
					'name' => $field['name'],
					'description' => $field['description'],
					'is_required' => $field['native_required'] ? 1 : 0,
					'field_order' => $index,
					'option_order' => 0,
					'can_delete' => 1,
					'is_default_option' => 0,
				];
				$rows[] = $row;
				$GLOBALS['profile_import_field_rows'][ $id ] = $row;
			}
			$this->last_error = '';
			return $rows;
		}
		if ( str_starts_with( $sql, 'SELECT object_id, meta_key, meta_value FROM %i WHERE object_type = %s AND object_id IN (' ) ) {
			$this->last_error = '';
			return [];
		}
		if ( str_starts_with( $sql, 'SELECT id FROM %i ORDER BY id ASC LIMIT 20001 FOR UPDATE' ) ) {
			$table = $args[0] ?? null;
			$ids = $this->definition_ids[ $table ] ?? null;
			if ( ! is_array( $ids ) ) {
				$this->last_error = 'unknown definition table';
				return false;
			}
			$this->lock_events[] = $table;
			$this->last_error = '';
			return array_map( static fn( int $id ): object => (object) [ 'id' => $id ], $ids );
		}
		if ( str_starts_with( $sql, 'SELECT option_name FROM %i WHERE option_name = %s ORDER BY option_name ASC LIMIT 2 FOR UPDATE' ) ) {
			$this->lock_events[] = 'option';
			$this->last_error = '';
			return null === $this->raw_option ? [] : [ (object) [ 'option_name' => IARF_Profile_Configuration_Store::OPTION ] ];
		}
		$this->last_error = 'unexpected get_results';
		return false;
	}

	public function query( string $query ) {
		if ( in_array( $query, [ 'START TRANSACTION', 'COMMIT AND NO CHAIN NO RELEASE', 'ROLLBACK AND NO CHAIN NO RELEASE' ], true ) || str_starts_with( $query, 'SAVEPOINT ' ) || str_starts_with( $query, 'RELEASE SAVEPOINT ' ) ) {
			return $this->transaction_query( $query );
		}
		$data = $this->unpack( $query );
		$sql = $data['query'];
		$args = $data['args'];
		if ( str_starts_with( $sql, 'SAVEPOINT ' ) || str_starts_with( $sql, 'RELEASE SAVEPOINT ' ) ) {
			return $this->transaction_query( str_replace( '%i', (string) ( $args[0] ?? '' ), $sql ) );
		}
		$this->queries[] = $sql;
		if ( str_starts_with( $sql, 'UPDATE %i SET option_value' ) ) {
			++$this->write_count;
			if ( null === $this->raw_option || $this->raw_option !== ( $args[3] ?? null ) ) {
				$this->last_error = '';
				return 0;
			}
			$this->raw_option = $args[1];
			$this->last_error = '';
			return 1;
		}
		if ( str_starts_with( $sql, 'INSERT INTO %i (option_name, option_value, autoload)' ) ) {
			++$this->write_count;
			if ( null !== $this->raw_option ) {
				$this->last_error = 'duplicate option';
				return false;
			}
			$this->raw_option = $args[2] ?? null;
			$this->last_error = '';
			return 1;
		}
		$this->last_error = 'unexpected query';
		return false;
	}

	public function suppress_errors( $suppress = null ): bool {
		$previous = $this->errors_suppressed;
		if ( null !== $suppress ) {
			$this->errors_suppressed = (bool) $suppress;
		}
		return $previous;
	}

	private function transaction_query( string $query ) {
		$this->queries[] = $query;
		if ( 'START TRANSACTION' === $query ) {
			if ( $this->transaction_active ) {
				$this->last_error = 'transaction already active';
				return false;
			}
			$this->transaction_active = true;
			$this->transaction_raw = $this->raw_option;
			$this->transaction_write_count = $this->write_count;
			++$this->transaction_starts;
			$this->last_error = '';
			return 0;
		}
		if ( 'COMMIT AND NO CHAIN NO RELEASE' === $query ) {
			++$this->transaction_commits;
			if ( 'active_failure' === $this->commit_mode ) {
				$this->last_error = 'commit acknowledgement unavailable';
				return false;
			}
			if ( ! $this->transaction_active ) {
				$this->last_error = 'transaction not active';
				return false;
			}
			$this->transaction_active = false;
			$this->transaction_raw = null;
			$this->last_error = 'unknown_committed' === $this->commit_mode ? 'commit acknowledgement unavailable' : '';
			return 'unknown_committed' === $this->commit_mode ? false : 0;
		}
		if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $query ) {
			++$this->transaction_rollbacks;
			if ( ! $this->transaction_active || $this->fail_rollback ) {
				$this->last_error = 'rollback unavailable';
				return false;
			}
			$this->raw_option = $this->transaction_raw;
			$this->transaction_active = false;
			$this->transaction_raw = null;
			$this->last_error = '';
			return 0;
		}
		if ( str_starts_with( $query, 'SAVEPOINT ' ) ) {
			$this->last_error = '';
			return 0;
		}
		if ( str_starts_with( $query, 'RELEASE SAVEPOINT ' ) ) {
			if ( ! $this->transaction_active ) {
				$this->last_error = 'savepoint does not exist';
				$this->diagnostic_code = 1305;
				return false;
			}
			$this->last_error = '';
			return 0;
		}
		$this->last_error = 'unexpected transaction query';
		return false;
	}

	private function unpack( string $query ): array {
		$data = json_decode( $query, true );
		if ( ! is_array( $data ) || ! is_string( $data['query'] ?? null ) ) {
			return [ 'query' => $query, 'args' => [] ];
		}
		return [ 'query' => $data['query'], 'args' => is_array( $data['args'] ?? null ) ? $data['args'] : [] ];
	}
}

final class ProfileImportFieldType {
	public bool $supports_options = false;
	public ?string $wp_user_key = null;

	public function get_field_type_supports(): array { return [ 'allow_custom_visibility' => true, 'required' => true ]; }
	public function field_type_supports( string $feature ): bool { return in_array( $feature, [ 'allow_custom_visibility', 'required' ], true ); }
}

final class ProfileImportBPField {
	public int $id;
	public int $group_id;
	public int $parent_id;
	public string $type;
	public string $name;
	public string $description;
	public bool $is_required;
	public int $field_order;
	public int $can_delete = 1;
	public ProfileImportFieldType $type_obj;

	public function __construct( object $row ) {
		$this->id = (int) $row->id;
		$this->group_id = (int) $row->group_id;
		$this->parent_id = (int) $row->parent_id;
		$this->type = (string) $row->type;
		$this->name = (string) $row->name;
		$this->description = (string) $row->description;
		$this->is_required = (bool) $row->is_required;
		$this->field_order = (int) $row->field_order;
		$this->type_obj = new ProfileImportFieldType();
	}

	public function get_field_type_supports(): array { return $this->type_obj->get_field_type_supports(); }
	public function field_type_supports( string $feature ): bool { return $this->type_obj->field_type_supports( $feature ); }
	public function get_default_visibility(): string { return 'public'; }
	public function get_allow_custom_visibility(): string { return 'allowed'; }
}

function profile_import_native_field( int $id, string $name, bool $required = false ): array {
	return [
		'source' => [ 'provider' => 'buddypress', 'field_id' => $id ],
		'name' => $name,
		'description' => 'Public profile field.',
		'group' => [ 'id' => 4, 'name' => 'Profile', 'order' => 0 ],
		'order' => $id,
		'native_type' => 'textbox',
		'kind' => 'text',
		'native_required' => $required,
		'supports_required' => true,
		'supports_options' => false,
		'choices' => [],
		'visibility' => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
		'member_types' => [],
		'wp_user_key' => null,
	];
}

function profile_import_composition( string $field_key, bool $required = false ): array {
	return [
		'schema_version' => 1,
		'form_key' => 'main',
		'title' => 'Portable registration',
		'description' => 'An inactive imported draft.',
		'sections' => [
			[
				'id' => 'section-profile',
				'title' => 'Profile',
				'description' => '',
				'items' => [
					[ 'id' => 'account-email', 'kind' => 'account', 'account_key' => 'email' ],
					[ 'id' => 'account-password', 'kind' => 'account', 'account_key' => 'password' ],
					[ 'id' => 'account-username', 'kind' => 'account', 'account_key' => 'username' ],
					[ 'id' => 'account-confirm', 'kind' => 'account', 'account_key' => 'confirm_password' ],
					[
						'id' => 'item-country',
						'kind' => 'profile',
						'field_key' => $field_key,
						'required' => $required,
						'when' => null,
					],
				],
			],
		],
	];
}

function profile_import_config( array $bindings, array $policies, array $draft, ?string $active_revision = null, bool $enabled = false, array $history = [] ): array {
	return [
		'schema_version' => 1,
		'bindings' => $bindings,
		'policies' => $policies,
		'registration' => [
			'draft' => $draft,
			'active_revision' => $active_revision,
			'enabled' => $enabled,
			'history' => $history,
		],
	];
}

function profile_import_policy( bool $enabled = true ): array {
	return [
		'enabled' => $enabled,
		'archived' => false,
		'edit_contexts' => [ 'registration' ],
		'validation' => [ 'format' => 'native' ],
		'retired_choices' => [],
	];
}

function profile_import_seed( IARF_Profile_Configuration_Store $store, array $configuration ): void {
	$empty = $store->read();
	$written = $store->write( $empty, $configuration );
	profile_import_assert( is_array( $written ) && true === ( $written['ok'] ?? null ), 'Fixture configuration is stored through the actual Store.' );
}

function profile_import_setup( array $definitions, array $configuration, ?array $member_types = null ): array {
	$database = new ProfileImportDatabase();
	$database->native_fields = $definitions;
	$store = new IARF_Profile_Configuration_Store( $database );
	$GLOBALS['profile_import_cache'] = [];
	$GLOBALS['profile_import_field_rows'] = [];
	$adapter = new IARF_BuddyPress_Field_Adapter( $database );
	$catalogue = new IARF_Profile_Field_Catalogue( $store, $adapter );
	$compiler = new IARF_Registration_Form_Compiler();
	profile_import_seed( $store, $configuration );
	$GLOBALS['profile_import_actions'] = [];
	return [ $database, $store, $adapter, $catalogue, $compiler, new IARF_Profile_Configuration_Importer( $store, $catalogue, $compiler, [], $database, $member_types ) ];
}

$source_draft = profile_import_composition( 'profile.home' );
$source_configuration = profile_import_config(
	[ 'profile.home' => [ 'provider' => 'buddypress', 'field_id' => 11, 'semantic_role' => 'country' ] ],
	[ 'profile.home' => profile_import_policy() ],
	$source_draft
);
[ $source_db, $source_store, $source_adapter, $source_catalogue, $source_compiler, $source_importer ] = profile_import_setup( [ profile_import_native_field( 11, 'Country' ) ], $source_configuration );
$source_snapshot = $source_store->read();
$source_catalogue_snapshot = $source_catalogue->snapshot();
profile_import_assert( is_array( $source_catalogue_snapshot ), 'Actual catalogue projects the source Native definition.' );
$exported = $source_importer->export( $source_snapshot['revision'], $source_catalogue_snapshot['native_signature'] );
profile_import_assert( is_array( $exported ) && is_array( $exported['bundle'] ?? null ), 'Importer exports the actual codec bundle.' );
$bundle = $exported['bundle'];
$expected_bundle = IARF_Profile_Configuration_Codec::export( $source_snapshot['configuration'], $source_catalogue_snapshot, $source_draft );
profile_import_assert( $bundle === $expected_bundle, 'Export matches the actual codec output exactly.' );
profile_import_assert( 'country' === $bundle['fields'][0]['semantic_role'], 'Portable export retains semantic role, not a source ID.' );
profile_import_assert( ! str_contains( json_encode( $bundle ), 'raw_value' ), 'Export contains no member values.' );

$missing_account_draft = profile_import_composition( 'profile.home' );
$missing_account_draft['sections'][0]['items'] = array_values( array_filter(
	$missing_account_draft['sections'][0]['items'],
	static fn( array $item ): bool => 'account-password' !== $item['id']
) );
$missing_account_configuration = profile_import_config(
	[ 'profile.home' => [ 'provider' => 'buddypress', 'field_id' => 11, 'semantic_role' => 'country' ] ],
	[ 'profile.home' => profile_import_policy() ],
	$missing_account_draft
);
[ $missing_account_db, $missing_account_store, $missing_account_adapter, $missing_account_catalogue, $missing_account_compiler, $missing_account_importer ] = profile_import_setup( [ profile_import_native_field( 11, 'Country' ) ], $missing_account_configuration );
$missing_account_snapshot = $missing_account_store->read();
$missing_account_catalogue_snapshot = $missing_account_catalogue->snapshot();
$missing_account_writes = $missing_account_db->write_count;
$missing_account_export = $missing_account_importer->export( $missing_account_snapshot['revision'], $missing_account_catalogue_snapshot['native_signature'] );
profile_import_error( $missing_account_export, 400, 'Export rejects a draft missing a required account item' );
profile_import_assert( $missing_account_writes === $missing_account_db->write_count && 0 === $missing_account_db->transaction_starts, 'Invalid account-incomplete export causes no writes or transaction.' );

$missing_native_draft = profile_import_composition( 'profile.home' );
$missing_native_draft['sections'][0]['items'] = array_values( array_filter(
	$missing_native_draft['sections'][0]['items'],
	static fn( array $item ): bool => 'item-country' !== $item['id']
) );
$missing_native_configuration = profile_import_config(
	[ 'profile.home' => [ 'provider' => 'buddypress', 'field_id' => 11, 'semantic_role' => 'country' ] ],
	[ 'profile.home' => profile_import_policy() ],
	$missing_native_draft
);
[ $missing_native_db, $missing_native_store, $missing_native_adapter, $missing_native_catalogue, $missing_native_compiler, $missing_native_importer ] = profile_import_setup( [ profile_import_native_field( 11, 'Country', true ) ], $missing_native_configuration );
$missing_native_snapshot = $missing_native_store->read();
$missing_native_catalogue_snapshot = $missing_native_catalogue->snapshot();
$missing_native_writes = $missing_native_db->write_count;
$missing_native_export = $missing_native_importer->export( $missing_native_snapshot['revision'], $missing_native_catalogue_snapshot['native_signature'] );
profile_import_error( $missing_native_export, 400, 'Export rejects a draft missing a required Native item' );
profile_import_assert( $missing_native_writes === $missing_native_db->write_count && 0 === $missing_native_db->transaction_starts, 'Invalid Native-incomplete export causes no writes or transaction.' );

$active_revision = str_repeat( 'a', 64 );
$destination_draft = profile_import_composition( 'profile.contact' );
$destination_configuration = profile_import_config(
	[
		'profile.contact' => [ 'provider' => 'buddypress', 'field_id' => 88, 'semantic_role' => 'contact' ],
	],
	[ 'profile.contact' => profile_import_policy( false ) ],
	$destination_draft,
	$active_revision,
	false,
	[ $active_revision ]
);
[ $database, $store, $adapter, $catalogue, $compiler, $importer ] = profile_import_setup(
	[ profile_import_native_field( 77, 'Country' ), profile_import_native_field( 88, 'Contact' ) ],
	$destination_configuration
);
$base_snapshot = $store->read();
$base_catalogue = $catalogue->snapshot();
profile_import_assert( is_array( $base_catalogue ), 'Actual destination catalogue reads current Native definitions.' );
$map = [ 'profile.home' => 77 ];
$malformed_io = [ $database->read_count, $GLOBALS['profile_import_native_reads'], count( $database->queries ), $database->write_count, $database->transaction_starts ];
$malformed_expected_revision = $importer->preview_import( $bundle, $map, 'bad-revision', $base_catalogue['native_signature'] );
profile_import_error( $malformed_expected_revision, 400, 'Malformed expected configuration revision' );
$malformed_expected_signature = $importer->export( $base_snapshot['revision'], 'bad-signature' );
profile_import_error( $malformed_expected_signature, 400, 'Malformed expected Native signature' );
$malformed_apply_revision = $importer->apply_import( $bundle, $map, 'bad-revision', $base_catalogue['native_signature'], str_repeat( '0', 64 ) );
profile_import_error( $malformed_apply_revision, 400, 'Malformed apply revision' );
profile_import_assert( $malformed_io === [ $database->read_count, $GLOBALS['profile_import_native_reads'], count( $database->queries ), $database->write_count, $database->transaction_starts ], 'Malformed expected revisions are rejected before any I/O.' );
$actions_before_preview = count( $GLOBALS['profile_import_actions'] );
$writes_before_preview = $database->write_count;
$transactions_before_preview = $database->transaction_starts;
$native_reads_before_preview = $GLOBALS['profile_import_native_reads'];
$preview = $importer->preview_import( $bundle, $map, $base_snapshot['revision'], $base_catalogue['native_signature'] );
$degraded_bundle = $bundle;
$degraded_map = $map;
profile_import_assert( is_array( $preview ), 'Compatible bundle with a different Native ID previews.' . ( is_wp_error( $preview ) ? ' [' . $preview->get_error_code() . ': ' . json_encode( $preview->get_error_data() ) . ']' : '' ) );
profile_import_assert( $preview['candidate_configuration']['bindings']['profile.home']['field_id'] === 77, 'Preview binds to the explicitly selected destination ID.' );
profile_import_assert( $preview['candidate_configuration']['bindings']['profile.contact']['field_id'] === 88, 'Preview preserves unrelated bindings.' );
profile_import_assert( $preview['candidate_configuration']['policies']['profile.contact'] === $destination_configuration['policies']['profile.contact'], 'Preview preserves unrelated policies.' );
profile_import_assert( $preview['candidate_configuration']['registration']['active_revision'] === $active_revision && $preview['candidate_configuration']['registration']['history'] === [ $active_revision ], 'Preview preserves active and history references.' );
profile_import_assert( false === $preview['candidate_configuration']['registration']['enabled'], 'Preview closes the imported draft.' );
profile_import_assert( is_string( $preview['compiled_schema']['revision'] ?? null ) && 64 === strlen( $preview['compiled_schema']['revision'] ), 'Preview compiles the candidate using the actual compiler.' );
profile_import_assert( $actions_before_preview === count( $GLOBALS['profile_import_actions'] ) && $writes_before_preview === $database->write_count && $transactions_before_preview === $database->transaction_starts, 'Preview causes no action, configuration write, or transaction.' );
profile_import_assert( 0 === $GLOBALS['profile_import_native_writes'] && $GLOBALS['profile_import_native_reads'] > $native_reads_before_preview, 'Preview reads definitions but performs no Native write.' );
profile_import_assert( ! array_filter( $database->queries, static fn( string $query ): bool => str_contains( $query, 'xprofile_data' ) || str_contains( $query, 'member_values' ) ), 'Preview performs no member-value query.' );

$applied = $importer->apply_import( $bundle, $map, $base_snapshot['revision'], $base_catalogue['native_signature'], $preview['impact_token'] );
profile_import_assert( is_array( $applied ) && true === ( $applied['success'] ?? null ), 'Apply commits a compatible bundle.' . ( is_wp_error( $applied ) ? ' [' . $applied->get_error_code() . ': ' . json_encode( $applied->get_error_data() ) . '; tx=' . json_encode( [ $database->transaction_starts, $database->transaction_commits, $database->transaction_rollbacks ] ) . '; tail=' . json_encode( array_slice( $database->queries, -12 ) ) . ']' : '' ) );
profile_import_assert( false === $applied['registration_enabled'], 'Apply reports the registration closed.' );
profile_import_assert( $preview['compiled_schema']['revision'] === $applied['compiled_revision'], 'Apply reports the read-back compiled revision.' );
profile_import_assert( [ 'bp_groups', 'bp_fields', 'bp_field_meta', 'option' ] === array_slice( $database->lock_events, -4 ), 'Apply locks groups, field/choice rows, metadata and the option in deterministic order.' );
$after_snapshot = $store->read();
profile_import_assert( $after_snapshot['configuration']['bindings']['profile.home']['field_id'] === 77, 'Readback contains the mapped Native field ID.' );
profile_import_assert( $after_snapshot['configuration']['bindings']['profile.contact']['field_id'] === 88, 'Readback preserves unrelated bindings.' );
profile_import_assert( $after_snapshot['configuration']['registration']['active_revision'] === $active_revision && $after_snapshot['configuration']['registration']['history'] === [ $active_revision ], 'Readback preserves active and history references.' );
profile_import_assert( false === $after_snapshot['configuration']['registration']['enabled'], 'Readback is a closed draft.' );
$writes_after_first_apply = $database->write_count;
$fresh_catalogue = $catalogue->snapshot();
$repeat_preview = $importer->preview_import( $bundle, $map, $after_snapshot['revision'], $fresh_catalogue['native_signature'] );
profile_import_assert( is_array( $repeat_preview ), 'Identical import previews after refreshing revisions.' );
$repeat_apply = $importer->apply_import( $bundle, $map, $after_snapshot['revision'], $fresh_catalogue['native_signature'], $repeat_preview['impact_token'] );
profile_import_assert( is_array( $repeat_apply ) && true === ( $repeat_apply['success'] ?? null ), 'Identical import converges after refreshing revisions.' );
profile_import_assert( $writes_after_first_apply === $database->write_count, 'Convergent apply does not rewrite identical Native/configuration state.' );

$malformed = $importer->preview_import( $bundle, [], $after_snapshot['revision'], $fresh_catalogue['native_signature'] );
profile_import_error( $malformed, 400, 'Malformed field map' );
$malformed_stale = $importer->preview_import( $bundle, [], str_repeat( '0', 64 ), $fresh_catalogue['native_signature'] );
profile_import_error( $malformed_stale, 409, 'Stale revision is rejected before mapping validation' );
$stale_preview_request = $importer->preview_import( $bundle, $map, str_repeat( '0', 64 ), $fresh_catalogue['native_signature'] );
profile_import_error( $stale_preview_request, 409, 'Valid preview request with stale revision' );
$wrong_token = $importer->apply_import( $bundle, $map, $after_snapshot['revision'], $fresh_catalogue['native_signature'], str_repeat( '0', 64 ) );
profile_import_error( $wrong_token, 409, 'Wrong impact token' );

$open_configuration = $after_snapshot['configuration'];
$open_configuration['registration']['enabled'] = true;
$open_revision = $store->read();
$open_write = $store->write( $open_revision, $open_configuration );
profile_import_assert( is_array( $open_write ) && true === ( $open_write['ok'] ?? null ), 'Fixture can publish an open active state through Store.' );
$open_snapshot = $store->read();
$open_catalogue = $catalogue->snapshot();
$open_preview = $importer->preview_import( $bundle, $map, $open_snapshot['revision'], $open_catalogue['native_signature'] );
profile_import_assert( is_array( $open_preview ), 'Open active form can be reviewed without mutation.' );
$open_writes = $database->write_count;
$open_malformed = $importer->apply_import( $bundle, [], $open_snapshot['revision'], $open_catalogue['native_signature'], $open_preview['impact_token'] );
profile_import_error( $open_malformed, 400, 'Malformed mapping is rejected before open-form refusal' );
$open_apply = $importer->apply_import( $bundle, $map, $open_snapshot['revision'], $open_catalogue['native_signature'], $open_preview['impact_token'] );
profile_import_error( $open_apply, 409, 'Open active registration refusal' );
profile_import_assert( $open_writes === $database->write_count, 'Open active refusal performs no configuration write.' );

$legacy_open_configuration = $after_snapshot['configuration'];
unset( $legacy_open_configuration['registration']['enabled'] );
$legacy_open_revision = $store->read();
$legacy_open_write = $store->write( $legacy_open_revision, $legacy_open_configuration );
profile_import_assert( is_array( $legacy_open_write ) && true === ( $legacy_open_write['ok'] ?? null ), 'Fixture stores a legacy published registration with no enabled key.' );
$legacy_open_snapshot = $store->read();
$legacy_open_catalogue = $catalogue->snapshot();
$legacy_open_preview = $importer->preview_import( $bundle, $map, $legacy_open_snapshot['revision'], $legacy_open_catalogue['native_signature'] );
profile_import_assert( is_array( $legacy_open_preview ), 'Legacy open registration can be reviewed without mutation.' );
$legacy_open_writes = $database->write_count;
$legacy_open_transactions = $database->transaction_starts;
$legacy_open_apply = $importer->apply_import( $bundle, $map, $legacy_open_snapshot['revision'], $legacy_open_catalogue['native_signature'], $legacy_open_preview['impact_token'] );
profile_import_error( $legacy_open_apply, 409, 'Legacy enabled-default-open registration refusal' );
profile_import_assert( $legacy_open_writes === $database->write_count && $legacy_open_transactions === $database->transaction_starts, 'Legacy open refusal causes no mutation or transaction.' );
$legacy_closed_configuration = $store->read()['configuration'];
$legacy_closed_configuration['registration']['enabled'] = false;
$legacy_closed_write = $store->write( $store->read(), $legacy_closed_configuration );
profile_import_assert( is_array( $legacy_closed_write ) && true === ( $legacy_closed_write['ok'] ?? null ), 'Fixture closes legacy registration before further import checks.' );

$closed_snapshot = $store->read();
$closed_configuration = $closed_snapshot['configuration'];
$closed_configuration['registration']['enabled'] = false;
$closed_write = $store->write( $closed_snapshot, $closed_configuration );
profile_import_assert( is_array( $closed_write ) && true === ( $closed_write['ok'] ?? null ), 'Fixture closes registration before further import checks.' );

$stale_snapshot = $store->read();
$stale_catalogue = $catalogue->snapshot();
$stale_preview = $importer->preview_import( $bundle, $map, $stale_snapshot['revision'], $stale_catalogue['native_signature'] );
profile_import_assert( is_array( $stale_preview ), 'Stale-race fixture preview succeeds before the change.' );
$changed_configuration = $stale_snapshot['configuration'];
$changed_configuration['policies']['profile.contact']['archived'] = true;
$changed = $store->write( $stale_snapshot, $changed_configuration );
profile_import_assert( is_array( $changed ) && true === ( $changed['ok'] ?? null ), 'Fixture changes config after preview.' );
$stale_apply = $importer->apply_import( $bundle, $map, $stale_snapshot['revision'], $stale_catalogue['native_signature'], $stale_preview['impact_token'] );
profile_import_error( $stale_apply, 409, 'Configuration revision race' );

$native_race_snapshot = $store->read();
$native_race_catalogue = $catalogue->snapshot();
$native_race_preview = $importer->preview_import( $bundle, $map, $native_race_snapshot['revision'], $native_race_catalogue['native_signature'] );
profile_import_assert( is_array( $native_race_preview ), 'Native-definition race fixture previews before a Native change.' );
$native_race_fields = $database->native_fields;
$native_race_writes = $database->write_count;
$native_race_transactions = $database->transaction_starts;
$database->native_fields[0]['description'] = 'Changed after import preview.';
wp_cache_delete( 77, 'bp_xprofile_fields' );
wp_cache_delete( 88, 'bp_xprofile_fields' );
$native_race_apply = $importer->apply_import( $bundle, $map, $native_race_snapshot['revision'], $native_race_catalogue['native_signature'], $native_race_preview['impact_token'] );
profile_import_error( $native_race_apply, 409, 'Native-definition signature race' );
profile_import_assert( $native_race_writes === $database->write_count && $native_race_transactions === $database->transaction_starts, 'Native-definition drift is rejected before transaction or Store write.' );
$database->native_fields = $native_race_fields;
wp_cache_delete( 77, 'bp_xprofile_fields' );
wp_cache_delete( 88, 'bp_xprofile_fields' );

$required_configuration = profile_import_config(
	[ 'profile.contact' => [ 'provider' => 'buddypress', 'field_id' => 88, 'semantic_role' => 'contact' ] ],
	[ 'profile.contact' => profile_import_policy( false ) ],
	profile_import_composition( 'profile.contact' )
);
[ $required_db, $required_store, $required_adapter, $required_catalogue, $required_compiler, $required_importer ] = profile_import_setup(
	[ profile_import_native_field( 77, 'Country' ), profile_import_native_field( 88, 'Contact' ), profile_import_native_field( 99, 'Required Native field', true ) ],
	$required_configuration
);
$required_snapshot = $required_store->read();
$required_catalogue_snapshot = $required_catalogue->snapshot();
$required_preview = $required_importer->preview_import( $bundle, $map, $required_snapshot['revision'], $required_catalogue_snapshot['native_signature'] );
profile_import_error( $required_preview, 400, 'Required Native field omitted from bundle' );

$candidate_snapshot = $store->read();
$candidate_catalogue = $catalogue->snapshot();
$bad_map = [ 'profile.home' => 999 ];
$incompatible = $importer->preview_import( $bundle, $bad_map, $candidate_snapshot['revision'], $candidate_catalogue['native_signature'] );
profile_import_error( $incompatible, 400, 'Incompatible selected Native definition' );
$private_bundle = $bundle;
$private_bundle['fields'][0]['definition']['visibility']['default_visibility'] = 'adminsonly';
profile_import_error( $importer->preview_import( $private_bundle, $map, $candidate_snapshot['revision'], $candidate_catalogue['native_signature'] ), 400, 'Incompatible Native privacy' );
$restricted_bundle = $bundle;
$restricted_bundle['fields'][0]['definition']['member_types'] = [ 'adult' ];
profile_import_error( $importer->preview_import( $restricted_bundle, $map, $candidate_snapshot['revision'], $candidate_catalogue['native_signature'] ), 400, 'Incompatible Native member-type restrictions' );

$before_failure = $database->raw();
$failure_snapshot = $store->read();
$failure_catalogue = $catalogue->snapshot();
$failure_bundle = $bundle;
$failure_bundle['registration_form']['description'] = 'Force Store readback after mutation.';
$failure_preview = $importer->preview_import( $failure_bundle, $map, $failure_snapshot['revision'], $failure_catalogue['native_signature'] );
profile_import_assert( is_array( $failure_preview ), 'Readback failure fixture gets a valid preview.' );
$database->fail_read_after_write = true;
$readback_failure = $importer->apply_import( $failure_bundle, $map, $failure_snapshot['revision'], $failure_catalogue['native_signature'], $failure_preview['impact_token'] );
profile_import_error( $readback_failure, 503, 'Store readback failure' );
$database->fail_read_after_write = false;
profile_import_assert( $before_failure === $database->raw(), 'Verified rollback restores raw configuration after readback failure.' );
profile_import_assert( ! $database->transaction_active, 'Readback failure leaves no importer transaction open.' );

$ambient_snapshot = $store->read();
$ambient_catalogue = $catalogue->snapshot();
$ambient_preview = $importer->preview_import( $bundle, $map, $ambient_snapshot['revision'], $ambient_catalogue['native_signature'] );
profile_import_assert( is_array( $ambient_preview ), 'Ambient transaction fixture gets a valid preview.' );
$database->transaction_active = true;
$ambient_apply = $importer->apply_import( $bundle, $map, $ambient_snapshot['revision'], $ambient_catalogue['native_signature'], $ambient_preview['impact_token'] );
profile_import_error( $ambient_apply, 503, 'Ambient transaction refusal' );
$database->transaction_active = false;
$database->unknown_transaction_state = true;
$unknown_apply = $importer->apply_import( $bundle, $map, $ambient_snapshot['revision'], $ambient_catalogue['native_signature'], $ambient_preview['impact_token'] );
profile_import_error( $unknown_apply, 503, 'Unknown transaction state refusal' );
$database->unknown_transaction_state = false;
$database->engine = 'MyISAM';
$nontransactional_apply = $importer->apply_import( $bundle, $map, $ambient_snapshot['revision'], $ambient_catalogue['native_signature'], $ambient_preview['impact_token'] );
profile_import_error( $nontransactional_apply, 503, 'Non-InnoDB refusal' );
$database->engine = 'InnoDB';

$commit_snapshot = $store->read();
$commit_catalogue = $catalogue->snapshot();
$commit_preview = $importer->preview_import( $bundle, $map, $commit_snapshot['revision'], $commit_catalogue['native_signature'] );
profile_import_assert( is_array( $commit_preview ), 'Commit uncertainty fixture gets a valid preview.' );
$database->commit_mode = 'active_failure';
$commit_failure = $importer->apply_import( $bundle, $map, $commit_snapshot['revision'], $commit_catalogue['native_signature'], $commit_preview['impact_token'] );
profile_import_error( $commit_failure, 503, 'Unconfirmed commit' );
profile_import_assert( ! $database->transaction_active, 'Unconfirmed active commit is rolled back when still owned.' );
$database->commit_mode = 'ok';

$overflow_snapshot = $store->read();
$overflow_catalogue = $catalogue->snapshot();
$overflow_preview = $importer->preview_import( $bundle, $map, $overflow_snapshot['revision'], $overflow_catalogue['native_signature'] );
profile_import_assert( is_array( $overflow_preview ), 'Definition-row overflow fixture gets a valid preview.' );
$database->definition_ids['bp_groups'] = range( 1, 20001 );
$overflow_starts = $database->transaction_starts;
$overflow_apply = $importer->apply_import( $bundle, $map, $overflow_snapshot['revision'], $overflow_catalogue['native_signature'], $overflow_preview['impact_token'] );
profile_import_error( $overflow_apply, 503, 'Definition table exceeding bounded lock size' );
profile_import_assert( $overflow_starts + 1 === $database->transaction_starts && ! $database->transaction_active, 'Oversized definition table is detected under lock and rolled back.' );
$database->definition_ids['bp_groups'] = [ 4 ];

$uncertain_snapshot = $store->read();
$uncertain_catalogue = $catalogue->snapshot();
$uncertain_bundle = $bundle;
$uncertain_bundle['registration_form']['description'] = 'Commit acknowledgement ambiguity.';
$uncertain_preview = $importer->preview_import( $uncertain_bundle, $map, $uncertain_snapshot['revision'], $uncertain_catalogue['native_signature'] );
profile_import_assert( is_array( $uncertain_preview ), 'Ambiguous-commit fixture gets a valid preview.' );
$before_ambiguous_commit = $database->raw();
$database->commit_mode = 'unknown_committed';
$ambiguous_commit = $importer->apply_import( $uncertain_bundle, $map, $uncertain_snapshot['revision'], $uncertain_catalogue['native_signature'], $uncertain_preview['impact_token'] );
profile_import_error( $ambiguous_commit, 503, 'Commit with lost acknowledgement' );
profile_import_assert( ! $database->transaction_active && $before_ambiguous_commit !== $database->raw(), 'Lost commit acknowledgement returns uncertainty even if commit took effect.' );
$database->commit_mode = 'ok';

$rollback_snapshot = $store->read();
$rollback_catalogue = $catalogue->snapshot();
$rollback_bundle = $bundle;
$rollback_bundle['registration_form']['description'] = 'Rollback acknowledgement failure.';
$rollback_preview = $importer->preview_import( $rollback_bundle, $map, $rollback_snapshot['revision'], $rollback_catalogue['native_signature'] );
profile_import_assert( is_array( $rollback_preview ), 'Rollback-failure fixture gets a valid preview.' );
$database->fail_read_after_write = true;
$database->fail_rollback = true;
$rollback_failure = $importer->apply_import( $rollback_bundle, $map, $rollback_snapshot['revision'], $rollback_catalogue['native_signature'], $rollback_preview['impact_token'] );
profile_import_error( $rollback_failure, 503, 'Unconfirmed rollback' );
profile_import_assert( $database->transaction_active, 'Unconfirmed rollback remains an uncertain active transaction.' );

profile_import_assert( 0 === $GLOBALS['profile_import_native_writes'], 'Import never writes Native field definitions.' );
profile_import_assert( $database->transaction_rollbacks > 0, 'Checked transaction control observed rollback paths.' );

// Portable directory v3 round-trips through the existing importer, remapping
// Native IDs while preserving stable directory keys and a closed v1 form draft.
$directory_registry = [ [ 'id' => 'trustees', 'label' => 'Trustees' ] ];
$directory_source_configuration = profile_import_config(
	[ 'profile.home' => [ 'provider' => 'buddypress', 'field_id' => 11, 'semantic_role' => 'country' ] ],
	[ 'profile.home' => profile_import_policy() ],
	profile_import_composition( 'profile.home' )
);
$directory_source_configuration['schema_version'] = 3;
$directory_source_configuration['directory'] = IARF_Directory_Configuration::empty();
$directory_source_configuration['directory']['details'][] = [ 'field_key' => 'profile.home', 'label' => '', 'icon' => 'globe' ];
$directory_source_configuration['directory']['member_types'][] = [ 'slug' => 'trustees', 'label' => '' ];
[ $directory_source_db, $directory_source_store, $directory_source_adapter, $directory_source_catalogue, $directory_source_compiler, $directory_source_importer ] = profile_import_setup(
	[ profile_import_native_field( 11, 'Country' ) ],
	$directory_source_configuration,
	$directory_registry
);
$directory_source_snapshot = $directory_source_store->read();
$directory_source_catalogue_snapshot = $directory_source_catalogue->snapshot();
$directory_exported = $directory_source_importer->export( $directory_source_snapshot['revision'], $directory_source_catalogue_snapshot['native_signature'] );
profile_import_assert( is_array( $directory_exported ) && 3 === $directory_exported['bundle']['schema_version'], 'Importer exports directory compositions as bundle v3.' );
$directory_bundle = $directory_exported['bundle'];
$directory_destination_configuration = profile_import_config(
	[ 'profile.contact' => [ 'provider' => 'buddypress', 'field_id' => 88, 'semantic_role' => 'contact' ] ],
	[ 'profile.contact' => profile_import_policy( false ) ],
	profile_import_composition( 'profile.contact' )
);
[ $directory_destination_db, $directory_destination_store, $directory_destination_adapter, $directory_destination_catalogue, $directory_destination_compiler, $directory_destination_importer ] = profile_import_setup(
	[ profile_import_native_field( 77, 'Country' ), profile_import_native_field( 88, 'Contact' ) ],
	$directory_destination_configuration,
	$directory_registry
);
$directory_destination_snapshot = $directory_destination_store->read();
$directory_destination_catalogue_snapshot = $directory_destination_catalogue->snapshot();
$directory_map = [ 'profile.home' => 77 ];
$directory_preview = $directory_destination_importer->preview_import(
	$directory_bundle,
	$directory_map,
	$directory_destination_snapshot['revision'],
	$directory_destination_catalogue_snapshot['native_signature']
);
profile_import_assert( is_array( $directory_preview ), 'Importer preview accepts a v3 directory bundle against the current catalogue.' );
profile_import_assert( 3 === $directory_preview['candidate_configuration']['schema_version'] && 77 === $directory_preview['candidate_configuration']['bindings']['profile.home']['field_id'], 'V3 import stores the local Native ID under its portable stable key.' );
profile_import_assert( $directory_bundle['directory'] === $directory_preview['candidate_configuration']['directory'], 'V3 import preserves directory references and mappings.' );
profile_import_assert( 1 === $directory_preview['candidate_configuration']['registration']['draft']['schema_version'] && false === $directory_preview['candidate_configuration']['registration']['enabled'], 'V3 directory import keeps registration schema independent and closed.' );
$missing_directory_type = $directory_bundle;
$missing_directory_type['directory']['member_types'][0]['slug'] = 'unregistered';
profile_import_error(
	$directory_destination_importer->preview_import( $missing_directory_type, $directory_map, $directory_destination_snapshot['revision'], $directory_destination_catalogue_snapshot['native_signature'] ),
	400,
	'Unregistered imported directory member type'
);
$directory_applied = $directory_destination_importer->apply_import(
	$directory_bundle,
	$directory_map,
	$directory_destination_snapshot['revision'],
	$directory_destination_catalogue_snapshot['native_signature'],
	$directory_preview['impact_token']
);
profile_import_assert( is_array( $directory_applied ) && true === ( $directory_applied['success'] ?? null ), 'Existing importer applies a compatible v3 directory bundle.' );
$directory_readback = $directory_destination_store->read();
profile_import_assert( 3 === $directory_readback['configuration']['schema_version'] && $directory_bundle['directory'] === $directory_readback['configuration']['directory'], 'V3 directory import persists and reads back through the existing root store.' );

$directory_only_source_configuration = $directory_source_configuration;
$directory_only_source_configuration['registration']['draft'] = null;
$directory_only_source_configuration['registration']['enabled'] = false;
[ $directory_only_source_db, $directory_only_source_store, $directory_only_source_adapter, $directory_only_source_catalogue, $directory_only_source_compiler, $directory_only_source_importer ] = profile_import_setup(
	[ profile_import_native_field( 11, 'Country' ) ],
	$directory_only_source_configuration,
	$directory_registry
);
$directory_only_source_snapshot = $directory_only_source_store->read();
$directory_only_source_catalogue_snapshot = $directory_only_source_catalogue->snapshot();
$directory_only_exported = $directory_only_source_importer->export( $directory_only_source_snapshot['revision'], $directory_only_source_catalogue_snapshot['native_signature'] );
profile_import_assert( is_array( $directory_only_exported ) && 3 === $directory_only_exported['bundle']['schema_version'] && null === $directory_only_exported['bundle']['registration_form'], 'Importer exports a directory independently when the registration draft is null.' );
$directory_only_bundle = $directory_only_exported['bundle'];
$preserved_active_revision = str_repeat( 'b', 64 );
$directory_only_destination_configuration = profile_import_config(
	[
		'profile.home' => [ 'provider' => 'buddypress', 'field_id' => 77, 'semantic_role' => 'country' ],
		'profile.contact' => [ 'provider' => 'buddypress', 'field_id' => 88, 'semantic_role' => 'contact' ],
	],
	[ 'profile.home' => profile_import_policy(), 'profile.contact' => profile_import_policy( false ) ],
	profile_import_composition( 'profile.home' ),
	$preserved_active_revision,
	false,
	[ $preserved_active_revision ]
);
[ $directory_only_destination_db, $directory_only_destination_store, $directory_only_destination_adapter, $directory_only_destination_catalogue, $directory_only_destination_compiler, $directory_only_destination_importer ] = profile_import_setup(
	[ profile_import_native_field( 77, 'Country' ), profile_import_native_field( 88, 'Contact' ) ],
	$directory_only_destination_configuration,
	$directory_registry
);
$directory_only_destination_snapshot = $directory_only_destination_store->read();
$directory_only_destination_catalogue_snapshot = $directory_only_destination_catalogue->snapshot();
$directory_only_map = [ 'profile.home' => 77 ];
$directory_only_preview = $directory_only_destination_importer->preview_import(
	$directory_only_bundle,
	$directory_only_map,
	$directory_only_destination_snapshot['revision'],
	$directory_only_destination_catalogue_snapshot['native_signature']
);
profile_import_assert( is_array( $directory_only_preview ) && null === $directory_only_preview['compiled_schema'], 'Directory-only preview reports no synthetic compiled form.' );
profile_import_assert( 77 === $directory_only_preview['candidate_configuration']['bindings']['profile.home']['field_id'], 'Directory-only preview remaps the stable key to the selected local Native ID.' );
profile_import_assert( is_array( $directory_only_destination_snapshot['configuration']['registration']['draft'] ) && $directory_only_destination_snapshot['configuration']['registration']['draft'] === $directory_only_preview['candidate_configuration']['registration']['draft'] && false === $directory_only_preview['candidate_configuration']['registration']['enabled'], 'Directory-only preview keeps the destination draft and leaves registration closed.' );
profile_import_assert( $preserved_active_revision === $directory_only_preview['candidate_configuration']['registration']['active_revision'] && [ $preserved_active_revision ] === $directory_only_preview['candidate_configuration']['registration']['history'], 'Directory-only preview preserves existing active and history metadata.' );
$directory_only_applied = $directory_only_destination_importer->apply_import(
	$directory_only_bundle,
	$directory_only_map,
	$directory_only_destination_snapshot['revision'],
	$directory_only_destination_catalogue_snapshot['native_signature'],
	$directory_only_preview['impact_token']
);
$directory_only_readback = $directory_only_destination_store->read();
profile_import_assert( is_array( $directory_only_applied ) && true === ( $directory_only_applied['success'] ?? null ) && is_string( $directory_only_applied['compiled_revision'] ?? null ) && false === ( $directory_only_applied['registration_enabled'] ?? null ), 'Directory-only import applies, compiles the kept draft for its revision, and leaves registration closed.' );
profile_import_assert( 3 === $directory_only_readback['configuration']['schema_version'] && 77 === $directory_only_readback['configuration']['bindings']['profile.home']['field_id'] && $directory_only_destination_snapshot['configuration']['registration']['draft'] === $directory_only_readback['configuration']['registration']['draft'] && false === $directory_only_readback['configuration']['registration']['enabled'], 'Directory-only apply persists the remapped directory with registration closed and the destination draft kept.' );
profile_import_assert( $preserved_active_revision === $directory_only_readback['configuration']['registration']['active_revision'] && [ $preserved_active_revision ] === $directory_only_readback['configuration']['registration']['history'], 'Directory-only apply preserves active and history metadata.' );

// The kept draft must still compile against the bundle's directory: a draft that uses a field the bundle leaves out refuses the import and changes nothing.
[ , $stale_store, , $stale_catalogue, , $stale_importer ] = profile_import_setup(
	[ profile_import_native_field( 77, 'Country' ), profile_import_native_field( 88, 'Contact' ) ],
	profile_import_config(
		[ 'profile.contact' => [ 'provider' => 'buddypress', 'field_id' => 88, 'semantic_role' => 'contact' ] ],
		[ 'profile.contact' => profile_import_policy( false ) ],
		profile_import_composition( 'profile.contact' ),
		$preserved_active_revision,
		false,
		[ $preserved_active_revision ]
	),
	$directory_registry
);
$stale_snapshot = $stale_store->read();
$stale_catalogue_snapshot = $stale_catalogue->snapshot();
$stale_preview = $stale_importer->preview_import( $directory_only_bundle, $directory_only_map, $stale_snapshot['revision'], $stale_catalogue_snapshot['native_signature'] );
profile_import_assert( is_array( $stale_preview ), 'Directory-only preview is available for a draft that uses a field the bundle omits.' );
$stale_applied = $stale_importer->apply_import( $directory_only_bundle, $directory_only_map, $stale_snapshot['revision'], $stale_catalogue_snapshot['native_signature'], $stale_preview['impact_token'] );
profile_import_assert( is_wp_error( $stale_applied ), 'A kept draft that the bundle no longer makes eligible refuses the import.' );
profile_import_assert( $stale_snapshot['configuration'] === $stale_store->read()['configuration'], 'The refused import leaves the destination configuration unchanged.' );

$null_draft_without_directory = $directory_only_source_configuration;
unset( $null_draft_without_directory['directory'] );
$null_draft_without_directory['schema_version'] = 2;
[ $null_form_db, $null_form_store, $null_form_adapter, $null_form_catalogue, $null_form_compiler, $null_form_importer ] = profile_import_setup(
	[ profile_import_native_field( 11, 'Country' ) ],
	$null_draft_without_directory,
	$directory_registry
);
$null_form_snapshot = $null_form_store->read();
$null_form_catalogue_snapshot = $null_form_catalogue->snapshot();
profile_import_error(
	$null_form_importer->export( $null_form_snapshot['revision'], $null_form_catalogue_snapshot['native_signature'] ),
	400,
	'Null registration drafts without a directory remain non-exportable'
);

// A destination whose bound field no longer exists still reads, with the field listed. An
// import that would keep that stale binding is refused, naming the missing binding.
[ $degraded_database, $degraded_store, , $degraded_catalogue_service, , $degraded_importer ] = profile_import_setup(
	[ profile_import_native_field( 77, 'Country' ) ],
	$destination_configuration
);
$degraded_stored = $degraded_store->read();
$degraded_snapshot = $degraded_catalogue_service->snapshot();
profile_import_assert( ! is_wp_error( $degraded_snapshot ) && 'profile.contact' === ( $degraded_snapshot['issues'][0]['field_key'] ?? null ), 'A destination with a deleted bound field still reads, with the field listed.' );
$degraded_preview = $degraded_importer->preview_import( $degraded_bundle, $degraded_map, $degraded_stored['revision'], $degraded_snapshot['native_signature'] );
profile_import_error( $degraded_preview, 400, 'An import that keeps a deleted bound field' );
profile_import_assert( 'profile_configuration_binding_missing' === $degraded_preview->get_error_code(), 'The refusal must name the missing binding.' );

fwrite( STDOUT, "Profile configuration importer tests passed ({$profile_import_assertions} assertions).\n" );
