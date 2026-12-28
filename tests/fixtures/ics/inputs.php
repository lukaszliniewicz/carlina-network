<?php
/**
 * The events the iCalendar fixtures are made from. Each writer gets rows in the shape it really receives: calendar
 * event rows for the event export, feed items for the personal calendar, and meeting rows for meeting files.
 */

declare(strict_types=1);

$long_title = str_repeat( 'Worship and study together ', 6 ) . 'Żółw 🐢 café: ‘quoted’ ' . str_repeat( 'é', 20 );

return [
	'event_export' => [
		'all_day_single'         => [
			'id' => 101, 'slug' => 'study-day', 'title' => 'Study day', 'description' => 'Bring a notebook.',
			'start_date' => '2027-03-14 00:00:00', 'end_date' => '2027-03-14 00:00:00', 'all_day' => 1,
			'event_timezone' => 'Europe/Warsaw', 'location_type' => 'physical', 'location_detail' => 'Room 4', 'country' => 'Poland',
			'online_link' => '', 'source_type' => '', 'course_link' => '',
		],
		'all_day_several_days'   => [
			'id' => 102, 'slug' => 'retreat', 'title' => 'Retreat, three days', 'description' => 'Silent; mornings only.',
			'start_date' => '2027-03-14 00:00:00', 'end_date' => '2027-03-16 00:00:00', 'all_day' => 1,
			'event_timezone' => 'Europe/Warsaw', 'location_type' => 'physical', 'location_detail' => 'Ośrodek', 'country' => 'Poland',
			'online_link' => '', 'source_type' => '', 'course_link' => '',
		],
		'timed_summer_dst'       => [
			'id' => 103, 'slug' => 'council-call', 'title' => 'Council call; budget, reports', 'description' => "Agenda: budget, reports;\nvotes at 17:00\r\nthen close",
			'start_date' => '2027-07-01 16:00:00', 'end_date' => '2027-07-01 17:30:00', 'all_day' => 0,
			'event_timezone' => 'Europe/Warsaw', 'location_type' => 'online', 'location_detail' => '', 'country' => '',
			'online_link' => 'https://zoom.example/j/1', 'source_type' => '', 'course_link' => '',
		],
		'timed_winter_no_end'    => [
			'id' => 104, 'slug' => 'evening-prayer', 'title' => 'Evening prayer', 'description' => '',
			'start_date' => '2027-01-10 17:00:00', 'end_date' => '', 'all_day' => 0,
			'event_timezone' => 'Europe/Warsaw', 'location_type' => 'hybrid', 'location_detail' => 'Hall', 'country' => 'Poland',
			'online_link' => '', 'source_type' => '', 'course_link' => '',
		],
		'course_session'         => [
			'id' => 105, 'slug' => 'ethics-session-2', 'title' => 'Session 2: Ethics', 'description' => 'Read chapter 3.',
			'start_date' => '2027-02-02 18:00:00', 'end_date' => '2027-02-02 19:00:00', 'all_day' => 0,
			'event_timezone' => 'UTC', 'location_type' => 'online', 'location_detail' => '', 'country' => '',
			'online_link' => '', 'source_type' => 'iarf_lms', 'course_link' => 'https://www.example.org/courses/ethics/session-2/',
		],
		'long_title_emoji'       => [
			'id' => 106, 'slug' => 'long-title', 'title' => $long_title, 'description' => 'Short text.',
			'start_date' => '2027-05-05 09:00:00', 'end_date' => '2027-05-05 10:00:00', 'all_day' => 0,
			'event_timezone' => 'UTC', 'location_type' => 'physical', 'location_detail' => 'Garden', 'country' => '',
			'online_link' => '', 'source_type' => '', 'course_link' => '',
		],
		'line_breaks_backslash'  => [
			'id' => 107, 'slug' => 'breaks', 'title' => 'Breaks \\ slash', "description" => "One\r\nTwo\nThree\rFour \\ back, semi; colon:",
			'start_date' => '2027-06-06 08:00:00', 'end_date' => '2027-06-06 09:00:00', 'all_day' => 0,
			'event_timezone' => 'UTC', 'location_type' => 'physical', 'location_detail' => "Hall, 2nd floor;\nNorth wing", 'country' => 'Ireland',
			'online_link' => '', 'source_type' => '', 'course_link' => '',
		],
	],

	'personal_feed' => [
		'all_day_single'         => [
			'start' => '2027-03-14', 'end' => '2027-03-14', 'allDay' => true, 'title' => 'Study day', 'ics_uid' => 'member9@example.org',
			'description' => 'Bring a notebook.', 'location' => 'Room 4, Warsaw', 'action_url' => 'https://www.example.org/event/study-day/',
		],
		'all_day_several_days'   => [
			'start' => '2027-03-14', 'end' => '2027-03-17', 'allDay' => true, 'title' => 'Retreat, three days', 'ics_uid' => 'member10@example.org',
			'description' => 'Silent; mornings only.', 'category' => 'Retreat',
		],
		'timed_summer_dst'       => [
			'start' => '2027-07-01T18:00:00+02:00', 'end' => '2027-07-01T19:30:00+02:00', 'title' => 'Council call; budget, reports',
			'ics_uid' => 'member11@example.org', 'description' => "Agenda: budget, reports;\nvotes at 17:00", 'location' => "Online;\nZoom",
			'url' => 'https://www.example.org/event/council-call/',
		],
		'timed_winter_no_end'    => [
			'start' => '2027-01-10T18:00:00+01:00', 'end' => null, 'title' => 'Evening prayer', 'ics_uid' => 'member12@example.org',
		],
		'repeating_sessions'     => [
			'start' => '2027-03-01T19:00:00+01:00', 'end' => '2027-03-01T20:00:00+01:00', 'title' => 'Weekly study',
			'ics_uid' => 'member13@example.org', 'description' => 'Week one',
		],
		'repeating_next_week'    => [
			'start' => '2027-03-08T19:00:00+01:00', 'end' => '2027-03-08T20:00:00+01:00', 'title' => 'Weekly study',
			'ics_uid' => 'member14@example.org', 'description' => 'Week two',
		],
		'uid_from_item'          => [
			'start' => '2027-04-04T10:00:00+02:00', 'end' => '2027-04-04T11:00:00+02:00', 'title' => 'No stored UID',
			'description' => 'The writer makes the UID.',
		],
		'external_title_only'    => [
			'start' => '2027-05-05T09:00:00+02:00', 'end' => '2027-05-05T10:00:00+02:00', 'title' => 'Internal name',
			'external_title' => 'Public name', 'ics_uid' => 'member15@example.org', 'description' => 'Hidden from the feed.',
			'location' => 'Hall', 'category' => 'Meeting',
		],
		'cancelled_hidden'       => [
			'start' => '2027-06-06T09:00:00+02:00', 'end' => '2027-06-06T10:00:00+02:00', 'title' => 'Withdrawn event',
			'ics_uid' => 'member16@example.org', 'external_hidden' => true,
		],
		'long_text_emoji'        => [
			'start' => '2027-08-08T09:00:00+02:00', 'end' => '2027-08-08T10:00:00+02:00', 'title' => $long_title,
			'ics_uid' => 'member17@example.org', 'description' => "Line one\r\nline two, with; semicolons \\ and emoji 🎵",
			'location' => 'Café &amp; garden, Kraków', 'action_url' => 'https://www.example.org/event/long/', 'category' => 'Worship, music',
		],
	],

	'meeting' => [
		'timed_basic'            => [
			'id' => 201, 'title' => 'Trustees call', 'start_at' => '2027-07-01 16:00:00', 'duration_minutes' => 90,
			'description' => 'Agenda: budget, reports; votes', 'zoom_join_url' => 'https://zoom.us/j/123', 'zoom_passcode' => 'abc',
		],
		'no_description_no_zoom' => [
			'id' => 202, 'title' => 'Quick check', 'start_at' => '2027-01-10 17:00:00', 'duration_minutes' => 30,
			'description' => '', 'zoom_join_url' => '',
		],
		'long_title_emoji'       => [
			'id' => 203, 'title' => $long_title, 'start_at' => '2027-05-05 09:00:00', 'duration_minutes' => 60,
			'description' => "Line one\nline two & more", 'zoom_join_url' => '',
		],
		'lone_cr_and_commas'     => [
			'id' => 204, 'title' => 'Minutes, round two', 'start_at' => '2027-03-14 08:00:00', 'duration_minutes' => 45,
			'description' => "Before\rafter, with; a semicolon", 'zoom_join_url' => '',
		],
		'cancelled_status'       => [
			'id' => 205, 'title' => 'Cancelled meeting', 'start_at' => '2027-06-06 09:00:00', 'duration_minutes' => 60,
			'description' => 'Not held.', 'zoom_join_url' => '', 'status' => 'cancelled',
		],
	],
];
