<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$emails = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications/emails.php' );
$digests = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications/digests.php' );
$derivatives = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-derivative-service.php' );
$helper = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-network-media-image-helper.php' );
$service = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-email-media-service.php' );
$chat = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications/handlers-chat.php' );
$activity = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications/handlers-activity.php' );
$mentions = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications/handlers-mentions.php' );

$checks = [
    'activity email images carry attachment identities' => [ $emails, '/data-iarf-attachment-id/' ],
    'history images are placeholders rather than raw assets' => [ $emails, '/Images from earlier messages are available in the app/' ],
    'immediate mail resolves media per recipient through the kernel' => [ $emails, '/IARF_Email_Delivery_Service::dispatch.*IARF_Outbound_Email/s' ],
    'digest mail resolves media per recipient through the kernel' => [ $digests, '/IARF_Email_Delivery_Service::dispatch.*IARF_Outbound_Email/s' ],
    'digest images carry attachment identities' => [ $digests, '/data-iarf-attachment-id/' ],
    'background derivatives include an email profile' => [ $derivatives, "/'email'\s*=>/" ],
    'email images are re-encoded with bounded dimensions' => [ $helper, '/build_email_profile.*600/s' ],
    'email images target 250KB' => [ $helper, '/250 \* 1024/' ],
    'private media uses CID delivery' => [ $service, "/'cid:'/" ],
    'public media uses portable canonical URLs' => [ $service, '/url_for\( \$object, \'email\', 0 \)/' ],
    'email embedding is authorized at send time' => [ $service, '/can_view_object/' ],
    'email payloads have image and total byte caps' => [ $service, '/MAX_IMMEDIATE_IMAGES.*MAX_DIGEST_IMAGES.*MAX_TOTAL_BYTES/s' ],
    'escaped signed URLs are replaced using serialized and decoded forms' => [ $service, '/serialized_url.*queue_url_replacement/s' ],
    'canonical media routes use the registry-aware resolver' => [ $emails, '/iarf_resolve_activity_attachment_id/' ],
    'chat notifications use recipient-aware media delivery' => [ $chat, '/iarf_prepare_chat_email_content.*authorized_attachment_ids/s' ],
    'reply notifications enrich their current image content' => [ $activity, '/iarf_enrich_email_content\(\s*\$comment_id/' ],
    'mention notifications enrich their current image content' => [ $mentions, '/iarf_enrich_email_content\(\s*\$activity->id/' ],
    'global theme notifications run after the publishing request' => [ $activity, '/iarf_async_theme_notification/' ],
    'activity notifications wait for email image derivatives' => [ $activity, '/iarf_defer_activity_notification_for_media.*IARF_ACTIVITY_NOTIFICATION_MEDIA_RETRY_DELAY/s' ],
    'notification readiness checks canonical email variants' => [ $activity, '/get_variant\(.*email/' ],
    'notification readiness rejects stale derivative schemas' => [ $activity, "/get_audit_payload\\([^;]+\\);[\\s\\S]+derivative_audit\\['status'\\][^;]+=== 'ready'/" ],
];

$failures = [];
foreach ( $checks as $name => [ $source, $pattern ] ) {
    if ( false === $source || ! preg_match( $pattern, $source ) ) $failures[] = $name;
}
if ( $failures ) {
    fwrite( STDERR, "Email media contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo 'Email media contract passed (' . count( $checks ) . " checks).\n";
