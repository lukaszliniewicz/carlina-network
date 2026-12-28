<?php // phpcs:ignore WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName -- The parent packet fixes this test path and requires host class doubles.
/**
 * Isolated behavior fixture for the passive group library navigation helper.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

/**
 * Minimal WordPress error type used to prove the provider rejects WP_Error.
 */
final class WP_Error {}

/**
 * Set the synthetic host state used by this fixture.
 *
 * @param array<string, mixed> $overrides State values to replace.
 * @return void
 */
function group_library_navigation_set_state( array $overrides = array() ): void { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- The standalone fixture combines required host function stubs and host class doubles.
	$GLOBALS['group_library_navigation_state'] = array_merge(
		array(
			'meta'                   => '1',
			'group'                  => (object) array(
				'id'   => 42,
				'slug' => 'science+faith',
			),
			'home'                   => 'https://example.test',
			'home_override_enabled'  => false,
			'home_override'          => null,
			'parse_override_enabled' => false,
			'parse_override'         => null,
			'fault'                  => '',
			'calls'                  => array(
				'meta'  => 0,
				'group' => 0,
				'home'  => 0,
				'parse' => 0,
			),
			'last_meta_args'         => null,
			'last_group_args'        => null,
			'last_home_path'         => null,
		),
		$overrides
	);
}

/**
 * Fail the fixture with a concise behavioral assertion.
 *
 * @param bool   $condition Assertion result.
 * @param string $message   Assertion description.
 * @return void
 */
function group_library_navigation_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Group library navigation test failed: {$message}\n" );
		exit( 1 );
	}
}

$child_mode = $argv[1] ?? '';
group_library_navigation_set_state();

if ( 'providers-absent' !== $child_mode ) {
	/**
	 * Synthetic enabled marker provider.
	 *
	 * @param int    $group_id Group ID.
	 * @param string $key      Metadata key.
	 * @param bool   $single   Whether one value is requested.
	 * @return mixed Synthetic metadata value.
	 * @throws RuntimeException When the fixture requests a synthetic provider failure.
	 */
	function groups_get_groupmeta( int $group_id, string $key, bool $single = false ) {
		$state = &$GLOBALS['group_library_navigation_state'];
		++$state['calls']['meta'];
		$state['last_meta_args'] = array( $group_id, $key, $single );
		if ( 'meta-throw' === $state['fault'] ) {
			throw new RuntimeException( 'synthetic metadata fault' );
		}
		return $state['meta'];
	}

	/**
	 * Synthetic canonical group provider.
	 *
	 * @param array<string, int> $args Group lookup arguments.
	 * @return mixed Synthetic group value.
	 * @throws RuntimeException When the fixture requests a synthetic provider failure.
	 */
	function groups_get_group( array $args ) {
		$state = &$GLOBALS['group_library_navigation_state'];
		++$state['calls']['group'];
		$state['last_group_args'] = $args;
		if ( 'group-throw' === $state['fault'] ) {
			throw new RuntimeException( 'synthetic group fault' );
		}
		return $state['group'];
	}

	/**
	 * Synthetic WordPress site URL provider.
	 *
	 * @param string $path URL path.
	 * @return mixed Synthetic site URL.
	 * @throws RuntimeException When the fixture requests a synthetic provider failure.
	 */
	function home_url( string $path = '' ) {
		$state = &$GLOBALS['group_library_navigation_state'];
		++$state['calls']['home'];
		$state['last_home_path'] = $path;
		if ( 'home-throw' === $state['fault'] ) {
			throw new RuntimeException( 'synthetic home URL fault' );
		}
		if ( $state['home_override_enabled'] ) {
			return $state['home_override'];
		}
		return rtrim( $state['home'], '/' ) . $path;
	}

	/**
	 * Synthetic WordPress URL parser.
	 *
	 * @param string   $url       URL to parse.
	 * @param int|null $component Requested URL component.
	 * @return mixed Synthetic parse result.
	 * @throws RuntimeException When the fixture requests a synthetic provider failure.
	 */
	function wp_parse_url( string $url, ?int $component = -1 ) {
		$state = &$GLOBALS['group_library_navigation_state'];
		++$state['calls']['parse'];
		if ( 'parse-throw' === $state['fault'] ) {
			throw new RuntimeException( 'synthetic parser fault' );
		}
		if ( $state['parse_override_enabled'] ) {
			return $state['parse_override'];
		}
		return parse_url( $url, $component );
	}
}

