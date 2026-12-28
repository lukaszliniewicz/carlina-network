<?php
/**
 * TR-32b: `translations.reviewer` is asked on every app page load. A member
 * with no review grant and no LMS assignment costs at most one query and never
 * reaches the provider's per-language access(); staff cost none. Anyone the
 * one query lets through is still decided by the provider, so the flag agrees
 * with access() for LMS reviewers, course managers and grant holders.
 */
declare(strict_types=1);
require __DIR__ . '/translation_review_fixture.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-provider.php';
require_once getenv('IARF_REVIEWER_HELPER') ?: dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localisation.php';

$failures = [];
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    if (!$condition) $failures[] = $message;
};

$GLOBALS['review_options']['iarf_lms_db_version'] = '1.14.0';
$GLOBALS['review_options'][IARF_Activity_Translation_Schema::SUGGESTIONS_STAMP_OPTION] = 1;
$db = new Review_Service_DB();
$db->lms_ready = true;
$db->lms_courses = [
    11 => ['id' => 11, 'title' => 'Alpha', 'slug' => 'alpha', 'published_revision_id' => 0, 'manager_user_id' => 100, 'instructor_id' => 0, 'status' => 'published', 'access_mode' => 'members'],
];
$db->lms_course_languages = [
    ['course_id' => 11, 'language_code' => 'pl', 'translator_user_id' => 201, 'reviewer_user_id' => 202],
];
$GLOBALS['wpdb'] = $db;

/** The flag for one user, with the queries it ran. */
$ask = static function (int $user) use ($db): array {
    IARF_Translation_Review_Provider::reset_request_cache();
    IARF_Translation_Review_V1::reset_request_cache();
    if (class_exists('IARF_LMS_Translation_Access', false)) IARF_LMS_Translation_Access::reset_cache();
    $db->query_count = 0;
    $db->query_log = [];
    $answer = iarf_network_translation_reviewer($user);
    return [$answer, $db->query_count, $db->query_log];
};

[$answer, $count, $log] = $ask(300);
fwrite(STDERR, "member without a role: {$count} " . (1 === $count ? 'query' : 'queries') . "\n");
$assert(false === $answer, 'a member with no grant and no LMS assignment is not a reviewer');
$assert($count <= 1, "a member with no role costs at most one query (ran {$count}: " . implode(' | ', array_map(static fn($q) => substr($q, 0, 60), $log)) . ')');
$assert(!array_filter($log, static fn($q) => str_contains($q, 'SHOW TABLES')), 'no table probes for a member with no role');

[$answer, $count] = $ask(7);
$assert(true === $answer && 0 === $count, "staff are reviewers at no query cost (ran {$count})");

// Anyone the one query lets through is decided by the provider, as before.
foreach ([202 => 'a declared course reviewer', 201 => 'a course translator', 100 => 'a course manager'] as $user => $who) {
    [$answer] = $ask($user);
    $assert($answer === ([] !== IARF_Translation_Review_Provider::languages_for($user)), "{$who}: the flag agrees with the provider's access()");
    $assert(true === $answer, "{$who} is a reviewer");
}
$GLOBALS['review_meta'][310]['iarf_translation_review_grants'] = json_encode(['v' => 1, 'grants' => [[
    'id' => 'g000000000310', 'language' => 'de', 'role' => 'reviewer', 'scope' => (object) [], 'expires_at' => null,
    'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'assignment' => null, 'note' => '',
]]]);
[$answer, $count] = $ask(310);
$assert(true === $answer, 'a shared grant holder is a reviewer');

// A grant for another owner gets through the first question, and the provider says no.
$GLOBALS['review_meta'][311]['iarf_translation_review_grants'] = json_encode(['v' => 1, 'grants' => [[
    'id' => 'g000000000311', 'language' => 'pl', 'role' => 'reviewer', 'scope' => (object) ['owner' => 'site-platform'], 'expires_at' => null,
    'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'assignment' => null, 'note' => '',
]]]);
[$answer] = $ask(311);
$assert($answer === ([] !== IARF_Translation_Review_Provider::languages_for(311)), 'another owner\'s grant: the provider decides');

// Where the LMS schema is too old to ask in one query, nobody is left out.
$GLOBALS['review_options']['iarf_lms_db_version'] = '1.9.0';
[$answer, $count] = $ask(202);
$assert(true === $answer, 'an older LMS schema still finds a course reviewer');
// Without the LMS at all, the one question needs no query.
unset($GLOBALS['review_options']['iarf_lms_db_version']);
[$answer, $count] = $ask(300);
$assert(false === $answer && 0 === $count, "no LMS installed: a member costs no query (ran {$count})");

// A course reviewer is asked in each served language until the one they review
// (Polish here, put last so every language is asked). The LMS table probe and
// the catalogue answer do not depend on the language, so adding a served
// language must not add their queries again.
$GLOBALS['review_options']['iarf_lms_db_version'] = '1.14.0';
$GLOBALS['review_served_languages'] = ['de', 'pl'];
[$answer_two, $count_two] = $ask(202);
$GLOBALS['review_served_languages'] = ['de', 'ja', 'pl'];
[$answer_three, $count_three] = $ask(202);
unset($GLOBALS['review_served_languages']);
fwrite(STDERR, "declared course reviewer, two served languages: {$count_two} queries\n");
fwrite(STDERR, "declared course reviewer, three served languages: {$count_three} queries\n");
$assert(true === $answer_two && true === $answer_three, 'a declared course reviewer is a reviewer with two and with three served languages');
$assert($count_three === $count_two, "the query count does not grow with the served languages (two: {$count_two}, three: {$count_three})");
$assert($count_two > 0, "a declared course reviewer still asks the LMS (ran {$count_two})");

// Switching user mid-process, with no reset between, never lends one user's
// catalogue answer to another: the reviewer still qualifies, and the holder
// of another owner's grant still does not.
foreach ([[202, 311], [311, 202]] as [$first_user, $second_user]) {
    IARF_Translation_Review_Provider::reset_request_cache();
    IARF_Translation_Review_V1::reset_request_cache();
    if (class_exists('IARF_LMS_Translation_Access', false)) IARF_LMS_Translation_Access::reset_cache();
    $db->query_count = 0;
    $db->query_log = [];
    $first = iarf_network_translation_reviewer($first_user);
    $second = iarf_network_translation_reviewer($second_user);
    $expect = static fn(int $user): bool => 202 === $user;
    $assert($first === $expect($first_user), "switching user mid-process: user {$first_user} first");
    $assert($second === $expect($second_user), "switching user mid-process: user {$second_user} second, after {$first_user}, keeps their own answer");
}

if ($failures) {
    foreach ($failures as $failure) fwrite(STDERR, "FAIL: {$failure}\n");
    exit(1);
}
echo "Translation reviewer query budget test passed ({$checks} checks).\n";
