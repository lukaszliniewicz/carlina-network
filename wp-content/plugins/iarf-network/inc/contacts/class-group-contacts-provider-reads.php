<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The two things a provider may ask the Network (contract section 5), both
 * answered from the Network's own tables, never by calling the provider.
 */
final class IARF_Group_Contacts_Provider_Reads {
    public const HOLDERS_FILTER = 'iarf_group_contacts_holders';
    public const SCOPE_IN_USE_FILTER = 'iarf_group_contacts_scope_in_use';

    public static function register_hooks(): void {
        add_filter( self::HOLDERS_FILTER, [ __CLASS__, 'holders' ], 10, 4 );
        add_filter( self::SCOPE_IN_USE_FILTER, [ __CLASS__, 'scope_in_use' ], 10, 3 );
    }

    /**
     * Which groups hold a provider record, for the provider's staff screens:
     * the groups the current user may see in BuddyPress, and how many others.
     * Null when the Network does not answer.
     *
     * @param mixed $answer   The value so far: null.
     * @param mixed $provider
     * @param mixed $type
     * @param mixed $id
     * @return array{groups:list<array{group_id:int,name:string,url:string,sharing:string}>,hidden:int}|null
     */
    public static function holders( $answer = null, $provider = null, $type = null, $id = null ): ?array {
        if ( ! is_string( $provider ) || ! is_string( $type ) || ! is_string( $id ) ) return null;
        if ( null === IARF_Group_Contacts_Provider_Calls::ref_key( [ 'type' => $type, 'id' => $id ] ) ) return null;
        if ( ! IARF_Group_Contacts_Schema::is_current() || null === IARF_Group_Contacts_Providers::get( $provider ) ) return null;

        $user_id = get_current_user_id();
        $moderator = current_user_can( 'bp_moderate' );
        $groups = [];
        $hidden = 0;
        foreach ( IARF_Group_Contacts_Official_Store::holders( $provider, $type, $id ) as $group_id => $sharing ) {
            $group = function_exists( 'groups_get_group' ) ? groups_get_group( [ 'group_id' => $group_id ] ) : null;
            if ( ! is_object( $group ) || empty( $group->id ) ) continue;
            $visible = $moderator
                || 'hidden' !== (string) ( $group->status ?? '' )
                || ( $user_id > 0 && IARF_Group_Contacts_Store::membership_facts( $group_id, $user_id )['confirmed'] );
            if ( ! $visible ) {
                $hidden++;
                continue;
            }
            $groups[] = [
                'group_id' => $group_id,
                'name'     => html_entity_decode( wp_strip_all_tags( stripslashes( (string) $group->name ) ), ENT_QUOTES, 'UTF-8' ),
                'url'      => self::contacts_url( $group ),
                'sharing'  => $sharing,
            ];
        }
        usort( $groups, static function ( $a, $b ) {
            return strcasecmp( $a['name'], $b['name'] ) ?: $a['group_id'] <=> $b['group_id'];
        } );
        return [ 'groups' => $groups, 'hidden' => $hidden ];
    }

    /**
     * Whether a scope is in use, so the provider refuses to delete it. An
     * incoming true stays true.
     *
     * @param mixed $in_use
     * @param mixed $provider
     * @param mixed $scope_id
     */
    public static function scope_in_use( $in_use = false, $provider = null, $scope_id = null ): bool {
        if ( true === $in_use ) return true;
        if ( ! is_string( $provider ) || ! preg_match( IARF_Group_Contacts_Providers::KEY_PATTERN, $provider ) ) return false;
        if ( ! IARF_Group_Contacts_Provider_Calls::is_id( $scope_id ) || ! IARF_Group_Contacts_Schema::is_current() ) return false;
        return IARF_Group_Contacts_Official_Store::scope_in_use( $provider, $scope_id );
    }

    /** The group's Contacts tab in the app, built as the contacts calendar builds it; '' without a slug. */
    private static function contacts_url( object $group ): string {
        $slug = (string) ( $group->slug ?? '' );
        if ( '' === $slug ) return '';
        return home_url( '/network/groups/' . rawurlencode( $slug ) . '/' . IARF_Group_Contacts_Settings::TAB_SLUG );
    }
}
