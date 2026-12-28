<?php
/**
 * The shared stand-ins in tests/support/wordpress-stand-ins.php give the results WordPress 7.2
 * gives for these inputs: sanitize_text_field() and the WP_Error methods that tests use.
 */

declare(strict_types=1);

require __DIR__ . '/support/wordpress-stand-ins.php';

$failures = array();
$expect   = static function ( $expected, $actual, string $label ) use ( &$failures ): void {
	if ( $expected !== $actual ) {
		$failures[] = $label . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true );
	}
};

$cases = array(
	'extra whitespace, tabs and newlines collapse' => array( "  Hello\n\tWorld  ", 'Hello World' ),
	'tags are removed and their text kept'         => array( '<b>Bold</b> text', 'Bold text' ),
	'script blocks go with their content'          => array( '<script>alert(1)</script>Safe', 'Safe' ),
	'style blocks go whatever the case'            => array( '<STYLE>p{}</STYLE>Kept', 'Kept' ),
	'a bare less-than sign is escaped'             => array( 'a < b', 'a &lt; b' ),
	'percent-encoded octets are removed'           => array( '50%25 off', '50 off' ),
	'carriage returns and line feeds collapse'     => array( "a\r\nb", 'a b' ),
	'multibyte text survives'                      => array( 'Ünïcödé <i>text</i>', 'Ünïcödé text' ),
	'an array gives an empty string'               => array( array( 'x' ), '' ),
	'a number is converted'                        => array( 42, '42' ),
	'null gives an empty string'                   => array( null, '' ),
);
foreach ( $cases as $label => $case ) {
	$expect( $case[1], sanitize_text_field( $case[0] ), 'sanitize_text_field: ' . $label );
}

$error = new WP_Error( 'invalid', 'First problem', array( 'field' => 'name' ) );
$expect( true, $error->has_errors(), 'an error with a code has errors' );
$expect( 'invalid', $error->get_error_code(), 'the first code is returned' );
$expect( 'First problem', $error->get_error_message(), 'the message of the first code' );
$expect( array( 'field' => 'name' ), $error->get_error_data(), 'the data is kept under its code' );
$error->add( 'invalid', 'Second problem' );
$expect( array( 'First problem', 'Second problem' ), $error->get_error_messages( 'invalid' ), 'a second message joins its code' );
$expect( array( 'field' => 'name' ), $error->get_error_data(), 'a message without data keeps the data' );
$expect( array( 'invalid' ), $error->get_error_codes(), 'two messages under one code are one code' );
$expect( null, $error->get_error_data( 'missing' ), 'an unknown code has no data' );
$expect( false, ( new WP_Error() )->has_errors(), 'an empty WP_Error has no errors' );
$expect( '', ( new WP_Error() )->get_error_message(), 'an empty WP_Error has no message' );
$expect( true, is_wp_error( $error ), 'is_wp_error recognises a WP_Error' );
$expect( false, is_wp_error( 'invalid' ), 'is_wp_error refuses a string' );

if ( array() !== $failures ) {
	fwrite( STDERR, "FAIL WordPress stand-ins:\n" . implode( "\n", $failures ) . "\n" );
	exit( 1 );
}
echo "WordPress stand-ins give WordPress 7.2's results for the tested inputs.\n";
