<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Internal Socket.IO adapter for the same deterministic thread policy used by
 * REST. WordPress remains the source of actor, membership and block facts.
 */
final class IARF_Socket_Policy_Adapter {
    private $kernel;
    private $account_state;
    private $capabilities;
    private $thread_facts;

    public function __construct(
        ?IARF_Policy_Kernel $kernel = null,
        $account_state = null,
        $capabilities = null,
        $thread_facts = null
    ) {
        $this->kernel = $kernel ?: new IARF_Policy_Kernel();
        $this->account_state = is_callable( $account_state )
            ? $account_state
            : [ $this, 'default_account_state' ];
        $this->capabilities = is_callable( $capabilities )
            ? $capabilities
            : [ $this, 'default_capabilities' ];
        $this->thread_facts = is_callable( $thread_facts )
            ? $thread_facts
            : [ $this, 'default_thread_facts' ];
    }

    public function authorize_thread( $user_id, $thread_id ) {
        $user_id = max( 0, (int) $user_id );
        $thread_id = max( 0, (int) $thread_id );
        $facts = (array) call_user_func( $this->thread_facts, $thread_id, $user_id );
        $participants = array_values( array_unique( array_filter( array_map(
            'intval',
            (array) ( $facts['participants'] ?? [] )
        ) ) ) );
        $account_state = (string) call_user_func( $this->account_state, $user_id );
        $capabilities = (array) call_user_func( $this->capabilities, $user_id );
        $takes_part = in_array( $user_id, $participants, true )
            || $this->reported_thread_access( $user_id, $thread_id, $account_state, $capabilities );
        $relationships = [
            'threads' => [
                $thread_id => [
                    'participant' => $takes_part,
                ],
            ],
        ];
        $actor = new IARF_Access_Context(
            $user_id,
            $account_state,
            $capabilities,
            $relationships
        );
        $resource = new IARF_Resource_Reference( 'thread', $thread_id, [
            'visibility'   => ! empty( $facts['exists'] ) ? 'private' : 'missing',
            'data_class'   => 'private',
            'projection'   => 'none',
            'cache_policy' => 'no-store',
        ] );
        return $this->kernel->decide( $actor, $resource, IARF_Policy_Action::JOIN );
    }

    /**
     * An administrator or moderator takes a conversation they are not in only where
     * the chat place for reported conversations says so. Everyone else is decided
     * by participation alone.
     */
    private function reported_thread_access( $user_id, $thread_id, $account_state, array $capabilities ) {
        if ( ! function_exists( 'iarf_chat_admin_may_open_reported_thread' ) ) return false;
        $administrator = new IARF_Access_Context( $user_id, $account_state, $capabilities );
        return $administrator->is_site_administrator()
            && iarf_chat_admin_may_open_reported_thread( $user_id, $thread_id );
    }

    public function default_account_state( $user_id ) {
        return function_exists( 'iarf_user_approval_status' )
            ? iarf_user_approval_status( $user_id )
            : 'deleted';
    }

    public function default_capabilities( $user_id ) {
        $capabilities = [];
        foreach ( [ 'manage_options', 'bp_moderate' ] as $capability ) {
            if ( function_exists( 'user_can' ) && user_can( $user_id, $capability ) ) {
                $capabilities[] = $capability;
            }
        }
        if ( function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) ) {
            $capabilities[] = 'super_admin';
        }
        return $capabilities;
    }

    public function default_thread_facts( $thread_id, $user_id = 0 ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || $thread_id <= 0 ) {
            return [ 'exists' => false, 'participants' => [] ];
        }
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_chat_threads WHERE id = %d LIMIT 1",
            $thread_id
        ) );
        if ( ! $exists ) return [ 'exists' => false, 'participants' => [] ];
        $participants = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d",
            $thread_id
        ) ) );
        return [
            'exists'       => true,
            'participants' => $participants,
        ];
    }
}
