<?php
/**
 * The reviewer and administrator sign-up review routes: their registration, permissions, listings, profile
 * projections, decisions, race answers, no-store headers and the administrator's reviewer list through the real
 * command bus.
 *
 * Run with: php tests/sign_up_review_routes_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/sign-up-review-wordpress.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-sign-up-reviewers.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/moderation/class-report-handlers.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-sign-up-review-service.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/integrations/class-webhook-event-store.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/integrations/class-signed-webhook-framework.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-bus.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-registry.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/api/class-sign-up-review-controller.php';
foreach (['access-context', 'policy-action', 'policy-decision', 'resource-reference', 'policy-kernel', 'frontend-capability-projection'] as $part) {
    require_once dirname(__DIR__) . "/wp-content/plugins/iarf-network/inc/security/class-{$part}.php";
}

if (!function_exists('wp_verify_nonce')) {
    /** The REST nonce check the command bus reads. */
    function wp_verify_nonce($nonce, $action): int|false
    {
        return 'valid-nonce' === $nonce ? 1 : false;
    }
}

$GLOBALS['sur']['visibility_rows'] = [
    (object) ['id' => 201, 'type' => 'wp-textbox', 'meta_key' => '', 'meta_value' => ''],
    (object) ['id' => 202, 'type' => 'textbox', 'meta_key' => 'default_visibility', 'meta_value' => 'public'],
    (object) ['id' => 202, 'type' => 'textbox', 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'allowed'],
    (object) ['id' => 203, 'type' => 'textbox', 'meta_key' => 'default_visibility', 'meta_value' => 'public'],
    (object) ['id' => 203, 'type' => 'textbox', 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'allowed'],
    (object) ['id' => 204, 'type' => 'textbox', 'meta_key' => 'default_visibility', 'meta_value' => 'public'],
    (object) ['id' => 204, 'type' => 'textbox', 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'allowed'],
    (object) ['id' => 205, 'type' => 'textbox', 'meta_key' => 'default_visibility', 'meta_value' => 'public'],
    (object) ['id' => 205, 'type' => 'textbox', 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'allowed'],
    (object) ['id' => 207, 'type' => 'textbox', 'meta_key' => 'default_visibility', 'meta_value' => 'public'],
    (object) ['id' => 207, 'type' => 'textbox', 'meta_key' => 'allow_custom_visibility', 'meta_value' => 'allowed'],
];

$GLOBALS['sur_checks'] = 0;
$GLOBALS['sur_failures'] = 0;

/** Record one check and print the label of a failure. */
function sur_check(bool $condition, string $label): void
{
    $GLOBALS['sur_checks']++;
    if (!$condition) {
        $GLOBALS['sur_failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

/** A request the command bus reads, with JSON parameters and headers, unlike the fixture's small REST request. */
final class SUR_Admin_Request implements ArrayAccess
{
    private array $params;
    private array $json;
    private array $headers;
    private string $route;

    /** Store the route, numbered parameters, JSON body and headers. */
    public function __construct(string $route, array $params = [], array $json = [], array $headers = [])
    {
        $this->route = $route;
        $this->params = $params;
        $this->json = $json;
        $this->headers = $headers;
    }

    /** The matched route. */
    public function get_route(): string
    {
        return $this->route;
    }

    /** One numbered route parameter. */
    public function get_param(string $key)
    {
        return $this->params[$key] ?? null;
    }

    /** The decoded JSON body. */
    public function get_json_params(): array
    {
        return $this->json;
    }

    /** One request header. */
    public function get_header(string $key): ?string
    {
        return $this->headers[$key] ?? null;
    }

    /** Whether a numbered route parameter exists. */
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->params[$offset]);
    }

    /** Read a numbered route parameter. */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->params[$offset] ?? null;
    }

    /** Set a numbered route parameter. */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->params[$offset] = $value;
    }

    /** Remove a numbered route parameter. */
    public function offsetUnset(mixed $offset): void
    {
        unset($this->params[$offset]);
    }
}