$network_root = dirname( __DIR__ );
$helper_path  = $network_root . '/wp-content/plugins/iarf-network/inc/group-library-navigation.php';

if ( 'providers-absent' === $child_mode ) {
	require $helper_path;
	group_library_navigation_assert( ! function_exists( 'groups_get_groupmeta' ), 'provider-absent child has no group metadata function' );
	group_library_navigation_assert( ! function_exists( 'groups_get_group' ), 'provider-absent child has no group lookup function' );
	group_library_navigation_assert( ! function_exists( 'home_url' ), 'provider-absent child has no home URL function' );
	group_library_navigation_assert( ! function_exists( 'wp_parse_url' ), 'provider-absent child has no URL parser function' );
	group_library_navigation_assert( ! class_exists( 'Free_Library', false ), 'provider-absent child has no Free Library class' );
	group_library_navigation_assert( null === iarf_get_group_library_url( 42 ), 'provider-absent child fails closed' );
	echo "Group library navigation provider-absent child passed.\n";
	exit( 0 );
}

if ( 'library-absent' === $child_mode ) {
	require $helper_path;
	group_library_navigation_assert( function_exists( 'groups_get_groupmeta' ), 'Library-absent child has the metadata provider' );
	group_library_navigation_assert( function_exists( 'groups_get_group' ), 'Library-absent child has the group provider' );
	group_library_navigation_assert( function_exists( 'home_url' ), 'Library-absent child has the home URL provider' );
	group_library_navigation_assert( ! class_exists( 'Free_Library', false ), 'Library-absent child has no Free Library class' );
	group_library_navigation_assert( 0 === $GLOBALS['group_library_navigation_state']['calls']['meta'], 'including the helper performs no metadata reads' );
	group_library_navigation_assert( null === iarf_get_group_library_url( 42 ), 'Library absence fails closed' );
	group_library_navigation_assert( 0 === $GLOBALS['group_library_navigation_state']['calls']['meta'], 'Library absence returns before provider work' );
	echo "Group library navigation Library-absent child passed.\n";
	exit( 0 );
}

group_library_navigation_assert( '' === $child_mode, 'only the fixture-owned child modes are accepted' );

if ( '' === $child_mode ) {
	/**
	 * Synthetic Free Library presence marker.
	 */
	final class Free_Library {} // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The fixture requires separate WP_Error and Free_Library host class doubles.
}

require $helper_path;
group_library_navigation_assert( 0 === $GLOBALS['group_library_navigation_state']['calls']['meta'], 'including the helper has no provider side effects' );

/**
 * Run this fixture in a fresh PHP process for provider and class absence.
 *
 * @param string $mode Isolated child mode.
 * @return void
 */
function group_library_navigation_run_child( string $mode ): void {
	$descriptors = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- This fixture launches only itself in fresh PHP processes to prove absent host functions and classes.
	$process = proc_open( array( PHP_BINARY, __FILE__, $mode ), $descriptors, $pipes, dirname( __DIR__ ) );
	group_library_navigation_assert( is_resource( $process ), 'the isolated PHP child starts successfully' );
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[2] );
	$status = proc_close( $process );
	group_library_navigation_assert( 0 === $status, 'isolated ' . $mode . ' child passes: ' . trim( $stdout . $stderr ) );
}

group_library_navigation_run_child( 'providers-absent' );
group_library_navigation_run_child( 'library-absent' );

group_library_navigation_set_state();
group_library_navigation_assert( null === iarf_get_group_library_url( 0 ), 'zero group IDs are rejected' );
group_library_navigation_assert( null === iarf_get_group_library_url( -42 ), 'negative group IDs are rejected' );
group_library_navigation_assert( 0 === $GLOBALS['group_library_navigation_state']['calls']['meta'], 'non-positive IDs return before provider work' );

