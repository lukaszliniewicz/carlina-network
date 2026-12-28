<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$delivery = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications/delivery.php' );
$loader = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications.php' );
$emails = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications/emails.php' );
$email_service = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-delivery-service.php' );
$chat = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications/handlers-chat.php' );

function assert_notification_delivery_contract( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Notification delivery contract test failed: {$message}\n" );
        exit( 1 );
    }
}

assert_notification_delivery_contract( strpos( $loader, "notifications/delivery.php" ) !== false, 'delivery infrastructure must load before handlers' );
assert_notification_delivery_contract( strpos( $delivery, 'source_type varchar(64) NOT NULL' ) !== false, 'source identity must fit hashed event types without truncation' );
assert_notification_delivery_contract( strpos( $delivery, 'PRIMARY KEY  (source_type, source_id, recipient_id, channel)' ) !== false, 'delivery ledger must have a composite idempotency key' );
assert_notification_delivery_contract( strpos( $delivery, "status varchar(16) NOT NULL DEFAULT 'processing'" ) !== false, 'delivery status must be persisted' );
assert_notification_delivery_contract( strpos( $delivery, 'as_schedule_single_action' ) !== false, 'Action Scheduler must be the durable queue when available' );
assert_notification_delivery_contract( strpos( $delivery, 'as_get_scheduled_actions' ) !== false && strpos( $delivery, "'status'   => 'pending'" ) !== false, 'queue deduplication must only consider pending successors, never the running worker' );
assert_notification_delivery_contract( strpos( $delivery, "'args'     => \$args" ) !== false, 'queue deduplication must compare complete work-item arguments' );
assert_notification_delivery_contract( strpos( $delivery, 'as_schedule_single_action( time() + $delay, $hook, $args, $group, false )' ) !== false, 'distinct work items sharing a hook must not be collapsed by Action Scheduler hook-level uniqueness' );
assert_notification_delivery_contract( strpos( $delivery, "status = 'failed' OR (status = 'processing'" ) !== false, 'failed and stale deliveries must be reclaimable' );
assert_notification_delivery_contract( strpos( $delivery, "'skipped'" ) !== false && strpos( $delivery, "no_push_device" ) !== false, 'no-device push deliveries must be terminally recorded as skipped rather than sent' );
assert_notification_delivery_contract( strpos( $delivery, "status = 'skipped' AND updated_at < %s" ) !== false, 'skipped delivery metadata must be included in bounded retention cleanup' );
assert_notification_delivery_contract( strpos( $delivery, "if ( \$attempt >= 5 ) return false" ) !== false, 'retries must be bounded' );
assert_notification_delivery_contract( strpos( $delivery, 'function iarf_notification_delivery_attempts_exhausted' ) !== false, 'periodic scanners can enforce the delivery-ledger dead-letter ceiling' );
assert_notification_delivery_contract( strpos( $delivery, "Message-ID: <notification-" ) !== false, 'email deliveries must have deterministic, deployment-neutral message IDs' );
assert_notification_delivery_contract( strpos( $delivery, 'IARF_EMAIL_MESSAGE_ID_DOMAIN' ) !== false, 'Message-ID domain must be host-configurable' );
assert_notification_delivery_contract( strpos( $delivery, "invalid.invalid" ) !== false && strpos( $delivery, 'iarf_notification_valid_message_id_host' ) !== false, 'Message-ID domain fallback must be generic and validated' );
assert_notification_delivery_contract( strpos( $delivery, 'iarf_notification_cleanup_deliveries' ) !== false && strpos( $delivery, 'LIMIT 5000' ) !== false, 'delivery metadata retention cleanup must be bounded' );
assert_notification_delivery_contract( strpos( $email_service, 'iarf_notification_current_message_id_header' ) !== false, 'central email delivery must attach deterministic message IDs' );
assert_notification_delivery_contract( strpos( $chat, 'iarf_async_chat_push_retry' ) !== false, 'chat push failures must enter the retry queue' );
assert_notification_delivery_contract( strpos( $chat, "'iarf_async_chat_email_check'" ) !== false && strpos( $chat, 'iarf_notification_schedule_retry' ) !== false, 'chat email failures must enter the retry queue' );

echo "Notification delivery contract test passed.\n";
