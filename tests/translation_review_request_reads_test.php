<?php
/**
 * One translation review request reads each course's rows once, however many
 * queue kinds it summarises, and each Pandrator project once, however many
 * items it builds from it. A reset starts the next request with fresh reads.
 */
declare(strict_types=1);

require __DIR__ . '/translation_review_fixture.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-provider.php';
require_once getenv('IARF_REVIEWER_HELPER') ?: dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localisation.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        fwrite(STDERR, "translation review request reads test failed: {$message}\n");
        exit(1);
    }
    $checks++;
};

$db = new Review_Service_DB();
$db->lms_ready = true;
$db->lms_courses = [
    11 => ['id' => 11, 'title' => 'Alpha', 'slug' => 'alpha', 'published_revision_id' => 0, 'manager_user_id' => 100, 'instructor_id' => 0, 'status' => 'published', 'access_mode' => 'members'],
];
$db->lms_course_languages = [
    ['course_id' => 11, 'language_code' => 'pl', 'translator_user_id' => 201, 'reviewer_user_id' => 202],
];
$GLOBALS['wpdb'] = $db;
$GLOBALS['review_actor'] = 202;

// --- The summary reads each course table once, not once per queue kind. ---
IARF_Translation_Review_Provider::reset_request_cache();
IARF_Translation_Review_V1::reset_request_cache();
$db->query_log = array();
IARF_Translation_Review_Provider::route_summary();
// The batched loads of each table, the reads a queue kind would repeat.
$reads_of = static function (string $table) use ($db): int {
    return count(array_filter($db->query_log, static fn($sql) => str_contains((string) $sql, "`wp_{$table}`") && str_contains((string) $sql, ' IN (')));
};
foreach (['iarf_lms_courses', 'iarf_lms_course_languages', 'iarf_lms_syllabus', 'iarf_lms_localizations'] as $table) {
    $assert($reads_of($table) <= 1, "a summary should read {$table} once (read " . $reads_of($table) . ' times)');
}
$assert($reads_of('iarf_lms_courses') === 1, 'the course rows should be read once for the summary');

// --- A request reads each Pandrator project once, and a reset starts a new request. ---
final class Counting_Pandrator_Client {
    public int $project_reads = 0;

    public function get_translation_project($project_id, $mode = 'long') {
        unset($mode);
        $this->project_reads++;
        return array('id' => $project_id, 'revision' => 1, 'branches' => array());
    }
}
$read_project = new ReflectionMethod(IARF_Translation_Review_Provider::class, 'translation_project');
$read_project->setAccessible(true);
$client = new Counting_Pandrator_Client();
IARF_Translation_Review_Provider::reset_request_cache();
$first = $read_project->invoke(null, $client, 'tp-7');
$second = $read_project->invoke(null, $client, 'tp-7');
$read_project->invoke(null, $client, 'tp-8');
$assert($first === $second, 'the same project should come back unchanged within one request');
$assert(2 === $client->project_reads, "two projects should be read once each in one request (read {$client->project_reads} times)");
IARF_Translation_Review_Provider::reset_request_cache();
$read_project->invoke(null, $client, 'tp-7');
$assert(3 === $client->project_reads, 'after a reset the project should be read again');

echo "Translation review request reads test passed ({$checks} checks).\n";
