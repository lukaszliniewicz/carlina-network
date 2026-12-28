<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves request-local registered choice lists and the shared country and language lists.
 */
final class IARF_Profile_Choice_Sources {
	private array $registered;
	private static ?array $country_values = null;
	private static ?array $language_values = null;

	public function __construct( array $registered = [] ) {
		$this->registered = $registered;
	}

	/** @return array<int,string> */
	public static function countries(): array {
		if ( null !== self::$country_values ) {
			return self::$country_values;
		}

		$path = __DIR__ . '/../data/countries.json';
		$raw = file_get_contents( $path );
		$values = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $values ) || ! array_is_list( $values ) || 194 !== count( $values ) ) {
			throw new RuntimeException( 'The shared country catalogue is unavailable.' );
		}
		if ( ! self::valid_values( $values, 194 ) || 194 !== count( array_unique( $values, SORT_STRING ) ) ) {
			throw new RuntimeException( 'The shared country catalogue is invalid.' );
		}

		self::$country_values = $values;
		return self::$country_values;
	}

	/** @return array<int,string> */
	public static function languages(): array {
		if ( null !== self::$language_values ) {
			return self::$language_values;
		}

		$path = __DIR__ . '/../data/languages.json';
		$raw = file_get_contents( $path );
		$entries = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $entries ) || ! array_is_list( $entries ) || [] === $entries ) {
			throw new RuntimeException( 'The shared language catalogue is unavailable.' );
		}
		$values = [];
		$names = [];
		$codes = [];
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! self::exact_keys( $entry, [ 'code', 'name' ] ) || ! is_string( $entry['code'] ) || 1 !== preg_match( '/\A[a-z]{2,3}\z/D', $entry['code'] ) || ! is_string( $entry['name'] ) || isset( $names[ "\0" . $entry['name'] ] ) || isset( $codes[ "\0" . $entry['code'] ] ) ) {
				throw new RuntimeException( 'The shared language catalogue is invalid.' );
			}
			$values[] = $entry['name'];
			$names[ "\0" . $entry['name'] ] = true;
			$codes[ "\0" . $entry['code'] ] = true;
		}
		$sorted = $values;
		sort( $sorted, SORT_STRING );
		if ( ! self::valid_values( $values, 1 ) || count( array_unique( $values, SORT_STRING ) ) !== count( $values ) || $sorted !== $values ) {
			throw new RuntimeException( 'The shared language catalogue is invalid.' );
		}

		self::$language_values = $values;
		return self::$language_values;
	}

	/** @return array<string,array<int,string>> */
	public static function defaults(): array {
		$countries = self::countries();
		$languages = self::languages();
		return [
			'core.countries' => $countries,
			'iarf.countries' => $countries,
			'core.languages' => $languages,
		];
	}

	/** @return array<int,array{value:string,label:string}>|WP_Error */
	public function resolve( string $key ): array|WP_Error {
		if ( ! self::valid_key( $key ) ) {
			return new WP_Error( 'profile_choice_source_invalid', 'The choice source is invalid.', [ 'status' => 400 ] );
		}

		$defaults = self::defaults();
		if ( array_key_exists( $key, $defaults ) ) {
			$values = $defaults[ $key ];
		} elseif ( array_key_exists( $key, $this->registered ) ) {
			$values = $this->registered[ $key ];
		} else {
			return new WP_Error( 'profile_choice_source_unavailable', 'The choice source is unavailable.', [ 'status' => 400 ] );
		}

		if ( ! is_array( $values ) || ! array_is_list( $values ) || ! self::valid_values( $values, 1 ) ) {
			return new WP_Error( 'profile_choice_source_invalid', 'The choice source is invalid.', [ 'status' => 400 ] );
		}
		if ( count( array_unique( $values, SORT_STRING ) ) !== count( $values ) ) {
			return new WP_Error( 'profile_choice_source_invalid', 'The choice source is invalid.', [ 'status' => 400 ] );
		}

		return array_map(
			static fn( string $value ): array => [ 'value' => $value, 'label' => $value ],
			$values
		);
	}

	private static function exact_keys( array $value, array $expected ): bool {
		$actual = array_keys( $value );
		sort( $actual, SORT_STRING );
		sort( $expected, SORT_STRING );
		return $actual === $expected;
	}

	private static function valid_key( string $key ): bool {
		return 1 === preg_match( '/\A[a-z][a-z0-9_.-]{0,63}\z/D', $key );
	}

	private static function valid_values( array $values, int $minimum_count ): bool {
		if ( ! array_is_list( $values ) || count( $values ) < $minimum_count || count( $values ) > 1000 ) {
			return false;
		}
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) || '' === $value || 1 !== preg_match( '//u', $value ) || str_contains( $value, "\0" ) ) {
				return false;
			}
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : preg_match_all( '/./us', $value, $matches );
			if ( false === $length || $length > 200 ) {
				return false;
			}
		}
		return true;
	}
}
