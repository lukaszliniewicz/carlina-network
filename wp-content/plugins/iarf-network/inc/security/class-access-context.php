<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Immutable, request-independent actor input for policy decisions.
 */
final class IARF_Access_Context {
    private $user_id;
    private $account_state;
    private $capabilities;
    private $relationships;

    public function __construct( $user_id, $account_state, array $capabilities = [], array $relationships = [] ) {
        $this->user_id = max( 0, (int) $user_id );

        $state = strtolower( trim( (string) $account_state ) );
        $allowed_states = [ 'anonymous', 'pending', 'approved', 'suspended', 'deleted', 'service' ];
        $this->account_state = in_array( $state, $allowed_states, true ) ? $state : 'invalid';

        $normalized_capabilities = [];
        foreach ( $capabilities as $key => $value ) {
            $capability = is_int( $key ) ? (string) $value : (string) $key;
            $enabled = is_int( $key ) ? true : (bool) $value;
            $capability = strtolower( preg_replace( '/[^a-z0-9:_-]/', '', $capability ) );
            if ( $capability !== '' && $enabled ) {
                $normalized_capabilities[ $capability ] = true;
            }
        }
        $this->capabilities = $normalized_capabilities;
        $this->relationships = $relationships;
    }

    public function user_id() {
        return $this->user_id;
    }

    public function account_state() {
        return $this->account_state;
    }

    public function is_authenticated() {
        return $this->user_id > 0 && $this->account_state !== 'anonymous';
    }

    public function is_approved() {
        return $this->user_id > 0 && $this->account_state === 'approved';
    }

    public function is_service() {
        return $this->account_state === 'service';
    }

    public function has_capability( $capability ) {
        $capability = strtolower( preg_replace( '/[^a-z0-9:_-]/', '', (string) $capability ) );
        return $capability !== '' && isset( $this->capabilities[ $capability ] );
    }

    public function is_site_administrator() {
        return $this->has_capability( 'manage_options' )
            || $this->has_capability( 'bp_moderate' )
            || $this->has_capability( 'super_admin' );
    }

    public function group_relationship( $group_id ) {
        return $this->relationship( 'groups', $group_id );
    }

    public function thread_relationship( $thread_id ) {
        return $this->relationship( 'threads', $thread_id );
    }

    public function course_relationship( $course_id ) {
        return $this->relationship( 'courses', $course_id );
    }

    public function relationship( $collection, $resource_id ) {
        $collection = preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $collection ) );
        $resource_id = (int) $resource_id;
        $value = $this->relationships[ $collection ][ $resource_id ] ?? [];
        return is_array( $value ) ? $value : [];
    }
}
