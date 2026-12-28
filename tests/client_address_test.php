<?php
/**
 * The address a limit counts. Without trusted proxies it is REMOTE_ADDR, and a forged X-Forwarded-For header must
 * never change it: from a direct visitor, behind one trusted proxy, or behind two.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['client_address_filter'] = null;

function sanitize_text_field( $value ) {
	return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
}
function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}
function apply_filters( $hook, $value, ...$args ) {
	return 'iarf_trusted_proxies' === $hook && null !== $GLOBALS['client_address_filter'] ? ( $GLOBALS['client_address_filter'] )( $value ) : $value;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/client-address.php';

$failures = 0;
function client_address_check( bool $ok, string $message ): void {
	global $failures;
	if ( ! $ok ) {
		++$failures;
		fwrite( STDERR, "FAIL: {$message}\n" );
	}
}

function client_address_request( $remote, $forwarded ): void {
	if ( null === $remote ) {
		unset( $_SERVER['REMOTE_ADDR'] );
	} else {
		$_SERVER['REMOTE_ADDR'] = $remote;
	}
	if ( null === $forwarded ) {
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
	} else {
		$_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded;
	}
}

function client_address_expect( string $expected, $remote, $forwarded, string $message ): void {
	client_address_request( $remote, $forwarded );
	$actual = iarf_client_address();
	client_address_check( $expected === $actual, $message . " (expected '{$expected}', got '{$actual}')" );
}

// Nothing configured: the address is REMOTE_ADDR, and forwarded headers are never read.
client_address_expect( '198.51.100.7', '198.51.100.7', null, 'without a setting a direct visitor is REMOTE_ADDR' );
client_address_expect( '198.51.100.7', '198.51.100.7', '203.0.113.99', 'without a setting a forged X-Forwarded-For is ignored' );
client_address_expect( '198.51.100.7', '198.51.100.7', '10.0.0.1, 203.0.113.99', 'without a setting a forged chain of several addresses is ignored' );
client_address_expect( '2001:db8::17', '2001:db8::17', '203.0.113.99', 'an IPv6 REMOTE_ADDR is kept as it is' );
client_address_expect( '198.51.100.17', '\\<em\\>198.51.100.17\\</em\\>', null, 'REMOTE_ADDR is unslashed and stripped of markup' );
client_address_expect( '', null, null, 'a request without REMOTE_ADDR has no address' );
client_address_expect( '', ['forged'], null, 'an array-valued REMOTE_ADDR has no address' );

// One string constant names two proxies; a list separated by commas or spaces is read as the same setting.
define( 'IARF_TRUSTED_PROXIES', '10.0.0.1, 10.0.0.2' );

// A direct visitor is not behind a proxy, so nothing it sends can name a different client, whatever it claims.
client_address_expect( '198.51.100.7', '198.51.100.7', '203.0.113.99', 'a direct visitor with a forged header is counted at REMOTE_ADDR' );
client_address_expect( '198.51.100.7', '198.51.100.7', '10.0.0.1', 'a direct visitor cannot claim to come through a trusted proxy' );
client_address_expect( '198.51.100.7', '198.51.100.7', '10.0.0.2, 203.0.113.99', 'a direct visitor cannot name a proxy at the start of the chain' );

// One trusted proxy: it appends the address it received the connection from, so the last entry is the client.
client_address_expect( '198.51.100.7', '10.0.0.1', '203.0.113.99, 198.51.100.7', 'behind one proxy the client is the appended address, not the forged entry' );
client_address_expect( '198.51.100.7', '10.0.0.1', '10.0.0.2, 198.51.100.7', 'behind one proxy a trusted address forged to the left is still ignored' );
client_address_expect( '10.0.0.1', '10.0.0.1', null, 'behind one proxy without the header the proxy is the address' );
client_address_expect( '2001:db8:5::9', '10.0.0.1', '2001:db8:5::9', 'an IPv6 client behind a proxy is read in full' );
client_address_expect( '198.51.100.7', '::ffff:10.0.0.1', '198.51.100.7', 'an IPv4-mapped proxy address matches the proxy it names' );

// Two trusted proxies: each appends its peer, so the client is the last entry that is not one of them.
client_address_expect( '198.51.100.7', '10.0.0.2', '203.0.113.99, 198.51.100.7, 10.0.0.1', 'behind two proxies the client is the entry before the first proxy' );
client_address_expect( '198.51.100.7', '10.0.0.2', '10.0.0.2, 203.0.113.99, 198.51.100.7, 10.0.0.1', 'behind two proxies a forged proxy address and forged client are ignored' );
client_address_expect( '10.0.0.2', '10.0.0.2', '10.0.0.1', 'when every hop is a trusted proxy the peer is the address' );

// A header that cannot be trusted never changes the address: the peer, a trusted proxy, is the address.
client_address_expect( '10.0.0.1', '10.0.0.1', '198.51.100.7, not-an-address', 'a malformed entry at the end of the chain is not believed' );
client_address_expect( '10.0.0.1', '10.0.0.1', '198.51.100.7,', 'an empty entry at the end of the chain is not believed' );
client_address_expect( '10.0.0.1', '10.0.0.1', '198.51.100.7:4433', 'an address with a port is not believed' );

// Ranges, invalid entries and the filter. The filter receives the setting and may replace it.
$GLOBALS['client_address_filter'] = static fn( array $setting ): array => [ '10.0.0.0/8', '2001:db8::/32', 'proxy.example', '192.0.2.0/33', '', 42, ' 172.16.0.1 ' ];

client_address_expect( '198.51.100.7', '10.20.30.40', '198.51.100.7', 'an address inside a trusted IPv4 range is a proxy' );
client_address_expect( '11.0.0.1', '11.0.0.1', '198.51.100.7', 'an address just outside a trusted range is not a proxy' );
client_address_expect( '198.51.100.7', '172.16.0.1', '198.51.100.7', 'an entry with spaces around it is trimmed and then trusted' );
client_address_expect( '192.0.2.5', '192.0.2.5', '198.51.100.7', 'a range with an impossible prefix is dropped and trusts nothing' );
client_address_expect( '203.0.113.9', '2001:db8:1::5', '203.0.113.9, 2001:db8:ffff::2', 'trusted IPv6 hops are skipped and the client before them is read' );
client_address_expect( '2001:db8::1', '2001:db8::1', '2001:db8:ffff::2', 'a trusted IPv6 hop with no client gives the peer' );
client_address_expect( '198.51.100.7', '10.0.0.1', '203.0.113.99, 198.51.100.7', 'the filter can replace the constant' );

// An empty list trusts nothing, even when a constant names proxies.
$GLOBALS['client_address_filter'] = static fn( array $setting ): array => [];
client_address_expect( '10.0.0.1', '10.0.0.1', '198.51.100.7', 'an empty filter result trusts no proxy' );

// What a limit counts: IPv4 by address, IPv6 by its /64 network, and one name for anything that is no address.
foreach ( [
	'198.51.100.7'            => 'ip:198.51.100.7',
	'::ffff:198.51.100.7'     => 'ip:198.51.100.7',
	'2001:db8:1:2:3:4:5:6'    => 'ip:2001:db8:1:2::/64',
	'2001:db8:1:2:ffff::1'    => 'ip:2001:db8:1:2::/64',
	'2001:db8:1:3::1'         => 'ip:2001:db8:1:3::/64',
	''                        => 'ip:unknown',
	'proxy.example'           => 'ip:unknown',
] as $address => $expected ) {
	$counted = iarf_rate_limit_address( (string) $address );
	if ( $expected !== $counted ) {
		$failures++;
		fwrite( STDERR, "FAIL: {$address} is counted as {$counted}, not {$expected}\n" );
	}
}

if ( $failures > 0 ) {
	fwrite( STDERR, "Client address test failed with {$failures} assertion(s).\n" );
	exit( 1 );
}
echo "Client address tests passed.\n";
