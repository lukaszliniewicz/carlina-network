<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
final class WP_Error {}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function get_option( string $key ): string { return 'configured'; }
function iarf_get_config_secret( string $key ): string { return 'fixture-secret'; }
function get_transient( string $key ): string { return 'fixture-token'; }
function wp_json_encode( mixed $value ): string { return json_encode( $value, JSON_THROW_ON_ERROR ); }
function wp_remote_retrieve_response_code( array $response ): int { return $response['status']; }
function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
function wp_remote_post( string $url, array $args ): array {
    $GLOBALS['zoom_topic_request'] = json_decode( $args['body'], true, 512, JSON_THROW_ON_ERROR );
    return [ 'status' => 201, 'body' => '{"id":123,"join_url":"https://example.test/join"}' ];
}
function wp_remote_request( string $url, array $args ): array {
    $GLOBALS['zoom_topic_request'] = json_decode( $args['body'], true, 512, JSON_THROW_ON_ERROR );
    return [ 'status' => 204, 'body' => '' ];
}
function topic_assert( bool $condition, string $message ): void {
    if ( ! $condition ) throw new RuntimeException( $message );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-zoom-service.php';
$service = new IARF_LMS_Zoom_Service();
$reported_topic = 'Rabbi Abraham Isaac Kuk: The Mysticism of the Transparency of Existence and the Unification of Partial Visions - Tolerance, Pluralism, and the Importance of Religious and Intellectual Freedom in the Thought of Rabbi Kuk';
topic_assert( strlen( $reported_topic ) === 219, 'The long title must keep its length.' );
foreach ( [ 'Short session', str_repeat( 'x', 200 ), $reported_topic, str_repeat( '語🙂', 110 ) ] as $topic ) {
    $original = $topic;
    $expected = mb_substr( $topic, 0, 200, 'UTF-8' );
    $created = $service->create_meeting( $topic, '2027-01-10 18:00:00 UTC', 90, 'UTC' );
    topic_assert( is_array( $created ) && $created['id'] === '123', 'Creation did not accept a valid Zoom response.' );
    $request = $GLOBALS['zoom_topic_request'];
    topic_assert( $request['topic'] === $expected, 'Create did not preserve the title prefix within the provider limit.' );
    topic_assert( mb_strlen( $request['topic'], 'UTF-8' ) <= 200 && preg_match( '//u', $request['topic'] ) === 1, 'Create split Unicode or exceeded the topic limit.' );
    topic_assert( $request['start_time'] === '2027-01-10T18:00:00' && $request['duration'] === 90 && $request['timezone'] === 'UTC', 'Topic handling changed meeting scheduling.' );
    $updated = $service->update_meeting( '123', $topic, '2027-01-10 18:00:00 UTC', 90, 'UTC' );
    topic_assert( $updated === true && $GLOBALS['zoom_topic_request']['topic'] === $expected, 'Update did not use the same topic boundary as creation.' );
    topic_assert( $topic === $original, 'Provider projection changed the original LMS title.' );
}
echo "LMS Zoom topic length regression passed.\n";
