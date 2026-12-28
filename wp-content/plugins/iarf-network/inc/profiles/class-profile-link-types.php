<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the portable link-type catalogue and lets one filter extend it.
 */
final class IARF_Profile_Link_Types {
	public const FILTER = 'profile_link_types';
	private const DATA_FILE = __DIR__ . '/data/link-types.json';

	/** @var array<string,array<string,mixed>>|null */
	private static ?array $base = null;

	/**
	 * Return every known link type keyed by its key.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all(): array {
		$types = self::base();
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( self::FILTER, $types );
			if ( is_array( $filtered ) ) {
				$normalized = self::normalize_types( $filtered );
				if ( null !== $normalized ) {
					$types = $normalized;
				}
			}
		}
		return $types;
	}

	/** @return array<string,mixed>|null */
	public static function get( string $key ): ?array {
		$types = self::all();
		return $types[ $key ] ?? null;
	}

	public static function role_for( string $key ): ?string {
		$type = self::get( $key );
		return is_array( $type ) && is_string( $type['role'] ?? null ) ? $type['role'] : null;
	}

	/** Return the type key that owns a known link role. */
	public static function key_for_role( string $role ): ?string {
		foreach ( self::all() as $key => $type ) {
			if ( $role === ( $type['role'] ?? null ) ) {
				return $key;
			}
		}
		return null;
	}

	/** @return array<string,array<string,mixed>> */
	private static function base(): array {
		if ( null !== self::$base ) {
			return self::$base;
		}
		$json = is_readable( self::DATA_FILE ) ? file_get_contents( self::DATA_FILE ) : false;
		if ( ! is_string( $json ) ) {
			throw new RuntimeException( 'Profile link types are unavailable.' );
		}
		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) || 1 !== ( $decoded['schema_version'] ?? null ) || ! is_array( $decoded['types'] ?? null ) ) {
			throw new RuntimeException( 'Profile link types are invalid.' );
		}
		$normalized = self::normalize_types( $decoded['types'] );
		if ( null === $normalized || [] === $normalized ) {
			throw new RuntimeException( 'Profile link types are invalid.' );
		}
		self::$base = $normalized;
		return self::$base;
	}

	/**
	 * @param array<mixed> $types
	 * @return array<string,array<string,mixed>>|null
	 */
	private static function normalize_types( array $types ): ?array {
		$output = [];
		$roles = [];
		foreach ( $types as $key => $type ) {
			if ( ! is_string( $key ) || '' === $key || ! is_array( $type ) ) {
				return null;
			}
			$name = $type['name'] ?? null;
			$role = $type['role'] ?? null;
			$hosts = $type['hosts'] ?? null;
			$bare = $type['bare'] ?? null;
			$bare_requires_dot = $type['bare_requires_dot'] ?? false;
			$example = $type['example'] ?? null;
			$canonical_host = $type['canonical_host'] ?? null;
			$paths = $type['paths'] ?? [];
			$keep_query = $type['keep_query'] ?? [];
			if ( ( $type['key'] ?? null ) !== $key
				|| ! is_string( $name ) || '' === $name
				|| ! is_string( $role ) || ! str_starts_with( $role, 'link.' ) || isset( $roles[ $role ] )
				|| ! is_array( $hosts ) || ! array_is_list( $hosts )
				|| ( null !== $bare && ! is_string( $bare ) )
				|| ! is_bool( $bare_requires_dot )
				|| ! is_string( $example ) || '' === $example
				|| ( null !== $canonical_host && ! is_string( $canonical_host ) )
				|| ! is_array( $paths ) || ! array_is_list( $paths )
				|| ! is_array( $keep_query ) || ( [] !== $keep_query && array_is_list( $keep_query ) )
			) {
				return null;
			}
			foreach ( $hosts as $host ) {
				if ( ! is_string( $host ) || '' === $host ) {
					return null;
				}
			}
			foreach ( $paths as $path ) {
				if ( ! self::valid_path_template( $path ) ) {
					return null;
				}
			}
			$normalized_keep_query = [];
			foreach ( $keep_query as $query_path => $parameters ) {
				if ( ! is_string( $query_path ) || ! self::valid_keep_query_path( $query_path )
					|| ! is_array( $parameters ) || ( [] !== $parameters && array_is_list( $parameters ) )
				) {
					return null;
				}
				$normalized_parameters = [];
				foreach ( $parameters as $parameter => $rule ) {
					if ( ! is_string( $parameter ) || 1 !== preg_match( '/\A[A-Za-z0-9_.-]{1,64}\z/D', $parameter )
						|| ! is_string( $rule ) || ! in_array( $rule, [ 'digits', 'text' ], true )
					) {
						return null;
					}
					$normalized_parameters[ $parameter ] = $rule;
				}
				$normalized_keep_query[ $query_path ] = $normalized_parameters;
			}
			$roles[ $role ] = true;
			$output[ $key ] = [
				'key'            => $key,
				'name'           => $name,
				'role'           => $role,
				'hosts'          => $hosts,
				'bare'           => $bare,
				'bare_requires_dot' => $bare_requires_dot,
				'canonical_host' => '' === $canonical_host ? null : $canonical_host,
				'paths'          => $paths,
				'keep_query'     => $normalized_keep_query,
				'example'        => $example,
			];
		}
		return $output;
	}

	private static function valid_path_template( mixed $path ): bool {
		return is_string( $path )
			&& '' !== $path
			&& str_starts_with( $path, '/' )
			&& strlen( $path ) <= 200
			&& 1 === preg_match( '/\A\/[^\s?#]*\z/u', $path )
			&& ! str_contains( $path, '**' );
	}

	private static function valid_keep_query_path( mixed $path ): bool {
		return is_string( $path )
			&& '' !== $path
			&& str_starts_with( $path, '/' )
			&& strlen( $path ) <= 200
			&& 1 === preg_match( '/\A\/[^\s?#*]*\z/u', $path );
	}
}
