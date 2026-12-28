<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
$GLOBALS['meta'] = [];

function add_action(...$args): void {}
function bp_activity_get_meta($id, $key, $single = true) {
    return $GLOBALS['meta'][(int) $id][$key] ?? '';
}
function sanitize_text_field($value): string {
    return trim(strip_tags((string) $value));
}
function subject_assert(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/delivery.php';

$fallback = 'Generated subject';
subject_assert(
    iarf_notification_activity_email_subject(41, $fallback) === $fallback,
    'missing metadata must retain the generated subject'
);

$GLOBALS['meta'][41]['iarf_notification_subject'] = 'Réunion 📣 <strong>notice</strong>';
subject_assert(
    iarf_notification_activity_email_subject(41, $fallback) === 'Réunion 📣 notice',
    'subject metadata must be sanitized as plain text while preserving Unicode'
);

$GLOBALS['meta'][40]['iarf_notification_subject'] = 'Root subject';
subject_assert(
    iarf_notification_activity_email_subject(42, $fallback) === $fallback,
    'a reply must never inherit the root activity subject'
);

$GLOBALS['meta'][41]['iarf_notification_subject'] = "Subject\r\nInjected";
subject_assert(
    iarf_notification_activity_email_subject(41, $fallback) === $fallback,
    'CRLF metadata must be rejected'
);

$GLOBALS['meta'][41]['iarf_notification_subject'] = "Subject\x01Injected";
subject_assert(
    iarf_notification_activity_email_subject(41, $fallback) === $fallback,
    'control-character metadata must be rejected'
);

$GLOBALS['meta'][41]['iarf_notification_subject'] = str_repeat('é', 161);
subject_assert(
    iarf_notification_activity_email_subject(41, $fallback) === $fallback,
    'metadata longer than 160 Unicode characters must be rejected'
);

$GLOBALS['meta'][41]['iarf_notification_subject'] = str_repeat('é', 160);
subject_assert(
    mb_strlen(iarf_notification_activity_email_subject(41, $fallback), 'UTF-8') === 160,
    'a 160-character Unicode subject must remain valid'
);

$GLOBALS['meta'][41]['iarf_notification_subject'] = [];
subject_assert(
    iarf_notification_activity_email_subject(41, $fallback) === $fallback,
    'non-string metadata must be rejected'
);

echo "Activity notification subject helper test passed.\n";
