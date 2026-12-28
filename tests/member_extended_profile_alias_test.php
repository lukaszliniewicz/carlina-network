<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class MemberAliasWpdb {
    public array $last_args = [];
    public string $prefix = 'wp_';
    public int $lookup_count = 0;
    public array $fields = [
        'Country' => 15,
        'Chapter' => 17,
        'Member Organisation' => 27,
        'Function' => 14,
        'Biography' => 13,
    ];

    public function prepare( $query, ...$args ) {
        $this->last_args = $args;
        member_alias_assert( ! str_contains( (string) $query, 'name' ) || str_contains( (string) $query, 'parent_id = 0' ), 'a choice option could be resolved in place of a field' );
        return (string) $query;
    }

    public function get_var( $query ) {
        $this->lookup_count++;
        foreach ( $this->last_args as $name ) {
            if ( isset( $this->fields[ $name ] ) ) return $this->fields[ $name ];
        }
        return null;
    }
}

$GLOBALS['wpdb'] = new MemberAliasWpdb();
$GLOBALS['member_alias_table'] = 'wp_bp_xprofile_fields';
$GLOBALS['member_alias_hooks'] = [];
$GLOBALS['member_alias_hidden'] = [ 7 => [ 15, 17 ] ];
$GLOBALS['member_alias_value_reads'] = [];
$GLOBALS['member_alias_name_fallback_reads'] = 0;

function buddypress() {
    return (object) [ 'profile' => (object) [ 'table_name_fields' => $GLOBALS['member_alias_table'] ] ];
}
function add_filter( ...$args ) {
    return function_exists( 'member_alias_register_filter' ) ? member_alias_register_filter( ...$args ) : true;
}
function add_action( $hook, $callback ) {
    $GLOBALS['member_alias_hooks'][ $hook ] = $callback;
    return true;
}
$GLOBALS['member_alias_filter_override'] = null;
$GLOBALS['member_alias_filter_calls'] = [];
function apply_filters( $hook, $value, ...$args ) {
    if ( $hook === 'iarf_profile_field_aliases' ) {
        $GLOBALS['member_alias_filter_calls'][] = [ $value, $args ];
        if ( null !== $GLOBALS['member_alias_filter_override'] ) return $GLOBALS['member_alias_filter_override'];
    }
    return $value;
}
function iarf_user_is_site_administrator( $user_id ) { return (int) $user_id === 99; }
function bp_xprofile_get_hidden_fields_for_user( $user_id, $viewer_id ) {
    return $GLOBALS['member_alias_hidden'][(int) $viewer_id] ?? [];
}
function xprofile_get_field_data( $field, $user_id ) {
    if ( function_exists( 'member_alias_native_field_read' ) ) member_alias_native_field_read( $field );
    if ( ! is_numeric( $field ) ) {
        $GLOBALS['member_alias_name_fallback_reads']++;
        return false;
    }
    $field_id = (int) $field;
    $GLOBALS['member_alias_value_reads'][] = [ $field_id, (int) $user_id ];
    return 'field-' . $field_id . '-user-' . (int) $user_id;
}

function member_alias_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Member extended-profile alias test failed: {$message}\n" );
        exit( 1 );
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php';

member_alias_assert( iarf_profile_field_aliases( 'chapter' ) === [ 'Chapter' ], 'chapter aliases are generic only' );
member_alias_assert( iarf_profile_field_aliases( 'organisation' ) === [ 'Member Organisation', 'Organisation' ], 'organisation aliases are generic only' );
member_alias_assert( iarf_profile_field_aliases( 'organization' ) === iarf_profile_field_aliases( 'organisation' ), 'both organisation spellings share generic aliases' );
member_alias_assert( iarf_profile_field_aliases( 'function' ) === [ 'Function', 'Role' ], 'function aliases are generic only' );
member_alias_assert( iarf_profile_field_aliases( 'unknown' ) === [], 'unknown roles have no aliases' );
$filter_calls_before = count( $GLOBALS['member_alias_filter_calls'] );
$GLOBALS['member_alias_filter_override'] = [ 'Local Chapter', 'Region' ];
member_alias_assert( iarf_profile_field_aliases( 'chapter' ) === [ 'Local Chapter', 'Region' ], 'the alias filter can add installation-specific labels' );
member_alias_assert( count( $GLOBALS['member_alias_filter_calls'] ) === $filter_calls_before + 1 && $GLOBALS['member_alias_filter_calls'][ $filter_calls_before ][1] === [ 'chapter' ], 'the alias filter receives the role' );
$GLOBALS['member_alias_filter_override'] = null;

