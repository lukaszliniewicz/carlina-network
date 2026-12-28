<?php
/**
 * English recipients get English, under WordPress's real switching
 * rules (TR-52a blocker fix).
 *
 * The stub tests cannot prove this: their switcher always succeeds
 * and their `__()` follows `get_locale()`. Real WordPress refuses a
 * switch to `en_US` when the request already determines `en_US`, and
 * the Network domain resolver otherwise translates into the
 * signed-in user's language. This test runs the reviewer's probe
 * shape against a real WordPress 7.1 core (the review workspace's
 * `wpcore` checkout) in three request modes:
 *
 *  - rest: the app's request, signed-in Polish actor, `_locale=user`;
 *  - mcp:  signed-in Polish actor, no `_locale` flag;
 *  - cli:  no user (scheduler).
 *
 * In every mode a recipient who never chose a language and a
 * recipient who chose English must get the English source string, a
 * Polish recipient the Polish translation, and a `de_DE_formal`
 * recipient the formal German translation, with the request locale
 * restored afterwards. Without a WordPress core the test fails; see
 * docs/TEST_AND_QUALITY_MAP.md for how to provide one.
 *
 * Core is found as in tests/lms_page_wp_core.php: WP_CORE_PATH, then
 * ~/.cache/iarf-wp-core/7.1.3, /var/www/html and /usr/src/wordpress
 * (the gate image), with this workspace's wpcore checkout last.
 *
 * Run directly: `php tests/mail_locale_request_test.php`
 * Probe mode:  `php tests/mail_locale_request_test.php --probe=rest|mcp|cli [--core=path]`
 */

declare(strict_types=1);

function mail_locale_request_core(): string {
	foreach ( array( (string) getenv( 'WP_CORE_PATH' ), (string) getenv( 'HOME' ) . '/.cache/iarf-wp-core/7.1.3', '/var/www/html', '/usr/src/wordpress', dirname( __DIR__, 4 ) . '/wpcore' ) as $candidate ) {
		$candidate = rtrim( $candidate, '/' );
		if ( str_ends_with( $candidate, '/wp-includes' ) ) {
			$candidate = substr( $candidate, 0, -strlen( '/wp-includes' ) );
		}
		if ( '' !== $candidate && is_file( $candidate . '/wp-includes/l10n.php' ) && is_file( $candidate . '/wp-includes/pomo/mo.php' ) ) {
			return $candidate;
		}
	}
	return '';
}

$probe_mode = null;
foreach ( $argv ?? [] as $arg ) {
	if ( str_starts_with( (string) $arg, '--probe=' ) ) $probe_mode = substr( (string) $arg, strlen( '--probe=' ) );
}

