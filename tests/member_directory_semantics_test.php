<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$legacy_child = '--legacy-child' === ( $argv[1] ?? '' );
$GLOBALS['member_directory_options'] = [];
$GLOBALS['member_directory_hooks'] = [];
$GLOBALS['member_directory_filters'] = [];
$GLOBALS['member_directory_current_user'] = 7;
$GLOBALS['member_directory_admin_ids'] = [ 99 ];
$GLOBALS['member_directory_meta'] = [];
$GLOBALS['member_directory_hidden_by_owner'] = [];
$GLOBALS['member_directory_visibility_rows'] = [];
$GLOBALS['member_directory_meta_prime_calls'] = 0;
$GLOBALS['member_directory_meta_primed'] = [];
$GLOBALS['member_directory_user_queries'] = [];
$GLOBALS['member_directory_value_reads'] = [];
$GLOBALS['member_directory_field_id_reads'] = 0;
$GLOBALS['member_directory_facet_queries'] = [];
$GLOBALS['member_directory_database_values'] = [];
$GLOBALS['member_directory_unapproved_ids'] = [];
$GLOBALS['member_directory_post_cutoff_missing_ids'] = [];
$GLOBALS['member_directory_approval'] = [];
$GLOBALS['member_directory_hidden_filter_present'] = false;

final class MemberDirectoryWpError {}

final class MemberDirectoryWpdb {
	public string $usermeta = 'wp_usermeta';
	public string $last_error = '';
	public array $last_prepared = [];
	public array $pending_prepare = [];

	public function prepare( $query, ...$args ) {
		$this->pending_prepare = [ 'query' => (string) $query, 'args' => $args ];
		return (string) $query;
	}

	public function get_var( $query ) {
		$this->last_prepared = $this->pending_prepare;
		$GLOBALS['member_directory_field_id_reads']++;
		foreach ( $this->pending_prepare['args'] ?? [] as $name ) {
			if ( isset( $GLOBALS['member_directory_legacy_ids'][ $name ] ) ) {
				return $GLOBALS['member_directory_legacy_ids'][ $name ];
			}
		}
		return null;
	}

	public function get_results( $query ) {
		if ( str_contains( (string) $query, 'wp_bp_xprofile_meta' ) ) {
			$rows = [];
			foreach ( $GLOBALS['member_directory_meta'] as $field_id => $meta ) {
				$asked = array_intersect_key( $meta, [ 'default_visibility' => 1, 'allow_custom_visibility' => 1 ] );
				foreach ( $asked as $key => $value ) $rows[] = (object) [ 'id' => $field_id, 'type' => $GLOBALS['member_directory_field_types'][ $field_id ] ?? 'textbox', 'meta_key' => $key, 'meta_value' => $value ];
			}
			return $rows;
		}
		$this->last_prepared = $this->pending_prepare;
		if ( false !== strpos( (string) $query, 'usermeta' ) ) {
			return $GLOBALS['member_directory_visibility_rows'];
		}
		return [];
	}

	public function get_col( $query ) {
		$prepared = $this->pending_prepare;
		$this->last_prepared = $prepared;
		$args = $prepared['args'] ?? [];
		if ( false === strpos( (string) $query, 'SELECT DISTINCT d.value' ) || ! isset( $args[0] ) ) {
			return [];
		}
		$field_id = (int) $args[0];
		$excluded = array_map( 'intval', array_slice( $args, 1 ) );
		$GLOBALS['member_directory_facet_queries'][] = [ 'query' => (string) $query, 'args' => $args ];
		$values = [];
		foreach ( $GLOBALS['member_directory_database_values'][ $field_id ] ?? [] as $row ) {
			if ( in_array( (int) $row['user_id'], $excluded, true ) ) {
				continue;
			}
			if ( '' !== (string) $row['value'] ) {
				$values[] = (string) $row['value'];
			}
		}
		$values = array_values( array_unique( $values ) );
		sort( $values );
		return $values;
	}
}
$GLOBALS['wpdb'] = new MemberDirectoryWpdb();
$GLOBALS['member_directory_legacy_ids'] = [
	'Country' => 75,
	'IARF Chapter' => 76,
	'Chapter' => 76,
	'IARF Member Organisation' => 77,
	'Member Organisation' => 77,
	'Organisation' => 77,
	'Function' => 78,
	'Bio' => 79,
	'Biography' => 79,
];

