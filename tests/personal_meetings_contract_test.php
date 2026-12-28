<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $path) use ($root): string {
    $source = file_get_contents($root . '/' . $path);
    if (!is_string($source)) throw new RuntimeException('Could not read ' . $path);
    return $source;
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$schema = $read('wp-content/plugins/iarf-network/inc/personal-meetings-core.php');
$service = $read('wp-content/plugins/iarf-network/inc/services/class-personal-meetings-service.php');
$controller = $read('wp-content/plugins/iarf-network/inc/api/class-personal-meetings-controller.php');
$calendar = $read('wp-content/plugins/iarf-network/inc/services/class-personal-calendar-service.php');
$reminders = $read('wp-content/plugins/iarf-network/inc/services/class-personal-calendar-reminder-service.php');
$projection = $read('wp-content/plugins/iarf-network/inc/security/class-frontend-capability-projection.php');
$notifications = $read('wp-content/plugins/iarf-network/inc/notifications/core.php');
$privacy = $read('wp-content/plugins/iarf-network/inc/privacy/class-personal-data-lifecycle.php') . $read('wp-content/plugins/iarf-network/config/personal-data-register.php');
$cleanup = $read('wp-content/plugins/iarf-network/inc/services/class-personal-meeting-zoom-cleanup-service.php');

$assert(str_contains($schema, 'iarf_personal_meetings') && str_contains($schema, 'iarf_personal_meeting_participants') && str_contains($schema, 'iarf_personal_meeting_artifacts') && str_contains($schema, 'iarf_personal_meeting_zoom_cleanup'), 'private meetings and provider cleanup use dedicated additive storage');
$assert(str_contains($schema, 'zoom_effect_key varchar(80) DEFAULT NULL') && str_contains($schema, 'UNIQUE KEY zoom_effect (zoom_effect_key)'), 'generated private Zoom ownership has one durable unique local effect identity even after request-ledger expiry');
$assert(substr_count($schema, 'zoom_effect_key varchar(80) DEFAULT NULL') === 2 && str_contains($schema, "'claim_token'"), 'cleanup retains an effect tombstone and per-attempt fencing token after the meeting row is removed');
$assert(str_contains($schema, "'iarf-personal-meetings migration'") && str_contains($schema, 'without --yes'), 'private-meeting DDL is a controlled explicit migration');
$assert(str_contains($service, "user_can( \$user_id, 'iarf_create_personal_meetings' )") && str_contains($service, "user_can( \$user_id, 'edit_others_posts' )"), 'creation is capability-gated for administrators, editors, or dedicated grants');
$assert(str_contains($service, 'owner_user_id') && str_contains($service, "p.status IN ('invited','accepted','active')") && str_contains($service, "status='revoked'"), 'view authority is owner-or-exact-active-invitee and revoked guests lose access');
$assert(str_contains($service, 'Only the owner can view the private participant list.') && str_contains($service, 'Only the owner can manage private participants.'), 'participant rosters are not exposed to invitees');
$assert(str_contains($service, 'personal_meeting_poll_unsupported'), 'private polling is explicitly rejected rather than routed through group polls');
$assert(str_contains($service, 'IARF_Request_Idempotency_Store') && str_contains($service, "effect_key( 'zoom' )"), 'creation uses durable request idempotency and a stable Zoom effect key');
$assert(str_contains($controller, '/members/me/personal-meetings') && !str_contains($controller, 'owner_user_id'), 'all private-meeting REST operations are actor-scoped and do not accept arbitrary owner IDs');
$assert(str_contains($controller, "'permission_callback'=>[\$this,'can_list']") && !str_contains($controller, "'permission_callback'=>'__return_true'"), 'private meeting collection reads require authentication at the permission boundary');
$assert(str_contains($controller, 'new WP_REST_Response($result,201)') && str_contains($service, 'complete( $claim, $response, 201 )'), 'private meeting creation and idempotent replay use HTTP 201');
$assert(str_contains($service, 'create_standalone_meeting') && str_contains($service, 'idempotency_key_required'), 'generated private Zoom meetings use the configured host and require stable idempotency');
$assert(str_contains($service, 'cleanup_generated_zoom') && str_contains($service, 'IARF_Personal_Meeting_Zoom_Cleanup_Service::enqueue'), 'generated Zoom meetings are synchronously deleted or durably queued during compensation and deletion');
$assert(str_contains($cleanup, "'completed'") && str_contains($cleanup, "'cancelled'") && str_contains($cleanup, 'MAX_ATTEMPTS'), 'provider deletion has bounded retry, completion, and same-key adoption states');
$assert(str_contains($cleanup, "state='processing' AND updated_at<=%s") && str_contains($cleanup, 'PROCESSING_LEASE'), 'a crashed cleanup worker is reclaimed after a bounded processing lease');
$assert(str_contains($cleanup, 'SELECT GET_LOCK(%s,0)') && str_contains($cleanup, "'claim_token' => \$token") && str_contains($cleanup, "state=IF(state='processing',state,'pending')"), 'cleanup uses a database mutex and attempt token, and enqueue cannot demote an active worker');
$assert(str_contains($service, 'row_by_zoom_effect') && str_contains($service, 'replay_owned_zoom_effect') && str_contains($service, "['status'=>'deleting'"), 'same-effect retries adopt the existing local meeting and deletion locks ownership before provider cleanup');
$assert(str_contains($service, 'zoom_effect_cleanup_state') && str_contains($service, "'zoom_effect_retired'") && str_contains($service, "'iarf_pm_delete_'"), 'cleanup tombstones permanently retire deleted effect identities and local deletion is mutex-protected');
$assert(str_contains($controller, "'agenda'=>['type'=>'string','maxLength'=>1922]") && str_contains($service, 'MAX_ZOOM_AGENDA_LENGTH = 1922'), 'private agendas reserve room for the stable provider reconciliation marker');
$assert(str_contains($service, 'iarf_user_is_approved') && str_contains($service, 'approved Network member'), 'private meeting invitees must be approved Network members');
$assert(str_contains($projection, "'create_personal_meetings'") && str_contains($projection, "current_user_can( 'iarf_create_personal_meetings' )"), 'the creator UI receives a server-authoritative capability projection');
$assert(str_contains($notifications, 'personal_meeting_invited') && str_contains($notifications, 'iarf_format_personal_meeting_bp_notification'), 'private meeting invitations have a usable BuddyPress formatter and destination');
$assert(str_contains($notifications, ". '/meetings' );"), 'private meeting invitations point to the canonical member Meetings workspace');
$assert(str_contains($privacy, 'Private meetings owned by the member') && str_contains($privacy, "'iarf_personal_meeting_participants'") && str_contains($privacy, 'zoom_cleanup_pending'), 'private meetings participate in personal-data export and erasure without silently orphaning generated Zoom meetings');
$assert(str_contains($calendar, 'IARF_Personal_Meetings_Service::calendar_rows_for_user') && str_contains($calendar, 'personal-meeting:'), 'owner and active invitees project private meetings into their personal calendars without colliding with group meeting IDs');
$assert(str_contains($reminders, 'personal_meeting_changed') && str_contains($reminders, 'personal-meeting:'), 'private-meeting changes reconcile owner and invitee reminders by private identity');

echo "Personal meeting contracts passed.\n";