if ( null !== $probe_mode ) {
	// --- Probe subprocess: real WordPress l10n, minimal environment ---
	$mode = $probe_mode;
	$core_arg = '';
	foreach ( $argv ?? [] as $arg ) {
		if ( str_starts_with( (string) $arg, '--core=' ) ) $core_arg = substr( (string) $arg, strlen( '--core=' ) );
	}
	$W = '' !== $core_arg ? $core_arg : mail_locale_request_core();
	if ( '' === $W ) {
		fwrite( STDERR, "probe: no WordPress core found\n" );
		exit( 2 );
	}
	$N = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
	$P = sys_get_temp_dir() . '/iarf-mail-locale-probe-' . getmypid();
	$cleanup_temp = static function() use ( $P ) {
		if ( ! is_dir( $P ) ) return;
		$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $P, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $P );
	};
	register_shutdown_function( $cleanup_temp );

	define( 'ABSPATH', $W . '/' );
	define( 'WPINC', 'wp-includes' );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'WP_LANG_DIR', $P . '/lang' );
	define( 'WP_PLUGIN_DIR', dirname( $N ) );

	$GLOBALS['opts'] = [ 'WPLANG' => '' ];
	function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
	function is_multisite() { return false; }
	function wp_installing() { return false; }
	function is_admin() { return false; }
	function is_network_admin() { return false; }
	function _doing_it_wrong( ...$a ) {}
	function wp_cache_get( ...$a ) { return false; }
	function wp_cache_set( ...$a ) { return true; }
	function wp_cache_delete( ...$a ) { return true; }
	function wp_normalize_path( $p ) { return str_replace( '\\', '/', (string) $p ); }
	function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
	function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
	function sanitize_locale_name( $s ) { return preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $s ); }
	function get_template_directory() { return '/nonexistent'; }
	function get_stylesheet_directory() { return '/nonexistent'; }
	function wp_is_json_request() { return 'rest' === $GLOBALS['mode']; }

	// Users: 5 = the actor (Polish), 6 = recipient who never chose, 7 = recipient English chosen, 8 = de_DE_formal.
	$GLOBALS['mode'] = $mode;
	$GLOBALS['meta'] = [ 5 => 'pl_PL', 6 => '', 7 => 'en_US', 8 => 'de_DE_formal' ];
	$GLOBALS['current'] = 'cli' === $mode ? 0 : 5;
	function get_user_meta( $id, $k = '', $s = false ) { return 'locale' === $k ? ( $GLOBALS['meta'][ (int) $id ] ?? '' ) : ''; }
	function get_current_user_id() { return $GLOBALS['current']; }
	function is_user_logged_in() { return $GLOBALS['current'] > 0; }
	function wp_get_current_user() { return (object) [ 'ID' => $GLOBALS['current'], 'locale' => $GLOBALS['meta'][ $GLOBALS['current'] ] ?? '' ]; }
	function get_user_by( $f, $v ) { return (object) [ 'ID' => (int) $v, 'locale' => $GLOBALS['meta'][ (int) $v ] ?? '' ]; }
	if ( 'rest' === $mode ) $_GET['_locale'] = 'user';

	require_once $W . '/wp-includes/plugin.php';
	require_once $W . '/wp-includes/pomo/translations.php';
	require_once $W . '/wp-includes/pomo/mo.php';
	require_once $W . '/wp-includes/pomo/po.php';
	require_once $W . '/wp-includes/l10n/class-wp-translation-controller.php';
	require_once $W . '/wp-includes/l10n/class-wp-translations.php';
	require_once $W . '/wp-includes/l10n/class-wp-translation-file.php';
	require_once $W . '/wp-includes/l10n/class-wp-translation-file-mo.php';
	require_once $W . '/wp-includes/l10n/class-wp-translation-file-php.php';
	require_once $W . '/wp-includes/l10n.php';
	require_once $W . '/wp-includes/class-wp-textdomain-registry.php';
	require_once $W . '/wp-includes/class-wp-locale.php';
	require_once $W . '/wp-includes/class-wp-locale-switcher.php';
	$GLOBALS['wp_textdomain_registry'] = new WP_Textdomain_Registry();
	$GLOBALS['wp_textdomain_registry']->init();

	// Installed-language files, so WordPress's admission list includes
	// Polish and formal German (the Network catalogues below carry the
	// actual translations; these only mark the locales installed).
	$lang_dir = $P . '/lang';
	if ( ! is_dir( $lang_dir ) ) mkdir( $lang_dir, 0777, true );
	foreach ( [ 'pl_PL', 'de_DE_formal' ] as $installed ) {
		$empty_mo = new MO();
		$empty_mo->headers = [ 'Language' => $installed ];
		$empty_mo->export_to_file( $lang_dir . '/' . $installed . '.mo' );
	}

	load_default_textdomain();
	$GLOBALS['wp_locale'] = new WP_Locale();
	$GLOBALS['wp_locale_switcher'] = new WP_Locale_Switcher();
	$GLOBALS['wp_locale_switcher']->init();

	// Compile this branch's Polish and formal-German catalogues to MO
	// in a scratch directory, then register the Network domain on them
	// exactly as the plugin does.
	$mo_dir = $P . '/netlang';
	if ( ! is_dir( $mo_dir ) ) mkdir( $mo_dir, 0777, true );
	foreach ( [ 'pl_PL', 'de_DE_formal' ] as $locale ) {
		$po = new PO();
		$po->import_from_file( $N . '/languages/iarf-network-' . $locale . '.po' );
		$mo = new MO();
		$mo->headers = $po->headers;
		$mo->entries = $po->entries;
		$mo->export_to_file( $mo_dir . '/iarf-network-' . $locale . '.mo' );
	}

	require $N . '/inc/appearance-v1/locale.php';
	require $N . '/inc/notifications/class-mail-locale.php';
	iarf_locale_register_domain_v1( 'iarf-network', $mo_dir );
	load_textdomain( 'iarf-network', $mo_dir . '/iarf-network-' . determine_locale() . '.mo' );

	printf( "mode=%s get_locale=%s determine_locale=%s current_user=%d\n", $mode, get_locale(), determine_locale(), get_current_user_id() );
	foreach ( [ 6 => 'never chose', 7 => 'chose English', 5 => 'Polish (the actor)', 8 => 'de_DE_formal' ] as $uid => $label ) {
		$out = IARF_Mail_Locale::in_locale( $uid, static fn() => [
			sprintf( __( 'New Message from %s', 'iarf-network' ), 'Ann' ),
			_x( 'Post', 'noun: a forum post in an activity list', 'iarf-network' ),
			sprintf( _n( '%1$d unread message from %2$s', '%1$d unread messages from %2$s', 5, 'iarf-network' ), 5, 'Ann' ),
			_nx( 'Instructor', 'Instructors', 2, 'calendar contributor role', 'iarf-network' ),
			is_locale_switched() ? 'switched' : 'not switched',
		] );
		printf( "  recipient %d (%s, rule says %s): %s [%s]\n", $uid, $label, IARF_Mail_Locale::locale_for_user( $uid ), $out[0], $out[4] );
		printf( "  extras %d: %s|%s|%s\n", $uid, $out[1], $out[2], $out[3] );
	}
	printf( "after: get_locale=%s switched=%s\n", get_locale(), is_locale_switched() ? 'yes' : 'no' );
	$cleanup_temp();
	exit( 0 );
}

