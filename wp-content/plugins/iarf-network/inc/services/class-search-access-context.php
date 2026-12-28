<?php
/**
 * Server-derived actor context for ecosystem search.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Search_Access_Context {
    private $user_id;
    private $effective_user_id;
    private $account_state;
    private $is_admin;
    private $member_access;
    private $group_ids;
    private $member_types;

    private function __construct( array $values ) {
        $this->user_id = (int) $values['user_id'];
        $this->effective_user_id = (int) $values['effective_user_id'];
        $this->account_state = (string) $values['account_state'];
        $this->is_admin = (bool) $values['is_admin'];
        $this->member_access = (bool) $values['member_access'];
        $this->group_ids = null;
        $this->member_types = null;
    }

    public static function current() {
        $user_id = get_current_user_id();
        $is_admin = $user_id > 0 && (
            ( function_exists( 'iarf_user_is_site_administrator' ) && iarf_user_is_site_administrator( $user_id ) )
            || current_user_can( 'manage_options' )
            || ( function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) )
        );

        if ( $user_id <= 0 ) {
            $state = 'anonymous';
        } elseif ( function_exists( 'iarf_user_approval_status' ) ) {
            $state = iarf_user_approval_status( $user_id );
        } else {
            $state = sanitize_key( (string) get_user_meta( $user_id, 'iarf_approval_status', true ) );
            if ( $state === '' ) $state = 'approved';
        }

        $member_access = $user_id > 0 && ( $is_admin || $state === 'approved' );
        return new self( [
            'user_id'          => $user_id,
            'effective_user_id'=> $member_access ? $user_id : 0,
            'account_state'    => $state,
            'is_admin'         => $is_admin,
            'member_access'    => $member_access,
        ] );
    }

    public function user_id() { return $this->user_id; }
    public function effective_user_id() { return $this->effective_user_id; }
    public function account_state() { return $this->account_state; }
    public function is_admin() { return $this->is_admin; }
    public function has_member_access() { return $this->member_access; }
    public function actor_class() {
        if ( $this->is_admin ) return 'administrator';
        return $this->member_access ? 'approved_member' : ( $this->user_id > 0 ? 'restricted' : 'anonymous' );
    }

    public function group_ids() {
        if ( $this->group_ids !== null ) return $this->group_ids;
        $this->group_ids = [];
        if ( ! $this->member_access || ! function_exists( 'groups_get_user_groups' ) ) return $this->group_ids;
        $groups = groups_get_user_groups( $this->user_id );
        $this->group_ids = array_values( array_unique( array_map( 'intval', (array) ( $groups['groups'] ?? [] ) ) ) );
        return $this->group_ids;
    }

    public function member_types() {
        if ( $this->member_types !== null ) return $this->member_types;
        $this->member_types = [];
        if ( ! $this->member_access || ! function_exists( 'bp_get_member_type' ) ) return $this->member_types;
        $types = bp_get_member_type( $this->user_id, false );
        $this->member_types = array_values( array_filter( array_map( 'sanitize_key', (array) $types ) ) );
        return $this->member_types;
    }

    public function has_member_type( $type ) {
        return in_array( sanitize_key( $type ), $this->member_types(), true );
    }

    public function can_search_group( $group_id ) {
        $group_id = (int) $group_id;
        if ( ! $this->member_access || $group_id <= 0 || ! function_exists( 'groups_get_group' ) ) return false;
        $group = groups_get_group( [ 'group_id' => $group_id ] );
        if ( ! $group || empty( $group->id ) ) return false;
        if ( $this->is_admin ) return true;
        if ( (string) $group->status === 'public' ) return true;
        return function_exists( 'groups_is_user_member' ) && (
            groups_is_user_member( $this->user_id, $group_id )
            || ( function_exists( 'groups_is_user_admin' ) && groups_is_user_admin( $this->user_id, $group_id ) )
            || ( function_exists( 'groups_is_user_mod' ) && groups_is_user_mod( $this->user_id, $group_id ) )
        );
    }

    public function can_discover_group( $group ) {
        if ( ! $this->member_access || ! $group || empty( $group->id ) ) return false;
        if ( $this->is_admin ) return true;
        $status = (string) ( $group->status ?? '' );
        if ( in_array( $status, [ 'public', 'private' ], true ) ) return true;
        return in_array( (int) $group->id, $this->group_ids(), true );
    }
}
