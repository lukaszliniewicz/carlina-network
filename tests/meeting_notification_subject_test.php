<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define('ABSPATH', __DIR__ . '/');

function add_action(...$args): void {}
function sanitize_text_field($value): string {
    return trim(strip_tags((string) $value));
}
function sanitize_key($value): string {
    return strtolower((string) preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $value));
}
function absint($value): int {
    return abs((int) $value);
}
function wp_kses_post($value): string {
    return strip_tags((string) $value, '<p><a><br><strong><em>');
}

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct($code = '', $message = '', $data = '') {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error($thing): bool {
    return $thing instanceof WP_Error;
}

function meeting_subject_assert(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/meetings-core.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/delivery.php';

$fallback = 'Meeting scheduled: Q3 planning (Working group)';

// Request normalization mirrors the activity notification_subject contract.
meeting_subject_assert(
    iarf_normalize_meeting_notification_subject('') === '',
    'a blank subject must normalize to empty so the generated subject is used'
);
meeting_subject_assert(
    iarf_normalize_meeting_notification_subject('  Quarterly review  ') === 'Quarterly review',
    'a custom subject must be sanitized as plain text'
);
$non_string = iarf_normalize_meeting_notification_subject(['not', 'a', 'string']);
meeting_subject_assert(
    is_wp_error($non_string) && $non_string->get_error_code() === 'invalid_notification_subject',
    'a non-string subject must be rejected'
);
$too_long = iarf_normalize_meeting_notification_subject(str_repeat('é', 161));
meeting_subject_assert(
    is_wp_error($too_long) && $too_long->get_error_code() === 'notification_subject_too_long',
    'a subject longer than 160 Unicode characters must be rejected'
);
meeting_subject_assert(
    mb_strlen(iarf_normalize_meeting_notification_subject(str_repeat('é', 160)), 'UTF-8') === 160,
    'a 160-character Unicode subject must remain valid'
);

// Occurrence-local resolution: missing and blank mean the generated subject.
meeting_subject_assert(
    iarf_notification_meeting_email_subject([], 0, $fallback) === $fallback,
    'a missing subject must retain the generated subject'
);
meeting_subject_assert(
    iarf_notification_meeting_email_subject(['notification_subject' => '   '], 0, $fallback) === $fallback,
    'a blank subject must retain the generated subject'
);
meeting_subject_assert(
    iarf_notification_meeting_email_subject(['notification_subject' => 'Quarterly review — please read'], 0, $fallback) === 'Quarterly review — please read',
    'a custom occurrence subject must override the generated subject'
);
meeting_subject_assert(
    iarf_notification_meeting_email_subject(['notification_subject' => "Subject\r\nInjected"], 0, $fallback) === $fallback,
    'a CRLF occurrence subject must be rejected'
);
meeting_subject_assert(
    iarf_notification_meeting_email_subject(['notification_subject' => "Subject\x01Injected"], 0, $fallback) === $fallback,
    'a control-character occurrence subject must be rejected'
);
meeting_subject_assert(
    iarf_notification_meeting_email_subject(['notification_subject' => str_repeat('é', 161)], 0, $fallback) === $fallback,
    'an over-long occurrence subject must be rejected'
);
meeting_subject_assert(
    iarf_notification_meeting_email_subject(['notification_subject' => ['array']], 0, $fallback) === $fallback,
    'a non-string occurrence subject must be rejected'
);

// Parent scenario: initial publication carries a custom subject, then later
// republish/schedule sends with blank AND omitted subjects must both use the
// newly generated default. Nothing is persisted, so even a stray
// activity-level value must never leak into a later send.
$GLOBALS['meta'] = [77 => ['iarf_notification_subject' => 'Stale first-send subject']];
$publish_context = [
    'occurrence_kind' => 'meeting_publish',
    'meeting_id' => 7,
    'notification_subject' => 'Kickoff — please read',
];
meeting_subject_assert(
    iarf_notification_meeting_email_subject($publish_context, 77, $fallback) === 'Kickoff — please read',
    'the initial publication occurrence must use its custom subject'
);
$republish_blank = [
    'occurrence_kind' => 'meeting_republish',
    'meeting_id' => 7,
    'occurrence_key' => '12345678-1234-1234-1234-123456789012',
    'notification_subject' => '',
];
meeting_subject_assert(
    iarf_notification_meeting_email_subject($republish_blank, 77, 'Meeting reminder: Q3 planning (Working group)') === 'Meeting reminder: Q3 planning (Working group)',
    'a republish with a blank subject must use the newly generated default'
);
$republish_omitted = [
    'occurrence_kind' => 'meeting_republish',
    'meeting_id' => 7,
    'occurrence_key' => '12345678-1234-1234-1234-123456789012',
];
meeting_subject_assert(
    iarf_notification_meeting_email_subject($republish_omitted, 77, 'Meeting reminder: Q3 planning (Working group)') === 'Meeting reminder: Q3 planning (Working group)',
    'a republish with an omitted subject must use the newly generated default'
);
$schedule_blank = [
    'occurrence_kind' => 'meeting_schedule',
    'meeting_id' => 7,
    'start_at' => '2026-10-02T10:00:00Z',
    'notification_subject' => '  ',
];
meeting_subject_assert(
    iarf_notification_meeting_email_subject($schedule_blank, 77, 'Meeting scheduled: Q3 planning (Working group)') === 'Meeting scheduled: Q3 planning (Working group)',
    'a schedule send with a blank subject must use the newly generated default'
);

// The subject must travel with the queued occurrence without affecting the
// ledger identity, so retries converge on one delivery.
$republish_plain = iarf_meeting_republish_delivery_identity(7, '12345678-1234-1234-1234-123456789012', '<p>Hi</p>');
$republish_resolved = iarf_resolve_meeting_notification_occurrence_identity(
    [
        'occurrence_kind' => 'meeting_republish',
        'meeting_id' => 7,
        'occurrence_key' => '12345678-1234-1234-1234-123456789012',
        'announcement_snapshot' => '<p>Hi</p>',
        'notification_subject' => 'Kickoff — please read',
    ],
    7
);
meeting_subject_assert(
    is_array($republish_resolved)
        && ($republish_resolved['notification_subject'] ?? '') === 'Kickoff — please read',
    'the resolved republish occurrence must carry the per-send subject'
);
meeting_subject_assert(
    is_array($republish_resolved)
        && $republish_resolved['source_type'] === $republish_plain['source_type']
        && $republish_resolved['source_id'] === $republish_plain['source_id']
        && $republish_resolved['canonical'] === $republish_plain['canonical'],
    'the per-send subject must not change the republish ledger identity'
);

$schedule_plain = iarf_meeting_schedule_delivery_identity(7, '2026-10-02T10:00:00Z', '<p>Hi</p>');
$schedule_resolved = iarf_resolve_meeting_notification_occurrence_identity(
    [
        'occurrence_kind' => 'meeting_schedule',
        'meeting_id' => 7,
        'start_at' => '2026-10-02T10:00:00Z',
        'announcement_snapshot' => '<p>Hi</p>',
        'occurrence_version' => 2,
        'notification_subject' => 'Scheduled — please read',
    ],
    7
);
meeting_subject_assert(
    is_array($schedule_resolved)
        && ($schedule_resolved['notification_subject'] ?? '') === 'Scheduled — please read',
    'the resolved schedule occurrence must carry the per-send subject'
);
meeting_subject_assert(
    is_array($schedule_resolved)
        && $schedule_resolved['source_type'] === $schedule_plain['source_type']
        && $schedule_resolved['source_id'] === $schedule_plain['source_id']
        && $schedule_resolved['canonical'] === $schedule_plain['canonical'],
    'the per-send subject must not change the schedule ledger identity'
);

$legacy_schedule = iarf_resolve_meeting_notification_occurrence_identity(
    ['meeting_id' => 7, 'start_at' => '2026-10-02T10:00:00Z'],
    7
);
meeting_subject_assert(
    is_array($legacy_schedule) && ! array_key_exists('notification_subject', $legacy_schedule),
    'legacy schedule occurrences without a subject must resolve unchanged'
);

echo "Meeting notification subject test passed.\n";