/** The event repository the administrator's command bus writes through. */
final class SUR_Command_Repository implements IARF_Webhook_Event_Repository
{
    /** Record a fresh command claim. */
    public function insert_processing(array $row) { return 1; }
    /** Find no earlier command claim. */
    public function find(string $provider, string $event_key) { return null; }
    /** Do not reclaim a command claim. */
    public function reclaim(int $id, int $now, int $lease_before) { return false; }
    /** Finish a command claim. */
    public function finish(int $id, string $state, string $result_json, int $now) { return true; }
    /** Release a command claim. */
    public function release(int $id, int $now) { return true; }
    /** Claim no retry. */
    public function claim_retryable(int $id, int $now) { return false; }
    /** Clean up no claims. */
    public function cleanup(int $before, int $limit) { return 0; }
}

/** Turn a handler result into the response the REST server would hand on, including a wrapped error. */
function sur_response($result): WP_REST_Response
{
    if ($result instanceof WP_Error) {
        return rest_convert_error_to_response($result);
    }
    if ($result instanceof WP_REST_Response && $result->get_data() instanceof WP_Error) {
        return rest_convert_error_to_response($result->get_data());
    }
    if ($result instanceof WP_REST_Response) {
        return $result;
    }
    return new WP_REST_Response($result);
}

/** Call a route handler and apply the controller's no-store filter when the request is a REST request. */
function sur_route_response(IARF_Sign_Up_Review_Controller $controller, $result, $request): WP_REST_Response
{
    $response = sur_response($result);
    if ($request instanceof WP_REST_Request) {
        $response = $controller->set_no_store($response, null, $request);
    }
    return $response;
}

/** The status, code and message of a route answer. */
function sur_answer_triple(WP_REST_Response $response): array
{
    $data = $response->get_data();
    return [
        'status' => $response->get_status(),
        'code' => is_array($data) ? ($data['code'] ?? null) : null,
        'message' => is_array($data) ? ($data['message'] ?? null) : null,
    ];
}

/** The field IDs present in the profile groups a route returned. */
function sur_shown_field_ids(array $groups): array
{
    $ids = [];
    foreach ($groups as $group) {
        foreach ($group['fields'] as $field) {
            $ids[] = (int) $field['id'];
        }
    }
    return $ids;
}

/** The capability holders stored in the stand-in user table, sorted by ID. */
function sur_holders(): array
{
    $ids = [];
    foreach ($GLOBALS['sur']['caps'] as $id => $caps) {
        if (!empty($caps[IARF_Sign_Up_Reviewers::CAPABILITY])) {
            $ids[] = (int) $id;
        }
    }
    sort($ids, SORT_NUMERIC);
    return $ids;
}

/** Headers the administrator's write carries: the REST nonce and a fresh idempotency key. */
function sur_admin_headers(): array
{
    static $sent = 0;
    return [
        'x-wp-nonce' => 'valid-nonce',
        'idempotency-key' => 'sur-admin-write-' . str_pad((string) ++$sent, 4, '0', STR_PAD_LEFT),
    ];
}

/** Install the real administrative command bus for the reviewer list. */
function sur_command_bus(): void
{
    $GLOBALS['iarf_admin_command_bus'] = new IARF_Admin_Command_Bus(
        new IARF_Webhook_Event_Store(new SUR_Command_Repository()),
        new IARF_Admin_Command_Confirmation(str_repeat('x', 32))
    );
    IARF_Admin_Command_Registry::register_defaults($GLOBALS['iarf_admin_command_bus']);
}

