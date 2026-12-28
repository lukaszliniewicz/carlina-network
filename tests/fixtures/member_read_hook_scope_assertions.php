<?php

declare(strict_types=1);

// Extend the existing owner/visibility fixtures with Native field constructors.
// Earlier assertions also exercise the legacy service without its adapter loaded.
require_once dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/profiles/class-buddypress-field-adapter.php';

class BP_XProfile_Field_Type_WordPress {
    public int $setter_calls = 0;

    public function __construct() {
        add_filter( 'bp_xprofile_set_field_data_pre_save', [ $this, 'set_field_value' ], 10, 2 );
    }

    public function set_field_value( mixed $value, mixed $field = null ): mixed {
        ++$this->setter_calls;
        return $value;
    }
}

function admin_member_hook_id( mixed $callback ): string {
    return is_array( $callback ) ? spl_object_hash( $callback[0] ) . $callback[1] : spl_object_hash( $callback );
}

function add_filter( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    $GLOBALS['wp_filter'][$hook][$priority][admin_member_hook_id( $callback )] = [
        'function' => $callback,
        'accepted_args' => $accepted_args,
    ];
    return true;
}

function remove_filter( string $hook, mixed $callback, int $priority = 10 ): bool {
    unset( $GLOBALS['wp_filter'][$hook][$priority][admin_member_hook_id( $callback )] );
    return true;
}

function admin_member_read_hook_fixture( string $stage ): void {
    if ( empty( $GLOBALS['admin_member_simulate_native_reads'] ) ) return;
    $GLOBALS['admin_member_native_read_stages'][$stage] = 1 + ( $GLOBALS['admin_member_native_read_stages'][$stage] ?? 0 );
    new BP_XProfile_Field_Type_WordPress();
    if ( 'render' === $stage && ! empty( $GLOBALS['admin_member_throw_on_render'] ) ) {
        throw new RuntimeException( 'Fixture profile rendering failed.' );
    }
}

$GLOBALS['wp_filter'] = [];
$GLOBALS['admin_member_manage_options'] = true;
$GLOBALS['admin_member_current_user'] = 99;
$baseline_admin = admin_member_data( $service->admin_get_user( new AdminMemberRequest( [ 'id' => 3 ] ) ) );
$baseline_profile = admin_member_data( $service->get_full_profile( [ 'slug' => 'gamma-member' ] ) );

$existing_native = new BP_XProfile_Field_Type_WordPress();
$custom_calls = 0;
$custom_hook = static function( mixed $value, mixed $field = null ) use ( &$custom_calls ): mixed {
    ++$custom_calls;
    return $value;
};
add_filter( 'bp_xprofile_set_field_data_pre_save', $custom_hook, 10, 2 );
$baseline_hooks = $GLOBALS['wp_filter'];
$GLOBALS['admin_member_simulate_native_reads'] = true;

for ( $read_number = 0; $read_number < 6; ++$read_number ) {
    $actual_admin = admin_member_data( $service->admin_get_user( new AdminMemberRequest( [ 'id' => 3 ] ) ) );
    $actual_profile = admin_member_data( $service->get_full_profile( [ 'slug' => 'gamma-member' ] ) );
    admin_member_assert( serialize( $actual_admin ) === serialize( $baseline_admin ), 'Native setter cleanup changed the complete admin profile' );
    admin_member_assert( serialize( $actual_profile ) === serialize( $baseline_profile ), 'Native setter cleanup changed the ordinary profile' );
    admin_member_assert( $GLOBALS['wp_filter'] === $baseline_hooks, 'repeated profile reads accumulated setters or removed an existing hook' );
}
foreach ( [ 'owner_groups', 'configured_groups', 'render', 'options' ] as $stage ) {
    admin_member_assert( ! empty( $GLOBALS['admin_member_native_read_stages'][$stage] ), 'Native read fixture missed ' . $stage );
}

$GLOBALS['admin_member_current_user'] = 1;
$GLOBALS['admin_member_manage_options'] = false;
$GLOBALS['admin_member_simulate_native_reads'] = false;
$baseline_public = admin_member_data( $service->get_full_profile( [ 'slug' => 'gamma-member' ] ) );
$GLOBALS['admin_member_simulate_native_reads'] = true;
admin_member_assert(
    serialize( admin_member_data( $service->get_full_profile( [ 'slug' => 'gamma-member' ] ) ) ) === serialize( $baseline_public ),
    'Native setter cleanup changed public profile visibility'
);
admin_member_assert( $GLOBALS['wp_filter'] === $baseline_hooks, 'public profile reads accumulated setters' );

$GLOBALS['admin_member_current_user'] = 99;
$GLOBALS['admin_member_manage_options'] = true;
$GLOBALS['admin_member_throw_on_render'] = true;
try {
    $service->get_full_profile( [ 'slug' => 'gamma-member' ], true );
    admin_member_assert( false, 'fixture rendering error was swallowed' );
} catch ( RuntimeException $error ) {
    admin_member_assert( $error->getMessage() === 'Fixture profile rendering failed.', 'profile error changed during cleanup' );
}
admin_member_assert( $GLOBALS['wp_filter'] === $baseline_hooks, 'a failed profile read leaked its Native setters' );

// A subsequent setter still invokes exactly the pre-existing callbacks.
$setter_value = 'following write value';
foreach ( $GLOBALS['wp_filter']['bp_xprofile_set_field_data_pre_save'] as $callbacks ) {
    foreach ( $callbacks as $callback ) {
        $setter_value = ( $callback['function'] )( $setter_value, (object) [ 'id' => 105 ] );
    }
}
admin_member_assert( $existing_native->setter_calls === 1 && $custom_calls === 1, 'a later write lost or duplicated a pre-existing callback' );
admin_member_assert( $setter_value === 'following write value', 'a later setter value was changed by a leaked read callback' );
