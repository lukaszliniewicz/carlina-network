<?php
/**
 * The attendance register's routes and who may call them: the route table as the source declares it, the permission gate
 * on each operation for every role, the course taken from the URL and not from the body or the query, the status codes,
 * the answers the browser may keep, the browser events that may not carry attendance, and the MCP servers, which do not
 * name the register routes. The service rules are in tests/session_register_test.php.
 *
 * WP_REST_Server is not part of the harness. The route table is therefore read from its source, and each callback it
 * names is called the way the server calls it: the permission callback first, then the callback only when it allows.
 *
 * Run from the repository root: php tests/session_register_routes_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/session-register-harness.php';

$plugin = dirname(__DIR__) . '/wp-content/plugins/iarf-network';

/** Calls a route as the REST server does: the permission callback first, the callback only when it returns true. */
function sr_route_call(IARF_LMS_Session_Register_Controller $controller, string $callback, WP_REST_Request $request)
{
    $allowed = $controller->can_take($request);
    if (true !== $allowed) {
        return $allowed;
    }

    return $controller->{$callback}($request);
}

const SR_ROUTE_MARKS = [['user_id' => 11, 'present' => true]];

// 1. The route table, as the source declares it.
$routes = (string) file_get_contents($plugin . '/inc/lms/api/routes.php');
$start = strpos($routes, "register_rest_route(\$ns, '/courses/(?P<id>\\d+)/management/registers', [");
$second = false === $start ? false : strpos($routes, 'register_rest_route(', $start + 1);
$after = false === $second ? false : strpos($routes, 'register_rest_route(', $second + 1);
$block = (false === $start || false === $after) ? '' : substr($routes, $start, $after - $start);

sr_check(str_contains($routes, "\$ns = 'iarf-lms/v1';"), 'the register routes are declared in the iarf-lms/v1 namespace');
sr_check(1 === substr_count($routes, '$session_register_controller = new IARF_LMS_Session_Register_Controller();'), 'the route table builds one register controller');
sr_check(2 === substr_count($block, 'register_rest_route('), 'the route table declares the two register routes together, with nothing between them');
sr_check(str_contains($block, "'/courses/(?P<id>\\d+)/management/registers'") && str_contains($block, "'/courses/(?P<id>\\d+)/management/registers/(?P<session_id>\\d+)'"), 'the register routes sit under the course in the path, with the session as the last segment');
sr_check(4 === substr_count($block, "'permission_callback' => [\$session_register_controller, 'can_take']"), 'every register operation is gated by the controller\'s can_take');
foreach (['list_registers', 'get_register', 'save_register', 'delete_register'] as $method) {
    sr_check(1 === substr_count($block, "'callback' => [\$session_register_controller, '{$method}']"), "the route table calls {$method}");
}
sr_check(2 === substr_count($block, "'methods' => 'GET'") && 1 === substr_count($block, "'methods' => 'PUT'") && 1 === substr_count($block, "'methods' => 'DELETE'"), 'the register routes accept GET, PUT and DELETE, and nothing else');
sr_check(1 === substr_count($block, "'minItems' => 1,") && 1 === substr_count($block, "'maxItems' => 1000,") && 1 === substr_count($block, "'maximum' => 1440,"), 'the marks of a save are bounded: one to 1000 people, and at most 1440 minutes each');

