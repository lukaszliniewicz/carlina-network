<?php
/** Published Calendar title contract; no providers or publication writes. */
define( 'ABSPATH', __DIR__ . '/' );
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php';
$rows = static function ( $parents ) {
    return array_map( static fn( $parent_id ) => array( 'row' => (object) array( 'parent_id' => $parent_id ) ), $parents );
};
$cases = array(
    array( 'Webinar title', 'Webinar title', array( 0 ), 'Webinar title' ),
    array( 'Webinar title', 'Live session', array( 0 ), 'Webinar title' ),
    array( 'Single session', 'First occurrence', array( 0, 14, 14 ), 'Single session' ),
    array( 'Lecture series', 'Freedom and creativity', array( 0, 0 ), 'Lecture series: Freedom and creativity' ),
    array( 'Shared title', 'shared   title', array( 0, 0 ), 'Shared title' ),
    array( 'Course: a subtitle', 'Session: a subtitle', array( 0, 0 ), 'Course: a subtitle: Session: a subtitle' ),
    array( '', 'Session title', array( 0 ), 'Session title' ),
    array( 'Item title', '', array( 0 ), 'Item title' ),
);
foreach ( $cases as $case ) {
    $actual = IARF_LMS_Course_Publication_Integration_Service::calendar_event_title( (object) array( 'title' => $case[0] ), (object) array( 'title' => $case[1] ), $rows( $case[2] ) );
    if ( $actual !== $case[3] ) throw new RuntimeException( 'Unexpected Calendar title: ' . $actual );
}
echo 'PASS Calendar event titles (' . count( $cases ) . " cases).\n";