foreach ( array( false, 1, 'true', '01', '' ) as $disabled_marker ) {
	group_library_navigation_set_state( array( 'meta' => $disabled_marker ) );
	group_library_navigation_assert( null === iarf_get_group_library_url( 42 ), 'only the exact string enabled marker is accepted' );
	group_library_navigation_assert( 0 === $GLOBALS['group_library_navigation_state']['calls']['group'], 'disabled markers do not request group identity' );
}

group_library_navigation_set_state();
$root_url = iarf_get_group_library_url( 42 );
group_library_navigation_assert(
	'https://example.test/network/groups/science%2Bfaith/library/' === $root_url,
	'root home URL preserves the escaped slug as one path component'
);
group_library_navigation_assert(
	array( 42, 'iarf_library_enabled', true ) === $GLOBALS['group_library_navigation_state']['last_meta_args'],
	'the helper reads only the exact enabled marker'
);
group_library_navigation_assert(
	array( 'group_id' => 42 ) === $GLOBALS['group_library_navigation_state']['last_group_args'],
	'the helper requests the canonical group by its exact ID'
);
group_library_navigation_assert(
	'/network/groups/science%2Bfaith/library/' === $GLOBALS['group_library_navigation_state']['last_home_path'],
	'the current application route is built through home_url'
);

group_library_navigation_set_state(
	array(
		'group' => (object) array(
			'id'   => '42',
			'slug' => 'modern-faith',
		),
		'home'  => 'https://example.test/wordpress/community/',
	)
);
group_library_navigation_assert(
	'https://example.test/wordpress/community/network/groups/modern-faith/library/' === iarf_get_group_library_url( 42 ),
	'canonical decimal string identity and a subpath home URL are accepted'
);

foreach (
	array(
		null,
		array(),
		new WP_Error(),
		(object) array( 'slug' => 'group' ),
		(object) array(
			'id'   => 43,
			'slug' => 'group',
		),
		(object) array(
			'id'   => '042',
			'slug' => 'group',
		),
		(object) array(
			'id'   => '42.0',
			'slug' => 'group',
		),
		(object) array(
			'id'   => 42.0,
			'slug' => 'group',
		),
		(object) array(
			'id'   => false,
			'slug' => 'group',
		),
		(object) array(
			'id'   => '0',
			'slug' => 'group',
		),
	) as $malformed_group
) {
	group_library_navigation_set_state( array( 'group' => $malformed_group ) );
	group_library_navigation_assert( null === iarf_get_group_library_url( 42 ), 'malformed, missing, or mismatched group identities are rejected' );
	group_library_navigation_assert( 0 === $GLOBALS['group_library_navigation_state']['calls']['home'], 'invalid group identities do not construct a URL' );
}

foreach (
	array(
		(object) array( 'id' => 42 ),
		(object) array(
			'id'   => 42,
			'slug' => null,
		),
		(object) array(
			'id'   => 42,
			'slug' => 7,
		),
		(object) array(
			'id'   => 42,
			'slug' => '',
		),
		(object) array(
			'id'   => 42,
			'slug' => '.',
		),
		(object) array(
			'id'   => 42,
			'slug' => '..',
		),
		(object) array(
			'id'   => 42,
			'slug' => ' ',
		),
		(object) array(
			'id'   => 42,
			'slug' => ' group',
		),
		(object) array(
			'id'   => 42,
			'slug' => "group\t",
		),
		(object) array(
			'id'   => 42,
			'slug' => "group\x00name",
		),
		(object) array(
			'id'   => 42,
			'slug' => "group\x7Fname",
		),
		(object) array(
			'id'   => 42,
			'slug' => "group\u{00A0}name",
		),
		(object) array(
			'id'   => 42,
			'slug' => 'parent/child',
		),
		(object) array(
			'id'   => 42,
			'slug' => 'back\\slash',
		),
		(object) array(
			'id'   => 42,
			'slug' => 'question?mark',
		),
		(object) array(
			'id'   => 42,
			'slug' => 'fragment#name',
		),
		(object) array(
			'id'   => 42,
			'slug' => "\xFF",
		),
	) as $malformed_slug_group
) {
	group_library_navigation_set_state( array( 'group' => $malformed_slug_group ) );
	group_library_navigation_assert( null === iarf_get_group_library_url( 42 ), 'missing or unsafe group slugs are rejected' );
	group_library_navigation_assert( 0 === $GLOBALS['group_library_navigation_state']['calls']['home'], 'invalid slugs do not construct a URL' );
}

