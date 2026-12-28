<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Bounded, redirect-aware and DNS-pinned client for user-influenced URLs.
 */
final class IARF_Safe_HTTP_Client {
    private $resolver;
    private $transport;
    private $cache_get;
    private $cache_set;
    private $metric;

    public function __construct(
        $resolver = null,
        $transport = null,
        $cache_get = null,
        $cache_set = null,
        $metric = null
    ) {
        $this->resolver = is_callable( $resolver ) ? $resolver : [ $this, 'resolve_dns' ];
        $this->transport = is_callable( $transport ) ? $transport : [ $this, 'curl_transport' ];
        $this->cache_get = is_callable( $cache_get ) ? $cache_get : static function( $key ) {
            return function_exists( 'get_transient' ) ? get_transient( $key ) : null;
        };
        $this->cache_set = is_callable( $cache_set ) ? $cache_set : static function( $key, $value, $ttl ) {
            return function_exists( 'set_transient' ) ? set_transient( $key, $value, $ttl ) : false;
        };
        $this->metric = is_callable( $metric ) ? $metric : static function( array $event ) {
            if ( function_exists( 'iarf_security_audit_event' ) ) {
                iarf_security_audit_event( 'safe_http', [
                    'source'      => 'public_dns',
                    'result'      => $event['result'] ?? 'unknown',
                    'duration_ms' => $event['duration_ms'] ?? 0,
                    'item_count'  => $event['bytes'] ?? 0,
                    'redirects'   => $event['redirects'] ?? 0,
                ] );
            }
        };
    }

    /**
     * Canonicalize and DNS-validate a URL. Returns no address details.
     */
    public function normalize( $url ) {
        $validated = $this->validate_url( $url );
        return is_wp_error( $validated ) ? $validated : $validated['url'];
    }

    public function get_link_preview( $input_url ) {
        $validated = $this->validate_url( $input_url );
        if ( is_wp_error( $validated ) ) return $validated;

        $cache_key = 'iarf_link_preview_v3_' . hash( 'sha256', $validated['url'] );
        $cached = call_user_func( $this->cache_get, $cache_key );
        if ( is_array( $cached ) ) return $cached;

        $started = microtime( true );
        $redirects = 0;
        $total_duration = 0;
        $current = $validated;
        while ( true ) {
            $response = call_user_func(
                $this->transport,
                $current['url'],
                $current['addresses'],
                [
                    'connect_timeout_ms' => 2000,
                    'timeout_ms'         => 5000,
                    'redirection'        => 0,
                    'maximum_bytes'      => 256 * 1024,
                    'maximum_headers'    => 32 * 1024,
                    'content_types'      => [ 'text/html', 'application/xhtml+xml' ],
                    // Preview-only: retain at most the 256KiB body prefix and
                    // extract metadata instead of rejecting a large page.
                    'allow_truncated_preview' => true,
                ]
            );
            if ( is_wp_error( $response ) ) {
                $this->emit_metric( 'transport_error', $started, 0, $redirects, $total_duration );
                return $response;
            }
            if ( ! is_array( $response ) ) {
                $this->emit_metric( 'transport_error', $started, 0, $redirects, $total_duration );
                return $this->error( 'link_preview_fetch_failed', 502 );
            }

            $total_duration += max( 0, (int) ( $response['duration_ms'] ?? 0 ) );
            $status = (int) ( $response['status'] ?? 0 );
            $headers = $this->normalize_headers( (array) ( $response['headers'] ?? [] ) );
            if ( in_array( $status, [ 301, 302, 303, 307, 308 ], true ) ) {
                if ( $redirects >= 3 || empty( $headers['location'] ) ) {
                    $this->emit_metric( 'redirect_rejected', $started, 0, $redirects, $total_duration );
                    return $this->error( 'link_preview_redirect_rejected', 502 );
                }
                $redirect_url = $this->resolve_redirect( $current['url'], (string) $headers['location'] );
                if ( is_wp_error( $redirect_url ) ) return $redirect_url;
                $current = $this->validate_url( $redirect_url );
                if ( is_wp_error( $current ) ) return $current;
                $redirects++;
                continue;
            }

            if ( $status < 200 || $status >= 300 ) {
                $this->emit_metric( 'bad_status', $started, 0, $redirects, $total_duration );
                return $this->error( 'link_preview_bad_status', 502 );
            }

            $content_type = strtolower( trim( explode( ';', (string) ( $headers['content-type'] ?? '' ), 2 )[0] ) );
            if ( ! in_array( $content_type, [ 'text/html', 'application/xhtml+xml' ], true ) ) {
                $this->emit_metric( 'type_rejected', $started, 0, $redirects, $total_duration );
                return $this->error( 'link_preview_not_html', 415 );
            }
            // Preview uses a bounded 256KiB body prefix: a large declared
            // Content-Length alone must not reject the preview. The actual
            // body length below still guards misbehaving transports that
            // return more than the cap, and curl_transport caps bytes itself.
            $body = (string) ( $response['body'] ?? '' );
            if ( strlen( $body ) > 256 * 1024 ) {
                $this->emit_metric( 'size_rejected', $started, strlen( $body ), $redirects, $total_duration );
                return $this->error( 'link_preview_too_large', 413 );
            }
            if ( $body === '' ) {
                $this->emit_metric( 'empty', $started, 0, $redirects, $total_duration );
                return $this->error( 'link_preview_empty', 502 );
            }

            $data = $this->extract_metadata( $body, $current['url'] );
            call_user_func( $this->cache_set, $cache_key, $data, 86400 );
            $this->emit_metric( 'ok', $started, strlen( $body ), $redirects, $total_duration );
            return $data;
        }
    }