// 2. Every role on every operation. The gate decides first; a refused role stores nothing.
$roles = [
    'the site administrator' => [1, true],
    'the course manager' => [2, true],
    'the instructor' => [3, true],
    'the teaching assistant' => [4, true],
    'the grader' => [5, true],
    'the analyst' => [6, false],
    'an enrolled participant' => [11, false],
    'a visitor who is not enrolled' => [99, false],
];
foreach ($roles as $label => [$user_id, $allowed]) {
    sr_scenario();
    sr_set_now('2030-01-10 17:00:00');
    $GLOBALS['sr']['current_user'] = $user_id;
    $controller = new IARF_LMS_Session_Register_Controller(sr_service());
    $before = sr_fingerprint();
    $operations = [
        'list' => ['list_registers', sr_request(100)],
        'read' => ['get_register', sr_request(100, 1001)],
        'save' => ['save_register', sr_request(100, 1001, [], ['revision' => 0, 'marks' => SR_ROUTE_MARKS])],
        'delete' => ['delete_register', sr_request(100, 1001, ['revision' => strtotime('2030-01-10 17:00:00 UTC')])],
    ];
    foreach ($operations as $name => [$callback, $request]) {
        $result = sr_route_call($controller, $callback, $request);
        if ($allowed) {
            sr_check(!is_wp_error($result), "{$label} may {$name} the register");
        } else {
            sr_check('register_forbidden' === sr_error_code($result) && 403 === sr_error_status($result), "{$label} is refused the register on {$name}, with 403 register_forbidden");
        }
    }
    if ($allowed) {
        sr_check(null === sr_register(1001) && array() === $GLOBALS['wpdb']->get_results('SELECT id FROM wp_iarf_lms_register_marks', ARRAY_A), "{$label} takes the register through to its deletion, which removes it and its marks");
    } else {
        sr_check($before === sr_fingerprint(), "{$label}'s refused calls store nothing");
    }
}

// 2b. The gate needs both flags. Staff with only one of them are refused, and staff with both are admitted, so the test is not
//     satisfied by a gate that refuses everyone.
foreach ([
    'a grader without identity access' => [7, 1, 0, false],
    'a viewer of participant identities without grading' => [8, 0, 1, false],
    'a grader with both flags' => [9, 1, 1, true],
] as $label => [$user_id, $grade, $identity, $allowed]) {
    sr_scenario();
    sr_set_now('2030-01-10 17:00:00');
    sr_insert('wp_users', ['ID' => $user_id, 'display_name' => "Staff {$user_id}", 'user_email' => "user{$user_id}@example.test", 'user_nicename' => "user-{$user_id}"]);
    sr_insert('wp_iarf_lms_course_staff', ['course_id' => 100, 'user_id' => $user_id, 'role' => 'grader', 'status' => 'active', 'can_grade_assessments' => $grade, 'can_view_participant_identity' => $identity]);
    $GLOBALS['sr']['current_user'] = $user_id;
    $controller = new IARF_LMS_Session_Register_Controller(sr_service());
    $listed_by_staff = sr_route_call($controller, 'list_registers', sr_request(100));
    if ($allowed) {
        sr_check(!is_wp_error($listed_by_staff), "{$label} may list the register");
    } else {
        sr_check('register_forbidden' === sr_error_code($listed_by_staff) && 403 === sr_error_status($listed_by_staff), "{$label} is refused the register");
    }
}

// 3. Answers: the browser keeps none of them.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
$GLOBALS['sr']['current_user'] = 1;
$controller = new IARF_LMS_Session_Register_Controller(sr_service());
$listed = sr_route_call($controller, 'list_registers', sr_request(100));
sr_check($listed instanceof WP_REST_Response && 'no-store, private' === ($listed->get_headers()['Cache-Control'] ?? ''), 'a register answer tells the browser and any cache to keep nothing');

// 4. The course comes from the URL. A body or a query string that names another course changes nothing.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
$GLOBALS['sr']['current_user'] = 1;
$controller = new IARF_LMS_Session_Register_Controller(sr_service());
$saved = sr_route_call($controller, 'save_register', sr_request(100, 1001, [], ['id' => 999, 'revision' => 0, 'marks' => SR_ROUTE_MARKS]));
sr_check(!is_wp_error($saved) && null !== sr_register(1001), 'a save with course 999 in its body is made in course 100, the course of the URL');
$deleted = sr_route_call($controller, 'delete_register', sr_request(100, 1001, ['id' => 999, 'revision' => sr_revision(1001)]));
sr_check(!is_wp_error($deleted) && null === sr_register(1001), 'a delete with course 999 in its query string is made in course 100, the course of the URL');
$missing = sr_route_call($controller, 'save_register', sr_request(999, 1001, [], ['id' => 100, 'revision' => 0, 'marks' => SR_ROUTE_MARKS]));
sr_check('course_not_found' === sr_error_code($missing) && 404 === sr_error_status($missing), 'a course that does not exist answers 404, even when the body names a course that does');

