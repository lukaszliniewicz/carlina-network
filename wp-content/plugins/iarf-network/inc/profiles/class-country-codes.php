<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ISO 3166-1 alpha-2 codes with the English country names that profiles store.
 *
 * The Network ships this table so that a country code means a country on any site. A site that answers the
 * iarf_member_country_data filter with its own list still wins for the codes it lists: see IARF_Member_Query_Privacy_Service.
 */
final class IARF_Country_Codes {
	/**
	 * @return array<string,array{name:string}> Uppercase code => ['name' => English name].
	 */
	public static function table(): array {
		$codes = json_decode( (string) file_get_contents( __DIR__ . '/data/country-codes.json' ), true );
		$table = [];
		foreach ( is_array( $codes ) ? $codes : [] as $code => $name ) {
			if ( is_string( $code ) && 1 === preg_match( '/^[A-Z]{2}$/', $code ) && is_string( $name ) && '' !== $name ) {
				$table[ $code ] = [ 'name' => $name ];
			}
		}
		return $table;
	}
}