function is_wp_error( $value ) { return $value instanceof MemberDirectoryWpError; }
function get_option( $name, $default = null ) { return $GLOBALS['member_directory_options'][ $name ] ?? $default; }
function add_action( $hook, $callback, ...$args ) {
	$GLOBALS['member_directory_hooks'][ $hook ][] = $callback;
	return true;
}
function add_filter( $hook, $callback, ...$args ) {
	$GLOBALS['member_directory_filters'][ $hook ][] = $callback;
	return true;
}
function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['member_directory_filters'][ $hook ] ?? [] as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function has_filter( $hook, $callback = false ) {
	if ( 'bp_xprofile_get_hidden_fields_for_user' === $hook && $GLOBALS['member_directory_hidden_filter_present'] ) {
		return 10;
	}
	return false;
}
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function get_current_user_id() { return (int) $GLOBALS['member_directory_current_user']; }
function current_user_can( $capability ) {
	return 'manage_options' === $capability && in_array( get_current_user_id(), $GLOBALS['member_directory_admin_ids'], true );
}
function iarf_user_is_site_administrator( $user_id ) {
	return in_array( (int) $user_id, $GLOBALS['member_directory_admin_ids'], true );
}
function iarf_user_is_approved( $user_id ) {
	return $GLOBALS['member_directory_approval'][ (int) $user_id ] ?? true;
}
function bp_xprofile_get_meta( $field_id, $object_type, $meta_key, $single = true ) {
	$field = $GLOBALS['member_directory_meta'][ (int) $field_id ] ?? [];
	return $field[ $meta_key ] ?? ( 'member_type' === $meta_key ? [] : '' );
}
function bp_xprofile_get_groups( $args = [] ) {
	$fields = [];
	foreach ( array_keys( $GLOBALS['member_directory_meta'] ) as $field_id ) {
		$fields[] = (object) [ 'id' => (int) $field_id, 'name' => 'Field ' . $field_id ];
	}
	return [ (object) [ 'id' => 1, 'name' => 'Profile', 'fields' => $fields ] ];
}
function update_meta_cache( $meta_type, $object_ids ) {
	$GLOBALS['member_directory_meta_prime_calls']++;
	foreach ( (array) $object_ids as $object_id ) {
		$GLOBALS['member_directory_meta_primed'][ (int) $object_id ] = true;
	}
	return [];
}
function get_user_meta( $user_id, $meta_key = '', $single = false ) {
	if ( 'bp_xprofile_visibility_levels' !== $meta_key ) return '';
	$user_id = (int) $user_id;
	foreach ( $GLOBALS['member_directory_visibility_rows'] as $row ) {
		if ( (int) ( $row->user_id ?? 0 ) === $user_id ) {
			return maybe_unserialize( $row->meta_value ?? '' );
		}
	}
	return '';
}
function bp_is_active( $component ) {
	return 'friends' === $component;
}
function friends_get_friend_user_ids( $user_id ) {
	return [];
}
function bp_xprofile_fullname_field_id() {
	return 1;
}
function bp_xprofile_get_hidden_fields_for_user( $owner_id, $viewer_id ) {
	return $GLOBALS['member_directory_hidden_by_owner'][ (int) $owner_id ] ?? [];
}
function maybe_unserialize( $value ) {
	if ( ! is_string( $value ) ) return $value;
	$decoded = @unserialize( $value );
	return false === $decoded && 'b:0;' !== $value ? $value : $decoded;
}
function buddypress() {
	return (object) [ 'profile' => (object) [
		'table_name_fields' => 'wp_bp_xprofile_fields',
		'table_name_meta' => 'wp_bp_xprofile_meta',
		'table_name_data' => 'wp_bp_xprofile_data',
	] ];
}
function xprofile_get_field_data( $field, $user_id ) {
	$GLOBALS['member_directory_value_reads'][] = [ $field, (int) $user_id ];
	if ( ! is_numeric( $field ) ) {
		return 'label-value-' . (string) $field;
	}
	return 'field-' . (int) $field . '-user-' . (int) $user_id;
}

