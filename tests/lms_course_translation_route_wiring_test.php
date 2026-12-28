<?php
/**
 * The registered LMS translation routes must match their deferring
 * inventory rows exactly.
 *
 * The policy enforcer matches an inventory entry by method and path
 * only, and a `course_management` row trusts whatever permission
 * callback is registered for that path. This test reads the real
 * registrations in `inc/lms/api/routes.php` (the page and structure
 * registrations included) and asserts, for each deferring route, that
 * method, path, callback and permission callback equal the inventory
 * row, and that both callbacks exist on their controller classes.
 * Changing a permission callback to `is_user_logged_in` fails here.
 *
 * @package IARF_Network
 */

// phpcs:disable WordPress.Files.FileName -- Standalone CLI fixtures use the repository's established underscore test names.
// phpcs:disable WordPress.WP.AlternativeFunctions -- This standalone fixture has no WordPress filesystem wrappers.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

$root = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network';

$assertion_count = 0;
$assert          = static function ( bool $condition, string $message ) use ( &$assertion_count ): void {
	++$assertion_count;
	if ( ! $condition ) {
		throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI assertion, never an HTTP response.
	}
};

/* Split a parenthesised source call on commas at its outer depth. */
$parse_call = static function ( array $tokens, int $open_index ): array {
	$parts = [];
	$current = '';
	$stack = [ ')' ];
	$token_text = static fn( $token ): string => is_array( $token ) ? $token[1] : $token;
	for ( $i = $open_index + 1, $n = count( $tokens ); $i < $n; ++$i ) {
		$token = $tokens[ $i ];
		$text = $token_text( $token );
		if ( ! is_array( $token ) ) {
			if ( '(' === $text ) $stack[] = ')';
			elseif ( '[' === $text ) $stack[] = ']';
			elseif ( '{' === $text ) $stack[] = '}';
			elseif ( $text === end( $stack ) ) {
				array_pop( $stack );
				if ( [] === $stack ) {
					$parts[] = $current;
					return [ $parts, $i ];
				}
			} elseif ( ',' === $text && 1 === count( $stack ) ) {
				$parts[] = $current;
				$current = '';
				continue;
			}
		}
		$current .= $text;
	}
	throw new RuntimeException( 'Unbalanced register_rest_route source call.' );
};

