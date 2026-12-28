<?php

declare( strict_types=1 );

$root = dirname( __DIR__ );
$notification = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-notification-reminders.php' );
$roster = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-roster-notifications.php' );
$templates = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-email-templates.php' );
$personal = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-reminder-service.php' );

function assert_calendar_email_contract( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Calendar email contract failed: {$message}\n" );
        exit( 1 );
    }
}

assert_calendar_email_contract( false !== $notification && false !== $roster && false !== $templates && false !== $personal, 'all owned calendar email sources must be readable' );
$owned_runtime = $notification . "\n" . $roster . "\n" . $templates . "\n" . $personal;
assert_calendar_email_contract( ! preg_match( '/\bwp_mail\s*\(/', $owned_runtime ), 'calendar email callers must use the central delivery boundary' );
assert_calendar_email_contract( ! preg_match( '/[\'"][a-z0-9._+-]+@[a-z0-9-]+\.[a-z]{2,}[\'"]/i', $owned_runtime ) && ! preg_match( '#https?://[a-z0-9-]+\.[a-z]{2,}#i', $owned_runtime ), 'calendar callers must not hardcode a sender or a domain' );
assert_calendar_email_contract( substr_count( $notification, "'calendar_subscription'" ) >= 2, 'publication announcements and legacy reminder subscriptions use calendar_subscription' );
assert_calendar_email_contract( str_contains( $notification, "// Group membership, not a category/organiser publication" ) && str_contains( $notification, "'activity'" ), 'group announcements use activity rather than Calendar criteria' );
assert_calendar_email_contract( str_contains( $notification, "iarf_notification_channel_is_enabled(\n                    (int) \$user->ID,\n                    'email',\n                    (int) \$event->working_group_id,\n                    'activity'" ), 'group announcements honour the member/group activity email ceiling' );
assert_calendar_email_contract( str_contains( $notification, "'individual' === (string) ( \$notification->type ?? '' )" ) && str_contains( $notification, "? 'calendar_subscription'" ) && str_contains( $notification, ": 'reminder'" ), 'individual legacy reminders stay one-click eligible while group reminders use reminder policy' );
assert_calendar_email_contract( str_contains( $personal, "'stream' => 'reminder'" ), 'personal calendar reminders use the reminder stream' );
assert_calendar_email_contract( str_contains( $templates, "method_exists( 'IARF_Email_Brand', 'effective' )" ) && str_contains( $templates, 'IARF_Email_Brand::effective()' ), 'calendar templates consume the guarded effective brand accessor' );
assert_calendar_email_contract( str_contains( $roster, "'stream' => 'operational_roster'" ), 'roster workflows use the operational_roster stream' );
assert_calendar_email_contract( str_contains( $roster, 'safe_external_reply_to' ) && str_contains( $roster, "'reply_to'" ), 'guest contact messages preserve a validated external Reply-To' );
assert_calendar_email_contract( str_contains( $notification, 'get_unsubscribe_url' ) && str_contains( $notification, 'get_unsubscribe_reminders_url' ), 'legacy calendar unsubscribe link builders remain in place' );
assert_calendar_email_contract( str_contains( $notification, "'legacy_unsubscribe_url'" ) && str_contains( $notification, "'legacy_subscription'" ), 'legacy calendar subscription metadata and links remain attached during migration' );
assert_calendar_email_contract( str_contains( $templates, "'preference_center_url'" ) && str_contains( $templates, 'email_brand' ), 'calendar branding has a generic preference-center fallback' );

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
require_once $root . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
assert_calendar_email_contract( IARF_Email_Stream_Registry::get( 'calendar_subscription' )['one_click'] === true, 'calendar subscriptions are one-click eligible' );
assert_calendar_email_contract( IARF_Email_Stream_Registry::get( 'reminder' )['one_click'] === false, 'personal reminders do not advertise one-click unsubscribe' );

echo "Calendar email contract passed.\n";