function iarf_unapproved_user_ids(): array|false {
	$ids = array_merge( $GLOBALS['member_directory_unapproved_ids'], $GLOBALS['member_directory_post_cutoff_missing_ids'] ?? [] );
	return array_values( array_filter( $ids, static fn( $id ) => ! iarf_user_is_approved( $id ) ) );
}

final class WP_User_Query {
	private array $args;

	public function __construct( array $args ) {
		$this->args = $args;
		$GLOBALS['member_directory_user_queries'][] = $args;
	}

	public function get_results() {
		return isset( $this->args['date_query'] )
			? $GLOBALS['member_directory_post_cutoff_missing_ids']
			: $GLOBALS['member_directory_unapproved_ids'];
	}
}

final class MemberDirectoryRequest {
	public function __construct( private array $params = [] ) {}
	public function get_param( $name ) { return $this->params[ $name ] ?? null; }
}

function member_directory_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Member directory semantics test failed: {$message}\n" );
		exit( 1 );
	}
}

if ( $legacy_child ) {
	require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php';
	require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-system-service.php';
	$GLOBALS['member_directory_meta'] = [
		75 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled', 'member_type' => [] ],
		76 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled', 'member_type' => [] ],
		77 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled', 'member_type' => [] ],
	];
	$GLOBALS['member_directory_database_values'] = [ 75 => [ [ 'user_id' => 2, 'value' => 'Legacy Country' ] ] ];
	member_directory_assert( ! class_exists( 'IARF_Profile_Manager_Module' ), 'legacy child unexpectedly loaded the profile-manager module' );
	member_directory_assert( iarf_get_profile_field_id( 'country', [ 'Country' ] ) === 75, 'unmanaged lookup did not retain the legacy label resolver' );
	member_directory_assert( iarf_get_extended_member_data( 2, 99 )['country'] === 'field-75-user-2', 'legacy extended profile lookup changed' );
	echo "Member directory legacy subprocess passed.\n";
	exit( 0 );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-policy.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-configuration-store.php';

if ( ! $legacy_child ) {
	final class MemberDirectoryCatalogue {
		public array|MemberDirectoryWpError|Throwable|false $snapshot_result = [];
		public int $snapshot_calls = 0;
		public array $applicability_calls = [];

		public function snapshot() {
			$this->snapshot_calls++;
			if ( $this->snapshot_result instanceof Throwable ) {
				throw $this->snapshot_result;
			}
			return $this->snapshot_result;
		}

		public function is_applicable( array $field, int $user_id ): bool {
			$field_id = (int) ( $field['source']['field_id'] ?? 0 );
			$this->applicability_calls[] = [ $field_id, $user_id ];
			return ! in_array( $field_id, $GLOBALS['member_directory_inapplicable_fields'], true );
		}
	}
	$GLOBALS['member_directory_inapplicable_fields'] = [];
	$GLOBALS['member_directory_catalogue'] = new MemberDirectoryCatalogue();

	final class IARF_Profile_Manager_Module {
		public function catalogue(): MemberDirectoryCatalogue {
			return $GLOBALS['member_directory_catalogue'];
		}
	}

	final class WP_REST_Request {
		private array $params = [];
		public function __construct( $method = 'GET', $route = '/' ) {}
		public function get_param( $name ) { return $this->params[ $name ] ?? null; }
		public function set_param( $name, $value ) { $this->params[ $name ] = $value; }
	}
}

function member_directory_field( string $role, int $field_id, string $visibility = 'public', string $custom_visibility = 'disabled', array $member_types = [] ): array {
	return [
		'field_key' => 'profile.' . $role,
		'semantic_role' => $role,
		'source' => [ 'provider' => 'buddypress', 'field_id' => $field_id ],
		'member_types' => $member_types,
		'visibility' => [ 'default_visibility' => $visibility, 'allow_custom_visibility' => $custom_visibility ],
	];
}

function member_directory_configuration( array $roles ): string {
	$bindings = [];
	foreach ( $roles as $role => $field_id ) {
		$bindings[ 'profile.' . $role ] = [
			'provider' => 'buddypress',
			'field_id' => $field_id,
			'semantic_role' => $role,
		];
	}
	return (string) wp_json_encode( [
		'schema_version' => 1,
		'bindings' => $bindings,
		'policies' => [],
		'registration' => [ 'draft' => null, 'active_revision' => null ],
	] );
}

function member_directory_set_snapshot( array $fields, string $revision = 'directory-revision-1' ): void {
	$GLOBALS['member_directory_catalogue']->snapshot_result = [
		'fields' => $fields,
		'catalogue_revision' => $revision,
	];
}

function member_directory_fire_native_hook( string $hook ): void {
	foreach ( $GLOBALS['member_directory_hooks'][ $hook ] ?? [] as $callback ) {
		$callback();
	}
}

function wp_json_encode( $value ) { return json_encode( $value ); }

$semantic_fields = [
	'profile.country' => member_directory_field( 'country', 101 ),
	'profile.chapter' => member_directory_field( 'chapter', 102, 'public', 'allowed' ),
	'profile.organisation' => member_directory_field( 'organisation', 103 ),
	'profile.bio' => member_directory_field( 'bio', 105 ),
];
member_directory_set_snapshot( $semantic_fields );
$GLOBALS['member_directory_options']['iarf_profile_configuration_v1'] = member_directory_configuration( [
	'country' => 101,
	'chapter' => 102,
	'organisation' => 103,
	'bio' => 105,
] );
$GLOBALS['member_directory_meta'] = [
	101 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled', 'member_type' => [] ],
	102 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed', 'member_type' => [] ],
	103 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled', 'member_type' => [] ],
	105 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled', 'member_type' => [] ],
];
$GLOBALS['member_directory_hidden_by_owner'] = [ 55 => [ 102 ] ];
$GLOBALS['member_directory_visibility_rows'] = [
	(object) [ 'user_id' => 55, 'meta_value' => serialize( [ 102 => 'friends' ] ) ],
];
$GLOBALS['member_directory_database_values'] = [
	101 => [
		[ 'user_id' => 7, 'value' => 'Canada' ],
		[ 'user_id' => 4, 'value' => 'Pending Country' ],
	],
	102 => [
		[ 'user_id' => 7, 'value' => 'Visible Chapter' ],
		[ 'user_id' => 55, 'value' => 'Hidden Chapter' ],
		[ 'user_id' => 4, 'value' => 'Pending Chapter' ],
	],
	103 => [
		[ 'user_id' => 7, 'value' => 'Open Organisation' ],
		[ 'user_id' => 4, 'value' => 'Pending Organisation' ],
	],
];
$GLOBALS['member_directory_unapproved_ids'] = [ 4 ];
$GLOBALS['member_directory_approval'][4] = false;

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php';
function iarf_rest_is_client_request( $request ): bool { unset( $request ); return true; }
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-query-privacy-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-system-service.php';

$semantic = iarf_get_profile_semantic_fields();
member_directory_assert( $semantic['managed'] === true, 'valid configured roles were not marked managed' );
member_directory_assert( array_keys( $semantic['fields'] ) === [ 'country', 'chapter', 'organisation', 'bio' ], 'semantic roles were not mapped from the catalogue' );
member_directory_assert( iarf_get_profile_field_id( 'country', [ 'Country' ] ) === 101, 'managed role did not take priority over a different legacy label ID' );
member_directory_assert( $GLOBALS['member_directory_field_id_reads'] === 0, 'managed resolution queried the legacy field-name table' );
$first_snapshot_count = $GLOBALS['member_directory_catalogue']->snapshot_calls;
iarf_get_profile_field_id( 'chapter', [ 'IARF Chapter', 'Chapter' ] );
iarf_get_profile_field_id( 'organisation', [ 'IARF Member Organisation', 'Organisation' ] );
member_directory_assert( $GLOBALS['member_directory_catalogue']->snapshot_calls === $first_snapshot_count, 'semantic catalogue snapshot was repeated without invalidation' );

$service = IARF_Member_Query_Privacy_Service::instance();
$filtered = $service->filter_member_query_args( [], new MemberDirectoryRequest( [
	'countries' => [ 'CA' ],
	'profile_fields' => [ 'chapter' => 'Open Chapter', 'organization' => 'Open Organisation' ],
] ) );
$friendly = $filtered['xprofile_query'];
member_directory_assert( $friendly[0]['field'] === 101 && $friendly[1]['field'] === 102 && $friendly[2]['field'] === 103, 'Native xprofile filters did not use configured semantic field IDs' );
member_directory_assert( $friendly[2]['value'] === 'Open Organisation', 'organization alias did not resolve through canonical organisation role' );
$resolver = new ReflectionMethod( IARF_Member_Query_Privacy_Service::class, 'resolve_member_profile_field' );
$resolver->setAccessible( true );
member_directory_assert(
	$resolver->invoke( $service, [ 'Shared Name' ], 'country' ) === 101
		&& $resolver->invoke( $service, [ 'Shared Name' ], 'bio' ) === 105,
	'member field resolver cache did not include semantic role'
);

$organization_alias = $service->filter_member_query_args( [], new MemberDirectoryRequest( [
	'profile_fields' => [ 'organisation' => 'Open Organisation' ],
] ) );
member_directory_assert( $organization_alias['xprofile_query'][0]['field'] === 103, 'organisation alias resolved to a different semantic field' );

$missing_role = $service->filter_member_query_args( [ 'include' => [ 12 ] ], new MemberDirectoryRequest( [
	'profile_fields' => [ 'function' => 'Secretary' ],
] ) );
member_directory_assert( $missing_role['include'] === [ 0 ], 'unresolved managed role did not force an empty include list' );
member_directory_assert( ! isset( $missing_role['xprofile_query'] ), 'unresolved role was converted to an arbitrary label query' );

$before_missing_value_reads = count( $GLOBALS['member_directory_value_reads'] );
$GLOBALS['member_directory_inapplicable_fields'] = [ 102 ];
$GLOBALS['member_directory_hidden_by_owner'][ 8 ] = [ 101 ];
$extended = iarf_get_extended_member_data( 8, 7 );
member_directory_assert( $extended['country'] === false, 'hidden configured field was exposed to another viewer' );
member_directory_assert( $extended['chapter'] === false, 'Native member-type applicability was not applied to the target owner' );
member_directory_assert( $extended['organisation'] === 'field-103-user-8', 'applicable visible semantic field was not read by Native ID' );
member_directory_assert( $extended['function'] === false, 'missing configured role returned a legacy value' );
member_directory_assert( count( $GLOBALS['member_directory_value_reads'] ) === $before_missing_value_reads + 2, 'hidden, inapplicable, or missing roles triggered value queries' );
member_directory_assert( ! array_filter( $GLOBALS['member_directory_value_reads'], static fn( $read ) => ! is_numeric( $read[0] ) ), 'managed projection queried profile values by label' );

$GLOBALS['member_directory_catalogue']->snapshot_result['fields']['profile.chapter']['member_types'] = [ 'chapter-member' ];
$GLOBALS['member_directory_catalogue']->snapshot_result['catalogue_revision'] = 'restricted-chapter';
member_directory_fire_native_hook( 'xprofile_fields_saved_field' );
$unresolved_chapter = $service->filter_member_query_args( [], new MemberDirectoryRequest( [
	'profile_fields' => [ 'chapter' => 'Visible Chapter' ],
] ) );
member_directory_assert( $unresolved_chapter['include'] === [ 0 ], 'member-type-restricted semantic field did not fail closed for an ordinary viewer' );
$GLOBALS['member_directory_current_user'] = 99;
$admin_chapter = $service->filter_member_query_args( [], new MemberDirectoryRequest( [
	'profile_fields' => [ 'chapter' => 'Visible Chapter' ],
] ) );
member_directory_assert( $admin_chapter['xprofile_query'][0]['field'] === 102, 'site administrator could not filter by a Native member-type-restricted field' );
$GLOBALS['member_directory_current_user'] = 7;
$GLOBALS['member_directory_catalogue']->snapshot_result['fields']['profile.chapter']['member_types'] = [];
$GLOBALS['member_directory_catalogue']->snapshot_result['catalogue_revision'] = 'directory-revision-1';
member_directory_fire_native_hook( 'xprofile_fields_saved_field' );
$GLOBALS['member_directory_inapplicable_fields'] = [];

$before_raw_invalidation = $GLOBALS['member_directory_catalogue']->snapshot_calls;
$GLOBALS['member_directory_options']['iarf_profile_configuration_v1'] = member_directory_configuration( [
	'country' => 111,
	'chapter' => 102,
	'organisation' => 103,
	'bio' => 105,
] );
$GLOBALS['member_directory_catalogue']->snapshot_result['fields']['profile.country'] = member_directory_field( 'country', 111 );
member_directory_assert( iarf_get_profile_field_id( 'country', [ 'Country' ] ) === 111, 'raw configuration byte change did not invalidate semantic bindings' );
member_directory_assert( $GLOBALS['member_directory_catalogue']->snapshot_calls === $before_raw_invalidation + 1, 'raw configuration change did not refresh exactly one catalogue snapshot' );

$before_native_invalidation = $GLOBALS['member_directory_catalogue']->snapshot_calls;
$GLOBALS['member_directory_catalogue']->snapshot_result['fields']['profile.country'] = member_directory_field( 'country', 112 );
member_directory_fire_native_hook( 'xprofile_fields_saved_field' );
member_directory_assert( iarf_get_profile_field_id( 'country', [ 'Country' ] ) === 112, 'Native field-save hook did not refresh semantic field IDs' );
member_directory_assert( $GLOBALS['member_directory_catalogue']->snapshot_calls === $before_native_invalidation + 1, 'Native save hook did not refresh exactly one catalogue snapshot' );

$before_delete_invalidation = $GLOBALS['member_directory_catalogue']->snapshot_calls;
$GLOBALS['member_directory_catalogue']->snapshot_result['fields']['profile.country'] = member_directory_field( 'country', 113 );
member_directory_fire_native_hook( 'xprofile_fields_deleted_field' );
member_directory_assert( iarf_get_profile_field_id( 'country', [ 'Country' ] ) === 113, 'Native field-delete hook did not refresh semantic field IDs' );
member_directory_assert( $GLOBALS['member_directory_catalogue']->snapshot_calls === $before_delete_invalidation + 1, 'Native delete hook did not refresh exactly one catalogue snapshot' );

$GLOBALS['member_directory_options']['iarf_profile_configuration_v1'] = member_directory_configuration( [
	'country' => 113,
	'chapter' => 102,
	'organisation' => 103,
	'bio' => 105,
] );
$GLOBALS['member_directory_catalogue']->snapshot_result = false;
$failed_snapshot = iarf_get_profile_semantic_fields();
member_directory_assert( $failed_snapshot['managed'] === true && $failed_snapshot['fields'] === [], 'unavailable catalogue did not fail closed' );
member_directory_assert( iarf_get_profile_field_id( 'country', [ 'Country' ] ) === 0, 'unavailable catalogue fell back to a legacy field label' );

$GLOBALS['member_directory_catalogue']->snapshot_result = [
	'catalogue_revision' => 'duplicate-role',
	'fields' => [
		'profile.country' => member_directory_field( 'country', 113 ),
		'profile.country_copy' => member_directory_field( 'country', 114 ),
	],
];
member_directory_fire_native_hook( 'xprofile_fields_saved_field' );
$duplicate_snapshot = iarf_get_profile_semantic_fields();
member_directory_assert( $duplicate_snapshot['managed'] === true && $duplicate_snapshot['fields'] === [], 'duplicate catalogue roles did not fail closed' );

$GLOBALS['member_directory_catalogue']->snapshot_result = new MemberDirectoryWpError();
$GLOBALS['member_directory_current_user'] = 7;
$GLOBALS['member_directory_options']['iarf_registration_approval_cutoff_v1'] = '2026-01-01 00:00:00';
$GLOBALS['member_directory_unapproved_ids'] = [ 4, 5 ];
$GLOBALS['member_directory_post_cutoff_missing_ids'] = [ 8, 9, 10 ];
$GLOBALS['member_directory_approval'] = [ 4 => false, 5 => false, 8 => false, 9 => true, 10 => true ];
$GLOBALS['member_directory_admin_ids'][] = 9;
$GLOBALS['member_directory_user_queries'] = [];
$cutoff_filtered = $service->filter_member_query_args( [], new MemberDirectoryRequest() );
member_directory_assert( $cutoff_filtered['exclude'] === [ 4, 5, 8 ], 'post-cutoff accounts missing approval state were not excluded safely' );

$duplicate_config = [
	'schema_version' => 1,
	'bindings' => [
		'profile.one' => [ 'provider' => 'buddypress', 'field_id' => 201, 'semantic_role' => 'country' ],
		'profile.two' => [ 'provider' => 'buddypress', 'field_id' => 202, 'semantic_role' => 'country' ],
	],
	'policies' => [],
	'registration' => [ 'draft' => null, 'active_revision' => null ],
];
$GLOBALS['member_directory_options']['iarf_profile_configuration_v1'] = (string) wp_json_encode( $duplicate_config );
$before_invalid_configuration = $GLOBALS['member_directory_catalogue']->snapshot_calls;
$invalid_configuration = iarf_get_profile_semantic_fields();
member_directory_assert( $invalid_configuration['managed'] === true && $invalid_configuration['fields'] === [], 'duplicate configured roles did not fail closed' );
member_directory_assert( $GLOBALS['member_directory_catalogue']->snapshot_calls === $before_invalid_configuration, 'invalid duplicate configuration reached the Native catalogue' );

$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --legacy-child';
$process = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
member_directory_assert( is_resource( $process ), 'legacy compatibility subprocess could not start' );
fclose( $pipes[0] );
$legacy_stdout = stream_get_contents( $pipes[1] );
$legacy_stderr = stream_get_contents( $pipes[2] );
fclose( $pipes[1] );
fclose( $pipes[2] );
$legacy_status = proc_close( $process );
member_directory_assert( 0 === $legacy_status, 'module-absent legacy subprocess failed: ' . trim( (string) $legacy_stderr ) );
member_directory_assert( false !== strpos( (string) $legacy_stdout, 'passed' ), 'module-absent legacy subprocess did not finish its checks' );

echo "Member directory semantics test passed.\n";