$wpdb = $GLOBALS['wpdb'];
$first = null;
for ( $user_id = 1; $user_id <= 20; $user_id++ ) {
    $data = iarf_get_extended_member_data( $user_id, 99 );
    member_alias_assert( $data['country'] === 'field-15-user-' . $user_id, 'country value was not read for each user' );
    member_alias_assert( $data['chapter'] === 'field-17-user-' . $user_id, 'chapter value was not read for each user' );
    member_alias_assert( $data['organisation'] === 'field-27-user-' . $user_id, 'organisation value was not read for each user' );
    member_alias_assert( $data['function'] === 'field-14-user-' . $user_id, 'the generic Function field label did not populate the projection' );
    member_alias_assert( $data['bio'] === 'field-13-user-' . $user_id, 'Biography did not populate the bio alias' );
    $first ??= $data;
}
member_alias_assert( $wpdb->lookup_count === 5, 'each alias set was not resolved once across twenty users' );
member_alias_assert( $first['country'] !== iarf_get_extended_member_data( 2, 99 )['country'], 'field values were incorrectly cached across users' );

$stranger = iarf_get_extended_member_data( 2, 7 );
member_alias_assert( $stranger['country'] === false && $stranger['chapter'] === false, 'BuddyPress-hidden fields were not redacted for another viewer' );
member_alias_assert( $stranger['organisation'] === 'field-27-user-2', 'a visible extended field was incorrectly redacted' );
$self = iarf_get_extended_member_data( 7, 7 );
member_alias_assert( $self['country'] === 'field-15-user-7', 'members cannot see their own extended fields' );
$administrator = iarf_get_extended_member_data( 2, 99 );
member_alias_assert( $administrator['country'] === 'field-15-user-2', 'site administrators cannot see extended fields' );

$before_missing = $wpdb->lookup_count;
member_alias_assert( iarf_get_xprofile_field_id( [ 'missing-one', 'missing-two' ] ) === 0, 'missing alias should resolve to zero' );
member_alias_assert( iarf_get_xprofile_field_id( [ 'missing-one', 'missing-two' ] ) === 0, 'cached missing alias should remain zero' );
member_alias_assert( $wpdb->lookup_count === $before_missing + 1, 'a missing alias was queried more than once' );

$before_different_inputs = $wpdb->lookup_count;
iarf_get_xprofile_field_id( [ 'Chapter', 'unlisted alias' ] );
iarf_get_xprofile_field_id( [ 'unlisted alias', 'Chapter' ] );
member_alias_assert( $wpdb->lookup_count === $before_different_inputs + 2, 'complete alias input order was not part of the cache key' );

$before_new_table = $wpdb->lookup_count;
$GLOBALS['member_alias_table'] = 'wp_bp_xprofile_fields_other';
member_alias_assert( iarf_get_xprofile_field_id( [ 'Country' ] ) === 15, 'alternate field table lookup failed' );
member_alias_assert( $wpdb->lookup_count === $before_new_table + 1, 'field table was not part of the cache key' );
$GLOBALS['member_alias_table'] = 'wp_bp_xprofile_fields';

$before_saved_hook = $wpdb->lookup_count;
$wpdb->fields['Country'] = 99;
member_alias_assert( isset( $GLOBALS['member_alias_hooks']['xprofile_fields_saved_field'] ), 'field-save cache invalidation hook was not registered' );
($GLOBALS['member_alias_hooks']['xprofile_fields_saved_field'])();
member_alias_assert( iarf_get_xprofile_field_id( [ 'Country' ] ) === 99, 'saved-field hook did not refresh a positive result' );
member_alias_assert( $wpdb->lookup_count === $before_saved_hook + 1, 'saved-field hook did not invalidate the cached lookup' );

$before_deleted_hook = $wpdb->lookup_count;
unset( $wpdb->fields['Country'] );
member_alias_assert( isset( $GLOBALS['member_alias_hooks']['xprofile_fields_deleted_field'] ), 'field-delete cache invalidation hook was not registered' );
($GLOBALS['member_alias_hooks']['xprofile_fields_deleted_field'])();
member_alias_assert( iarf_get_xprofile_field_id( [ 'Country' ] ) === 0, 'deleted-field hook did not refresh a positive result' );
member_alias_assert( iarf_get_xprofile_field_id( [ 'Country' ] ) === 0, 'deleted-field negative result was not cached' );
member_alias_assert( $wpdb->lookup_count === $before_deleted_hook + 1, 'deleted-field hook did not invalidate exactly once' );
$missing_country = iarf_get_extended_member_data( 3, 7 );
member_alias_assert( $missing_country['country'] === false, 'missing profile field should not return a name-fallback value' );
member_alias_assert( $GLOBALS['member_alias_name_fallback_reads'] === 0, 'an authoritative missing field caused a name-fallback read' );

$wpdb->fields['Country'] = 77;
$before_added_hook = $wpdb->lookup_count;
($GLOBALS['member_alias_hooks']['xprofile_fields_saved_field'])();
member_alias_assert( iarf_get_xprofile_field_id( [ 'Country' ] ) === 77, 'saved-field hook did not invalidate a cached negative result' );
member_alias_assert( $wpdb->lookup_count === $before_added_hook + 1, 'saved-field hook did not refresh the negative lookup exactly once' );

require __DIR__ . '/fixtures/member_summary_hook_scope_assertions.php';

echo "Member extended-profile alias test passed.\n";