/* Variable-to-class map from `$var = new ClassName` in the source. */
$variable_class = static function ( string $source ): array {
	$map = [];
	if ( preg_match_all( '/\$(\w+)\s*=\s*new\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $source, $matches, PREG_SET_ORDER ) ) {
		foreach ( $matches as $match ) {
			if ( ! isset( $map[ $match[1] ] ) ) $map[ $match[1] ] = $match[2];
		}
	}
	return $map;
};

$source = (string) file_get_contents( $plugin . '/inc/lms/api/routes.php' );
$tokens = token_get_all( $source );
$classes = $variable_class( $source );
$assert( isset( $classes['controller'], $classes['page_translation_controller'], $classes['structure_controller'] ), 'Could not map the registration controller variables to their classes.' );

$targets = [
	'/courses/(?P<id>\\d+)/translation-workspace/(?P<language>[A-Za-z0-9-]+)',
	'/courses/(?P<id>\\d+)/translation-workspace/(?P<language>[A-Za-z0-9-]+)/drafts',
	'/courses/(?P<id>\\d+)/translation-workspace/(?P<language>[A-Za-z0-9-]+)/transition',
	'/courses/(?P<id>\\d+)/subtitle-workspace/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)',
	'/courses/(?P<id>\\d+)/subtitle-workspace/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)/apply',
	'/courses/(?P<id>\\d+)/localizations/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)',
	'/courses/(?P<id>\\d+)/localizations/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)/transition',
	'/courses/(?P<id>\\d+)/source-subtitle-revision',
	'/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations',
	'/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations/(?P<language>[A-Za-z0-9-]+)',
	'/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations/(?P<language>[A-Za-z0-9-]+)/status',
	'/courses/(?P<id>\\d+)/structure/translations',
	'/courses/(?P<id>\\d+)/structure/translations/(?P<language>[A-Za-z0-9-]+)',
];

$ns = 'iarf-lms/v1';
$captured = [];
for ( $i = 0, $n = count( $tokens ); $i < $n; ++$i ) {
	if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || 'register_rest_route' !== strtolower( $tokens[ $i ][1] ) ) continue;
	$open = $i + 1;
	while ( $open < $n && is_array( $tokens[ $open ] ) && in_array( $tokens[ $open ][0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) ++$open;
	if ( $open >= $n || '(' !== ( is_array( $tokens[ $open ] ) ? $tokens[ $open ][1] : $tokens[ $open ] ) ) continue;
	[ $args, $end ] = $parse_call( $tokens, $open );
	$i = $end;
	if ( count( $args ) < 3 ) continue;
	if ( ! preg_match( '/^\s*[\'"]/', $args[1] ) || str_contains( $args[1], '$' ) ) continue;
	$relative_path = eval( 'return (' . $args[1] . ');' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Evaluate the fixed registration path expression only.
	if ( ! in_array( $relative_path, $targets, true ) ) continue;
	$call_namespace = eval( 'return (' . $args[0] . ');' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Evaluate the fixed registration namespace expression only.
	if ( $ns !== $call_namespace ) continue;

	/* One registration may carry several handler rows (the subtitle
	 * workspace GET and PUT). Split the definition text at each
	 * top-level 'methods' entry and read each row's callbacks. */
	$definition = $args[2];
	$row_starts = [];
	if ( preg_match_all( "/'methods'\\s*=>/", $definition, $method_matches, PREG_OFFSET_CAPTURE ) ) {
		foreach ( $method_matches[0] as [ $text, $offset ] ) $row_starts[] = $offset;
	}
	$assert( [] !== $row_starts, "Registration {$relative_path} has no methods entry." );
	foreach ( $row_starts as $index => $start ) {
		$row_end = $row_starts[ $index + 1 ] ?? strlen( $definition );
		$row_text = substr( $definition, $start, $row_end - $start );

		if ( preg_match( "/'methods'\\s*=>\\s*WP_REST_Server::EDITABLE/", $row_text ) ) {
			$methods = [ 'PATCH', 'POST', 'PUT' ];
		} elseif ( preg_match( "/'methods'\\s*=>\\s*'([A-Z]+)'/", $row_text, $method_match ) ) {
			$methods = [ $method_match[1] ];
		} elseif ( preg_match( "/'methods'\\s*=>\\s*\\[([^\\]]+)\\]/", $row_text, $method_match ) ) {
			preg_match_all( "/'([A-Z]+)'/", $method_match[1], $inner );
			$methods = $inner[1];
		} else {
			throw new RuntimeException( "Could not read the methods of registration {$relative_path}." );
		}
		sort( $methods, SORT_STRING );

		$callback_of = static function ( string $key, string $row_text ) use ( $classes ): ?string {
			if ( ! preg_match( "/'" . $key . "'\\s*=>\\s*\\[\\s*\\$(\\w+)\\s*,\\s*'([^']+)'\\s*\\]/", $row_text, $match ) ) return null;
			$class = $classes[ $match[1] ] ?? null;
			return null === $class ? null : $class . '::' . $match[2];
		};
		$callback = $callback_of( 'callback', $row_text );
		$permission = $callback_of( 'permission_callback', $row_text );
		if ( null === $permission && preg_match( "/'permission_callback'\\s*=>\\s*'([^']+)'/", $row_text, $permission_match ) ) {
			$permission = $permission_match[1];
		}
		if ( null === $permission && preg_match( "/'permission_callback'\\s*=>\\s*function\\b/", $row_text ) ) {
			$permission = 'Closure';
		}
		$assert( null !== $callback && null !== $permission, "Registration {$relative_path} row {$index} callbacks could not be read literally." );
		$captured[] = [
			'namespace'           => $call_namespace,
			'methods'           => $methods,
			'path'              => '/' . $call_namespace . $relative_path,
			'callback'          => $callback,
			'permission_callback' => $permission,
		];
	}
}

$assert( 16 === count( $captured ), 'Expected 16 deferring route registrations in routes.php, captured ' . count( $captured ) . '.' );

$class_files = [
	'IARF_LMS_API_Controller'                => $plugin . '/inc/lms/api/class-lms-api-controller.php',
	'IARF_LMS_Page_Translation_Controller'   => $plugin . '/inc/lms/api/class-page-translation-controller.php',
	'IARF_LMS_Structure_Controller'          => $plugin . '/inc/lms/api/class-structure-controller.php',
];
foreach ( $captured as $row ) {
	foreach ( [ $row['callback'], $row['permission_callback'] ] as $callable ) {
		if ( ! str_contains( (string) $callable, '::' ) ) continue;
		[ $class, $method ] = explode( '::', (string) $callable, 2 );
		$assert( isset( $class_files[ $class ] ), "Callback class {$class} has no known controller file." );
		$controller_source = (string) file_get_contents( $class_files[ $class ] );
		$assert( preg_match( '/function\s+' . preg_quote( $method, '/' ) . '\s*\(/', $controller_source ) === 1, "{$callable} is not defined on {$class}." );
	}
}

$inventory = json_decode( (string) file_get_contents( $plugin . '/config/route-policy-inventory.json' ), true, 512, JSON_THROW_ON_ERROR );
$find_row = static function ( array $identity ) use ( $inventory ): ?array {
	foreach ( $inventory['routes'] ?? [] as $entry ) {
		if (
			( $entry['namespace'] ?? null ) === $identity['namespace']
			&& ( $entry['methods'] ?? null ) === $identity['methods']
			&& ( $entry['path'] ?? null ) === $identity['path']
			&& ( $entry['callback'] ?? null ) === $identity['callback']
			&& ( $entry['permission_callback'] ?? null ) === $identity['permission_callback']
		) {
			return $entry;
		}
	}
	return null;
};
foreach ( $captured as $row ) {
	$entry = $find_row( $row );
	$assert( is_array( $entry ), "Registered route {$row['methods'][0]} {$row['path']} ({$row['callback']}, {$row['permission_callback']}) has no exact inventory row." );
	$assert_same_scope = 'course_management' === ( $entry['resource']['scope'] ?? null );
	$assert( $assert_same_scope, "Inventory row for {$row['path']} must carry the deferring course_management scope." );
}

fwrite( STDOUT, "PASS: LMS course translation route wiring ({$assertion_count} assertions)\n" );