// 5. The status codes the gate and the operations answer with.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
$GLOBALS['sr']['current_user'] = 1;
$controller = new IARF_LMS_Session_Register_Controller(sr_service());
$GLOBALS['sr']['options']['iarf_lms_learning_rollups_enabled'] = '0';
$off = sr_route_call($controller, 'list_registers', sr_request(100));
sr_check('learning_rollups_disabled' === sr_error_code($off) && 503 === sr_error_status($off), 'with learning analytics off, every register operation answers 503 learning_rollups_disabled');

sr_scenario();
sr_set_now('2030-01-10 17:00:00');
$GLOBALS['sr']['current_user'] = 1;
$controller = new IARF_LMS_Session_Register_Controller(sr_service());
$no_session = sr_route_call($controller, 'get_register', sr_request(100, 9999));
sr_check('session_not_found' === sr_error_code($no_session) && 404 === sr_error_status($no_session), 'a session that is not in the course answers 404 session_not_found');
$no_revision = sr_route_call($controller, 'delete_register', sr_request(100, 1001));
sr_check('rest_invalid_param' === sr_error_code($no_revision) && 400 === sr_error_status($no_revision), 'a delete without a revision answers 400 rest_invalid_param, and deletes nothing');
$stale = sr_route_call($controller, 'save_register', sr_request(100, 1001, [], ['revision' => 5, 'marks' => SR_ROUTE_MARKS]));
sr_check('register_changed' === sr_error_code($stale) && 409 === sr_error_status($stale), 'a save at a revision the register never had answers 409 register_changed');

// A register the database cannot read is an error with a sentence, not an empty list and not a crash.
$GLOBALS['wpdb']->query('ALTER TABLE wp_iarf_lms_registers RENAME TO wp_iarf_lms_registers_moved');
foreach (['list_registers' => sr_request(100), 'get_register' => sr_request(100, 1001)] as $callback => $request) {
    $unread = sr_route_call($controller, $callback, $request);
    sr_check('register_unavailable' === sr_error_code($unread) && 500 === sr_error_status($unread), "{$callback} answers 500 register_unavailable when the registers cannot be read");
}
$GLOBALS['wpdb']->query('ALTER TABLE wp_iarf_lms_registers_moved RENAME TO wp_iarf_lms_registers');

// 6. The browser may not send attendance. A plain event is accepted, so the refusal is the event type and not the envelope.
sr_scenario();
$GLOBALS['sr']['options']['iarf_lms_learning_events_enabled'] = '1';
$event_service = new IARF_LMS_Learning_Event_Service();
$occurred_at = gmdate('Y-m-d\TH:i:s\Z'); // the event service checks the time against the real clock
$envelope = ['event_uuid' => '11111111-1111-4111-8111-111111111111', 'session_uuid' => '22222222-2222-4222-8222-222222222222', 'event_version' => 1, 'occurred_at' => $occurred_at];
$refused = $event_service->ingest(100, 11, [$envelope + ['event_type' => 'attendance_verified', 'sequence_no' => 1]]);
sr_check(array() === $refused['accepted'] && 'invalid_learning_event_type' === ($refused['rejected'][0]['code'] ?? ''), 'a learner cannot send attendance_verified: the event is refused as an unknown type');
$accepted = $event_service->ingest(100, 11, [$envelope + ['event_uuid' => '33333333-3333-4333-8333-333333333333', 'event_type' => 'player_ready', 'sequence_no' => 1]]);
sr_check(1 === count($accepted['accepted']), 'a player_ready event from the same learner is accepted, so the refusal above is specific to the event type');

// 7. The MCP servers do not name the register routes, so they cannot reach them.
$mcp_files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin . '/inc', FilesystemIterator::SKIP_DOTS)) as $file) {
    if (str_contains($file->getPathname(), 'mcp') && 'php' === $file->getExtension()) {
        $mcp_files[] = $file->getPathname();
    }
}
$named = 0;
foreach ($mcp_files as $file) {
    $named += substr_count((string) file_get_contents($file), 'registers');
}
sr_check(count($mcp_files) > 0 && 0 === $named, 'no MCP server file under inc/ names the register routes, so the MCP servers cannot reach them');

sr_finish('session register routes');
