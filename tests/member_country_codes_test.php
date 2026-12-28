<?php
/**
 * A country code in a member query means its English name on any site, without another plugin's list. The Network ships
 * the ISO table; a filter can add or replace entries for another provider.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['country_code_filters'] = [];

function add_filter( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['country_code_filters'][ $tag ][] = $callback;
	return true;
}

function apply_filters( string $tag, $value, ...$args ) {
	foreach ( $GLOBALS['country_code_filters'][ $tag ] ?? [] as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-query-privacy-service.php';

$assertions = 0;
function country_code_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// The shipped table holds the same 194 English names that profiles store, each under its ISO code.
$table = IARF_Country_Codes::table();
country_code_assert( 194 === count( $table ), 'the shipped table holds the 194 countries that profiles store' );
country_code_assert( [ 'name' => 'Japan' ] === ( $table['JP'] ?? null ), 'JP names Japan' );
$names = array_column( $table, 'name' );
$stored = IARF_Profile_Choice_Sources::countries();
sort( $names );
sort( $stored );
country_code_assert( $stored === $names, 'the table names the same countries as the profile country list' );

// Without another plugin's list, a code and a stored name both give the English name.
$service = ( new ReflectionClass( IARF_Member_Query_Privacy_Service::class ) )->newInstanceWithoutConstructor();
$values  = new ReflectionMethod( IARF_Member_Query_Privacy_Service::class, 'member_country_values' );
$values->setAccessible( true );

$from_code = $values->invoke( $service, [ 'UA' ] );
country_code_assert( in_array( 'UA', $from_code, true ) && in_array( 'Ukraine', $from_code, true ), 'an ISO code is matched with its stored name' );

$from_name = $values->invoke( $service, [ 'Ukraine' ] );
country_code_assert( in_array( 'Ukraine', $from_name, true ), 'a stored name is kept' );

country_code_assert( [ 'ZZ' ] === $values->invoke( $service, [ 'ZZ' ] ), 'a code the table does not hold is kept as it was given' );

// A provider filter can add a country that the table does not hold.
add_filter( 'iarf_member_country_data', static function ( array $data ): array {
	$data['ZZ'] = [ 'name' => 'Example Land' ];
	return $data;
} );
$from_provider = $values->invoke( $service, [ 'ZZ' ] );
country_code_assert( in_array( 'Example Land', $from_provider, true ), 'a filter-supplied country is matched by its code' );

echo "Member country codes test passed ({$assertions} assertions).\n";
