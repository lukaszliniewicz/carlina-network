<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-policy-action.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-access-context.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-resource-reference.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-policy-decision.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-policy-kernel.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-socket-policy-adapter.php';

function phase2_socket_policy_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['phase2_socket_policy_passes'] = ++$passes;
}

$states = [ 7 => 'approved', 8 => 'pending', 9 => 'suspended' ];
$participants = [ 44 => [ 7, 8, 9 ] ];
$adapter = new IARF_Socket_Policy_Adapter(
    new IARF_Policy_Kernel(),
    static fn( int $user_id ): string => $states[$user_id] ?? 'deleted',
    static fn( int $user_id ): array => [],
    static function( int $thread_id ) use ( &$participants ): array {
        return [
            'exists' => isset( $participants[$thread_id] ),
            'participants' => $participants[$thread_id] ?? [],
        ];
    }
);

$allowed = $adapter->authorize_thread( 7, 44 );
phase2_socket_policy_assert( $allowed->is_allowed(), 'approved participant is allowed' );
phase2_socket_policy_assert( $allowed->reason() === 'thread_participant', 'allow reason is stable' );
phase2_socket_policy_assert( $allowed->cache_policy() === 'no-store', 'thread decisions never permit shared caching' );

$pending = $adapter->authorize_thread( 8, 44 );
phase2_socket_policy_assert( ! $pending->is_allowed() && $pending->reason() === 'pending_approval', 'pending participant is denied centrally' );
$suspended = $adapter->authorize_thread( 9, 44 );
phase2_socket_policy_assert( ! $suspended->is_allowed() && $suspended->reason() === 'account_suspended', 'suspended participant is denied centrally' );
$outsider = $adapter->authorize_thread( 10, 44 );
phase2_socket_policy_assert( ! $outsider->is_allowed(), 'nonparticipant is denied' );

$states[7] = 'approved';
$missing = $adapter->authorize_thread( 7, 999 );
phase2_socket_policy_assert( ! $missing->is_allowed(), 'missing thread is denied without enumeration' );

echo 'Phase 2 socket policy adapter tests passed (' . (int) $GLOBALS['phase2_socket_policy_passes'] . " assertions).\n";
