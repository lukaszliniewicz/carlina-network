<?php
/**
 * Verifies exact PandaTask note route classifications through the inventory builder.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

$root = dirname( __DIR__ );
// The rows file that the builder writes exits without this constant.
define( 'ABSPATH', $root . '/' );
$permission = 'Pandatask\\Http\\Rest\\V1\\PermissionChecker::check_user_logged_in_permission';
$note_handler = 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler';
$asset_handler = 'Pandatask\\Http\\Rest\\V1\\NoteAssetRouteHandler';
$id_arg = array(
	'type'    => 'integer',
	'minimum' => 1,
	'maximum' => 9007199254740991,
);
$per_page_arg = array(
	'type'    => 'integer',
	'minimum' => 1,
	'maximum' => 100,
);
$list_args = array(
	'scope'       => array(
		'type' => 'string',
		'enum' => array( 'visible', 'private', 'board' ),
	),
	'state'       => array(
		'type' => 'string',
		'enum' => array( 'active', 'trash', 'all' ),
	),
	'board_name'  => array(
		'type'    => 'string',
		'pattern' => '^[a-z0-9][a-z0-9_-]{0,190}$',
	),
	'search'      => array(
		'type'      => 'string',
		'maxLength' => 200,
	),
	'category_id' => $id_arg,
	'target_id'   => $id_arg,
	'target_type' => array(
		'type' => 'string',
		'enum' => array( 'project', 'task', 'note' ),
	),
	'unfiled'     => array( 'type' => 'boolean' ),
	'source_key'  => array(
		'type'    => 'string',
		'pattern' => '^[a-f0-9]{64}$',
	),
	'sort'        => array(
		'type' => 'string',
		'enum' => array( 'updated', 'newest', 'oldest', 'reading' ),
	),
	'page'        => $id_arg,
	'per_page'    => $per_page_arg,
);

$make_case = static function (
	array $methods,
	string $path,
	string $callback,
	array $args,
	string $resolver,
	string $projection,
	string $idempotency,
	string $resource_type = 'note'
) use ( $permission ): array {
	return array(
		'route'           => array(
			'namespace'           => 'pandatask/v1',
			'methods'             => $methods,
			'path'                => $path,
			'callback'            => $callback,
			'permission_callback' => $permission,
			'args'                => $args,
		),
		'resource_type'   => $resource_type,
		'resolver'        => $resolver,
		'projection'      => $projection,
		'idempotency'     => $idempotency,
	);
};

$note_id_path = '/pandatask/v1/notes/(?P<id>\\d+)';
$asset_id_path = $note_id_path . '/assets/(?P<asset_id>\\d+)';
$cases = array(
	$make_case( array( 'GET' ), '/pandatask/v1/notes', $note_handler . '::list_notes', $list_args, 'collection', 'note_collection.relationship', 'safe', 'note_collection' ),
	$make_case( array( 'POST' ), '/pandatask/v1/notes', $note_handler . '::capture', array(), 'collection', 'note.relationship', 'required-caller-key', 'note_collection' ),
	$make_case( array( 'GET' ), $note_id_path, $note_handler . '::get_note', array( 'id' => $id_arg ), 'route_params:id', 'note.relationship', 'safe' ),
	$make_case( array( 'PATCH' ), $note_id_path, $note_handler . '::update_note', array( 'id' => $id_arg ), 'route_params:id', 'note.relationship', 'required-concurrency-token' ),
	$make_case( array( 'DELETE' ), $note_id_path, $note_handler . '::purge', array( 'id' => $id_arg ), 'route_params:id', 'note.relationship', 'required-concurrency-token-and-confirmation' ),
	$make_case( array( 'POST' ), $note_id_path . '/actions', $note_handler . '::create_action', array( 'id' => $id_arg ), 'route_params:id', 'note.relationship', 'required-caller-key-and-concurrency-token' ),
	$make_case( array( 'GET' ), $note_id_path . '/export', $note_handler . '::export_snapshot', array( 'id' => $id_arg ), 'route_params:id', 'note.relationship', 'safe' ),
	$make_case( array( 'POST' ), $note_id_path . '/references', $note_handler . '::link', array( 'id' => $id_arg ), 'route_params:id', 'note.relationship', 'required-concurrency-token' ),
	$make_case( array( 'DELETE' ), $note_id_path . '/references/(?P<target_type>project|task|note)/(?P<target_id>\\d+)', $note_handler . '::unlink', array( 'id' => $id_arg, 'target_id' => $id_arg ), 'route_params:id,target_type,target_id', 'note.relationship', 'required-concurrency-token' ),
	$make_case( array( 'POST' ), $note_id_path . '/publish', $note_handler . '::publish', array( 'id' => $id_arg ), 'route_params:id', 'note.relationship', 'required-caller-key' ),
	$make_case( array( 'GET' ), $note_id_path . '/revisions', $note_handler . '::history', array( 'page' => $id_arg, 'per_page' => $per_page_arg, 'id' => $id_arg ), 'route_params:id', 'note.relationship', 'safe' ),
	$make_case( array( 'GET' ), $note_id_path . '/revisions/(?P<version>\\d+)', $note_handler . '::revision', array( 'id' => $id_arg, 'version' => $id_arg ), 'route_params:id,version', 'note.relationship', 'safe' ),
	$make_case( array( 'POST' ), $note_id_path . '/revisions/(?P<version>\\d+)/restore', $note_handler . '::restore_revision', array( 'id' => $id_arg, 'version' => $id_arg ), 'route_params:id,version', 'note.relationship', 'required-concurrency-token' ),
	$make_case( array( 'POST' ), $note_id_path . '/source', $note_handler . '::move_to_source', array( 'id' => $id_arg ), 'route_params:id', 'note.relationship', 'required-concurrency-token' ),
	$make_case( array( 'POST' ), $note_id_path . '/trash', $note_handler . '::trash', array( 'id' => $id_arg ), 'route_params:id', 'note.relationship', 'required-concurrency-token' ),
	$make_case( array( 'POST' ), $note_id_path . '/restore', $note_handler . '::restore', array( 'id' => $id_arg ), 'route_params:id', 'note.relationship', 'required-concurrency-token' ),
	$make_case( array( 'POST' ), $note_id_path . '/assets', $asset_handler . '::add', array( 'id' => $id_arg ), 'route_params:id', 'note.relationship', 'required-caller-key-and-concurrency-token' ),
	$make_case( array( 'GET' ), $asset_id_path, $asset_handler . '::get', array( 'id' => $id_arg, 'asset_id' => $id_arg, 'include_content' => array( 'type' => 'boolean' ) ), 'route_params:id,asset_id', 'note.relationship', 'safe' ),
	$make_case( array( 'DELETE' ), $asset_id_path, $asset_handler . '::remove', array( 'id' => $id_arg, 'asset_id' => $id_arg ), 'route_params:id,asset_id', 'note.relationship', 'required-concurrency-token' ),
	$make_case( array( 'PATCH' ), $asset_id_path, $asset_handler . '::update_metadata', array( 'id' => $id_arg, 'asset_id' => $id_arg ), 'route_params:id,asset_id', 'note.relationship', 'required-concurrency-token' ),
	$make_case( array( 'GET', 'HEAD' ), $asset_id_path . '/content', $asset_handler . '::content', array( 'id' => $id_arg, 'asset_id' => $id_arg ), 'route_params:id,asset_id', 'note.relationship', 'safe' ),
	$make_case( array( 'GET' ), '/pandatask/v1/notes/groups', $note_handler . '::list_groups', $list_args, 'collection', 'note_collection.relationship', 'safe', 'note_collection' ),
);

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$assert_same = static function ( mixed $expected, mixed $actual, string $message ) use ( $assert ): void {
	$assert( $expected === $actual, $message );
};
$find_entry = static function ( array $output, array $route ): ?array {
	foreach ( $output['routes'] ?? array() as $entry ) {
		if (
			( $entry['namespace'] ?? null ) === ( $route['namespace'] ?? null )
			&& ( $entry['methods'] ?? null ) === ( $route['methods'] ?? null )
			&& ( $entry['path'] ?? null ) === ( $route['path'] ?? null )
			&& ( $entry['callback'] ?? null ) === ( $route['callback'] ?? null )
			&& ( $entry['permission_callback'] ?? null ) === ( $route['permission_callback'] ?? null )
		) {
			return $entry;
		}
	}
	return null;
};

$temp_dir = sys_get_temp_dir() . '/pandatask-notes-route-policy-' . bin2hex( random_bytes( 8 ) );
if ( ! mkdir( $temp_dir, 0700 ) ) {
	fwrite( STDERR, "FAIL: Could not create isolated synthetic route export directory.\n" );
	exit( 1 );
}

$run_builder = static function ( array $routes ) use ( $root, $temp_dir ): array {
	$fixture_path = $temp_dir . '/runtime-routes-' . bin2hex( random_bytes( 6 ) ) . '.json';
	$rows_path = $temp_dir . '/rows-' . bin2hex( random_bytes( 6 ) ) . '.php';
	$encoded = json_encode( array( 'routes' => $routes ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
	if ( file_put_contents( $fixture_path, $encoded ) === false ) {
		throw new RuntimeException( 'Could not write the synthetic runtime route export.' );
	}
	$command = escapeshellarg( PHP_BINARY )
		. ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' )
		. ' ' . escapeshellarg( $fixture_path )
		. ' ' . escapeshellarg( $rows_path )
		. ' 2>&1';
	$output_lines = array();
	$status = 1;
	exec( $command, $output_lines, $status );
	@unlink( $fixture_path );
	$stdout = implode( PHP_EOL, $output_lines );
	$decoded = json_decode( $stdout, true );
	if ( $status !== 0 || ! is_array( $decoded ) ) {
		throw new RuntimeException( 'Synthetic route builder failed: ' . $stdout );
	}
	// Pandatask's rows are not the Network's own, so the builder writes them to its second file.
	$rows = require $rows_path;
	return array(
		'route_count' => $decoded['route_count'] + count( $rows ),
		'routes'      => array_merge( $decoded['routes'], $rows ),
	);
};

$failure = null;
try {
	$assert_same( 22, count( $cases ), 'Expected 22 fixed endpoint records from the note registrars.' );
	$method_path_pairs = 0;
	foreach ( $cases as $case ) {
		$method_path_pairs += count( $case['route']['methods'] );
	}
	$assert_same( 23, $method_path_pairs, 'The grouped binary GET,HEAD endpoint must account for two method/path pairs.' );

	$export_routes = array_column( $cases, 'route' );
	$generated = $run_builder( $export_routes );
	$assert_same( 22, $generated['route_count'] ?? null, 'The synthetic note export must emit 22 route records.' );
	$assert_same( 22, count( $generated['routes'] ?? array() ), 'No exact synthetic note endpoint record may be dropped or duplicated.' );

	foreach ( $cases as $case ) {
		$route = $case['route'];
		$entry = $find_entry( $generated, $route );
		$assert( is_array( $entry ), 'The builder omitted exact route ' . implode( ',', $route['methods'] ) . ' ' . $route['path'] . '.' );
		$assert_same( 'Pandatask', $entry['owner'] ?? null, 'The note route owner must remain Pandatask.' );
		$assert_same( $route['namespace'], $entry['namespace'] ?? null, 'The registered namespace must remain exact.' );
		$assert_same( $route['methods'], $entry['methods'] ?? null, 'The method set must remain exact and grouped.' );
		$assert_same( $route['path'], $entry['path'] ?? null, 'The registered path must remain exact.' );
		$assert_same( $route['callback'], $entry['callback'] ?? null, 'The route callback must remain exact.' );
		$assert_same( $route['permission_callback'], $entry['permission_callback'] ?? null, 'The permission callback must remain exact.' );
		$assert_same( 'relationship', $entry['auth_class'] ?? null, 'Exact note routes must use relationship auth classification.' );
		$assert_same( 'resource', $entry['permission_model'] ?? null, 'Exact note routes must retain the handler resource permission model.' );
		$assert_same( $case['resource_type'], $entry['resource']['type'] ?? null, 'The route must use its note resource type.' );
		$assert_same( $case['resolver'], $entry['resource']['resolver'] ?? null, 'The existing collection or route-parameter resolver must remain unchanged.' );
		$assert_same( 'pandatask_note_audience', $entry['resource']['scope'] ?? null, 'The route must declare the Pandatask note-audience scope.' );
		$assert_same( 'private', $entry['data_class'] ?? null, 'Note audience data must be classified private.' );
		$assert_same( $case['projection'], $entry['projection'] ?? null, 'The route must use the note relationship projection.' );
		$assert_same( 'no-store', $entry['cache_policy'] ?? null, 'Note and asset responses must not be stored.' );
		$assert_same( $case['idempotency'], $entry['idempotency'] ?? null, 'The route idempotency contract must be exact.' );
		$assert_same( 'pandatask-handler-note-audience', $entry['classification_rule'] ?? null, 'The route must identify the authoritative Pandatask handler audience check.' );
		$assert_same( 'registered_args', $entry['schema']['source'] ?? null, 'Request schema provenance must remain the registered WordPress args.' );
		$assert_same( $route['args'], $entry['schema']['request'] ?? null, 'The builder must not fabricate body arguments.' );
		$assert_same( 'projection:' . $case['projection'], $entry['schema']['response'] ?? null, 'The response schema projection must agree with its exact route.' );
	}

	$binary_case_count = count(
		array_filter(
			$generated['routes'],
			static fn( array $route ): bool => $route['path'] === $asset_id_path . '/content'
		)
	);
	$assert_same( 1, $binary_case_count, 'Binary GET and HEAD must remain one grouped endpoint record.' );

	$changed_callback = $cases[1]['route'];
	$changed_callback['callback'] = $note_handler . '::unreviewed_capture';
	$changed_permission = $cases[1]['route'];
	$changed_permission['permission_callback'] = 'Pandatask\\Http\\Rest\\V1\\PermissionChecker::check_board_write_permission';
	$unsupported_method = $cases[3]['route'];
	$unsupported_method['methods'] = array( 'PUT' );
	$new_path = $cases[2]['route'];
	$new_path['path'] .= '/annotations';
	$negative_routes = array( $changed_callback, $changed_permission, $unsupported_method, $new_path );
	$negative_output = $run_builder( $negative_routes );
	$negative_names = array( 'changed callback', 'changed permission', 'unsupported method', 'new path' );
	foreach ( $negative_routes as $index => $route ) {
		$entry = $find_entry( $negative_output, $route );
		$assert( is_array( $entry ), 'The negative fixture route was not emitted: ' . $negative_names[ $index ] . '.' );
		$assert_same( false, ( $entry['classification_rule'] ?? null ) === 'pandatask-handler-note-audience', ucfirst( $negative_names[ $index ] ) . ' must not receive the note-audience classifier.' );
		$assert( ( $entry['resource']['type'] ?? '' ) !== 'note' && ( $entry['resource']['type'] ?? '' ) !== 'note_collection', ucfirst( $negative_names[ $index ] ) . ' must not receive a note resource type.' );
		$assert( ( $entry['resource']['scope'] ?? '' ) !== 'pandatask_note_audience', ucfirst( $negative_names[ $index ] ) . ' must not receive the note audience scope.' );
		$assert( ( $entry['projection'] ?? '' ) !== 'note.relationship' && ( $entry['projection'] ?? '' ) !== 'note_collection.relationship', ucfirst( $negative_names[ $index ] ) . ' must not receive a note projection.' );
		if ( in_array( $route['methods'], array( array( 'POST' ), array( 'PATCH' ), array( 'PUT' ) ), true ) ) {
			$assert( ! in_array( $entry['idempotency'] ?? '', array( 'required-caller-key', 'required-caller-key-and-concurrency-token', 'required-concurrency-token' ), true ), ucfirst( $negative_names[ $index ] ) . ' must not receive note-specific idempotency.' );
		}
	}

} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	foreach ( glob( $temp_dir . '/*' ) ?: array() as $temporary_file ) {
		@unlink( $temporary_file );
	}
	@rmdir( $temp_dir );
}

if ( $failure instanceof Throwable ) {
	fwrite( STDERR, 'FAIL PandaTask note route policy contract: ' . $failure->getMessage() . "\n" );
	exit( 1 );
}

echo "PASS PandaTask note route policy contract (22 records, 23 method/path pairs).\n";
