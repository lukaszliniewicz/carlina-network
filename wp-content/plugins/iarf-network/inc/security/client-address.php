<?php
/**
 * The address that a limit counts for a request.
 *
 * Without a list of trusted proxies that address is REMOTE_ADDR. An installation behind a reverse proxy names
 * the proxies in IARF_TRUSTED_PROXIES, or in the iarf_trusted_proxies filter, as addresses or CIDR ranges. Only
 * when REMOTE_ADDR is one of them is X-Forwarded-For read: the proxy appends the address it received the
 * connection from, so the client is the last entry that is not a trusted proxy, and the entries to its left were
 * sent by the client. A header from any other address is ignored.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

function iarf_client_address(): string {
    $peer    = iarf_request_peer_address();
    $proxies = iarf_trusted_proxy_ranges();
    if ( [] === $proxies || ! iarf_ip_in_ranges( $peer, $proxies ) ) {
        return $peer;
    }

    $forwarded = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) && is_string( $_SERVER['HTTP_X_FORWARDED_FOR'] )
        ? wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] )
        : '';
    $hops = array_map( 'trim', explode( ',', $forwarded ) );
    for ( $index = count( $hops ) - 1; $index >= 0; $index-- ) {
        // A malformed entry means the header cannot be trusted at all, so the proxy's own address stands.
        if ( null === iarf_ip_packed( $hops[ $index ] ) ) {
            return $peer;
        }
        if ( ! iarf_ip_in_ranges( $hops[ $index ], $proxies ) ) {
            return $hops[ $index ];
        }
    }
    return $peer;
}

/**
 * What a limit counts for an address: an IPv4 address itself, and for IPv6 its /64 network, within which one
 * connection can take a new address for every request.
 */
function iarf_rate_limit_address( string $address ): string {
    $packed = false === filter_var( $address, FILTER_VALIDATE_IP ) ? null : iarf_ip_packed( $address );
    if ( null === $packed ) {
        return 'ip:unknown';
    }
    if ( str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
        return 'ip:' . inet_ntop( substr( $packed, 12 ) );
    }
    return 'ip:' . inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
}

function iarf_request_peer_address(): string {
    if ( ! isset( $_SERVER['REMOTE_ADDR'] ) || ! is_string( $_SERVER['REMOTE_ADDR'] ) ) {
        return '';
    }
    return trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) );
}

/**
 * The configured trusted proxies as parsed ranges. Entries that are not addresses or ranges are dropped, so an
 * entry can only ever widen trust to what it names.
 *
 * @return list<array{0:string,1:int}> The network in 16 bytes and its prefix length in those bits.
 */
function iarf_trusted_proxy_ranges(): array {
    $setting = defined( 'IARF_TRUSTED_PROXIES' ) ? constant( 'IARF_TRUSTED_PROXIES' ) : [];
    if ( is_string( $setting ) ) {
        $setting = preg_split( '/[\s,]+/', $setting, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
    }
    /**
     * Names the reverse proxies whose X-Forwarded-For header is trusted for a visitor's address.
     * Return a list of IP addresses or CIDR ranges; other entries are ignored.
     */
    $entries = apply_filters( 'iarf_trusted_proxies', is_array( $setting ) ? $setting : [] );

    $ranges = [];
    foreach ( is_array( $entries ) ? $entries : [] as $entry ) {
        $range = is_string( $entry ) ? iarf_ip_range( trim( $entry ) ) : null;
        if ( null !== $range ) {
            $ranges[] = $range;
        }
    }
    return $ranges;
}

/**
 * The address in 16 bytes, with an IPv4 address written in its IPv6-mapped form, so that both families compare alike.
 *
 * @return string|null Null when the text is not an address.
 */
function iarf_ip_packed( string $address ): ?string {
    $packed = inet_pton( $address );
    if ( false === $packed ) {
        return null;
    }
    return 4 === strlen( $packed ) ? "\0\0\0\0\0\0\0\0\0\0\xff\xff" . $packed : $packed;
}

/** @return array{0:string,1:int}|null */
function iarf_ip_range( string $entry ): ?array {
    $parts  = explode( '/', $entry, 2 );
    $packed = iarf_ip_packed( $parts[0] );
    if ( null === $packed ) {
        return null;
    }
    $ipv4 = ! str_contains( $parts[0], ':' );
    $max  = $ipv4 ? 32 : 128;
    $bits = $max;
    if ( isset( $parts[1] ) ) {
        if ( 1 !== preg_match( '/\A\d{1,3}\z/', $parts[1] ) || (int) $parts[1] > $max ) {
            return null;
        }
        $bits = (int) $parts[1];
    }
    return [ $packed, $ipv4 ? $bits + 96 : $bits ];
}

/** @param list<array{0:string,1:int}> $ranges */
function iarf_ip_in_ranges( string $address, array $ranges ): bool {
    $packed = iarf_ip_packed( $address );
    if ( null === $packed ) {
        return false;
    }
    foreach ( $ranges as [ $network, $bits ] ) {
        $whole = intdiv( $bits, 8 );
        $rest  = $bits % 8;
        if ( substr( $packed, 0, $whole ) !== substr( $network, 0, $whole ) ) {
            continue;
        }
        if ( 0 === $rest || 0 === ( ord( $packed[ $whole ] ) ^ ord( $network[ $whole ] ) ) >> ( 8 - $rest ) ) {
            return true;
        }
    }
    return false;
}
