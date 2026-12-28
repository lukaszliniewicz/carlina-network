<?php
/**
 * Functions such as wp_tempnam() are in files that WordPress loads in wp-admin only. A REST request or a scheduled job
 * that calls one without loading its file ends in a server error, and a test with stand-ins cannot see that. This test
 * reads every function of the plugin and looks for such a call: the function must load the file itself, or ask
 * function_exists() first.
 *
 * Menus, settings pages and buttons are left out, because WordPress calls those only while it builds an admin page.
 */

declare(strict_types=1);

$core = '';
foreach ( array( (string) getenv( 'WP_CORE_PATH' ), (string) getenv( 'HOME' ) . '/.cache/iarf-wp-core/7.1.3', '/var/www/html', '/usr/src/wordpress' ) as $folder ) {
	if ( '' !== $folder && is_file( $folder . '/wp-admin/includes/file.php' ) ) {
		$core = $folder;
		break;
	}
}
if ( '' === $core ) {
	fwrite( STDERR, "FAIL admin function loading: no WordPress core found (set WP_CORE_PATH).\n" );
	exit( 1 );
}

/** @return list<string> The names of the functions that a file defines. */
function admin_loading_defined( string $file ): array {
	preg_match_all( '/^\s*function\s+&?([a-z_0-9]+)\s*\(/m', (string) file_get_contents( $file ), $found );
	return $found[1];
}

/** @return Generator<string> The PHP files below a folder, without other people's code. */
function admin_loading_files( string $folder ): Generator {
	$skip = array( 'vendor', 'node_modules', 'build', 'dist', 'tests' );
	$list = new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ),
		static fn( SplFileInfo $entry ): bool => ! in_array( $entry->getFilename(), $skip, true )
	);
	foreach ( new RecursiveIteratorIterator( $list ) as $entry ) {
		if ( 'php' === $entry->getExtension() ) {
			yield $entry->getPathname();
		}
	}
}

$home = array();
foreach ( array( 'file', 'media', 'image', 'image-edit', 'misc', 'post', 'taxonomy', 'theme', 'update', 'upgrade', 'user', 'plugin' ) as $name ) {
	foreach ( admin_loading_defined( $core . '/wp-admin/includes/' . $name . '.php' ) as $function ) {
		$home[ $function ] = $name;
	}
}
foreach ( admin_loading_files( $core . '/wp-includes' ) as $file ) {
	foreach ( admin_loading_defined( $file ) as $function ) {
		unset( $home[ $function ] );
	}
}
foreach ( array_keys( $home ) as $function ) {
	if ( preg_match( '/^(add|remove)_.*(menu|page)|^get_admin_page|settings_(fields|error)|^(un)?register_setting/', $function ) ) {
		unset( $home[ $function ] );
	}
}

/**
 * The calls in one file that nothing in their own function prepares.
 *
 * @param array<string, string> $home Function name => the wp-admin file that defines it.
 * @return list<string>
 */
function admin_loading_problems( string $code, array $home ): array {
	$tokens = array_values(
		array_filter(
			PhpToken::tokenize( $code ),
			static fn( PhpToken $token ): bool => ! $token->is( array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ) )
		)
	);
	$scope    = array( 'name' => 'the file itself', 'ready' => array(), 'calls' => array() );
	$outer    = array();
	$done     = array();
	$depth    = 0;
	$function = null;
	foreach ( $tokens as $at => $token ) {
		$next = $tokens[ $at + 1 ]->text ?? '';
		$last = $tokens[ $at - 1 ]->text ?? '';
		if ( $token->is( T_FUNCTION ) ) {
			$name     = '&' === $next ? $tokens[ $at + 2 ]->text : $next;
			$function = '(' === $name ? 'a closure in ' . $scope['name'] : $name;
		} elseif ( ';' === $token->text ) {
			$function = null;
		} elseif ( '{' === $token->text && null !== $function && ! $token->is( T_CURLY_OPEN ) ) {
			++$depth;
			$outer[]  = array( $scope, $depth );
			$scope    = array(
				'name'  => $function,
				'ready' => str_starts_with( $function, 'a closure' ) ? $scope['ready'] : array(),
				'calls' => array(),
			);
			$function = null;
		} elseif ( '{' === $token->text || $token->is( array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ) ) ) {
			++$depth;
		} elseif ( '}' === $token->text ) {
			if ( $outer && end( $outer )[1] === $depth ) {
				$done[] = $scope;
				$scope  = array_pop( $outer )[0];
			}
			--$depth;
		} elseif ( $token->is( T_CONSTANT_ENCAPSED_STRING ) ) {
			if ( preg_match( '#wp-admin/includes/([a-z-]+)\.php#', $token->text, $found ) ) {
				$scope['ready'][] = $found[1];
			} elseif ( '(' === $last && 'function_exists' === ( $tokens[ $at - 2 ]->text ?? '' ) ) {
				$scope['ready'][] = trim( $token->text, '\'"' );
			}
		} elseif ( $token->is( T_STRING ) && '(' === $next && isset( $home[ $token->text ] )
			&& ! in_array( $last, array( '->', '?->', '::', 'function', 'new' ), true ) ) {
			$scope['calls'][] = array( $token->text, $token->line );
		}
	}
	$done[]   = $scope;
	$problems = array();
	foreach ( $done as $part ) {
		$ready = array_merge( $part['ready'], $scope['ready'] );
		foreach ( $part['calls'] as [ $name, $line ] ) {
			if ( ! in_array( $home[ $name ], $ready, true ) && ! in_array( $name, $ready, true ) ) {
				$problems[] = "line {$line}: {$part['name']} calls {$name}() without loading wp-admin/includes/{$home[$name]}.php";
			}
		}
	}
	return $problems;
}

// The reader itself: a call is found, and each of the accepted forms is accepted.
$samples = array(
	array( 1, '<?php class A { function a() { return wp_tempnam( "x" ); } }' ),
	array( 1, '<?php function a() { require_once ABSPATH . \'wp-admin/includes/file.php\'; } function b() { wp_tempnam( "x" ); }' ),
	array( 1, '<?php function a() { $f = "{$x}"; $g = function () { return wp_tempnam( "x" ); }; }' ),
	array( 0, '<?php function a() { require_once ABSPATH . \'wp-admin/includes/file.php\'; return wp_tempnam( "x" ); }' ),
	array( 0, '<?php function a() { if ( function_exists( \'wp_tempnam\' ) ) { wp_tempnam( "x" ); } }' ),
	array( 0, '<?php function a( $b ) { return $b->wp_tempnam( "x" ); }' ),
);
foreach ( $samples as [ $expected, $code ] ) {
	if ( count( admin_loading_problems( $code, $home ) ) !== $expected ) {
		fwrite( STDERR, "FAIL admin function loading: the reader misjudges: {$code}\n" );
		exit( 1 );
	}
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
$failed = array();
$read   = 0;
foreach ( admin_loading_files( $plugin ) as $file ) {
	++$read;
	foreach ( admin_loading_problems( (string) file_get_contents( $file ), $home ) as $problem ) {
		$failed[] = substr( $file, strlen( $plugin ) + 1 ) . ', ' . $problem;
	}
}
if ( $failed ) {
	fwrite( STDERR, "FAIL admin function loading:\n" . implode( "\n", $failed ) . "\n" );
	exit( 1 );
}
echo "Admin function loading test passed ({$read} files, " . count( $home ) . " functions known).\n";
