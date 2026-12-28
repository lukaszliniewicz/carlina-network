<?php

declare(strict_types=1);

// The member profile reader while the profile catalogue cannot be read: retired fields must not reach members.
define( 'ABSPATH', __DIR__ );

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = '' ): string { return $text; }
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-manager-module.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-member-profile-reader.php';

function catalogue_fault_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function catalogue_fault_groups(): array {
	return [ 'xprofile_groups' => [
		[ 'id' => 1, 'name' => 'About', 'fields' => [
			[ 'id' => 10, 'name' => 'Retired answer', 'value' => 'old', 'editable' => true ],
		] ],
	] ];
}

// A manager built without its constructor cannot build the catalogue: the reader sees a fault, as it does in production.
$manager = ( new ReflectionClass( IARF_Profile_Manager_Module::class ) )->newInstanceWithoutConstructor();
$reader = new IARF_Member_Profile_Reader( $manager );
$decorate = new ReflectionMethod( IARF_Member_Profile_Reader::class, 'decorate_profile_fields' );
$decorate->setAccessible( true );

foreach ( [ 'public', 'profile' ] as $context ) {
	$result = $decorate->invoke( $reader, catalogue_fault_groups(), 2, $context );
	catalogue_fault_assert( false === $result['profile_catalogue_available'], "$context: the fault must be reported" );
	catalogue_fault_assert( [] === $result['xprofile_groups'][0]['fields'], "$context: retired fields must not be returned" );
	catalogue_fault_assert( 'About' === $result['xprofile_groups'][0]['name'], "$context: group names stay" );
}

$admin = $decorate->invoke( $reader, catalogue_fault_groups(), 2, 'admin' );
catalogue_fault_assert( false === $admin['profile_catalogue_available'], 'admin: the fault must be reported' );
catalogue_fault_assert( 1 === count( $admin['xprofile_groups'][0]['fields'] ), 'admin: the stored fields stay for administrators' );
catalogue_fault_assert( false === $admin['xprofile_groups'][0]['fields'][0]['editable'], 'admin: fields are read-only during a fault' );

echo "member profile catalogue fault: ok\n";
