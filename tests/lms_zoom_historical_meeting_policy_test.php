<?php
/** Historical LMS Zoom meetings retain their provider IDs without update PATCH. */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-zoom-historical-meeting-policy.php';
$check = static function($value,$message) { if (!$value) throw new RuntimeException($message); };
$now = strtotime('2026-11-07 16:00:00 UTC');
$past = '2026-08-23 15:00:00';
$future = '2026-11-08 16:30:00';
$check(IARF_LMS_Zoom_Historical_Meeting_Policy::both_dates_past($past,$past,$now), 'Past meeting update must be skipped');
$check(!IARF_LMS_Zoom_Historical_Meeting_Policy::both_dates_past($past,$future,$now), 'Moving past session into future needs update');
$check(!IARF_LMS_Zoom_Historical_Meeting_Policy::both_dates_past($future,$past,$now), 'Moving future session to past cannot silently skip');
$check(!IARF_LMS_Zoom_Historical_Meeting_Policy::both_dates_past($future,$future,$now), 'Upcoming session needs update');
$check(!IARF_LMS_Zoom_Historical_Meeting_Policy::both_dates_past('garbage',$past,$now), 'Unknown old date must not skip');
$check(!IARF_LMS_Zoom_Historical_Meeting_Policy::both_dates_past($past,'',$now), 'Empty current date must not skip');
$check(IARF_LMS_Zoom_Historical_Meeting_Policy::date_past($past,$now), 'Compensation skips past Zoom meetings');
$check(!IARF_LMS_Zoom_Historical_Meeting_Policy::date_past($future,$now), 'Compensation restores future meetings');
echo "Historical LMS Zoom meeting policy passed.\n";
