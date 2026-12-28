<?php

declare(strict_types=1);

$root = dirname(__DIR__);

$files = [
    'main'          => 'wp-content/plugins/iarf-network/iarf-network.php',
    'loader'        => 'wp-content/plugins/iarf-network/inc/class-iarf-plugin-loader.php',
    'security'      => 'wp-content/plugins/iarf-network/inc/security-core.php',
    'safe_http'     => 'wp-content/plugins/iarf-network/inc/integrations/class-safe-http-client.php',
    'system_api'    => 'wp-content/plugins/iarf-network/inc/api/class-system-controller.php',
    'system'        => 'wp-content/plugins/iarf-network/inc/services/class-system-service.php',
    'activity_api'  => 'wp-content/plugins/iarf-network/inc/api/class-activity-controller.php',
    'enrichment_api'=> 'wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php',
    'activity'      => 'wp-content/plugins/iarf-network/inc/services/class-activity-service.php',
    'topic_index'   => 'wp-content/plugins/iarf-network/inc/topic-index-core.php',
    'topic_access'  => 'wp-content/plugins/iarf-network/inc/topic-access-core.php',
    'member'        => 'wp-content/plugins/iarf-network/inc/services/class-member-service.php',
    'member_reader' => 'wp-content/plugins/iarf-network/inc/services/class-member-profile-reader.php',
    'messaging_api' => 'wp-content/plugins/iarf-network/inc/api/class-messaging-controller.php',
    'messaging'     => 'wp-content/plugins/iarf-network/inc/services/class-messaging-service.php',
    'emails'        => 'wp-content/plugins/iarf-network/inc/notifications/emails.php',
    'chat_email'    => 'wp-content/plugins/iarf-network/inc/notifications/handlers-chat.php',
    'group_api'     => 'wp-content/plugins/iarf-network/inc/api/class-group-controller.php',
    'group'         => 'wp-content/plugins/iarf-network/inc/services/class-group-service.php',
    'zoom_api'      => 'wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php',
    'zoom'          => 'wp-content/plugins/iarf-network/inc/lms/services/class-zoom-service.php',
    'webhooks'      => 'wp-content/plugins/iarf-network/inc/integrations/class-signed-webhook-framework.php',
    'socket'        => 'socket-server/server.js',
    'socket_sec'    => 'socket-server/security.js',
    'socket_events' => 'socket-server/thread-events.js',
    'socket_policy' => 'wp-content/plugins/iarf-network/inc/security/class-socket-policy-adapter.php',
    'socket_front'  => 'frontend/src/shared/context/SocketContext.tsx',
    'zoom_front'    => 'frontend/src/features/directory/pages/AdminZoom.tsx',
    'mailbox'       => 'ops/network-email-replies.py',
    'reply_caps'    => 'wp-content/plugins/iarf-network/inc/integrations/class-email-reply-capability-store.php',
    'analytics_hooks'=> 'wp-content/plugins/iarf-network/inc/analytics-hooks.php',
];

$contents = [];
$failures = [];

foreach ($files as $key => $relative) {
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    if (!is_file($path)) {
        $contents[$key] = '';
        $failures[] = "required Stage 1 file exists: {$relative}";
        continue;
    }

    $contents[$key] = (string) file_get_contents($path);
}

foreach ([
    'trait-activity-topic-endpoints.php',
    'trait-activity-write-operations.php',
    'trait-activity-poll-edit.php',
    'trait-activity-moderation-subscriptions.php',
    'trait-activity-content-tools.php',
] as $activityTrait) {
    $relative = 'wp-content/plugins/iarf-network/inc/services/activity/traits/' . $activityTrait;
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    if (!is_file($path)) {
        $failures[] = "required Stage 1 file exists: {$relative}";
        continue;
    }
    $contents['activity'] .= "\n" . file_get_contents($path);
}