foreach ( array( 'meta-throw', 'group-throw', 'home-throw', 'parse-throw' ) as $provider_fault ) {
	group_library_navigation_set_state( array( 'fault' => $provider_fault ) );
	ob_start();
	$result = iarf_get_group_library_url( 42 );
	$output = ob_get_clean();
	group_library_navigation_assert( null === $result, 'thrown provider failures fail closed' );
	group_library_navigation_assert( '' === $output, 'provider failures emit no raw diagnostics' );
}

$invalid_home_urls = array(
	'',
	false,
	'https://' . str_repeat( 'a', 2048 - strlen( 'https://' ) - strlen( '/network/groups/science%2Bfaith/library/' ) + 1 ) . '/network/groups/science%2Bfaith/library/',
	'https://example.test/has space',
	"https://example.test/control\x01",
	"https://example.test/del\x7F",
	'https://example.test/back\\slash',
	'ftp://example.test/library',
	'/network/groups/group/library/',
	'//example.test/network/groups/group/library/',
	'https:///network/groups/group/library/',
	'https://user@example.test/network/groups/group/library/',
	'https://@example.test/network/groups/group/library/',
	'https://:password@example.test/network/groups/group/library/',
);
foreach ( $invalid_home_urls as $invalid_home_url ) {
	group_library_navigation_set_state(
		array(
			'home_override_enabled' => true,
			'home_override'         => $invalid_home_url,
		)
	);
	group_library_navigation_assert( null === iarf_get_group_library_url( 42 ), 'malformed or unsafe home URLs are rejected' );
}

$max_length_path = '/network/groups/science%2Bfaith/library/';
$max_length_url  = 'https://' . str_repeat( 'a', 2048 - strlen( 'https://' ) - strlen( $max_length_path ) ) . $max_length_path;
group_library_navigation_set_state(
	array(
		'home_override_enabled' => true,
		'home_override'         => $max_length_url,
	)
);
group_library_navigation_assert( 2048 === strlen( $max_length_url ), 'the URL boundary fixture is exactly 2048 bytes' );
group_library_navigation_assert( iarf_get_group_library_url( 42 ) === $max_length_url, 'URLs at the 2048-byte limit are admitted' );

foreach ( array(
	false,
	array(),
	array(
		'scheme' => 'https',
		'host'   => '',
	),
	array(
		'scheme' => 'ftp',
		'host'   => 'example.test',
	),
	array(
		'scheme' => 'https',
		'host'   => 'example.test',
		'user'   => '',
	),
) as $malformed_parse_result ) {
	group_library_navigation_set_state(
		array(
			'parse_override_enabled' => true,
			'parse_override'         => $malformed_parse_result,
		)
	);
	group_library_navigation_assert( null === iarf_get_group_library_url( 42 ), 'malformed URL parser results are rejected' );
}

group_library_navigation_set_state();
$first_url = iarf_get_group_library_url( 42 );
$GLOBALS['group_library_navigation_state']['group'] = (object) array(
	'id'   => 42,
	'slug' => 'second-group',
);
$second_url = iarf_get_group_library_url( 42 );
group_library_navigation_assert(
	'https://example.test/network/groups/science%2Bfaith/library/' === $first_url
	&& 'https://example.test/network/groups/second-group/library/' === $second_url,
	'each call reads the current canonical group instead of retaining a URL'
);
group_library_navigation_assert(
	2 === $GLOBALS['group_library_navigation_state']['calls']['meta']
	&& 2 === $GLOBALS['group_library_navigation_state']['calls']['group'],
	'each successful call performs fresh feature and group reads'
);
$GLOBALS['group_library_navigation_state']['meta'] = '0';
group_library_navigation_assert( null === iarf_get_group_library_url( 42 ), 'a changed disabled marker is observed on the next call' );
group_library_navigation_assert(
	3 === $GLOBALS['group_library_navigation_state']['calls']['meta']
	&& 2 === $GLOBALS['group_library_navigation_state']['calls']['group'],
	'feature state is fresh while a disabled marker avoids another group read'
);

echo "Group library navigation contract test passed.\n";