/** Route registration and permission checks. */
function sur_test_routes_and_permissions(IARF_Sign_Up_Review_Controller $controller): void
{
    sur_reset();
    $controller->register_routes();
    $expected = [
        'iarf/v1/sign-ups',
        'iarf/v1/sign-ups/(?P<id>\d+)',
        'iarf/v1/sign-ups/(?P<id>\d+)/approve',
        'iarf/v1/sign-ups/(?P<id>\d+)/reject',
        'iarf/v1/admin/sign-up-reviewers',
    ];
    $routes = $GLOBALS['sur']['routes'];
    $registered = array_keys($routes);
    sort($registered);
    $sorted_expected = $expected;
    sort($sorted_expected);
    sur_check($registered === $sorted_expected, 'register_routes stores the five expected route keys');
    $all_have_summary = true;
    foreach ($routes as $definition) {
        foreach ((array) $definition as $endpoint) {
            $all_have_summary = $all_have_summary
                && isset($endpoint['iarf_mcp'])
                && is_array($endpoint['iarf_mcp'])
                && is_string($endpoint['iarf_mcp']['summary'] ?? null)
                && '' !== $endpoint['iarf_mcp']['summary'];
        }
    }
    sur_check($all_have_summary, 'every registered endpoint has an iarf_mcp array with a summary');

    sur_reset();
    sur_add_user(1, ['manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_user(2, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    sur_add_user(3, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'pending']);
    sur_add_user(4, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'suspended']);
    sur_add_user(5, [], ['iarf_approval_status' => 'approved']);
    $GLOBALS['sur']['current'] = 0;
    sur_check(!$controller->can_review(), 'can_review is false for a visitor');
    $GLOBALS['sur']['current'] = 3;
    sur_check(!$controller->can_review(), 'can_review is false for a pending account');
    $GLOBALS['sur']['current'] = 5;
    sur_check(!$controller->can_review(), 'can_review is false for an approved member without the capability');
    $GLOBALS['sur']['current'] = 4;
    sur_check(!$controller->can_review(), 'can_review is false for a suspended reviewer');
    $GLOBALS['sur']['current'] = 2;
    sur_check($controller->can_review(), 'can_review is true for a reviewer');
    $GLOBALS['sur']['current'] = 1;
    sur_check($controller->can_review(), 'can_review is true for an administrator');
}

/** The listing route checks. */
function sur_test_listing(IARF_Sign_Up_Review_Controller $controller): void
{
    sur_reset();
    $GLOBALS['sur']['current'] = 1;
    sur_add_user(1, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    for ($i = 1; $i <= 25; $i++) {
        $meta = [];
        if (1 === $i) {
            $meta['iarf_address_state'] = 'unconfirmed';
        } elseif (2 === $i) {
            $meta['iarf_address_state'] = 'confirmed';
        }
        sur_add_pending(1000 + $i, sprintf('2026-12-%02d 09:00:00', $i), null, null, $meta);
    }
    sur_add_pending(91, '2026-12-01 08:00:00', null, null, ['iarf_registration_incomplete' => '1']);
    sur_add_user(92, ['manage_options'], ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    sur_add_user(93, ['edit_posts'], ['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0']);
    sur_add_pending(94, '2026-12-01 08:00:00');
    $GLOBALS['sur']['posts'][94]['post'] = 1;

    $page_one_request = new WP_REST_Request('/iarf/v1/sign-ups');
    $page_one = sur_route_response($controller, $controller->list_people($page_one_request), $page_one_request);
    $data = $page_one->get_data();
    sur_check(array_keys($data) === ['people', 'total', 'page', 'total_pages'],
        'GET /sign-ups answers people, total, page and total_pages');
    $keys_ok = true;
    foreach ($data['people'] as $person) {
        $keys_ok = $keys_ok && array_keys($person) === ['id', 'name', 'email', 'registered', 'address_state'];
    }
    sur_check($keys_ok, 'every listed person has exactly id, name, email, registered and address_state');
    $states = [];
    foreach ($data['people'] as $person) {
        $states[$person['id']] = $person['address_state'];
    }
    sur_check('unconfirmed' === ($states[1001] ?? null) && 'confirmed' === ($states[1002] ?? null) && '' === ($states[1003] ?? null),
        'address_state is unconfirmed, confirmed or empty from the member meta');
    sur_check(25 === $data['total'] && 2 === $data['total_pages'] && 1 === $data['page'] && 20 === count($data['people']),
        'the listing counts only reachable accounts, twenty people on page one and two pages in all');
    sur_check(array_column($data['people'], 'id') === range(1001, 1020),
        'the longest wait comes first on page one');

    $page_two_request = new WP_REST_Request('/iarf/v1/sign-ups', ['page' => 2]);
    $page_two = sur_route_response($controller, $controller->list_people($page_two_request), $page_two_request);
    $second = $page_two->get_data();
    sur_check(2 === $second['page'] && 25 === $second['total'] && array_column($second['people'], 'id') === range(1021, 1025),
        'page two holds the rest of the waiting accounts');
}

/** The detail route profile projection checks. */
function sur_test_detail(IARF_Sign_Up_Review_Controller $controller): void
{
    sur_reset();
    $GLOBALS['sur']['current'] = 1;
    sur_add_user(1, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    sur_xprofile_group(1, 'About', [
        ['id' => 201, 'name' => 'Public Always', 'type' => 'textbox'],
        ['id' => 202, 'name' => 'Public Choice', 'type' => 'textbox'],
        ['id' => 203, 'name' => 'Loggedin Choice', 'type' => 'textbox'],
        ['id' => 204, 'name' => 'Admin Choice', 'type' => 'textbox'],
        ['id' => 205, 'name' => 'Friends Choice', 'type' => 'textbox'],
        ['id' => 206, 'name' => 'Unknown Choice', 'type' => 'textbox'],
        ['id' => 207, 'name' => 'Empty Choice', 'type' => 'textbox'],
    ]);
    $levels = [202 => 'public', 203 => 'loggedin', 204 => 'adminsonly', 205 => 'friends'];
    sur_add_pending(50, '2026-12-20 09:00:00', null, null, ['bp_xprofile_visibility_levels' => $levels]);
    $GLOBALS['sur']['xprofile_values'][50] = [
        201 => 'Always visible answer',
        202 => 'Public choice answer',
        203 => 'Loggedin choice answer',
        204 => 'SECRET_ADMIN_VALUE',
        205 => 'SECRET_FRIENDS_VALUE',
        206 => 'SECRET_UNKNOWN_VALUE',
        207 => '',
    ];
    $request = new WP_REST_Request('/iarf/v1/sign-ups/50', ['id' => 50]);
    $response = sur_route_response($controller, $controller->get_person($request), $request);
    $data = $response->get_data();
    sur_check(array_keys($data) === ['id', 'name', 'email', 'registered', 'address_state', 'xprofile_groups', 'kept_private'],
        'GET /sign-ups/{id} has the person keys, xprofile_groups and kept_private');
    $encoded = (string) json_encode($data);
    sur_check(!str_contains($encoded, 'SECRET_ADMIN_VALUE') && !str_contains($encoded, 'SECRET_FRIENDS_VALUE')
        && in_array('Admin Choice', $data['kept_private'], true)
        && in_array('Friends Choice', $data['kept_private'], true),
        'adminsonly and friends values appear nowhere, and their field names are listed in kept_private');
    sur_check(!in_array(206, sur_shown_field_ids($data['xprofile_groups']), true)
        && in_array('Unknown Choice', $data['kept_private'], true)
        && !str_contains($encoded, 'SECRET_UNKNOWN_VALUE'),
        'a filled field with no level that can be told is absent and named');
    sur_check(str_contains($encoded, 'Always visible answer') && str_contains($encoded, 'Public choice answer')
        && str_contains($encoded, 'Loggedin choice answer'),
        'public and loggedin fields are shown with their values');
    sur_check(!str_contains($encoded, 'Empty Choice'), 'an empty answer is neither shown nor named');
}

/** Not-found answers, decisions and the race answer on the reviewer routes. */
function sur_test_decisions(IARF_Sign_Up_Review_Controller $controller): void
{
    sur_reset();
    $GLOBALS['sur']['current'] = 1;
    sur_add_user(1, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    sur_add_user(60, [], ['iarf_approval_status' => 'approved']);
    sur_add_user(61, [], ['iarf_approval_status' => 'suspended']);
    sur_add_user(62, ['manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_pending(63);
    $GLOBALS['sur']['posts'][63]['post'] = 1;
    $expected = ['status' => 404, 'code' => 'sign_up_not_found', 'message' => 'This person is not waiting for a decision.'];
    foreach (['approved member' => 60, 'suspended account' => 61, 'administrator' => 62, 'published account' => 63, 'missing account' => 999] as $label => $id) {
        $detail_request = new WP_REST_Request('/iarf/v1/sign-ups/' . $id, ['id' => $id]);
        $approve_request = new WP_REST_Request('/iarf/v1/sign-ups/' . $id . '/approve', ['id' => $id]);
        $reject_request = new WP_REST_Request('/iarf/v1/sign-ups/' . $id . '/reject', ['id' => $id]);
        $detail = sur_answer_triple(sur_route_response($controller, $controller->get_person($detail_request), $detail_request));
        $approve = sur_answer_triple(sur_route_response($controller, $controller->approve($approve_request), $approve_request));
        $reject = sur_answer_triple(sur_route_response($controller, $controller->reject($reject_request), $reject_request));
        sur_check($detail === $approve && $approve === $reject && $detail === $expected,
            "detail, approve and reject answer identically for a {$label}");
    }

    sur_reset();
    $GLOBALS['sur']['current'] = 1;
    sur_add_user(1, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    sur_add_pending(70);
    $approve_request = new WP_REST_Request('/iarf/v1/sign-ups/70/approve', ['id' => 70]);
    $approved = sur_route_response($controller, $controller->approve($approve_request), $approve_request);
    $approved_data = $approved->get_data();
    sur_check(200 === $approved->get_status() && ['success', 'email_sent', 'email_status'] === array_keys($approved_data)
        && true === $approved_data['success'] && is_bool($approved_data['email_sent']) && is_string($approved_data['email_status']),
        'POST approve answers success with the mail fields');
    sur_check('approved' === get_user_meta(70, 'iarf_approval_status', true) && 1 === (int) get_user_meta(70, 'iarf_approved_by', true),
        'POST approve approves the account and records the reviewer');

    sur_reset();
    $GLOBALS['sur']['current'] = 1;
    sur_add_user(1, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    sur_add_pending(71);
    $reject_request = new WP_REST_Request('/iarf/v1/sign-ups/71/reject', ['id' => 71]);
    $rejected = sur_route_response($controller, $controller->reject($reject_request), $reject_request);
    sur_check(200 === $rejected->get_status() && ['success' => true] === $rejected->get_data()
        && in_array(71, $GLOBALS['sur']['deleted'], true) && false === get_userdata(71),
        'POST reject answers success and deletes the account');

    sur_reset();
    $GLOBALS['sur']['current'] = 1;
    sur_add_user(1, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    sur_add_pending(72);
    $GLOBALS['sur']['race'][72] = static function (): void {
        $GLOBALS['sur']['meta'][72]['iarf_approval_status'] = 'approved';
    };
    $race_request = new WP_REST_Request('/iarf/v1/sign-ups/72/approve', ['id' => 72]);
    $decided = sur_route_response($controller, $controller->approve($race_request), $race_request);
    $decided_data = $decided->get_data();
    sur_check(409 === $decided->get_status()
        && 'sign_up_decided' === ($decided_data['code'] ?? null)
        && 'Somebody has already decided about this sign-up.' === ($decided_data['message'] ?? null),
        'a race at route level answers 409 sign_up_decided');
}

/** No-store headers and the administrator's reviewer routes. */
function sur_test_no_store_and_admin(IARF_Sign_Up_Review_Controller $controller): void
{
    sur_reset();
    $success = new WP_REST_Response(['ok' => true], 200);
    $success_request = new WP_REST_Request('/iarf/v1/sign-ups');
    $out = $controller->set_no_store($success, null, $success_request);
    sur_check($out instanceof WP_REST_Response && 'private, no-store, max-age=0' === ($out->headers['Cache-Control'] ?? ''),
        'set_no_store marks a success response private and never cached');

    $error = new WP_Error('sign_up_not_found', 'This person is not waiting for a decision.', ['status' => 404]);
    $error_request = new WP_REST_Request('/iarf/v1/sign-ups/9');
    $out = $controller->set_no_store($error, null, $error_request);
    sur_check($out instanceof WP_REST_Response && 404 === $out->get_status()
        && 'private, no-store, max-age=0' === ($out->headers['Cache-Control'] ?? ''),
        'set_no_store converts an error and marks it private and never cached');

    $GLOBALS['sur']['current'] = 0;
    $refused = !$controller->can_review();
    $refusal = new WP_REST_Response(['code' => 'rest_forbidden', 'message' => 'Sorry, you are not allowed to do that.'], 403);
    $refusal_request = new WP_REST_Request('/iarf/v1/sign-ups/9');
    $out = $controller->set_no_store($refusal, null, $refusal_request);
    sur_check($refused && $out instanceof WP_REST_Response && 403 === $out->get_status()
        && 'private, no-store, max-age=0' === ($out->headers['Cache-Control'] ?? ''),
        'a refusal from can_review is private and never cached');

    sur_reset();
    $GLOBALS['sur']['current'] = 1;
    sur_add_user(1, ['manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_user(2, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    $GLOBALS['sur']['users'][2]['display_name'] = 'Reviewer Two';
    $request = new WP_REST_Request('/iarf/v1/admin/sign-up-reviewers');
    $response = sur_route_response($controller, $controller->get_reviewers($request), $request);
    $data = $response->get_data();
    sur_check(200 === $response->get_status() && array_key_exists('reviewers', $data)
        && 1 === count($data['reviewers'])
        && array_keys($data['reviewers'][0]) === ['id', 'name', 'avatar']
        && 2 === $data['reviewers'][0]['id'] && 'Reviewer Two' === $data['reviewers'][0]['name']
        && 'https://example.test/avatar/2' === $data['reviewers'][0]['avatar'],
        'GET /admin/sign-up-reviewers returns reviewers with id, name and avatar');
    $GLOBALS['sur']['current'] = 2;
    $reviewer_admin = $controller->can_administer();
    $GLOBALS['sur']['current'] = 1;
    sur_check(!$reviewer_admin && $controller->can_administer(),
        'can_administer is false for a reviewer and true for an administrator');

    sur_reset();
    sur_command_bus();
    $GLOBALS['sur']['current'] = 1;
    sur_add_user(1, ['manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_user(2, ['manage_options'], ['iarf_approval_status' => 'approved']);
    sur_add_user(10, [], ['iarf_approval_status' => 'approved']);
    sur_add_user(11, [], ['iarf_approval_status' => 'approved']);
    sur_add_user(12, [], ['iarf_approval_status' => 'approved']);
    sur_add_user(13, [], ['iarf_approval_status' => 'pending']);
    for ($id = 100; $id <= 120; $id++) {
        sur_add_user($id, [], ['iarf_approval_status' => 'approved']);
    }
    $route = '/iarf/v1/admin/sign-up-reviewers';
    $put = static function (array $user_ids) use ($controller, $route): WP_REST_Response {
        $request = new SUR_Admin_Request($route, [], ['user_ids' => $user_ids], sur_admin_headers());
        return sur_response($controller->put_reviewers($request));
    };
    $saved = $put([10, 11, 10]);
    $saved_data = $saved->get_data();
    sur_check(200 === $saved->get_status() && array_keys($saved_data) === ['reviewers']
        && [10, 11] === array_column($saved_data['reviewers'], 'id')
        && [10, 11] === sur_holders(),
        'PUT /admin/sign-up-reviewers saves the list through the command bus, counting a repeated number once');
    $refusals = [
        'an unknown number' => [10, 999],
        'an unapproved account' => [10, 13],
        'an administrator' => [10, 1],
        'more than 20 numbers' => range(100, 120),
    ];
    foreach ($refusals as $label => $list) {
        $before = sur_holders();
        $refused = $put($list);
        sur_check(400 === $refused->get_status() && $before === sur_holders(),
            "a reviewer list with {$label} is refused with 400 and saves nothing");
    }
}

/** The flag the menu goes by says the same as the routes, for everyone. */
function sur_test_menu_flag(IARF_Sign_Up_Review_Controller $controller): void
{
    sur_reset();
    sur_add_user(1, ['manage_options', 'bp_moderate'], ['iarf_approval_status' => 'approved']);
    sur_add_user(2, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'approved']);
    sur_add_user(3, ['bp_moderate'], ['iarf_approval_status' => 'approved']);
    sur_add_user(4, ['iarf_review_sign_ups'], ['iarf_approval_status' => 'suspended']);
    sur_add_user(5, [], ['iarf_approval_status' => 'approved']);
    foreach ([1 => true, 2 => true, 3 => false, 4 => false, 5 => false, 0 => false] as $id => $expected) {
        $GLOBALS['sur']['current'] = $id;
        $flag = IARF_Frontend_Capability_Projection::for_current_user()['actions']['review_sign_ups'];
        sur_check($expected === $flag['allowed'] && $expected === $controller->can_review(), "the menu's flag and the routes agree for account {$id}");
    }
}

$controller = new IARF_Sign_Up_Review_Controller();
sur_test_menu_flag($controller);
sur_test_routes_and_permissions($controller);
sur_test_listing($controller);
sur_test_detail($controller);
sur_test_decisions($controller);
sur_test_no_store_and_admin($controller);

@unlink($GLOBALS['sur_log']);
if ($GLOBALS['sur_failures'] > 0) {
    fwrite(STDERR, "FAIL Sign-up review routes: {$GLOBALS['sur_checks']} checks, {$GLOBALS['sur_failures']} failed\n");
    exit(1);
}
echo "Sign-up review route checks passed ({$GLOBALS['sur_checks']} checks).\n";
