<?php

if ( ! defined( 'ABSPATH' ) ) exit;

interface IARF_Replay_Store {
    public function claim( $namespace, $nonce, $ttl, $now = null );
    public function release( $namespace, $nonce );
}

/**
 * Atomic WordPress-option replay claims with bounded expiry.
 */
final class IARF_WordPress_Replay_Store implements IARF_Replay_Store {
    public function claim( $namespace, $nonce, $ttl, $now = null ) {
        if ( function_exists( 'iarf_claim_replay_nonce' ) ) {
            return iarf_claim_replay_nonce( $namespace, $nonce, $ttl, $now );
        }

        $clock = $now === null ? time() : (int) $now;
        $key = $this->key( $namespace, $nonce );
        if ( ! function_exists( 'get_option' ) || ! function_exists( 'add_option' ) ) return false;
        $existing = get_option( $key, false );
        if ( $existing !== false && (int) $existing <= $clock && function_exists( 'delete_option' ) ) {
            delete_option( $key );
            $existing = false;
        }
        if ( $existing !== false ) return false;
        return add_option( $key, $clock + max( 60, (int) $ttl ), '', false );
    }

    public function release( $namespace, $nonce ) {
        if ( function_exists( 'iarf_release_replay_nonce' ) ) {
            return iarf_release_replay_nonce( $namespace, $nonce );
        }
        return function_exists( 'delete_option' ) ? delete_option( $this->key( $namespace, $nonce ) ) : false;
    }

    private function key( $namespace, $nonce ) {
        return '_iarf_replay_' . substr(
            hash( 'sha256', sanitize_key( (string) $namespace ) . '|' . (string) $nonce ),
            0,
            48
        );
    }
}
