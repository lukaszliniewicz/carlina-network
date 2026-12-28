<?php
/**
 * The report routes: their registration and arguments, the permission of each kind of member, the shape of each answer, the
 * no-store header on every answer (refusals included), and the route-policy rows that describe them.
 *
 * Run with: php tests/reports_routes_test.php
 */
declare(strict_types=1);

define('ABSPATH', dirname(__DIR__) . '/');
require_once __DIR__ . '/fixtures/reports-test-world.php';

$GLOBALS['checks'] = 0;
$GLOBALS['failures'] = 0;

function rr_check(bool $ok, string $label): void
{
    $GLOBALS['checks']++;
    if (!$ok) {
        $GLOBALS['failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

const RR_NO_STORE = 'private, no-store, max-age=0';

/** The world with the report routes registered, a member, a moderator of group 5, an administrator and an outsider. */
function rr_scenario(): IARF_Report_Controller
{
    rw_reset();
    rw_user(10, 'Ann Author');
    rw_user(20, 'Dee Reporter');
    rw_user(40, 'Fay Moderator');
    rw_user(41, 'Gil Banned');
    rw_user(42, 'Hue Pending');
    rw_user(50, 'Gus Unapproved');
    rw_unapprove(50);
    rw_user(90, 'Ivy Admin', true);
    rw_group(5, 'Gardeners');
    rw_join(5, 10);
    rw_join(5, 20);
    rw_join(5, 40, 'mod');
    rw_join(5, 41, 'banned');
    rw_join(5, 42, 'pending');
    rw_post(100, 10, 5, '<p>A post</p>');
    IARF_Report_Lifecycle::register_hooks();
    IARF_Report_Mail::register_hooks();
    $controller = new IARF_Report_Controller();
    $controller->register_routes();
    return $controller;
}

/** The registered route for a path under iarf/v1, as the stand-in recorded it. */
function rr_route(string $path): array
{
    foreach ($GLOBALS['rw']['routes'] as $route) {
        if ('/' . ltrim($route['route'], '/') === '/' . ltrim($path, '/')) {
            return $route;
        }
    }
    return [];
}

/** The endpoint of a registered route for one method. */
function rr_endpoint(array $route, string $method): array
{
    foreach ($route['args'] as $endpoint) {
        if ($method === $endpoint['methods']) {
            return $endpoint;
        }
    }
    return [];
}

/** Every answer passes through the no-store filter WordPress runs after a route, as it does on the live site. */
function rr_answer(IARF_Report_Controller $controller, $result, WP_REST_Request $request)
{
    return $controller->set_no_store($result, null, $request);
}

$controller = rr_scenario();

/* ---------------------------------------------------------------- Registration and arguments */

$filed = rr_route('reports');
rr_check(['namespace' => 'iarf/v1'] === ['namespace' => $filed['namespace']], 'routes: the reports routes live in iarf/v1');
$post = rr_endpoint($filed, 'POST');
$get = rr_endpoint($filed, 'GET');
rr_check(IARF_Report_Controller::class === get_class($controller), 'routes: the controller is the report controller');
rr_check(is_array($post['callback']) && 'file' === $post['callback'][1], 'routes: POST /reports is the file callback');
rr_check('can_report' === $post['permission_callback'][1], 'routes: POST /reports is guarded by can_report');
rr_check(is_array($get['callback']) && 'list_cases' === $get['callback'][1] && 'can_handle' === $get['permission_callback'][1], 'routes: GET /reports is list_cases behind can_handle');
rr_check(IARF_Report_Store::KINDS === $post['args']['kind']['enum'], 'routes: the kinds accepted are the three the store knows');
rr_check(IARF_Report_Store::REASONS === $post['args']['reason']['enum'], 'routes: the reasons accepted are the five the store knows');
rr_check(['open', 'closed'] === $get['args']['state']['enum'] && 1 === $get['args']['page']['minimum'], 'routes: the list takes state open or closed, and a page from 1');

$count = rr_route('reports/count');
rr_check('can_handle' === rr_endpoint($count, 'GET')['permission_callback'][1], 'routes: the count is behind can_handle');

$decision = rr_route('reports/(?P<id>\d+)/decision');
$decide = rr_endpoint($decision, 'POST');
rr_check('decide' === $decide['callback'][1] && 'can_handle' === $decide['permission_callback'][1], 'routes: the decision is behind can_handle');
rr_check(['dismiss', 'remove'] === $decide['args']['decision']['enum'], 'routes: the decision is dismiss or remove');
rr_check(true === $decide['args']['latest']['required'] && 'integer' === $decide['args']['latest']['type'], 'routes: a decision says which report was the newest one read');
rr_check(true === $decide['args']['notify']['default'] && '' === $decide['args']['message']['default'], 'routes: notify defaults to true and the message to empty');

rr_check(3 === count($GLOBALS['rw']['routes']), 'routes: three paths are registered (the reports path has both methods)');

/* ---------------------------------------------------------------- Who may do what */

rw_as(0);
rr_check(is_wp_error($controller->can_handle()) && 401 === $controller->can_handle()->get_error_data()['status'], 'permission: an anonymous visitor is asked to sign in to handle reports');
rr_check(is_wp_error($controller->can_report()), 'permission: an anonymous visitor cannot report');

rw_as(20);
rr_check(true === $controller->can_report(), 'permission: an approved member may report');
rr_check(is_wp_error($controller->can_handle()) && 403 === $controller->can_handle()->get_error_data()['status'], 'permission: an ordinary member may not handle reports');

rw_as(50);
rr_check(is_wp_error($controller->can_report()), 'permission: an unapproved member may not report');

rw_as(40);
rr_check(true === $controller->can_handle(), 'permission: a group moderator may handle reports');
rr_check(true === $controller->can_report(), 'permission: a group moderator may report');

rw_as(41);
rr_check(is_wp_error($controller->can_handle()), 'permission: a banned moderator may not handle reports');

rw_as(42);
rr_check(is_wp_error($controller->can_handle()), 'permission: a pending moderator may not handle reports');

rw_as(90);
rr_check(true === $controller->can_handle(), 'permission: an administrator may handle reports');

// The central gate asks user_can(): the capability is projected for the same accounts can_handle() admits, and no others.
$projected = static fn(int $user): array => IARF_Report_Handlers::project_capability([], ['iarf_handle_reports'], [], get_userdata($user));
rr_check(true === ($projected(90)['iarf_handle_reports'] ?? false), 'capability: an administrator is projected the handler capability');
rr_check(true === ($projected(40)['iarf_handle_reports'] ?? false), 'capability: a group moderator is projected the handler capability');
rr_check([] === $projected(20) && [] === $projected(41) && [] === $projected(42) && [] === $projected(50), 'capability: a member, a banned or pending moderator and an unapproved account are not projected it');
rr_check(['read' => true] === IARF_Report_Handlers::project_capability(['read' => true], ['edit_posts'], [], get_userdata(40)), 'capability: other capabilities are left as they were');

// Staff whose role has been taken away lose the page on the next request: the check reads the groups as they are now.
rw_as(40);
rw_db()->update('wp_bp_groups_members', ['is_mod' => 0], ['user_id' => 40]);
rr_check(is_wp_error($controller->can_handle()), 'permission: a demoted moderator loses the page on the next request');

/* ---------------------------------------------------------------- Answers */

$controller = rr_scenario();
rr_scenario_answers($controller);

function rr_scenario_answers(IARF_Report_Controller $controller): void
{
    rw_as(20);
    $request = new WP_REST_Request('POST', '/iarf/v1/reports', ['kind' => 'activity', 'id' => 100, 'reason' => 'spam', 'note' => '']);
    $filed = rr_answer($controller, $controller->file($request), $request);
    rr_check(201 === $filed->get_status() && ['success' => true] === $filed->get_data(), 'answer: a stored report answers 201 with success');
    rr_check(RR_NO_STORE === ($filed->headers['Cache-Control'] ?? ''), 'answer: a stored report carries the no-store header');

    $duplicate = new WP_REST_Request('POST', '/iarf/v1/reports', ['kind' => 'activity', 'id' => 100, 'reason' => 'abuse', 'note' => '']);
    $again = rr_answer($controller, $controller->file($duplicate), $duplicate);
    rr_check(201 === $again->get_status() && 1 === count(rw_reports()), 'answer: a second report while the first is open answers the same and stores nothing');

    $missing = new WP_REST_Request('POST', '/iarf/v1/reports', ['kind' => 'activity', 'id' => 999, 'reason' => 'spam', 'note' => '']);
    $gone = rr_answer($controller, $controller->file($missing), $missing);
    rr_check(404 === $gone->get_status() && RR_NO_STORE === ($gone->headers['Cache-Control'] ?? ''), 'answer: a refusal is a 404 and carries the no-store header too');
    rr_check('report_target_unavailable' === $gone->get_data()['code'], 'answer: the refusal names the one code');

    $bad = new WP_REST_Request('POST', '/iarf/v1/reports', ['kind' => 'activity', 'id' => 100, 'reason' => 'other', 'note' => 'ab']);
    rr_check(400 === rr_answer($controller, $controller->file($bad), $bad)->get_status(), 'answer: a note too short for "other" is a 400');

    rw_as(40);
    $list = new WP_REST_Request('GET', '/iarf/v1/reports', ['state' => 'open', 'page' => 1]);
    $page = rr_answer($controller, $controller->list_cases($list), $list);
    $body = $page->get_data();
    rr_check(['items', 'total', 'page', 'per_page', 'total_pages', 'open_count'] === array_keys($body), 'answer: the list has the page keys the app reads');
    rr_check(1 === $body['total'] && 20 === $body['per_page'] && 1 === $body['total_pages'] && 1 === $body['open_count'], 'answer: the list counts one case in one page of twenty');
    rr_check(RR_NO_STORE === ($page->headers['Cache-Control'] ?? ''), 'answer: the list carries the no-store header');
    $item = $body['items'][0];
    rr_check(['id', 'kind', 'object_id', 'type', 'state', 'words', 'context', 'changed', 'link', 'file', 'group', 'author', 'can_remove', 'reports', 'first_at', 'closed_by', 'closed_at'] === array_keys($item), 'answer: a case has the keys of the contract, in order');
    rr_check(['id', 'reason', 'note', 'at', 'reporter'] === array_keys($item['reports'][0]), 'answer: a report inside a case has the keys of the contract');
    rr_check(null === $item['reports'][0]['reporter'], 'answer: a group moderator is not shown the reporter');
    rr_check('post' === $item['type'] && 'open' === $item['state'] && true === $item['can_remove'], 'answer: a post in the open list can be removed');
    rr_check('/network/activity/100/' === $item['link'] && 5 === $item['group']['id'], 'answer: the case links to the post and names its group');

    $count = rr_answer($controller, $controller->count_open(), new WP_REST_Request('GET', '/iarf/v1/reports/count'));
    rr_check(['open' => 1] === $count->get_data(), 'answer: the count is the number of open cases');
    rr_check(RR_NO_STORE === ($count->headers['Cache-Control'] ?? ''), 'answer: the count carries the no-store header');

    $report_id = (int) rw_reports()[0]['id'];
    $decision = new WP_REST_Request('POST', '/iarf/v1/reports/' . $report_id . '/decision', ['id' => $report_id, 'latest' => $report_id, 'decision' => 'dismiss', 'notify' => true, 'message' => '']);
    rr_check(['success' => true, 'email_sent' => false] === $controller->decide($decision)->get_data(), 'answer: a dismissal answers success');
    $dismissed = rr_answer($controller, $controller->decide($decision), $decision);
    rr_check(409 === $dismissed->get_status() && 'report_closed' === $dismissed->get_data()['code'], 'answer: a decision on a closed case is a 409 report_closed');
    rr_check(RR_NO_STORE === ($dismissed->headers['Cache-Control'] ?? ''), 'answer: a decision carries the no-store header');

    rw_as(20);
    $denied_request = new WP_REST_Request('GET', '/iarf/v1/reports/count');
    $denied = rr_answer($controller, $controller->can_handle(), $denied_request);
    rr_check(403 === $denied->get_status() && RR_NO_STORE === ($denied->headers['Cache-Control'] ?? ''), 'answer: a refusal from the permission check is a 403 with the no-store header');
}

/* ---------------------------------------------------------------- Route policy */

$policy = json_decode((string) file_get_contents(RW_PLUGIN . 'config/route-policy-inventory.json'), true);
rr_check(is_array($policy), 'policy: the inventory is readable JSON');
rr_check('2026-12-31.4' === ($policy['policy_version'] ?? ''), 'policy: the policy version is 2026-12-31.4');
rr_check(658 === ($policy['route_count'] ?? 0) && 658 === count($policy['routes'] ?? []), 'policy: the route count is 658 and the rows agree');

$rows = [];
foreach ($policy['routes'] ?? [] as $row) {
    if (str_starts_with((string) ($row['path'] ?? ''), '/iarf/v1/reports')) {
        $rows[$row['methods'][0] . ' ' . $row['path']] = $row;
    }
}
rr_check(4 === count($rows), 'policy: four rows describe the report routes');
foreach ([
    'POST /iarf/v1/reports' => ['IARF_Report_Controller::file', 'IARF_Report_Controller::can_report', 'member-write'],
    'GET /iarf/v1/reports' => ['IARF_Report_Controller::list_cases', 'IARF_Report_Controller::can_handle', 'administrator-read'],
    'GET /iarf/v1/reports/count' => ['IARF_Report_Controller::count_open', 'IARF_Report_Controller::can_handle', 'administrator-read'],
    'POST /iarf/v1/reports/(?P<id>\d+)/decision' => ['IARF_Report_Controller::decide', 'IARF_Report_Controller::can_handle', 'administrator-write'],
] as $key => [$callback, $permission, $rate]) {
    $row = $rows[$key] ?? [];
    rr_check(($row['callback'] ?? '') === $callback, "policy: {$key} names its callback");
    rr_check(($row['permission_callback'] ?? '') === $permission, "policy: {$key} names its permission callback");
    rr_check(($row['rate_policy'] ?? '') === $rate, "policy: {$key} has the {$rate} rate policy");
    rr_check(($row['cache_policy'] ?? '') === 'no-store' && ($row['data_class'] ?? '') === 'private', "policy: {$key} is private and never cached");
    rr_check(false === ($row['public_mutation'] ?? true), "policy: {$key} is not a public mutation");
}
$handle = $rows['GET /iarf/v1/reports'] ?? [];
rr_check('iarf_handle_reports' === ($handle['required_capability'] ?? ''), 'policy: the report page is gated by the iarf_handle_reports capability');
rr_check('role_capability' === ($handle['auth_class'] ?? ''), 'policy: the report page is authorised by a role capability');

// Every route the controller registers has a row: a fresh generation cannot leave one out.
foreach ($GLOBALS['rw']['routes'] as $route) {
    foreach ($route['args'] as $endpoint) {
        $key = $endpoint['methods'] . ' /' . $route['namespace'] . $route['route'];
        rr_check(isset($rows[$key]), "policy: the registered {$key} has a row");
    }
}

fwrite(STDOUT, "reports_routes_test: {$GLOBALS['checks']} checks, {$GLOBALS['failures']} failed\n");
exit($GLOBALS['failures'] > 0 ? 1 : 0);
