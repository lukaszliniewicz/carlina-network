<?php
// The translation parts a page of the members app is given, for its locale.

declare(strict_types=1);

$source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localisation.php' );
if ( 1 !== preg_match( '/^function iarf_network_translation_parts_v1\(.*?^}$/ms', $source, $match ) ) {
	throw new RuntimeException( 'Missing iarf_network_translation_parts_v1' );
}
eval( $match[0] ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Extracts the function under test, as the other tests do.

$failures = array();
$check    = static function ( bool $passed, string $message ) use ( &$failures ): void {
	if ( ! $passed ) {
		$failures[] = $message;
	}
};

$dir = sys_get_temp_dir() . '/iarf-parts-' . bin2hex( random_bytes( 4 ) );
mkdir( $dir );
foreach ( array(
	'iarf-network-pl_PL-iarf-react.js',
	'iarf-network-pl_PL-iarf-react-groups.js',
	'iarf-network-pl_PL-iarf-react-lms.js',
	'iarf-network-pl_PL-iarf-react-Bad.js',
	'iarf-network-hi_IN-iarf-react-groups.js',
	'iarf-network-es_419-iarf-react-groups.js',
	'iarf-network-sr_RS@latin-iarf-react-groups.js',
	'iarf-network-pl_PL-iarf-react-lms.json',
) as $name ) {
	file_put_contents( "$dir/$name", "// $name\n" );
}

$parts = iarf_network_translation_parts_v1( $dir, 'pl_PL', 'https://example.test/languages/' );
$check( array( 'groups', 'lms' ) === array_keys( $parts['urls'] ), 'the pl_PL parts, by lower-case name: ' . implode( ' ', array_keys( $parts['urls'] ) ) );
$check( 1 === preg_match( '#^https://example\.test/languages/iarf-network-pl_PL-iarf-react-groups\.js\?ver=[0-9a-f]{12}$#', (string) $parts['urls']['groups'] ), 'the groups address is the file, versioned by its hash: ' . (string) $parts['urls']['groups'] );
$check( 'pl_PL' === $parts['locale'], 'the locale is reported back' );
$english = iarf_network_translation_parts_v1( $dir, 'en_US', 'https://example.test/languages' );
$check( array() === $english['urls'], 'English has no parts' );
foreach ( array( 'es_419', 'sr_RS@latin' ) as $name ) {
	$found = iarf_network_translation_parts_v1( $dir, $name, 'https://example.test/languages' );
	$check( array( 'groups' ) === array_keys( $found['urls'] ), "the $name parts are found" );
}
foreach ( array( '../pl_PL', 'pl/PL', 'pl.PL', 'pl_*' ) as $refused ) {
	$found = iarf_network_translation_parts_v1( $dir, $refused, 'https://example.test/languages' );
	$check( array() === $found['urls'], "$refused is not a locale name, so it gives no parts" );
}

foreach ( glob( "$dir/*" ) ?: array() as $file ) {
	unlink( $file );
}
rmdir( $dir );

if ( $failures ) {
	fwrite( STDERR, "Translation parts test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Translation parts test passed.\n";
