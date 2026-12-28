<?php
if ( ! defined( 'ABSPATH' ) ) exit;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\WebPush;
use Minishlink\WebPush\Subscription;

/**
 * Sends one notification to the member's devices, or to the device ids given, and reports each
 * device on its own. A device that accepted it is not sent it again, and a retry is only for the
 * ids in "failed".
 *
 * $timeout is the seconds each device gets to answer before it is reported as failed.
 *
 * @return array{accepted: string[], failed: string[]} Device ids. A device whose subscription has
 *         gone is removed by the device service and is in neither list.
 */
function iarf_web_push_deliver( $user_id, $payload, $device_ids = [], $timeout = 30 ) {
    $result = [ 'accepted' => [], 'failed' => [] ];
    // A suspended member gets no push, so none of their devices is tried.
    if ( IARF_Account_Suspension::is_suspended( (int) $user_id ) ) return $result;

    $device_service = new IARF_Push_Device_Service();
    $subs = $device_service->transport_devices( $user_id, $device_ids );
    if (empty($subs) || !is_array($subs)) return $result;

    $ids = array_column( $subs, 'id' );

    // Check if keys exist
    $pub = function_exists( 'iarf_vapid_public_key' ) ? iarf_vapid_public_key() : '';
    $priv = function_exists( 'iarf_vapid_private_key' ) ? iarf_vapid_private_key() : '';
    if ( ! $pub || ! $priv ) return [ 'accepted' => [], 'failed' => $ids ];

    // A copy of the web-push library that does not fit is reported to administrators by IARF_Library_Fit. Nothing is sent
    // and no device is changed, so no subscription is pruned because of the library.
    $library_problem = IARF_Library_Fit::push_problem();
    if ( '' !== $library_problem ) {
        static $reported = false;
        if ( ! $reported ) {
            $reported = true;
            error_log( 'iarf-network: Web Push not sent: ' . $library_problem );
        }
        return [ 'accepted' => [], 'failed' => $ids ];
    }

    $auth = [
        'VAPID' => [
            'subject' => 'mailto:' . get_option('admin_email'),
            'publicKey' => $pub,
            'privateKey' => $priv,
        ],
    ];

    try {
        $factory = new HttpFactory();
        $webPush = new WebPush(
            $auth,
            client: new Client( [ 'timeout' => (int) $timeout ] ),
            requestFactory: $factory,
            streamFactory: $factory
        );
        // The service worker is a static file and does not know the site's name.
        if ( is_array( $payload ) && empty( $payload['title'] ) ) $payload['title'] = iarf_network_name();
        // The worker shows the app's own picture and badge, which every message names here as app_icon and app_badge.
        // A message's `icon` is left as its sender gave it: chat, feed and mention messages carry a person's photo
        // there, and the worker never shows it.
        if ( is_array( $payload ) && function_exists( 'iarf_network_app_identity' ) ) {
            $app = iarf_network_app_identity();
            $payload['app_icon']  = $app['any'][192];
            $payload['app_badge'] = $app['badge'];
        }
        $encoded_payload = wp_json_encode($payload);

        if ( false === $encoded_payload ) {
            error_log("iarf-network: Push Fail User $user_id: Failed to encode push payload.");
            return [ 'accepted' => [], 'failed' => $ids ];
        }

        foreach ($subs as $sub_data) {
            $transport = [
                'endpoint' => $sub_data['endpoint'],
                'keys' => $sub_data['keys'],
                'contentEncoding' => $sub_data['contentEncoding'],
            ];

            $webPush->queueNotification(
                Subscription::create($transport),
                $encoded_payload,
                ['id' => $sub_data['id']]
            );
        }

        foreach ($webPush->flush() as $report) {
            $endpoint = $report->getRequest()->getUri()->__toString();
            $device_id = IARF_Push_Device_Service::device_id( $endpoint );
            if (!$report->isSuccess()) {
                $expired = $report->isSubscriptionExpired();
                $device_service->record_delivery( $user_id, $endpoint, false, $expired );
                if (!$expired) {
                    $result['failed'][] = $device_id;
                }
                error_log( sprintf( 'iarf-network: Push delivery failed for user %d (expired=%s).', (int) $user_id, $expired ? 'yes' : 'no' ) );
            } else {
                $result['accepted'][] = $device_id;
                $device_service->record_delivery( $user_id, $endpoint, true, false );
            }
        }

        return $result;

    } catch (Throwable $e) {
        error_log( sprintf(
            'iarf-network: Web Push failed for user %d (%s).',
            (int) $user_id,
            get_class( $e )
        ) );
        // The devices that gave no answer are the ones to send it to again.
        return [
            'accepted' => $result['accepted'],
            'failed' => array_values( array_diff( $ids, $result['accepted'] ) ),
        ];
    }
}

/**
 * Delivered once any device of the member accepted it.
 */
function iarf_send_web_push($user_id, $payload, $only_device_id = '') {
    $device_ids = (string) $only_device_id === '' ? [] : [ (string) $only_device_id ];
    return iarf_web_push_deliver( $user_id, $payload, $device_ids )['accepted'] !== [];
}

add_action( 'iarf_prune_push_devices', static function() {
    ( new IARF_Push_Device_Service() )->prune_all();
} );

add_action( 'init', static function() {
    if ( ! wp_next_scheduled( 'iarf_prune_push_devices' ) ) {
        wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'iarf_prune_push_devices' );
    }
}, 30 );