    /**
     * Fetch a bounded public resource without caching or interpreting it.
     *
     * The caller supplies a trusted content-type allowlist. Wildcards are
     * limited to a complete subtype (for example `image/*`).
     */
    public function get_public_resource( $input_url, array $options = [] ) {
        $maximum_bytes = max(
            1,
            min( 64 * 1024 * 1024, (int) ( $options['maximum_bytes'] ?? 8 * 1024 * 1024 ) )
        );
        $maximum_redirects = max( 0, min( 3, (int) ( $options['maximum_redirects'] ?? 3 ) ) );
        $content_types = [];
        foreach ( (array) ( $options['content_types'] ?? [] ) as $content_type ) {
            $content_type = strtolower( trim( (string) $content_type ) );
            if ( preg_match( '~^[a-z0-9!#$&^_.+-]+/(?:\*|[a-z0-9!#$&^_.+-]+)$~', $content_type ) ) {
                $content_types[] = $content_type;
            }
        }
        $content_types = array_values( array_unique( $content_types ) );
        if ( $content_types === [] ) return $this->error( 'safe_http_content_type_required', 500 );

        $current = $this->validate_url( $input_url );
        if ( is_wp_error( $current ) ) return $current;

        $started = microtime( true );
        $redirects = 0;
        $total_duration = 0;
        while ( true ) {
            $response = call_user_func(
                $this->transport,
                $current['url'],
                $current['addresses'],
                [
                    'connect_timeout_ms' => max( 250, min( 5000, (int) ( $options['connect_timeout_ms'] ?? 2000 ) ) ),
                    'timeout_ms'         => max( 500, min( 30000, (int) ( $options['timeout_ms'] ?? 15000 ) ) ),
                    'redirection'        => 0,
                    'maximum_bytes'      => $maximum_bytes,
                    'maximum_headers'    => 32 * 1024,
                    'content_types'      => $content_types,
                ]
            );
            if ( is_wp_error( $response ) || ! is_array( $response ) ) {
                $this->emit_metric( 'resource_transport_error', $started, 0, $redirects, $total_duration );
                return is_wp_error( $response )
                    ? $response
                    : $this->error( 'safe_http_fetch_failed', 502 );
            }

            $total_duration += max( 0, (int) ( $response['duration_ms'] ?? 0 ) );
            $status = (int) ( $response['status'] ?? 0 );
            $headers = $this->normalize_headers( (array) ( $response['headers'] ?? [] ) );
            if ( in_array( $status, [ 301, 302, 303, 307, 308 ], true ) ) {
                if ( $redirects >= $maximum_redirects || empty( $headers['location'] ) ) {
                    $this->emit_metric( 'resource_redirect_rejected', $started, 0, $redirects, $total_duration );
                    return $this->error( 'safe_http_redirect_rejected', 502 );
                }
                $redirect_url = $this->resolve_redirect( $current['url'], (string) $headers['location'] );
                if ( is_wp_error( $redirect_url ) ) return $redirect_url;
                $current = $this->validate_url( $redirect_url );
                if ( is_wp_error( $current ) ) return $current;
                $redirects++;
                continue;
            }

            if ( $status < 200 || $status >= 300 ) {
                $this->emit_metric( 'resource_bad_status', $started, 0, $redirects, $total_duration );
                return $this->error( 'safe_http_bad_status', 502 );
            }

            $content_type = strtolower( trim( explode(
                ';',
                (string) ( $headers['content-type'] ?? '' ),
                2
            )[0] ) );
            if ( ! $this->content_type_allowed( $content_type, $content_types ) ) {
                $this->emit_metric( 'resource_type_rejected', $started, 0, $redirects, $total_duration );
                return $this->error( 'safe_http_content_type_rejected', 415 );
            }

            $declared_length = (string) ( $headers['content-length'] ?? '' );
            if (
                $declared_length !== ''
                && (
                    ! preg_match( '/^\d+$/', $declared_length )
                    || (int) $declared_length > $maximum_bytes
                )
            ) {
                $this->emit_metric( 'resource_size_rejected', $started, 0, $redirects, $total_duration );
                return $this->error( 'safe_http_response_too_large', 413 );
            }

            $body = (string) ( $response['body'] ?? '' );
            $bytes = strlen( $body );
            if ( $bytes === 0 ) return $this->error( 'safe_http_empty_response', 502 );
            if ( $bytes > $maximum_bytes ) {
                $this->emit_metric( 'resource_size_rejected', $started, $bytes, $redirects, $total_duration );
                return $this->error( 'safe_http_response_too_large', 413 );
            }

            $this->emit_metric( 'resource_ok', $started, $bytes, $redirects, $total_duration );
            return [
                'body'         => $body,
                'bytes'        => $bytes,
                'content_type' => $content_type,
                'url'          => $current['url'],
            ];
        }
    }

