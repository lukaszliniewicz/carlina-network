<?php
/** Direct shared-control boundaries; lifecycle fixtures retain their distinct owner policy checks. */
declare(strict_types=1);
define('IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true);
require __DIR__ . '/lms_course_lifecycle_transaction_test.php';

$checks = 0;
$assert = static function (bool $ok, string $message) use (&$checks): void {
    $checks++;
    if (!$ok) throw new RuntimeException($message);
};
$db = new IARF_Course_Lifecycle_Transaction_Test_DB();
$control = new IARF_Database_Transaction_Control($db);
$assert(false === $control->transaction_state(), 'Idle connection was not observed');
$assert([true, true] === $control->run_control_and_observe('START TRANSACTION'), 'Start did not observe the same active connection');
$assert([true, false] === $control->run_control_and_observe('COMMIT AND NO CHAIN NO RELEASE'), 'Explicit commit did not observe idle');
$assert([true, true] === $control->run_control_and_observe('START TRANSACTION'), 'Second start failed');
$assert([true, false] === $control->run_control_and_observe('ROLLBACK AND NO CHAIN NO RELEASE'), 'Explicit rollback did not observe idle');

foreach (['COMMIT', 'ROLLBACK', 'START TRANSACTION; SELECT 1', 'SAVEPOINT arbitrary', 'DROP TABLE arbitrary', '', 'start transaction'] as $unsupported) {
    $db = new IARF_Course_Lifecycle_Transaction_Test_DB();
    $db->last_error = 'Existing diagnostic';
    try {
        (new IARF_Database_Transaction_Control($db))->run_query($unsupported);
        throw new RuntimeException('Unsupported control was accepted');
    } catch (InvalidArgumentException $expected) {
        $assert([] === $db->calls, 'Rejected control affected the connection');
        $assert('Existing diagnostic' === $db->last_error, 'Rejected control changed the diagnostic');
    }
}
$db = new IARF_Course_Lifecycle_Transaction_Test_DB(['commit_result' => false, 'commit_stays_active' => true]);
$control = new IARF_Database_Transaction_Control($db);
$control->run_query('START TRANSACTION');
$assert([false, true] === $control->run_control_and_observe('COMMIT AND NO CHAIN NO RELEASE'), 'Failed commit and active state were conflated');
$assert($db->transaction_open, 'Observation closed an uncertain transaction');

echo json_encode(['status' => 'passed', 'checks' => $checks, 'scope' => 'Shared control public API against the existing SQL-aware lifecycle adapter; no native database claim'], JSON_THROW_ON_ERROR) . "\n";
