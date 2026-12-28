<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$files = [
    'emails.php' => [ 'account' ],
    'handlers-activity.php' => [ 'activity' ],
    'handlers-mentions.php' => [ 'activity' ],
    'handlers-chat.php' => [ 'conversation' ],
    'digests.php' => [ 'digest' ],
    'roster-reminders.php' => [ 'operational_roster' ],
    'class-translation-work-notifications.php' => [ 'operational_roster' ],
];

function assert_email_caller_contract( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Email caller contract failed: {$message}\n" );
        exit( 1 );
    }
}

foreach ( $files as $file => $streams ) {
    $source = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications/' . $file );
    assert_email_caller_contract( false !== $source, $file . ' must be readable' );
    assert_email_caller_contract( false === strpos( $source, 'wp_mail(' ), $file . ' must not submit mail directly' );
    assert_email_caller_contract( false === strpos( $source, 'IARF_Email_Media_Service::send' ), $file . ' must not bypass the delivery kernel' );
    foreach ( $streams as $stream ) {
        assert_email_caller_contract( false !== strpos( $source, "'stream' => '{$stream}'" ), $file . ' must declare the ' . $stream . ' stream' );
    }
}

$emails = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/notifications/emails.php' );
assert_email_caller_contract( false !== strpos( $emails, "'reply_to' => \$reply_to" ), 'reply capability must be passed through the envelope' );

$activity_writes = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-write-operations.php' );
assert_email_caller_contract( false !== $activity_writes, 'activity write operations must be readable' );
assert_email_caller_contract( false === strpos( $activity_writes, 'wp_mail(' ), 'activity write operations must not submit mail directly' );
assert_email_caller_contract( false === strpos( $activity_writes, 'iarf_send_html_email' ) && false === strpos( $activity_writes, 'iarf_send_notification_email' ), 'shared-post writes must not send mail directly' );
// The shared-post sender no longer passes a stream at the call site: the
// activity stream is the default of both sending helpers in emails.php.
assert_email_caller_contract( 1 === preg_match( "/function iarf_send_html_email\\([^)]*\\\$stream = 'activity'[^)]*\\)/", $emails ), 'shared-post email must declare the activity stream by default' );
assert_email_caller_contract( 1 === preg_match( "/'stream'\\s*=>\\s*'activity',/", $emails ), 'the notification sender must default to the activity stream' );

$polls = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-scheduling-poll-notification-service.php' );
assert_email_caller_contract( false !== $polls, 'scheduling-poll notification service must be readable' );
assert_email_caller_contract( false === strpos( $polls, 'wp_mail(' ), 'scheduling-poll rollups must not submit mail directly' );
assert_email_caller_contract( false !== strpos( $polls, "'stream' => 'scheduling_poll'" ), 'scheduling-poll rollups must declare the dedicated scheduling_poll stream' );
assert_email_caller_contract( false === strpos( $polls, "'stream' => 'digest'" ), 'scheduling-poll rollups must not use the generic digest stream' );
assert_email_caller_contract( false === strpos( $polls, "'author_name' => 'IARF Network'" ), 'scheduling-poll rollups must not hardcode the deployment brand' );

echo "Email caller stream contract passed.\n";