    private function validate_url( $url ) {
        $url = trim( (string) $url );
        if (
            $url === ''
            || strlen( $url ) > 2048
            || preg_match( '/[\x00-\x20\x7f\\\\]/', $url )
            || preg_match( '/%(?:00|0a|0d|5c)/i', $url )
        ) {
            return $this->error( 'invalid_url', 400 );
        }

        $parts = parse_url( $url );
        if (
            ! is_array( $parts )
            || empty( $parts['scheme'] )
            || empty( $parts['host'] )
            || isset( $parts['user'] )
            || isset( $parts['pass'] )
            // An encoded dot or slash could hide a path step. In the query string it is ordinary: ?url=https%3A%2F%2F…
            || preg_match( '/%2[ef]/i', $parts['host'] . ( $parts['path'] ?? '' ) )
        ) {
            return $this->error( 'invalid_url', 400 );
        }

        $scheme = strtolower( (string) $parts['scheme'] );
        if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
            return $this->error( 'invalid_url', 400 );
        }

        $host = strtolower( rtrim( (string) $parts['host'], '.' ) );
        if ( function_exists( 'idn_to_ascii' ) && preg_match( '/[^\x20-\x7e]/', $host ) ) {
            $ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
            $host = is_string( $ascii ) ? strtolower( $ascii ) : '';
        }
        if (
            $host === ''
            || $host === 'localhost'
            || str_ends_with( $host, '.localhost' )
            || str_contains( $host, '%' )
            || filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP )
            || preg_match( '/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+)){0,3}$/i', $host )
            || ! preg_match( '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host )
        ) {
            return $this->error( 'unsafe_url', 400 );
        }

