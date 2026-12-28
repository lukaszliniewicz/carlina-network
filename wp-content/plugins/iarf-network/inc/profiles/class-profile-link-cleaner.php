<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-profile-link-types.php';

/**
 * Turns a typed address or name into one canonical HTTPS address.
 *
 * This class performs no WordPress, database or network access. Refusals carry
 * only a stable code; callers word the message for their screen.
 */
final class IARF_Profile_Link_Cleaner {
	public const ERROR_UNKNOWN_TYPE        = 'profile_link_unknown_type';
	public const ERROR_INVALID_INPUT       = 'profile_link_invalid_input';
	public const ERROR_EMPTY               = 'profile_link_empty';
	public const ERROR_TOO_LONG            = 'profile_link_too_long';
	public const ERROR_INVALID_CHARACTERS  = 'profile_link_invalid_characters';
	public const ERROR_CONTAINS_SPACES     = 'profile_link_contains_spaces';
	public const ERROR_SCHEME_NOT_ALLOWED  = 'profile_link_scheme_not_allowed';
	public const ERROR_CREDENTIALS         = 'profile_link_credentials';
	public const ERROR_MISSING_HOST        = 'profile_link_missing_host';
	public const ERROR_INVALID_HOST        = 'profile_link_invalid_host';
	public const ERROR_IDN_UNAVAILABLE     = 'profile_link_idn_unavailable';
	public const ERROR_IP_ADDRESS          = 'profile_link_ip_address';
	public const ERROR_LOCAL_HOST          = 'profile_link_local_host';
	public const ERROR_WRONG_HOST          = 'profile_link_wrong_host';
	public const ERROR_INVALID_PORT        = 'profile_link_invalid_port';
	public const ERROR_MISSING_IDENTIFIER  = 'profile_link_missing_identifier';
	public const ERROR_INVALID_IDENTIFIER  = 'profile_link_invalid_identifier';
	public const ERROR_INVALID_PATH        = 'profile_link_invalid_path';
	public const ERROR_FULL_ADDRESS_REQUIRED = 'profile_link_full_address_required';
	public const ERROR_INVALID_CHECKSUM    = 'profile_link_invalid_checksum';

	private const MAX_CHARACTERS = 2000;
	private const PATH_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&\'()*+,;=:@/';
	private const QUERY_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$\'()*+,;=:@/?';
	/** Click identifiers and campaign tags: no site uses them to choose a page. */
	private const TRACKING_PARAMETERS = [
		'fbclid', 'gclid', 'dclid', 'gbraid', 'wbraid', 'msclkid', 'twclid', 'ttclid', 'yclid', 'rb_clickid',
		'mc_cid', 'mc_eid', 'mkt_tok', '_ga', '_gl', 's_cid', 'wickedid', 'vero_id', 'oly_anon_id', 'oly_enc_id',
		'_hsenc', '_hsmi', 'hsctatracking',
	];
	/** Trackers that some sites also use to choose a page: dropped only on the sites listed here. */
	private const HOST_TRACKING_PARAMETERS = [
		'youtube.com'    => [ 'feature', 'si' ],
		'youtu.be'       => [ 'si' ],
		'spotify.com'    => [ 'si' ],
		'instagram.com'  => [ 'igsh', 'igshid' ],
		'instagr.am'     => [ 'igsh', 'igshid' ],
		'x.com'          => [ 'ref_src', 'ref_url' ],
		'twitter.com'    => [ 'ref_src', 'ref_url' ],
		'aliexpress.com' => [ 'spm' ],
	];
	private const LOCAL_SUFFIXES = [
		'localhost', 'local', 'localdomain', 'internal', 'lan', 'home', 'home.arpa',
		'corp', 'intranet', 'private',
	];

	/** @var array<string,array<string,mixed>> */
	private array $types;

	/** @param array<string,array<string,mixed>>|null $types */
	public function __construct( ?array $types = null ) {
		$this->types = $types ?? IARF_Profile_Link_Types::all();
	}

