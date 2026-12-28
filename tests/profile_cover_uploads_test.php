<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['profile_cover_filters'] = [];

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['profile_cover_filters'][ $hook ][ (int) $priority ][] = [ $callback, (int) $accepted_args ];
	return true;
}

function apply_filters( $hook, $value, ...$args ) {
	$priorities = array_keys( $GLOBALS['profile_cover_filters'][ $hook ] ?? [] );
	sort( $priorities );
	foreach ( $priorities as $priority ) {
		foreach ( $GLOBALS['profile_cover_filters'][ $hook ][ $priority ] as [ $callback, $accepted_args ] ) {
			$value = call_user_func_array( $callback, array_slice( array_merge( [ $value ], $args ), 0, $accepted_args ) );
		}
	}
	return $value;
}

function __return_true() { return true; }

function profile_cover_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-cover-uploads.php';
IARF_Profile_Cover_Uploads::register_hooks();

profile_cover_assert( true === apply_filters( 'bp_disable_cover_image_uploads', false ), 'Member cover image uploads are disabled.' );
profile_cover_assert( false === apply_filters( 'bp_disable_group_cover_image_uploads', false ), 'Group cover image uploads keep their setting.' );
profile_cover_assert( true === apply_filters( 'bp_disable_group_cover_image_uploads', true ), 'A disabled group cover setting stays disabled.' );
profile_cover_assert( [ 'bp_disable_cover_image_uploads' ] === array_keys( $GLOBALS['profile_cover_filters'] ), 'Only the member cover filter is hooked.' );

echo "Profile cover upload tests passed.\n";