        $port = isset( $parts['port'] ) ? (int) $parts['port'] : ( $scheme === 'https' ? 443 : 80 );
        if ( ( $scheme === 'https' && $port !== 443 ) || ( $scheme === 'http' && $port !== 80 ) ) {
            return $this->error( 'unsafe_url', 400 );
        }

        $path = $this->normalize_path( (string) ( $parts['path'] ?? '/' ) );
        if ( is_wp_error( $path ) ) return $path;
        $query = isset( $parts['query'] ) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
        $canonical = $scheme . '://' . $host . $path . $query;

        $addresses = call_user_func( $this->resolver, $host );
        if ( is_wp_error( $addresses ) ) return $addresses;
        $addresses = array_values( array_unique( array_filter( array_map( 'strval', (array) $addresses ) ) ) );
        if ( $addresses === [] ) return $this->error( 'unsafe_url', 400 );
        foreach ( $addresses as $address ) {
            if ( ! $this->is_public_address( $address ) ) {
                return $this->error( 'unsafe_url', 400 );
            }
        }

        return [
            'url'       => $canonical,
            'host'      => $host,
            'port'      => $port,
            'addresses' => $addresses,
        ];
    }

    /**
     * PHP's NO_PRIV/NO_RES flags do not reject every IANA special-purpose
     * range (notably CGNAT, benchmarking, protocol and multicast space).
     */
    private function is_public_address( $address ) {
        $address = (string) $address;
        if (
            filter_var(
                $address,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) === false
        ) return false;

        $blocked = [
            '0.0.0.0/8',
            '10.0.0.0/8',
            '100.64.0.0/10',
            '127.0.0.0/8',
            '169.254.0.0/16',
            '172.16.0.0/12',
            '192.0.0.0/24',
            '192.0.2.0/24',
            '192.31.196.0/24',
            '192.52.193.0/24',
            '192.88.99.0/24',
            '192.168.0.0/16',
            '192.175.48.0/24',
            '198.18.0.0/15',
            '198.51.100.0/24',
            '203.0.113.0/24',
            '224.0.0.0/4',
            '240.0.0.0/4',
            '::/96',
            '::ffff:0:0/96',
            '64:ff9b::/96',
            '64:ff9b:1::/48',
            '100::/64',
            '2001::/23',
            '2001:db8::/32',
            '2002::/16',
            'fc00::/7',
            'fe80::/10',
            'ff00::/8',
        ];
        foreach ( $blocked as $range ) {
            if ( $this->address_in_cidr( $address, $range ) ) return false;
        }
        return true;
    }

    private function address_in_cidr( $address, $range ) {
        [ $network, $bits ] = array_pad( explode( '/', (string) $range, 2 ), 2, '' );
        $packed_address = @inet_pton( (string) $address );
        $packed_network = @inet_pton( $network );
        $bits = (int) $bits;
        if (
            $packed_address === false
            || $packed_network === false
            || strlen( $packed_address ) !== strlen( $packed_network )
            || $bits < 0
            || $bits > strlen( $packed_address ) * 8
        ) return false;

        $whole_bytes = intdiv( $bits, 8 );
        if (
            $whole_bytes > 0
            && substr( $packed_address, 0, $whole_bytes ) !== substr( $packed_network, 0, $whole_bytes )
        ) return false;
        $remaining = $bits % 8;
        if ( $remaining === 0 ) return true;
        $mask = ( 0xff << ( 8 - $remaining ) ) & 0xff;
        return ( ord( $packed_address[ $whole_bytes ] ) & $mask )
            === ( ord( $packed_network[ $whole_bytes ] ) & $mask );
    }

    private function normalize_path( $path ) {
        if ( $path === '' ) return '/';
        if ( ! str_starts_with( $path, '/' ) ) return $this->error( 'invalid_url', 400 );

        $segments = explode( '/', $path );
        $output = [];
        foreach ( $segments as $segment ) {
            if ( $segment === '' || $segment === '.' ) continue;
            if ( $segment === '..' ) {
                array_pop( $output );
                continue;
            }
            $output[] = $segment;
        }
        $normalized = '/' . implode( '/', $output );
        if ( str_ends_with( $path, '/' ) && $normalized !== '/' ) $normalized .= '/';
        return $normalized;
    }

    public function resolve_dns( $host ) {
        if ( ! function_exists( 'dns_get_record' ) ) return [];
        $records = @dns_get_record( (string) $host, DNS_A | DNS_AAAA );
        $addresses = [];
        foreach ( is_array( $records ) ? $records : [] as $record ) {
            $address = (string) ( $record['ip'] ?? $record['ipv6'] ?? '' );
            if ( $address !== '' ) $addresses[] = $address;
        }
        return $addresses;
    }

    /**
     * Deterministic bounded-prefix append used by the cURL write callback.
     *
     * Returns [ 'truncated' => bool ] and appends at most up to $maximum_bytes.
     * Preview-only callers deliberately abort the transfer once the cap is
     * reached; generic resource callers treat truncation as an error.
     */
    public static function append_bounded_prefix( &$body, $chunk, $maximum_bytes ) {
        $body = (string) $body;
        $chunk = (string) $chunk;
        $maximum_bytes = max( 1, (int) $maximum_bytes );
        $remaining = $maximum_bytes - strlen( $body );
        if ( $remaining <= 0 ) {
            return [ 'truncated' => true ];
        }
        if ( strlen( $chunk ) > $remaining ) {
            $body .= substr( $chunk, 0, $remaining );
            return [ 'truncated' => true ];
        }
        $body .= $chunk;
        return [ 'truncated' => false ];
    }

    /**
     * cURL transport pins validated DNS answers and never follows redirects.
     */
    public function curl_transport( $url, array $addresses, array $options ) {
        if ( ! function_exists( 'curl_init' ) ) return $this->error( 'safe_http_transport_unavailable', 503 );
        $parts = parse_url( (string) $url );
        $host = (string) ( $parts['host'] ?? '' );
        $port = (int) ( $parts['port'] ?? ( ( $parts['scheme'] ?? '' ) === 'https' ? 443 : 80 ) );
        if ( $host === '' || $addresses === [] ) return $this->error( 'unsafe_url', 400 );

        $body = '';
        $headers = [];
        $header_bytes = 0;
        $truncated_prefix = false;
        $maximum_bytes = max( 1, (int) ( $options['maximum_bytes'] ?? 262144 ) );
        $maximum_headers = max( 1024, (int) ( $options['maximum_headers'] ?? 32768 ) );
        // Preview-only internal flag set by get_link_preview(). Generic
        // get_public_resource() never sets it and keeps strict rejection.
        $allow_truncated_preview = ! empty( $options['allow_truncated_preview'] );
        $accepted_content_types = array_values( array_filter(
            array_map(
                static fn( $value ) => strtolower( trim( (string) $value ) ),
                (array) ( $options['content_types'] ?? [] )
            ),
            static fn( $value ) => preg_match(
                '~^[a-z0-9!#$&^_.+-]+/(?:\*|[a-z0-9!#$&^_.+-]+)$~',
                $value
            ) === 1
        ) );
        if ( $accepted_content_types === [] ) $accepted_content_types = [ '*/*' ];
        $handle = curl_init( (string) $url );
        // One entry with every checked address: libcurl keeps only the last entry for a host and port.
        $pinned = array_map( static fn( $address ) => str_contains( $address, ':' ) ? '[' . $address . ']' : $address, $addresses );
        $resolve = [ $host . ':' . $port . ':' . implode( ',', $pinned ) ];
        curl_setopt_array( $handle, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT_MS => max( 250, (int) ( $options['connect_timeout_ms'] ?? 2000 ) ),
            CURLOPT_TIMEOUT_MS => max( 500, (int) ( $options['timeout_ms'] ?? 5000 ) ),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => 0,
            CURLOPT_RESOLVE => $resolve,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => iarf_network_http_user_agent(),
            CURLOPT_HTTPHEADER => [ 'Accept: ' . implode( ', ', $accepted_content_types ), 'Connection: close' ],
            CURLOPT_HEADERFUNCTION => static function( $curl, $line ) use ( &$headers, &$header_bytes, $maximum_headers ) {
                $header_bytes += strlen( $line );
                if ( $header_bytes > $maximum_headers ) return 0;
                $trimmed = trim( $line );
                if ( $trimmed === '' || ! str_contains( $trimmed, ':' ) ) return strlen( $line );
                [ $name, $value ] = array_map( 'trim', explode( ':', $trimmed, 2 ) );
                $headers[ strtolower( $name ) ] = $value;
                return strlen( $line );
            },
            CURLOPT_WRITEFUNCTION => static function( $curl, $chunk ) use ( &$body, &$truncated_prefix, $maximum_bytes ) {
                $result = IARF_Safe_HTTP_Client::append_bounded_prefix( $body, $chunk, $maximum_bytes );
                if ( ! empty( $result['truncated'] ) ) {
                    $truncated_prefix = true;
                    // Deliberate abort at the byte cap; cURL reports
                    // CURLE_WRITE_ERROR for this exact case.
                    return 0;
                }
                return strlen( (string) $chunk );
            },
        ] );
        if ( defined( 'IARF_SAFE_HTTP_EGRESS_PROXY' ) && is_string( IARF_SAFE_HTTP_EGRESS_PROXY ) ) {
            curl_setopt( $handle, CURLOPT_PROXY, IARF_SAFE_HTTP_EGRESS_PROXY );
        }

        $started = microtime( true );
        $ok = curl_exec( $handle );
        $status = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
        $duration = (int) round( ( microtime( true ) - $started ) * 1000 );
        $error_number = curl_errno( $handle );

        if ( $truncated_prefix ) {
            if ( ! $allow_truncated_preview ) {
                // Generic downloads keep exact strict behavior: any
                // truncation/oversize is rejected, never silently kept.
                return $this->error( 'link_preview_too_large', 413 );
            }
            // Preview-only: keep the bounded prefix. Suppress only the
            // expected deliberate-cap abort (CURLE_WRITE_ERROR, 23); any
            // other transport error still fails closed.
            $expected_write_error = defined( 'CURLE_WRITE_ERROR' ) ? (int) CURLE_WRITE_ERROR : 23;
            if ( $error_number !== 0 && $error_number !== $expected_write_error ) {
                return $this->error( 'link_preview_fetch_failed', 502 );
            }
            return [
                'status'      => $status,
                'headers'     => $headers,
                'body'        => $body,
                'duration_ms' => $duration,
                'truncated'   => true,
            ];
        }
        if ( $ok === false || $error_number !== 0 ) return $this->error( 'link_preview_fetch_failed', 502 );
        return [
            'status'      => $status,
            'headers'     => $headers,
            'body'        => $body,
            'duration_ms' => $duration,
        ];
    }

    private function resolve_redirect( $base, $location ) {
        $location = trim( (string) $location );
        if ( $location === '' || preg_match( '/[\x00-\x20\x7f\\\\]/', $location ) ) {
            return $this->error( 'invalid_url', 400 );
        }
        if ( preg_match( '#^https?://#i', $location ) ) return $location;

        $base_parts = parse_url( (string) $base );
        if ( ! is_array( $base_parts ) || empty( $base_parts['scheme'] ) || empty( $base_parts['host'] ) ) {
            return $this->error( 'invalid_url', 400 );
        }
        if ( str_starts_with( $location, '//' ) ) return $base_parts['scheme'] . ':' . $location;

        $origin = $base_parts['scheme'] . '://' . $base_parts['host'];
        if ( isset( $base_parts['port'] ) ) $origin .= ':' . (int) $base_parts['port'];
        if ( str_starts_with( $location, '/' ) ) return $origin . $location;
        if ( str_starts_with( $location, '?' ) ) return $origin . ( $base_parts['path'] ?? '/' ) . $location;

        $directory = preg_replace( '#/[^/]*$#', '/', (string) ( $base_parts['path'] ?? '/' ) );
        return $origin . $directory . $location;
    }

    private function extract_metadata( $html, $url ) {
        $meta = static function( $name, $document ) {
            $quoted = preg_quote( (string) $name, '/' );
            foreach ( [
                '/<meta[^>]+(?:property|name)=[\'"]' . $quoted . '[\'"][^>]+content=[\'"]([^"\']*)[\'"][^>]*>/i',
                '/<meta[^>]+content=[\'"]([^"\']*)[\'"][^>]+(?:property|name)=[\'"]' . $quoted . '[\'"][^>]*>/i',
            ] as $pattern ) {
                if ( preg_match( $pattern, (string) $document, $matches ) ) {
                    return html_entity_decode( $matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
                }
            }
            return '';
        };

        $title = $meta( 'og:title', $html );
        if ( $title === '' && preg_match( '/<title[^>]*>(.*?)<\/title>/is', (string) $html, $matches ) ) {
            $title = html_entity_decode( $matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        }
        $description = $meta( 'og:description', $html );
        if ( $description === '' ) $description = $meta( 'description', $html );
        $image = $meta( 'og:image', $html );
        if ( $image !== '' ) {
            $resolved_image = $this->resolve_redirect( $url, $image );
            $normalized_image = is_wp_error( $resolved_image ) ? $resolved_image : $this->normalize( $resolved_image );
            $image = is_wp_error( $normalized_image ) ? '' : $normalized_image;
        }

        return [
            'title'       => sanitize_text_field( $title ),
            'description' => sanitize_textarea_field( $description ),
            'image'       => $image,
            'url'         => $url,
            'domain'      => strtolower( (string) parse_url( $url, PHP_URL_HOST ) ),
        ];
    }

    private function normalize_headers( array $headers ) {
        $normalized = [];
        foreach ( $headers as $name => $value ) {
            $normalized[ strtolower( trim( (string) $name ) ) ] = is_array( $value ) ? end( $value ) : trim( (string) $value );
        }
        return $normalized;
    }

    private function content_type_allowed( $content_type, array $allowed ) {
        if ( ! is_string( $content_type ) || $content_type === '' ) return false;
        foreach ( $allowed as $candidate ) {
            if ( hash_equals( $candidate, $content_type ) ) return true;
            if (
                str_ends_with( $candidate, '/*' )
                && str_starts_with( $content_type, substr( $candidate, 0, -1 ) )
                && ! str_contains( substr( $content_type, strlen( $candidate ) - 1 ), '/' )
            ) {
                return true;
            }
        }
        return false;
    }

    private function emit_metric( $result, $started, $bytes, $redirects, $transport_duration ) {
        $result = strtolower( preg_replace( '/[^a-z0-9_-]+/i', '_', (string) $result ) );
        call_user_func( $this->metric, [
            'host_class'  => 'public_dns',
            'result'      => trim( $result, '_' ),
            'duration_ms' => max( (int) round( ( microtime( true ) - $started ) * 1000 ), (int) $transport_duration ),
            'bytes'       => max( 0, (int) $bytes ),
            'redirects'   => max( 0, (int) $redirects ),
        ] );
    }

    private function error( $code, $status ) {
        $messages = [
            'invalid_url'                       => 'A valid public URL is required.',
            'unsafe_url'                        => 'The requested URL is not publicly reachable.',
            'safe_http_transport_unavailable'   => 'Safe outbound HTTP is unavailable.',
            'link_preview_fetch_failed'         => 'The URL could not be fetched safely.',
            'link_preview_redirect_rejected'    => 'The URL redirected too many times.',
            'link_preview_bad_status'            => 'The URL did not return a usable page.',
            'link_preview_not_html'              => 'Only HTML pages can be previewed.',
            'link_preview_too_large'             => 'The URL returned too much data.',
            'link_preview_empty'                 => 'The URL returned an empty page.',
        ];
        return new WP_Error( $code, $messages[ $code ] ?? 'The URL could not be fetched safely.', [ 'status' => (int) $status ] );
    }
}
