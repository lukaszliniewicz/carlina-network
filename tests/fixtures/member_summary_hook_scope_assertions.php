<?php

declare(strict_types=1);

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

function member_alias_hook_id( mixed $callback ): string {
    return is_array( $callback ) ? spl_object_hash( $callback[0] ) . $callback[1] : spl_object_hash( $callback );
}

function member_alias_register_filter( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    $GLOBALS['wp_filter'][$hook][$priority][member_alias_hook_id( $callback )] = [
        'function' => $callback,
        'accepted_args' => $accepted_args,
    ];
    return true;
}

function remove_filter( string $hook, mixed $callback, int $priority = 10 ): bool {
    unset( $GLOBALS['wp_filter'][$hook][$priority][member_alias_hook_id( $callback )] );
    return true;
}

function member_alias_native_field_read( mixed $field ): void {
    if ( empty( $GLOBALS['member_alias_simulate_native_fields'] ) || 13 !== (int) $field ) return;
    ++$GLOBALS['member_alias_native_constructors'];
    new BP_XProfile_Field_Type_WordPress();
    if ( ! empty( $GLOBALS['member_alias_throw_on_read'] ) ) {
        throw new RuntimeException( 'Fixture Native summary read failed.' );
    }
}

$GLOBALS['wp_filter'] = [];
$GLOBALS['member_alias_native_constructors'] = 0;
$baseline_summaries = [
    1 => iarf_get_extended_member_data( 1, 99 ),
    2 => iarf_get_extended_member_data( 2, 99 ),
];
$existing_native = new BP_XProfile_Field_Type_WordPress();
$custom_hook = static fn( mixed $value, mixed $field = null ): mixed => $value;
add_filter( 'bp_xprofile_set_field_data_pre_save', $custom_hook, 10, 2 );
$baseline_hooks = $GLOBALS['wp_filter'];
$GLOBALS['member_alias_simulate_native_fields'] = true;
for ( $read_number = 0; $read_number < 6; ++$read_number ) {
    foreach ( $baseline_summaries as $owner_id => $expected ) {
        member_alias_assert( iarf_get_extended_member_data( $owner_id, 99 ) === $expected, 'Native scope changed owner-specific summary values' );
        member_alias_assert( $GLOBALS['wp_filter'] === $baseline_hooks, 'summary reads accumulated Native setters or removed an existing hook' );
    }
}
member_alias_assert( $GLOBALS['member_alias_native_constructors'] === 12, 'summary fixture did not construct the WordPress field on every read' );

$GLOBALS['member_alias_throw_on_read'] = true;
try {
    iarf_get_extended_member_data( 2, 99 );
    member_alias_assert( false, 'Native summary read error was swallowed' );
} catch ( RuntimeException $error ) {
    member_alias_assert( $error->getMessage() === 'Fixture Native summary read failed.', 'summary read error changed during cleanup' );
}
member_alias_assert( $GLOBALS['wp_filter'] === $baseline_hooks, 'a failed summary read leaked Native setters' );
foreach ( $GLOBALS['wp_filter']['bp_xprofile_set_field_data_pre_save'] as $callbacks ) {
    foreach ( $callbacks as $callback ) ( $callback['function'] )( 'following write', (object) [ 'id' => 13 ] );
}
member_alias_assert( $existing_native->setter_calls === 1, 'summary reads duplicated or removed a later write callback' );
