<?php
declare( strict_types=1 );
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['grouping_options'] = array();
function get_option( $key, $default = false ) { return $GLOBALS['grouping_options'][$key] ?? $default; }
function is_wp_error( $value ) { return false; }
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-catalogue-presentation.php';
$checks = 0;
function grouping_check( $actual, $expected, $message ) {
    global $checks; $checks++;
    if ( $actual !== $expected ) { fwrite( STDERR, "FAIL: {$message}\n" ); exit(1); }
}
$now = strtotime('2026-09-10T12:00:00Z');
$base = array('id' => 1, 'type' => 'live', 'is_completed' => false, 'timezone' => 'Europe/Warsaw');
$cases = array(
    array(array(), 'auto', 'current', 'unscheduled course remains current'),
    array(array('last_session_date'=>'2026-09-09'), 'auto', 'past', 'ended scheduled course becomes past without mutating completion'),
    array(array('last_session_date'=>'2026-09-10'), 'auto', 'current', 'course is not archived in the middle of its last day'),
    array(array('last_session_date'=>'2026-10-10'), 'auto', 'current', 'future last session stays current'),
    array(array('last_session_date'=>'2026-09-09','next_session_date'=>'2026-09-15'), 'auto', 'current', 'a next session wins over stale last-session metadata'),
    array(array('type'=>'series','last_session_date'=>'2025-01-01'), 'auto', 'current', 'open-ended series stays current between scheduling'),
    array(array('type'=>'self-paced','last_session_date'=>'2025-01-01'), 'auto', 'past', 'genuine self-paced courses join completed and self-paced offerings'),
    array(array('type'=>'webinar','first_session_date'=>'2026-09-09'), 'auto', 'past', 'past one-off webinar can use its first date'),
    array(array('type'=>'event','first_session_date'=>'2026-09-09'), 'auto', 'past', 'past one-off event can use its first date'),
    array(array('first_session_date'=>'2026-09-09'), 'auto', 'current', 'a live series is not archived merely because its first session happened'),
    array(array('is_completed'=>true), 'auto', 'past', 'explicit completed flag remains authoritative by default'),
    array(array('is_completed'=>true), 'current', 'current', 'explicit current placement override is respected'),
    array(array('type'=>'series'), 'past', 'past', 'explicit past placement can close an unscheduled series'),
    array(array('last_session_date'=>'2026-02-31'), 'auto', 'current', 'invalid calendar date does not silently archive'),
    array(array('last_session_date'=>'garbage'), 'auto', 'current', 'unknown schedule remains current'),
    array(array('last_session_date'=>'2026-09-09','timezone'=>'not-a-timezone'), 'auto', 'past', 'invalid timezone uses a deterministic UTC fallback'),
);
foreach ($cases as [$patch,$override,$expected,$label]) {
    $course = array_merge($base,$patch); $before=$course;
    grouping_check(IARF_LMS_Catalogue_Presentation::group($course,$now,$override),$expected,$label);
    grouping_check($course,$before,'grouping never changes publication, completion, or learning state');
}
// Session times are stored in UTC. The course day is the one the session falls on in the course's zone.
$tokyo_webinar = array('id'=>11,'type'=>'webinar','timezone'=>'Asia/Tokyo','first_session_date'=>'2026-09-10 23:00:00','last_session_date'=>'2026-09-10 23:00:00');
grouping_check(IARF_LMS_Catalogue_Presentation::group($tokyo_webinar,strtotime('2026-09-10T16:00:00Z'),'auto'),'current','a webinar that is still ahead is filed as past in a zone ahead of UTC');
grouping_check(IARF_LMS_Catalogue_Presentation::group($tokyo_webinar,strtotime('2026-09-11T14:59:59Z'),'auto'),'current','the course day in a zone ahead of UTC ends too early');
grouping_check(IARF_LMS_Catalogue_Presentation::group($tokyo_webinar,strtotime('2026-09-11T15:00:00Z'),'auto'),'past','the course day in a zone ahead of UTC does not end at the end of its local day');
grouping_check(IARF_LMS_Catalogue_Presentation::group(array('id'=>12,'type'=>'live','timezone'=>'Asia/Tokyo','last_session_date'=>'2026-09-10'),strtotime('2026-09-10T16:00:00Z'),'auto'),'past','a bare session date keeps its own calendar day in the course zone');
$new_york_live = array('id'=>13,'type'=>'live','timezone'=>'America/New_York','last_session_date'=>'2026-09-10 02:00:00');
grouping_check(IARF_LMS_Catalogue_Presentation::group($new_york_live,strtotime('2026-09-10T05:00:00Z'),'auto'),'past','a session late in the UTC day is filed on its local day in a zone behind UTC');
$GLOBALS['grouping_options'][IARF_LMS_Catalogue_Presentation::OVERRIDES_OPTION]=array(1=>'past');
$annotated=IARF_LMS_Catalogue_Presentation::annotate((object)$base);
grouping_check($annotated->catalogue_group,'past','stored per-course override is projected');
grouping_check($annotated->is_completed,false,'projected placement does not turn into a completed course');
grouping_check(IARF_LMS_Catalogue_Presentation::annotate(null),null,'missing courses remain missing');
$ordering = array(
    array('id'=>1),
    array('id'=>2, 'next_session_time'=>'2026-09-13T10:00:00Z'),
    array('id'=>3, 'next_session_date'=>'2026-09-11 10:00:00'),
    array('id'=>4, 'next_session_time'=>'2026-09-11T12:00:00+02:00'),
    array('id'=>5, 'next_session_time'=>'2026-09-09T10:00:00Z'),
    array('id'=>6, 'first_session_time'=>'2026-09-12T10:00:00Z'),
    array('id'=>7, 'next_session_time'=>'garbage', 'next_session_date'=>'2026-09-14 10:00:00'),
    array('id'=>8, 'next_session_time'=>'2026-09-12T09:00:00Z', 'next_session_date'=>'2026-09-15 10:00:00'),
    array('id'=>9, 'next_session_date'=>'2027-02-30'),
);
$before = $ordering;
grouping_check(array_column(IARF_LMS_Catalogue_Presentation::sort_running($ordering, $now), 'id'), array(3,4,8,6,2,7,1,5,9), 'SSR chronological order matches the browser, including stable ties and invalid dates');
grouping_check($ordering, $before, 'SSR sorting preserves input records');
grouping_check(IARF_LMS_Catalogue_Presentation::group(array('id'=>9,'type'=>'self-paced','is_completed'=>false), $now, 'current'), 'current', 'self-paced manual placement remains possible');
echo "LMS catalogue grouping tests passed ({$checks} assertions).\n";
