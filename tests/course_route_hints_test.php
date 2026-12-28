<?php
/**
 * What a course page and the catalogue ask the browser to load up front: the scripts of the app,
 * of the page and of the early reads, each once, and nothing on any other page.
 */

declare(strict_types=1);

$source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/iarf-network.php' );
foreach ( array( 'iarf_network_manifest_css_files', 'iarf_network_manifest_script_files', 'iarf_network_early_route_key', 'iarf_network_print_route_hints' ) as $function ) {
	if ( 1 !== preg_match( '/^function ' . $function . '\(.*?^}$/ms', $source, $match ) ) {
		throw new RuntimeException( "Missing {$function}" );
	}
	eval( $match[0] ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- The plugin file cannot be loaded without WordPress.
}

$path = '';
function iarf_network_request_path() {
	return $GLOBALS['path'];
}
function untrailingslashit( $value ) {
	return rtrim( $value, '/' );
}
function plugin_dir_url( $file ) {
	return 'https://iarf.test/plugin/';
}
function esc_url( $url ) {
	return $url;
}

$failures = array();
$check    = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

$catalogue = 'src/features/lms/pages/CourseCatalog/index.tsx';
$course    = 'src/features/lms/pages/CourseView/index.tsx';
foreach (
	array(
		'/network/courses/'                          => $catalogue,
		'/pl/network/courses'                        => $catalogue,
		'/network/courses/peace/'                    => $course,
		'/pl/network/courses/peace/content/week-1/'  => $course,
		'/network/courses/peace/content/week-1/text/3/' => $course,
		'/network/courses/create/'                   => '',
		'/network/courses/12/manage/syllabus/'       => '',
		'/network/courses/12/edit/'                  => '',
		'/network/members/'                          => '',
		'/network/'                                  => '',
	) as $address => $expected
) {
	$path = $address;
	$check( $expected === iarf_network_early_route_key(), "wrong page for {$address}" );
}

$manifest = array(
	'early.html' => array( 'file' => 'assets/early.js', 'imports' => array( '_shared.js' ) ),
	'index.html' => array( 'file' => 'assets/app.js', 'css' => array( 'assets/app.css' ), 'imports' => array( '_shared.js', '_vendor.js' ), 'dynamicImports' => array( $course ) ),
	$course      => array( 'file' => 'assets/course.js', 'css' => array( 'assets/course.css', 'assets/app.css' ), 'imports' => array( 'index.html', '_vendor.js', '_player.js' ), 'dynamicImports' => array( '_editor.js' ) ),
	'_shared.js' => array( 'file' => 'assets/shared.js' ),
	'_vendor.js' => array( 'file' => 'assets/vendor.js', 'imports' => array( '_shared.js' ) ),
	'_player.js' => array( 'file' => 'assets/player.js', 'css' => array( 'assets/player.css' ) ),
	'_editor.js' => array( 'file' => 'assets/editor.js' ),
);
ob_start();
iarf_network_print_route_hints( $manifest, $course );
$hints = (string) ob_get_clean();
preg_match_all( '#rel="modulepreload"(?: fetchpriority="low")? href="https://iarf\.test/plugin/frontend/dist/assets/([^"]+)"#', $hints, $scripts );
preg_match_all( '#rel="preload" as="style" crossorigin href="https://iarf\.test/plugin/frontend/dist/assets/([^"]+)"#', $hints, $styles );
$check( array( 'early.js', 'shared.js', 'app.js', 'vendor.js', 'course.js', 'player.js' ) === $scripts[1], 'every script once, the early reads first, nothing loaded on demand: ' . implode( ' ', $scripts[1] ) );
preg_match_all( '#rel="modulepreload" href="[^"]+/([^"/]+)"#', $hints, $ahead );
$check( array( 'early.js', 'shared.js' ) === $ahead[1], 'only the early script goes ahead of the stylesheets: ' . implode( ' ', $ahead[1] ) );
$check( array( 'course.css', 'player.css' ) === $styles[1], "the page's own styles only: " . implode( ' ', $styles[1] ) );

if ( $failures ) {
	fwrite( STDERR, "Course route hints test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Course route hints test passed (13 checks).\n";