// --- Parent mode: run each probe mode and check the contract ---
$core = mail_locale_request_core();
if ( '' === $core ) {
	fwrite( STDERR, "FAIL mail locale request: no WordPress core found (set WP_CORE_PATH).\n" );
	exit( 1 );
}

function mail_locale_request_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Mail locale request test failed: {$message}\n" );
		exit( 1 );
	}
}

foreach ( [ 'rest', 'mcp', 'cli' ] as $mode ) {
	$output = [];
	$status = 0;
	$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --probe=' . escapeshellarg( $mode ) . ' --core=' . escapeshellarg( $core ) . ' 2>&1';
	exec( $command, $output, $status );
	$text = implode( "\n", $output );
	mail_locale_request_assert( 0 === $status, "probe {$mode} must exit cleanly:\n{$text}" );
	$rendered = [];
	$extras = [];
	foreach ( $output as $line ) {
		if ( preg_match( '/recipient (\d+) \(.*\): (.+?) \[(?:not )?switched\]$/', $line, $m ) ) {
			$rendered[ (int) $m[1] ] = $m[2];
		}
		if ( preg_match( '/extras (\d+): (.+)$/', $line, $m ) ) {
			$extras[ (int) $m[1] ] = $m[2];
		}
	}
	mail_locale_request_assert( isset( $rendered[6], $rendered[7], $rendered[5], $rendered[8] ), "probe {$mode} must render every recipient:\n{$text}" );
	mail_locale_request_assert( 'New Message from Ann' === $rendered[6], "probe {$mode}: a recipient with no language set gets English, got " . json_encode( $rendered[6] ) );
	mail_locale_request_assert( 'New Message from Ann' === $rendered[7], "probe {$mode}: an English recipient gets English, got " . json_encode( $rendered[7] ) );
	mail_locale_request_assert( 'New Message from Ann' !== $rendered[5] && str_contains( $rendered[5], 'Ann' ), "probe {$mode}: a Polish recipient gets Polish, got " . json_encode( $rendered[5] ) );
	mail_locale_request_assert( 'New Message from Ann' !== $rendered[8] && str_contains( $rendered[8], 'Ann' ), "probe {$mode}: a de_DE_formal recipient gets formal German, got " . json_encode( $rendered[8] ) );
	mail_locale_request_assert( (bool) preg_grep( '/^after: .*switched=no$/', $output ), "probe {$mode}: the request locale is restored afterwards:\n{$text}" );
	mail_locale_request_assert( isset( $extras[6], $extras[7], $extras[5], $extras[8] ), "probe {$mode} must render _x/_n/_nx extras:\n{$text}" );
	mail_locale_request_assert( 'Post|5 unread messages from Ann|Instructors' === $extras[6], "probe {$mode}: _x/_n/_nx stay English for a recipient with no language set, got " . json_encode( $extras[6] ) );
	mail_locale_request_assert( 'Post|5 unread messages from Ann|Instructors' === $extras[7], "probe {$mode}: _x/_n/_nx stay English for an English recipient, got " . json_encode( $extras[7] ) );
	$pl_extras = explode( '|', $extras[5] );
	mail_locale_request_assert( 'Wpis' === $pl_extras[0] && '5 unread messages from Ann' !== $pl_extras[1] && str_contains( $pl_extras[1], 'Ann' ) && 'Instruktorzy' === $pl_extras[2], "probe {$mode}: _x/_n/_nx are Polish for a Polish recipient, got " . json_encode( $extras[5] ) );
	$de_extras = explode( '|', $extras[8] );
	mail_locale_request_assert( 'Beitrag' === $de_extras[0] && '5 unread messages from Ann' !== $de_extras[1] && 'Kursleitende' === $de_extras[2], "probe {$mode}: _x/_n/_nx are formal German for a de_DE_formal recipient, got " . json_encode( $extras[8] ) );
}

echo "Mail locale request test passed (rest, mcp, cli against real WordPress switching).\n";
