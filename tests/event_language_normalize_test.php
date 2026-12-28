<?php
/**
 * Event content language normalisation.
 *
 * Whatever normaliser the install provides must still yield a BCP 47 tag. A
 * bare trim() (the LMS-absent fallback inside iarf_network_normalize_language)
 * must never let an arbitrary string reach the events table.
 */
declare(strict_types=1);
define('ABSPATH', dirname(__DIR__) . '/');

final class WP_Error {
    public function __construct(private string $code, private string $message = '', private array $data = []) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function __($text, $domain = null) { return $text; }

/** The LMS-absent normaliser: a bare trim(), as course-equivalents.php falls back to. */
function iarf_network_normalize_language($value): string { return is_scalar($value) ? trim((string) $value) : ''; }
function iarf_network_enabled_registry_languages(): array { return ['en', 'pl', 'de']; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-event-language.php';

function event_language_normalize_assert($condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    $GLOBALS['event_language_normalize_assertions'] = ($GLOBALS['event_language_normalize_assertions'] ?? 0) + 1;
}

/* The shape check --------------------------------------------------------- */
event_language_normalize_assert('' === iarf_cal_normalize_content_language('this is not a language tag'), 'a sentence is not a language tag');
event_language_normalize_assert('' === iarf_cal_normalize_content_language('abcdefghijklmnopqrstuvwxyzabc'), 'a single long word is not a language tag');
event_language_normalize_assert('' === iarf_cal_normalize_content_language('2026-11-14 10:00:00'), 'a timestamp is not a language tag');
event_language_normalize_assert('' === iarf_cal_normalize_content_language('en--GB'), 'an empty subtag is not a language tag');
event_language_normalize_assert('' === iarf_cal_normalize_content_language(str_repeat('e', 40)), 'an over-long tag is not a language tag');
event_language_normalize_assert('' === iarf_cal_normalize_content_language('und'), 'an undetermined tag is no language');

/* Real tags survive ------------------------------------------------------- */
event_language_normalize_assert('pl' === iarf_cal_normalize_content_language('pl'), 'a primary tag survives');
event_language_normalize_assert('en-GB' === iarf_cal_normalize_content_language('en-GB'), 'a regional tag survives');
event_language_normalize_assert('pl' === iarf_cal_normalize_content_language('  pl  '), 'surrounding whitespace is trimmed');
event_language_normalize_assert('en' === iarf_cal_event_content_language(array('content_language' => 'this is not a language tag')), 'an unusable stored value falls back to the site language');

/* Validation uses the same shape ----------------------------------------- */
$invalid = iarf_cal_validate_content_language('this is not a language tag');
event_language_normalize_assert(is_wp_error($invalid) && 'invalid_content_language' === $invalid->get_error_code(), 'validation refuses an arbitrary string');
event_language_normalize_assert('pl' === iarf_cal_validate_content_language('pl'), 'validation keeps a real tag');
event_language_normalize_assert('en-GB' === iarf_cal_validate_content_language('en-GB'), 'validation keeps a regional tag');

echo 'Event language normalisation test passed (', $GLOBALS['event_language_normalize_assertions'] ?? 0, " assertions).\n";