	/**
	 * @return array{ok:true,value:string}|array{ok:false,code:string}
	 */
	public function clean( string $type, mixed $input ): array {
		if ( ! isset( $this->types[ $type ] ) ) {
			return $this->failure( self::ERROR_UNKNOWN_TYPE );
		}
		$spec = $this->types[ $type ];
		if ( ! is_string( $input ) ) {
			return $this->failure( self::ERROR_INVALID_INPUT );
		}
		if ( strlen( $input ) > self::MAX_CHARACTERS * 4 ) {
			return $this->failure( self::ERROR_TOO_LONG );
		}
		if ( 1 !== preg_match( '//u', $input ) || preg_match( '/\p{Cc}/u', $input ) ) {
			return $this->failure( self::ERROR_INVALID_CHARACTERS );
		}
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $input, 'UTF-8' ) : preg_match_all( '/./us', $input, $matches );
		if ( false === $length || $length > self::MAX_CHARACTERS ) {
			return $this->failure( self::ERROR_TOO_LONG );
		}
		$value = trim( $input, ' ' );
		if ( '' === $value ) {
			return $this->failure( self::ERROR_EMPTY );
		}
		if ( preg_match( '/[\s\p{Z}]/u', $value ) ) {
			return $this->failure( self::ERROR_CONTAINS_SPACES );
		}
		if ( $this->needs_full_address( $type, $spec, $value ) ) {
			return $this->failure( self::ERROR_FULL_ADDRESS_REQUIRED );
		}