$mustMatch = [
    'security core is loaded before route and integration code' => [ 'loader', '/require_once\s+\$base\s*\.\s*[\'"]inc\/security-core\.php[\'"]/' ],
    'safe HTTP core is loaded centrally' => [ 'loader', '/require_once\s+\$base\s*\.\s*[\'"]inc\/safe-http-core\.php[\'"]/' ],
    'approval gate is registered at REST pre-dispatch' => [ 'security', '/rest_pre_dispatch.*iarf_rest_enforce_account_approval/s' ],
    'pending approval has a stable server error code' => [ 'security', '/pending_approval/' ],
    'suspended approval has a stable server error code' => [ 'security', '/account_suspended/' ],
    'socket JWTs require a dedicated external secret' => [ 'security', '/IARF_SOCKET_JWT_SECRET/' ],
    'socket JWT verification pins issuer and audience' => [ 'security', '/iarf-network.*iarf-socket|iarf-socket.*iarf-network/s' ],
    'socket tokens include unique IDs' => [ 'security', '/[\'"]jti[\'"]\s*=>/' ],
    'socket token REST issuance requires an approved actor' => [ 'security', '/socket\/token.*iarf_rest_require_approved_user/s' ],
    'socket thread authorization verifies service authentication' => [ 'security', '/socket\/authorize-thread.*IARF_SOCKET_SERVICE_SECRET|IARF_SOCKET_SERVICE_SECRET.*socket\/authorize-thread/s' ],
    'socket thread authorization checks the participants table' => [ 'socket_policy', '/iarf_chat_participants/' ],
    'link preview requires an approved actor' => [ 'system_api', '/link-preview.*permission_callback.*iarf_rest_require_approved_user/s' ],
    'safe fetch pins validated DNS answers' => [ 'safe_http', '/CURLOPT_RESOLVE/' ],
    'safe fetch limits response bytes' => [ 'safe_http', '/maximum_bytes/' ],
    'safe fetch requires HTML content' => [ 'safe_http', '/text\/html/' ],
    'activity visibility has one reusable guard' => [ 'topic_access', '/function\s+iarf_user_can_view_activity\s*\(/' ],
    'tag matching is exact instead of substring matching' => [ 'activity', '/FIND_IN_SET\s*\(/i' ],
    'tag aggregation joins activity visibility state' => [ 'activity', '/get_all_tags.*table_name_meta.*table_name/s' ],
    'pinned activity checks the reusable visibility guard' => [ 'activity', '/get_pinned_activity.*iarf_user_can_view_activity/s' ],
    'pin writes reject activity outside the requested public scope' => [ 'activity', '/set_pinned_activity.*invalid_pinned_activity/s' ],
    'liker identities check the reusable visibility guard' => [ 'activity', '/get_activity_likes.*iarf_user_can_view_activity/s' ],
    'liker identities require an approved actor at the route' => [ 'activity_api', '/activity\/\(\?P<id>\\\\d\+\)\/likes.*iarf_rest_require_approved_user/s' ],
    'shared activity field delegates to the common projection' => [ 'activity_api', '/shared_activity.*IARF_API_Enrichment::instance\(\)->shared_activity_for_response/s' ],
    'shared activity projection checks original visibility' => [ 'enrichment_api', '/function shared_activity_for_response.*! iarf_user_can_view_activity\( \$original, get_current_user_id\(\) \).*return null/s' ],
    'member projection explicitly asks BuddyPress for hidden fields' => [ 'member_reader', '/bp_xprofile_get_hidden_fields_for_user\s*\(/' ],
    'member account email is limited to self or administrators' => [ 'member_reader', '/can_view_private.*user_email|user_email.*can_view_private/s' ],
    'mailbox ingress uses an independent service secret' => [ 'messaging_api', '/IARF_INBOUND_EMAIL_SERVICE_SECRET/' ],
    'mailbox ingress is no longer an unconditional public callback' => [ 'messaging_api', '/inbound-reply.*permission_callback.*verify/s' ],
    'reply addresses use persisted one-shot capabilities' => [ 'emails', '/iarf_email_reply_capability_store.*->issue/s' ],
    'reply tokens carry at least 128 random bits' => [ 'reply_caps', '/TOKEN_BYTES = (?:1[6-9]|[2-9][0-9]);.*call_user_func\s*\(\s*\$this->random\s*,\s*self::TOKEN_BYTES\s*\)/s' ],
    'reply persistence stores only token hashes' => [ 'reply_caps', '/token_hash.*hash\s*\(\s*[\'"]sha256[\'"]\s*,\s*\$token/s' ],
    'message likes verify thread participation' => [ 'messaging', '/toggle_message_like.*user_can_access_thread/s' ],
    'inbound activity replies verify activity access' => [ 'messaging', '/handle_inbound_python_reply.*iarf_user_can_(?:reply_to|view)_activity/s' ],
    'chat email only advertises reply-by-email when configured' => [ 'chat_email', '/\$reply_to\s*\?.*reply_tip|if\s*\(\s*\$reply_to\s*\)/s' ],
    'Zoom authenticates the raw request body' => [ 'zoom_api', '/handle_webhook_request\s*\(\s*\$request\s*\)/' ],
    'Zoom verifies its signature and timestamp headers' => [ 'webhooks', '/x-zm-signature.*x-zm-request-timestamp|x-zm-request-timestamp.*x-zm-signature/s' ],
    'Zoom webhook replay is claimed before mutation' => [ 'webhooks', '/events->claim.*handler/s' ],
    'Zoom settings expose configured state rather than secret values' => [ 'zoom', '/client_secret_configured.*webhook_secret_configured/s' ],
    'Zoom admin UI explains write-only secret replacement' => [ 'zoom_front', '/configured|replace/i' ],
    'group creation validates its parent belongs to the route group' => [ 'group', '/create_page.*validate_page_parent/s' ],
    'group updates validate their parent belongs to the page group' => [ 'group', '/update_page.*validate_page_parent/s' ],
    'group reorder receives the route group ID' => [ 'group_api', '/reorder_pages\s*\(\s*\(int\)\s*\$request\[[\'"]id[\'"]\]/' ],
    'group reorder performs an all-items preflight' => [ 'group', '/reorder_pages.*validate_page_items/s' ],
    'socket verification is isolated into a testable module' => [ 'socket', '/require\s*\(\s*[\'"]\.\/security[\'"]\s*\)/' ],
    'socket JWT verifier pins HS256' => [ 'socket_sec', '/algorithms\s*:\s*\[\s*[\'"]HS256[\'"]\s*\]/' ],
    'socket relay requires its JWT and service credentials to differ' => [ 'socket', '/requireDistinctSecrets/' ],
    'socket joins call the WordPress authorization boundary' => [ 'socket', '/authorizeThread/' ],
    'socket transient events require an authorized thread set' => [ 'socket', '/authorizedThreads.*has\s*\(/s' ],
    'socket thread events are routed through their tested module' => [ 'socket', '/deliverThreadEvent\(event,\s*threadId,\s*recipientIds\(event\)/' ],
    'socket deletion and edit events check revocation for every recipient' => [ 'socket_events', '/case\s+\'message_deleted\':\s*case\s+\'message_updated\':[\s\S]*?revocationCache\.has\(recipientId,\s*threadId\)/' ],
    'frontend obtains a fresh socket token for connection attempts' => [ 'socket_front', '/socket\/token/' ],
    'frontend reconnects after planned server token expiry' => [ 'socket_front', '/io server disconnect.*connect\(\)/s' ],
    'mailbox worker signs the exact outbound request body' => [ 'mailbox', '/X-IARF-Signature.*body|body.*X-IARF-Signature/s' ],
    'mailbox worker supports a configurable API target' => [ 'mailbox', '/IARF_REPLY_API_URL/' ],
    'VAPID credentials are host-only in the administrator UX' => [ 'main', '/VAPID credentials are managed only in protected host configuration/' ],
    'VAPID private key has a status-only projection' => [ 'main', '/Private key.*Configured.*Not configured/s' ],
    'topic index rebuild runs through the typed admin command boundary' => [ 'main', '/topics\.index\.rebuild.*admin_post_iarf_preview_admin_command/s' ],
    'activity analytics updates BuddyPress last-active state through its supported API' => [ 'analytics_hooks', '/bp_update_user_last_activity\s*\(/' ],
];

