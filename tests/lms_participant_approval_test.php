<?php
/** Shape the manager approval shown in the participant drawer, without a database or provider. */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$approval_test_users = [
    7 => 'Staff Manager',
];

function absint( $maybeint ): int {
    return abs( (int) $maybeint );
}

function get_userdata( int $user_id ) {
    global $approval_test_users;
    return isset( $approval_test_users[ $user_id ] ) ? (object) [ 'display_name' => $approval_test_users[ $user_id ] ] : false;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-query-service.php';

$service = new IARF_LMS_Learning_Query_Service( new stdClass() );
$approval_summary = new ReflectionMethod( $service, 'approval_summary' );
$assertions = 0;
$assert = static function ( bool $condition, string $message ) use ( &$assertions ): void {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
    ++$assertions;
};

$assert( null === $approval_summary->invoke( $service, null ), 'A participant with no approval event has no approval.' );

$granted = $approval_summary->invoke( $service, [
    'event_type' => 'completion_approval_granted',
    'actor_user_id' => '7',
    'created_at' => '2026-12-20 09:30:00',
] );
$assert( true === $granted['granted'], 'A granted approval event reads as granted.' );
$assert( 'Staff Manager' === $granted['changed_by'], 'The approval names the staff member who gave it.' );
$assert( '2026-12-20 09:30:00' === $granted['changed_at'], 'The approval keeps the time it was given.' );

$revoked = $approval_summary->invoke( $service, [
    'event_type' => 'completion_approval_revoked',
    'actor_user_id' => '0',
    'created_at' => '2026-12-21 10:00:00',
] );
$assert( false === $revoked['granted'], 'A revoked approval event does not read as granted.' );
$assert( '' === $revoked['changed_by'], 'An event without a user names nobody.' );

echo "lms participant approval test passed ({$assertions} assertions)\n";
