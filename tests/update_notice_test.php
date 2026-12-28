<?php
/** New versions are read from the releases on GitHub, for this plugin alone. */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
define( 'KB_IN_BYTES', 1024 );
define( 'IARF_NETWORK_VERSION', '1.2.3' );

$wanted  = true;
$header  = 'https://github.com/someone/members-network';
$status  = 200;
$release = array( 'tag_name' => 'v1.3.0', 'assets' => array( array( 'name' => 'SHA256SUMS.txt' ), array( 'name' => 'iarf-network.zip' ) ) );
$asked   = array();
$checks  = 0;

function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_html__( string $text, string $domain ): string { return esc_html( $text ); }
function esc_url( string $address ): string { return esc_html( $address ); }
function plugin_basename( string $file ): string { return 'iarf-network/' . basename( $file ); }
function apply_filters( string $hook, $value ) { return 'iarf_network_update_check' === $hook ? $GLOBALS['wanted'] : $value; }
function get_file_data( string $file, array $headers ): array { return array_intersect_key( array( 'address' => $GLOBALS['header'], 'name' => 'Members & friends', 'author' => 'Somebody' ), $headers ); }
function wp_safe_remote_get( string $address, array $arguments ) { $GLOBALS['asked'][] = array( $address, $arguments ); return $GLOBALS['release']; }
function wp_remote_retrieve_response_code( $response ): int { return $GLOBALS['status']; }
function wp_remote_retrieve_body( $response ): string { return is_string( $response ) ? $response : (string) json_encode( $response ); }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-update-notice.php';

$expect = static function ( bool $passed, string $what ) use ( &$checks ): void {
	++$checks;
	if ( ! $passed ) {
		fwrite( STDERR, "Update notice test failed: {$what}\n" );
		exit( 1 );
	}
};
$answer = static fn( string $plugin = 'iarf-network/iarf-network.php' ) => IARF_Update_Notice::answer( false, array(), $plugin );

$expect( array(
	'slug'    => 'iarf-network',
	'version' => '1.3.0',
	'url'     => 'https://github.com/someone/members-network/releases/tag/v1.3.0',
	'package' => 'https://github.com/someone/members-network/releases/download/v1.3.0/iarf-network.zip',
) === $answer(), 'the newest release is offered' );
$expect( 'https://api.github.com/repos/someone/members-network/releases/latest' === $asked[0][0] && 'IARF-Network/1.2.3' === $asked[0][1]['user-agent'], 'the question names the plugin and not the site' );
$expect( false === $answer( 'other/other.php' ) && 1 === count( $asked ), 'another plugin from GitHub is left alone' );
$wanted = false;
$expect( false === $answer() && 1 === count( $asked ), 'a site can switch the question off' );
$wanted = true;
foreach ( array( 'https://example.org/someone/members-network', 'https://github.com/someone', '' ) as $header ) {
	$expect( false === $answer() && '' === IARF_Update_Notice::guide( 'SETTINGS.md' ), 'a header that names no place on GitHub asks nothing' );
}
$expect( 1 === count( $asked ), 'nothing was asked without an address' );
$header = 'https://github.com/someone/members-network';
$expect( 'https://github.com/someone/members-network/blob/main/docs/SETTINGS.md' === IARF_Update_Notice::guide( 'SETTINGS.md' ), 'the handbook is in the same place' );
$details = IARF_Update_Notice::details( false, 'plugin_information', (object) array( 'slug' => 'iarf-network' ) );
$expect( 'iarf-network' === $details->slug && 'Members & friends' === $details->name && str_contains( $details->sections['changelog'], 'href="https://github.com/someone/members-network/releases"' ), 'the window with the details leads to the releases' );
$expect( false === IARF_Update_Notice::details( false, 'plugin_information', (object) array( 'slug' => 'other' ) ) && false === IARF_Update_Notice::details( false, 'query_plugins', (object) array() ), 'the details of other plugins are left alone' );
$status = 404;
$expect( false === $answer(), 'no answer from GitHub changes nothing' );
$status = 200;
foreach ( array( 'not json', array( 'tag_name' => '1.3.0' ), array( 'tag_name' => 'v1.3.0-beta', 'assets' => $release['assets'] ), array( 'tag_name' => 'v1.3.0', 'assets' => array() ) ) as $release ) {
	$expect( false === $answer(), 'a release without a plain version or without the plugin is not offered' );
}

echo "Update notice test passed: {$checks} checks.\n";