$mustNotMatch = [
    'legacy shared JWT secret name is absent from runtime code' => [ 'main', '/IARF_JWT_SECRET/' ],
    'legacy GET reconstruction trigger is absent' => [ 'loader', '/\$_GET\s*\[\s*[\'"]iarf_reconstruct[\'"]\s*\]/' ],
    'legacy GET topic-index rebuild trigger is absent' => [ 'topic_index', '/\$_GET\s*\[\s*[\'"]iarf_rebuild_topics[\'"]\s*\]/' ],
    'link previews never use the unsafe generic GET client' => [ 'system', '/wp_remote_get\s*\(/' ],
    'pinned public GET performs no cleanup mutation' => [ 'activity', '/get_pinned_activity.*(?:delete_option|groups_delete_groupmeta)\s*\(/s' ],
    'frontend bootstrap no longer embeds a JWT' => [ 'main', '/[\'"]jwt_token[\'"]\s*=>/' ],
    'frontend socket no longer consumes a bootstrap JWT' => [ 'socket_front', '/settings\.jwt_token/' ],
    'socket no longer trusts arbitrary numeric thread joins' => [ 'socket', '/if\s*\(\s*threadId\s*\)\s*socket\.join/' ],
    'socket has no recipient-less thread-room deletion fallback' => [ 'socket', '/else\s*\{\s*io\.to\(`thread_\$\{threadId\}`\)\.emit\([\'"]message_deleted[\'"]/s' ],
    'Zoom settings never return stored secret values' => [ 'zoom', '/[\'"]client_secret[\'"]\s*=>\s*get_option|[\'"]webhook_secret[\'"]\s*=>\s*get_option/' ],
    'mailbox ingress never derives trust from the socket JWT secret' => [ 'messaging', '/IARF_JWT_SECRET/' ],
    'reply addresses never derive trust from the socket JWT secret' => [ 'emails', '/IARF_JWT_SECRET/' ],
    'reply addresses no longer use deterministic shared-secret tokens' => [ 'emails', '/IARF_EMAIL_REPLY_SECRET|hash_hmac/' ],
    'VAPID private key value is never rendered back to HTML' => [ 'main', '/name=[\'"]private_key[\'"][^>]+value=[\'"][^\'"]+/' ],
    'VAPID credentials have no database fallback' => [ 'security', '/return\s+\(string\)\s+get_option\s*\(\s*[\'"]iarf_vapid/' ],
    'VAPID credentials have no administrator input fields' => [ 'main', '/name=[\'"](?:public_key|private_key)[\'"]/' ],
    'activity analytics does not write BuddyPress last-active state into usermeta' => [ 'analytics_hooks', '/update_user_meta\s*\([^,]+,\s*[\'"]last_activity[\'"]/' ],
];

foreach ($mustMatch as $name => [ $source, $pattern ]) {
    if (!preg_match($pattern, $contents[$source])) {
        $failures[] = $name;
    }
}

foreach ($mustNotMatch as $name => [ $source, $pattern ]) {
    if (preg_match($pattern, $contents[$source])) {
        $failures[] = $name;
    }
}

if ($failures) {
    fwrite(STDERR, "Stage 1 containment contract failed:\n- " . implode("\n- ", array_values(array_unique($failures))) . "\n");
    exit(1);
}

echo "Stage 1 containment contract passed (" . (count($mustMatch) + count($mustNotMatch)) . " checks).\n";
