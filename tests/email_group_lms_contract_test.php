<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$group = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php' );
$lms = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-notification-service.php' );

function assert_group_lms_email_contract( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Group/LMS email contract failed: {$message}\n" );
        exit( 1 );
    }
}

assert_group_lms_email_contract( false !== $group && false !== $lms, 'group and LMS notification sources must be readable' );
assert_group_lms_email_contract( ! preg_match( '/\bwp_mail\s*\(/', $group . "\n" . $lms ), 'migrated callers must not bypass the central email boundary' );
assert_group_lms_email_contract( str_contains( $group, "'stream' => 'activity'" ), 'group additions must use the activity stream' );
assert_group_lms_email_contract( str_contains( $lms, "'stream' => 'activity'" ), 'course updates must use the activity stream' );
assert_group_lms_email_contract( str_contains( $lms, "'stream' => 'reminder'" ), 'timed course sessions must use the reminder stream' );
assert_group_lms_email_contract( str_contains( $lms, "\$course_email_enabled = \$force_notify_all || 'none' !== \$prefs['email_frequency'];" ), 'course discussion and announcement email must follow the global activity-email ceiling' );
assert_group_lms_email_contract( str_contains( $lms, "iarf_notification_channel_is_enabled( \$user_id, 'email', 0, 'transactional' )" ), 'timed LMS reminders must use the transactional email gate' );
assert_group_lms_email_contract( str_contains( $lms, "\$email_stream = 'activity';" ), 'course posts and replies must remain in the activity stream; conversation is reserved for direct chat' );
assert_group_lms_email_contract( str_contains( $group, "'target_user' => \$user" ) && substr_count( $lms, "'target_user' => \$user" ) >= 2, 'all migrated HTML envelopes must carry the recipient user identity' );
assert_group_lms_email_contract( substr_count( $group, "class_exists( 'IARF_Email_Brand' )" ) >= 1 && substr_count( $lms, "class_exists( 'IARF_Email_Brand' )" ) >= 1, 'branding must be guarded for optional admin/settings loading' );
assert_group_lms_email_contract( str_contains( $group, "method_exists( 'IARF_Email_Brand', 'effective' )" ) && str_contains( $lms, "method_exists( 'IARF_Email_Brand', 'effective' )" ), 'branding must consume the effective brand accessor when present' );
assert_group_lms_email_contract( ! preg_match( '/[\'"][a-z0-9._+-]+@[a-z0-9-]+\.[a-z]{2,}[\'"]/i', $group . $lms ), 'no caller writes a sender address of its own' );
assert_group_lms_email_contract( ! str_contains( $lms, 'IARF Learning' ) && ! str_contains( $lms, 'IARF calendar timezone' ), 'LMS boilerplate must use configurable/generic wording' );
assert_group_lms_email_contract( str_contains( $group, "function_exists( 'iarf_send_notification_email' )" ) && str_contains( $group, "class_exists( 'IARF_Email_Delivery_Service' )" ) && str_contains( $lms, "function_exists( 'iarf_send_notification_email' )" ) && str_contains( $lms, "class_exists( 'IARF_Email_Delivery_Service' )" ), 'missing kernel must be handled explicitly' );
assert_group_lms_email_contract( str_contains( $group, "return [ 'success' => true ];" ), 'group membership keeps its historical response and does not misreport policy suppression as a sent email' );

echo 'Group/LMS email contract passed (15 checks).\n';
