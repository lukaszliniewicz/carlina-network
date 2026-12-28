<?php

declare(strict_types=1);

use Base64Url\Base64Url;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;

$root = dirname( __DIR__ );
$plugin_root = $root . '/wp-content/plugins/iarf-network';
require $plugin_root . '/vendor/autoload.php';

function web_push_transport_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Web Push transport compatibility test failed: {$message}\n" );
        exit( 1 );
    }
}

function generated_subscription( string $endpoint ): Subscription {
    $key = openssl_pkey_new( [
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name'       => 'prime256v1',
    ] );
    web_push_transport_assert( false !== $key, 'generated subscription key was created' );
    $details = openssl_pkey_get_details( $key );
    web_push_transport_assert( is_array( $details['ec'] ?? null ), 'generated subscription key details are available' );
    $public_key = "\x04"
        . str_pad( $details['ec']['x'], 32, "\0", STR_PAD_LEFT )
        . str_pad( $details['ec']['y'], 32, "\0", STR_PAD_LEFT );

    return Subscription::create( [
        'endpoint' => $endpoint,
        'keys' => [
            'p256dh' => Base64Url::encode( $public_key ),
            'auth'   => Base64Url::encode( random_bytes( 16 ) ),
        ],
        'contentEncoding' => 'aes128gcm',
    ] );
}

/** @return array{report: MessageSentReport, client: Client, mock: MockHandler} */
function run_web_push_transport_case( int $status, array $auth ): array {
    $mock = new MockHandler( [ new Response( $status ) ] );
    $client = new Client( [
        'handler' => HandlerStack::create( $mock ),
        'timeout' => 30,
    ] );
    $factory = new HttpFactory();
    $web_push = new WebPush(
        $auth,
        client: $client,
        requestFactory: $factory,
        streamFactory: $factory
    );
    $endpoint = 'https://push.example.test/status-' . $status;
    $web_push->queueNotification( generated_subscription( $endpoint ), json_encode( [ 'status' => $status ], JSON_THROW_ON_ERROR ), [ 'id' => (string) $status ] );
    $reports = iterator_to_array( $web_push->flush() );

    web_push_transport_assert( count( $reports ) === 1, "status {$status} produced one report" );
    web_push_transport_assert( $mock->count() === 0, "status {$status} consumed the mocked response" );
    web_push_transport_assert( $client->getConfig( 'timeout' ) === 30, "status {$status} retained the 30 second timeout" );
    web_push_transport_assert( $reports[0]->getRequestPayload() !== '', "status {$status} retained the encrypted user payload" );

    return [ 'report' => $reports[0], 'client' => $client, 'mock' => $mock ];
}

$vapid_keys = VAPID::createVapidKeys();
$auth = [
    'VAPID' => [
        'subject'    => 'mailto:web-push-test@example.invalid',
        'publicKey'  => $vapid_keys['publicKey'],
        'privateKey' => $vapid_keys['privateKey'],
    ],
];
web_push_transport_assert( strlen( base64_decode( strtr( $vapid_keys['publicKey'], '-_', '+/' ), true ) ?: '' ) === 65, 'generated VAPID public key has the expected length' );
web_push_transport_assert( strlen( base64_decode( strtr( $vapid_keys['privateKey'], '-_', '+/' ), true ) ?: '' ) === 32, 'generated VAPID private key has the expected length' );

$success = run_web_push_transport_case( 201, $auth )['report'];
web_push_transport_assert( $success->isSuccess(), 'HTTP 201 is a successful report' );
web_push_transport_assert( ! $success->isSubscriptionExpired(), 'HTTP 201 is not an expired subscription' );
web_push_transport_assert( $success->getRequest()->getUri()->__toString() === 'https://push.example.test/status-201', 'successful report exposes its request endpoint' );

$expired = run_web_push_transport_case( 410, $auth )['report'];
web_push_transport_assert( ! $expired->isSuccess(), 'HTTP 410 is an unsuccessful report' );
web_push_transport_assert( $expired->isSubscriptionExpired(), 'HTTP 410 is an expired subscription' );
web_push_transport_assert( $expired->getRequest()->getUri()->__toString() === 'https://push.example.test/status-410', 'expired report exposes its request endpoint' );

$failure = run_web_push_transport_case( 500, $auth )['report'];
web_push_transport_assert( ! $failure->isSuccess(), 'HTTP 500 is an unsuccessful report' );
web_push_transport_assert( ! $failure->isSubscriptionExpired(), 'HTTP 500 is not an expired subscription' );
web_push_transport_assert( $failure->getRequest()->getUri()->__toString() === 'https://push.example.test/status-500', 'failure report exposes its request endpoint' );

$push_source = file_get_contents( $plugin_root . '/inc/notifications/push.php' );
web_push_transport_assert( is_string( $push_source ), 'push transport source is readable' );
web_push_transport_assert( str_contains( $push_source, 'use GuzzleHttp\\Client;' ) && str_contains( $push_source, 'use GuzzleHttp\\Psr7\\HttpFactory;' ), 'push transport imports the explicit Guzzle PSR-18/17 classes' );
web_push_transport_assert( str_contains( $push_source, "client: new Client( [ 'timeout' => (int) \$timeout ] )" ) && str_contains( $push_source, 'requestFactory: $factory' ) && str_contains( $push_source, 'streamFactory: $factory' ), 'push transport injects the explicit client and shared PSR factory' );
web_push_transport_assert( str_contains( $push_source, 'transport_devices( $user_id, $device_ids )' ) && str_contains( $push_source, '$encoded_payload = wp_json_encode($payload);' ) && str_contains( $push_source, 'Subscription::create($transport)' ), 'push transport preserves device filtering, payload encoding, and subscription construction' );
web_push_transport_assert( str_contains( $push_source, '$device_service->record_delivery' ) && str_contains( $push_source, '$webPush->flush()' ) && str_contains( $push_source, 'if (!$expired)' ), 'push transport preserves delivery outcome and expired-device handling' );

echo "Web Push transport compatibility test passed.\n";
