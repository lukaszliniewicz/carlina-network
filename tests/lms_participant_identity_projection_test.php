<?php
/** Exercise the native participant projection without a database or provider. */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
$participant_projection_salt = 'synthetic-private-auth-salt-a';
function wp_salt( string $scheme ): string {
    global $participant_projection_salt;
    if ( 'auth' !== $scheme ) {
        throw new RuntimeException( 'Unexpected salt scheme.' );
    }
    return $participant_projection_salt;
}
function get_avatar_url( int $user_id ): string {
    return 'https://example.invalid/avatar/' . $user_id;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-query-service.php';
$service = new IARF_LMS_Learning_Query_Service( new stdClass() );
$projection = new ReflectionMethod( $service, 'present_participant' );
$assertions = 0;
$assert = static function ( bool $condition, string $message ) use ( &$assertions ): void {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
    ++$assertions;
};
$row = [
    'user_id' => 41,
    'display_name' => 'Identified Learner',
    'user_email' => 'learner@example.invalid',
    'user_nicename' => 'identified-learner',
    'enrollment_id' => 17,
    'enrollment_status' => 'active',
    'date_enrolled' => '2026-10-21 10:00:00',
    'last_activity_at' => null,
    'updated_at' => null,
    'progress_percent' => '37.5',
    'required_items' => '8',
    'completed_required_items' => '3',
];
$hidden_a = $projection->invoke( $service, $row, false, 77 );
$hidden_repeat = $projection->invoke( $service, $row, false, 77 );
$identified_a = $projection->invoke( $service, $row, true, 77 );
$assert( $hidden_a === $hidden_repeat, 'A participant remains stable within a course and private salt.' );
$assert( 1 === preg_match( '/^[a-f0-9]{16}$/D', $hidden_a['participant_key'] ), 'Opaque participant identifiers retain their public format.' );
$assert( 1 === preg_match( '/^Participant [A-F0-9]{4}$/D', $hidden_a['display_name'] ), 'Hidden display labels retain their public format.' );

$participant_projection_salt = 'synthetic-private-auth-salt-b';
$hidden_b = $projection->invoke( $service, $row, false, 77 );
$identified_b = $projection->invoke( $service, $row, true, 77 );
$assert( $hidden_a['participant_key'] !== $hidden_b['participant_key'], 'Public course and user IDs do not determine the opaque identifier without the private salt.' );
$assert( $hidden_a['display_name'] !== $hidden_b['display_name'], 'Public course and user IDs do not determine the display label without the private salt.' );

$participant_projection_salt = 'synthetic-private-auth-salt-a';
$other_course = $projection->invoke( $service, $row, false, 78 );
$other_user = $projection->invoke( $service, array_replace( $row, [ 'user_id' => 42 ] ), false, 77 );
foreach ( [ $other_course, $other_user ] as $other ) {
    $assert( $hidden_a['participant_key'] !== $other['participant_key'], 'Participant identifiers are isolated by course and user.' );
    $assert( $hidden_a['display_name'] !== $other['display_name'], 'Display labels distinguish the representative course and user controls.' );
}
foreach ( [ $hidden_a, $hidden_b, $other_course, $other_user ] as $hidden ) {
    foreach ( [ 'user_id', 'email', 'slug', 'avatar_url', 'enrollment_id', 'date_enrolled' ] as $field ) {
        $assert( ! array_key_exists( $field, $hidden ), 'The hidden projection omits identifying fields.' );
    }
    $assert( $row['display_name'] !== $hidden['display_name'], 'The hidden projection does not reuse the actual display name.' );
}

$assert( $identified_a === $identified_b, 'Private salt changes do not alter the authorised identity projection.' );
$assert( $identified_a['user_id'] === $row['user_id'] && $identified_a['display_name'] === $row['display_name']
    && $identified_a['email'] === $row['user_email'] && $identified_a['slug'] === $row['user_nicename']
    && $identified_a['avatar_url'] === 'https://example.invalid/avatar/41', 'Authorised identity fields retain their exact values.' );
$assert( ! array_key_exists( 'participant_key', $identified_a ), 'The authorised identity projection retains its existing shape.' );
$assert( $identified_a['enrollment_id'] === $row['enrollment_id'] && $identified_a['date_enrolled'] === $row['date_enrolled'], 'Authorised enrollment identity remains available.' );
$without_identity = static function ( array $participant ): array {
    foreach ( [ 'participant_key', 'user_id', 'display_name', 'email', 'slug', 'avatar_url', 'enrollment_id', 'date_enrolled' ] as $field ) {
        unset( $participant[ $field ] );
    }
    return $participant;
};
$assert( $without_identity( $hidden_a ) === $without_identity( $hidden_b )
    && $without_identity( $hidden_a ) === $without_identity( $identified_a ), 'Analytics values survive both privacy branches and salt rotation.' );
$assert( 37.5 === $hidden_a['progress_percent'] && 8 === $hidden_a['required_items']
    && 3 === $hidden_a['completed_required_items'] && null === $hidden_a['last_activity_at'], 'Representative analytics preserve their native values and types.' );
echo "PASS participant identity projection ({$assertions} assertions)\n";