		$expanded = $this->expand_bare( $type, $spec, $value );
		if ( false === $expanded ) {
			return $this->failure( self::ERROR_INVALID_IDENTIFIER );
		}
		if ( is_string( $expanded ) ) {
			$value = $expanded;
		}
		return $this->clean_address( $type, $spec, $value );
	}

	/**
	 * Report whether a stored value is already canonical for this type.
	 *
	 * Empty stored values are valid because a link field may be cleared.
	 */
	public function stored_value_is_valid( string $type, mixed $stored ): bool {
		if ( ! isset( $this->types[ $type ] ) || ! is_string( $stored ) ) {
			return false;
		}
		if ( '' === $stored ) {
			return true;
		}
		$result = $this->clean( $type, $stored );
		return true === $result['ok'] && $result['value'] === $stored;
	}

	/**
	 * @param array<string,mixed> $spec
	 */
	private function needs_full_address( string $type, array $spec, string $value ): bool {
		if ( in_array( $type, [ 'website', 'mastodon', 'orcid' ], true )
			|| is_string( $spec['bare'] ?? null )
			|| [] === $spec['hosts']
			|| $this->looks_like_ip( $value )
		) {
			return false;
		}
		foreach ( [ '/', ':', '?', '#', '@' ] as $delimiter ) {
			if ( str_contains( $value, $delimiter ) ) {
				return false;
			}
		}
		return ! $this->host_is_allowed( strtolower( rtrim( $value, '.' ) ), $spec['hosts'] );
	}

	/**
	 * @param array<string,mixed> $spec
	 * @return string|false|null A full address, false for a malformed bare form, null when not bare.
	 */
	private function expand_bare( string $type, array $spec, string $value ): string|false|null {
		if ( 'website' === $type ) {
			return null;
		}
		if ( 'mastodon' === $type ) {
			if ( ! str_starts_with( $value, '@' ) ) {
				return null;
			}
			if ( 1 !== preg_match( '/\A@([^@\s\/?#:]+)@([^@\s\/?#]+)\z/u', $value, $matches ) ) {
				return false;
			}
			return 'https://' . $matches[2] . '/@' . $matches[1];
		}
		if ( 'orcid' === $type ) {
			if ( preg_match( '/\A[A-Za-z][A-Za-z0-9+.-]*:/', $value ) || str_contains( $value, '/' ) || str_contains( $value, '?' ) || str_contains( $value, '#' ) ) {
				return null;
			}
			return 1 === preg_match( '/\A[0-9Xx-]+\z/', $value ) ? 'https://orcid.org/' . $value : null;
		}
		if ( ! is_string( $spec['bare'] ?? null ) ) {
			return null;
		}
		if ( str_starts_with( $value, '@' ) ) {
			$candidate = substr( $value, 1 );
			if ( str_contains( $candidate, '/' ) || str_contains( $candidate, '?' ) || str_contains( $candidate, '#' ) || str_contains( $candidate, ':' ) || str_contains( $candidate, '@' ) ) {
				return false;
			}
			$name = $candidate;
		} else {
			if ( $this->looks_like_ip( $value ) ) {
				return null;
			}
			foreach ( [ '/', ':', '?', '#', '@' ] as $delimiter ) {
				if ( str_contains( $value, $delimiter ) ) {
					return null;
				}
			}
			if ( [] !== $spec['hosts'] && $this->host_is_allowed( strtolower( rtrim( $value, '.' ) ), $spec['hosts'] ) ) {
				return null;
			}
			$name = $value;
		}
		if ( 1 !== preg_match( '/\A[^\/?#@:\s]+\z/u', $name ) ) {
			return false;
		}
		if ( true === ( $spec['bare_requires_dot'] ?? false ) && ! str_contains( $name, '.' ) ) {
			return false;
		}
		return str_replace( '{name}', $name, $spec['bare'] );
	}

	/**
	 * @param array<string,mixed> $spec
	 * @return array{ok:true,value:string}|array{ok:false,code:string}
	 */
	private function clean_address( string $type, array $spec, string $value ): array {
		$scheme = null;
		$rest = $value;
		if ( 1 === preg_match( '/\A([A-Za-z][A-Za-z0-9+.-]*):\/\//', $value, $matches ) ) {
			$scheme = strtolower( $matches[1] );
			$rest = substr( $value, strlen( $matches[0] ) );
		} elseif ( 1 === preg_match( '/\A([A-Za-z][A-Za-z0-9+.-]*):/', $value, $matches )
			&& 1 !== preg_match( '/\A[A-Za-z][A-Za-z0-9.-]*:[0-9]+(?:[\/?#]|\z)/', $value )
		) {
			$scheme = strtolower( $matches[1] );
			$rest = substr( $value, strlen( $matches[1] ) + 1 );
		}
		if ( null !== $scheme && ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return $this->failure( self::ERROR_SCHEME_NOT_ALLOWED );
		}
		if ( null === $scheme && str_starts_with( $rest, '//' ) ) {
			$rest = substr( $rest, 2 );
		}

		$hash = strpos( $rest, '#' );
		if ( false !== $hash ) {
			$rest = substr( $rest, 0, $hash );
		}
		$query = '';
		$query_pos = strpos( $rest, '?' );
		if ( false !== $query_pos ) {
			$query = substr( $rest, $query_pos + 1 );
			$rest = substr( $rest, 0, $query_pos );
		}
		$path = '';
		$slash = strpos( $rest, '/' );
		if ( false !== $slash ) {
			$authority = substr( $rest, 0, $slash );
			$path = substr( $rest, $slash );
		} else {
			$authority = $rest;
		}
		if ( '' === $authority ) {
			return $this->failure( self::ERROR_MISSING_HOST );
		}
		if ( str_contains( $authority, '@' ) ) {
			return $this->failure( self::ERROR_CREDENTIALS );
		}
		if ( str_starts_with( $authority, '[' ) || false !== filter_var( $authority, FILTER_VALIDATE_IP ) ) {
			return $this->failure( self::ERROR_IP_ADDRESS );
		}

		$port = null;
		if ( str_contains( $authority, ':' ) ) {
			if ( 1 !== substr_count( $authority, ':' ) ) {
				return $this->failure( self::ERROR_IP_ADDRESS );
			}
			[ $host, $raw_port ] = explode( ':', $authority, 2 );
			if ( 1 !== preg_match( '/\A[0-9]{1,5}\z/', $raw_port ) || (int) $raw_port < 1 || (int) $raw_port > 65535 ) {
				return $this->failure( self::ERROR_INVALID_PORT );
			}
			$port = (string) (int) $raw_port;
		} else {
			$host = $authority;
		}
		if ( null !== $port && ! in_array( $type, [ 'website', 'mastodon' ], true ) ) {
			return $this->failure( self::ERROR_INVALID_PORT );
		}
		if ( '' === $host ) {
			return $this->failure( self::ERROR_MISSING_HOST );
		}
		$error = null;
		$host = $this->normalize_host( $host, $error );
		if ( null === $host ) {
			return $this->failure( $error ?? self::ERROR_INVALID_HOST );
		}
		if ( [] !== $spec['hosts'] && ! $this->host_is_allowed( $host, $spec['hosts'] ) ) {
			return $this->failure( self::ERROR_WRONG_HOST );
		}
		$canonical_host = is_string( $spec['canonical_host'] ?? null ) && '' !== $spec['canonical_host']
			? $spec['canonical_host']
			: $host;
		$encoded_path = '' === $path ? '' : $this->encode_component( $path, self::PATH_CHARS );
		$path_result = $this->validate_path( $type, $spec, $encoded_path );
		if ( null !== $path_result['code'] ) {
			return $this->failure( $path_result['code'] );
		}
		$output_path = $path_result['path'];
		if ( 'website' === $type ) {
			$output_query = $this->clean_website_query( $query, $host );
		} else {
			$query_result = $this->kept_query( $spec, $encoded_path, $query );
			if ( null !== $query_result['code'] ) {
				return $this->failure( $query_result['code'] );
			}
			$output_query = $query_result['query'];
		}
		$output_scheme = 'website' === $type && 'http' === $scheme ? 'http' : 'https';
		$url = $output_scheme . '://' . $canonical_host . ( null !== $port ? ':' . $port : '' ) . $output_path;
		if ( '' !== $output_query ) {
			$url .= '?' . $output_query;
		}
		// Written out for a browser, one letter can take up to twelve characters.
		if ( strlen( $url ) > self::MAX_CHARACTERS ) {
			return $this->failure( self::ERROR_TOO_LONG );
		}
		return [ 'ok' => true, 'value' => $url ];
	}

	private function looks_like_ip( string $value ): bool {
		return 1 === preg_match( '/\A[0-9.]+\z/', $value ) || 1 === preg_match( '/\A0x[0-9a-f.]+\z/i', $value );
	}

	/**
	 * @param string[] $hosts
	 */
	private function host_is_allowed( string $host, array $hosts ): bool {
		foreach ( $hosts as $allowed ) {
			$allowed = strtolower( (string) $allowed );
			if ( '' !== $allowed && ( $host === $allowed || str_ends_with( $host, '.' . $allowed ) ) ) {
				return true;
			}
		}
		return false;
	}

	private function normalize_host( string $host, ?string &$error ): ?string {
		$host = rtrim( $host, '.' );
		if ( '' === $host ) {
			$error = self::ERROR_INVALID_HOST;
			return null;
		}
		if ( 1 === preg_match( '/[^\x00-\x7F]/', $host ) ) {
			if ( ! function_exists( 'idn_to_ascii' ) ) {
				$error = self::ERROR_IDN_UNAVAILABLE;
				return null;
			}
			$flags = defined( 'IDNA_NONTRANSITIONAL_TO_ASCII' ) ? IDNA_NONTRANSITIONAL_TO_ASCII : 0;
			$variant = defined( 'INTL_IDNA_VARIANT_UTS46' ) ? INTL_IDNA_VARIANT_UTS46 : 0;
			$info = [];
			$ascii = idn_to_ascii( $host, $flags, $variant, $info );
			if ( ! is_string( $ascii ) || '' === $ascii || ( is_array( $info ) && 0 !== (int) ( $info['errors'] ?? 0 ) ) ) {
				$error = self::ERROR_INVALID_HOST;
				return null;
			}
			$host = $ascii;
		}
		$host = strtolower( $host );
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP )
			|| 1 === preg_match( '/\A[0-9.]+\z/', $host )
			|| 1 === preg_match( '/\A0x[0-9a-f.]+\z/i', $host )
			|| ( str_contains( $host, ':' ) && 1 === preg_match( '/\A[0-9a-f:.]+\z/i', $host ) )
		) {
			$error = self::ERROR_IP_ADDRESS;
			return null;
		}
		foreach ( self::LOCAL_SUFFIXES as $suffix ) {
			if ( $host === $suffix || str_ends_with( $host, '.' . $suffix ) ) {
				$error = self::ERROR_LOCAL_HOST;
				return null;
			}
		}
		if ( ! str_contains( $host, '.' ) ) {
			$error = self::ERROR_LOCAL_HOST;
			return null;
		}
		if ( strlen( $host ) > 253 ) {
			$error = self::ERROR_INVALID_HOST;
			return null;
		}
		$labels = explode( '.', $host );
		foreach ( $labels as $label ) {
			if ( 1 !== preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $label ) ) {
				$error = self::ERROR_INVALID_HOST;
				return null;
			}
		}
		if ( ctype_digit( (string) end( $labels ) ) ) {
			$error = self::ERROR_INVALID_HOST;
			return null;
		}
		return $host;
	}

	/**
	 * @param array<string,mixed> $spec
	 * @return array{path:string,code:?string}
	 */
	private function validate_path( string $type, array $spec, string $path ): array {
		if ( 'website' === $type ) {
			return [ 'path' => $path, 'code' => null ];
		}
		if ( 'orcid' === $type ) {
			if ( '' === $path || '/' === $path ) {
				return [ 'path' => '', 'code' => self::ERROR_MISSING_IDENTIFIER ];
			}
			$identifier = trim( $path, '/' );
			if ( str_contains( $identifier, '/' ) ) {
				return [ 'path' => '', 'code' => self::ERROR_INVALID_PATH ];
			}
			$normalized = $this->normalize_orcid( $identifier );
			return null === $normalized
				? [ 'path' => '', 'code' => $this->orcid_error( $identifier ) ]
				: [ 'path' => '/' . $normalized, 'code' => null ];
		}
		$templates = is_array( $spec['paths'] ?? null ) ? $spec['paths'] : [];
		if ( [] === $templates ) {
			return [ 'path' => $path, 'code' => null ];
		}
		if ( '' === $path || '/' === $path ) {
			return [ 'path' => '', 'code' => self::ERROR_MISSING_IDENTIFIER ];
		}
		foreach ( $templates as $template ) {
			if ( is_string( $template ) && $this->matches_path_template( $path, $template ) ) {
				return [ 'path' => $path, 'code' => null ];
			}
		}
		return [ 'path' => '', 'code' => self::ERROR_INVALID_PATH ];
	}

	private function matches_path_template( string $path, string $template ): bool {
		$candidate = strlen( $path ) > 1 && str_ends_with( $path, '/' ) ? substr( $path, 0, -1 ) : $path;
		$parts = array_map( static fn( string $part ): string => preg_quote( $part, '~' ), explode( '*', $template ) );
		return 1 === preg_match( '~\A' . implode( '[^/]+', $parts ) . '\z~D', $candidate );
	}

	/**
	 * @param array<string,mixed> $spec
	 * @return array{query:string,code:?string}
	 */
	private function kept_query( array $spec, string $path, string $query ): array {
		$rules = $spec['keep_query'] ?? [];
		$lookup = strlen( $path ) > 1 && str_ends_with( $path, '/' ) ? substr( $path, 0, -1 ) : $path;
		if ( ! is_array( $rules ) || ! isset( $rules[ $lookup ] ) || ! is_array( $rules[ $lookup ] ) ) {
			return [ 'query' => '', 'code' => null ];
		}
		$pairs = [];
		if ( '' !== $query ) {
			foreach ( explode( '&', $query ) as $pair ) {
				if ( '' === $pair ) {
					continue;
				}
				$parts = explode( '=', $pair, 2 );
				$name = rawurldecode( $parts[0] );
				if ( ! array_key_exists( $name, $pairs ) ) {
					$raw = $parts[1] ?? '';
					$pairs[ $name ] = [ 'raw' => $raw, 'decoded' => rawurldecode( $raw ) ];
				}
			}
		}
		$kept = [];
		foreach ( $rules[ $lookup ] as $name => $rule ) {
			if ( ! isset( $pairs[ $name ] ) || '' === $pairs[ $name ]['decoded'] ) {
				return [ 'query' => '', 'code' => self::ERROR_MISSING_IDENTIFIER ];
			}
			$decoded = $pairs[ $name ]['decoded'];
			if ( 'digits' === $rule ) {
				if ( ! ctype_digit( $decoded ) ) {
					return [ 'query' => '', 'code' => self::ERROR_INVALID_IDENTIFIER ];
				}
				$kept[] = $name . '=' . $decoded;
				continue;
			}
			$kept[] = $name . '=' . $this->encode_component( $pairs[ $name ]['raw'], self::QUERY_CHARS );
		}
		return [ 'query' => implode( '&', $kept ), 'code' => null ];
	}

	private function normalize_orcid( string $identifier ): ?string {
		$plain = str_replace( '-', '', $identifier );
		if ( 1 !== preg_match( '/\A[0-9]{15}[0-9Xx]\z/', $plain ) ) {
			return null;
		}
		$plain = strtoupper( $plain );
		$total = 0;
		for ( $index = 0; $index < 15; ++$index ) {
			$total = ( ( $total + (int) $plain[ $index ] ) * 2 ) % 11;
		}
		$check = ( 12 - $total ) % 11;
		$expected = 10 === $check ? 'X' : (string) $check;
		if ( $plain[15] !== $expected ) {
			return null;
		}
		return substr( $plain, 0, 4 ) . '-' . substr( $plain, 4, 4 ) . '-' . substr( $plain, 8, 4 ) . '-' . substr( $plain, 12, 4 );
	}

	private function orcid_error( string $identifier ): string {
		$plain = str_replace( '-', '', $identifier );
		return 1 === preg_match( '/\A[0-9]{15}[0-9Xx]\z/', $plain ) ? self::ERROR_INVALID_CHECKSUM : self::ERROR_INVALID_IDENTIFIER;
	}

	private function clean_website_query( string $query, string $host ): string {
		if ( '' === $query ) {
			return '';
		}
		$site_parameters = $this->host_tracking_parameters( $host );
		$kept = [];
		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$name = explode( '=', $pair, 2 )[0];
			$decoded = strtolower( rawurldecode( $name ) );
			if ( str_starts_with( $decoded, 'utm_' )
				|| in_array( $decoded, self::TRACKING_PARAMETERS, true )
				|| in_array( $decoded, $site_parameters, true )
			) {
				continue;
			}
			$kept[] = $this->encode_component( $pair, self::QUERY_CHARS );
		}
		return implode( '&', $kept );
	}

	/** @return list<string> */
	private function host_tracking_parameters( string $host ): array {
		$names = [];
		foreach ( self::HOST_TRACKING_PARAMETERS as $site => $parameters ) {
			if ( $this->host_is_allowed( $host, [ $site ] ) ) {
				$names = array_merge( $names, $parameters );
			}
		}
		return $names;
	}

	private function encode_component( string $value, string $allowed ): string {
		$output = '';
		$length = strlen( $value );
		for ( $index = 0; $index < $length; ++$index ) {
			$character = $value[ $index ];
			if ( '%' === $character && $index + 2 < $length && ctype_xdigit( substr( $value, $index + 1, 2 ) ) ) {
				$output .= '%' . substr( $value, $index + 1, 2 );
				$index += 2;
				continue;
			}
			$ordinal = ord( $character );
			if ( $ordinal < 128 && str_contains( $allowed, $character ) ) {
				$output .= $character;
				continue;
			}
			$output .= sprintf( '%%%02X', $ordinal );
		}
		return $output;
	}

	/** @return array{ok:false,code:string} */
	private function failure( string $code ): array {
		return [ 'ok' => false, 'code' => $code ];
	}
}
