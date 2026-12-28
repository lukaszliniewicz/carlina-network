<?php
/**
 * The first-steps routes and the administrator's new-member group routes: their shapes, who may call each, what a refusal
 * answers, that every answer is private and never cached, and that a refused write saves nothing. The controller runs for
 * real, and the administrative write goes through the real command bus, so its validation and capability check run too.
 *
 * Run with: php tests/first_steps_routes_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/first-steps-wordpress.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-new-member-groups.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/integrations/class-webhook-event-store.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/integrations/class-signed-webhook-framework.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-bus.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-registry.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/api/class-first-steps-controller.php';

$GLOBALS['fsr_checks'] = 0;
$GLOBALS['fsr_failures'] = 0;
$GLOBALS['rest_routes'] = [];
$GLOBALS['fsr_log'] = tempnam(sys_get_temp_dir(), 'fsr-log-');
ini_set('error_log', $GLOBALS['fsr_log']);

final class FSR_Repository implements IARF_Webhook_Event_Repository
{
    public function insert_processing(array $row) { return 1; }
    public function find(string $provider, string $event_key) { return null; }
    public function reclaim(int $id, int $now, int $lease_before) { return false; }
    public function finish(int $id, string $state, string $result_json, int $now) { return true; }
    public function release(int $id, int $now) { return true; }
    public function claim_retryable(int $id, int $now) { return false; }
    public function cleanup(int $before, int $limit) { return 0; }
}

class WP_REST_Response
{
    public array $headers = [];
    public mixed $data;
    public int $status;

    public function __construct($data = null, int $status = 200)
    {
        $this->data = $data;
        $this->status = $status;
    }

    public function header(string $key, $value): void
    {
        $this->headers[$key] = $value;
    }

    public function get_data(): mixed
    {
        return $this->data;
    }

    public function get_status(): int
    {
        return $this->status;
    }
}

class WP_REST_Request
{
    private string $route;
    private array $params;
    private array $json;
    private array $headers;

    public function __construct(string $route, array $params = [], array $json = [], array $headers = [])
    {
        $this->route = $route;
        $this->params = $params;
        $this->json = $json;
        $this->headers = $headers;
    }

    public function get_route(): string
    {
        return $this->route;
    }

    public function get_param(string $key): mixed
    {
        return $this->params[$key] ?? null;
    }

    public function get_json_params(): array
    {
        return $this->json;
    }

    public function get_header(string $key): ?string
    {
        return $this->headers[$key] ?? null;
    }
}

function register_rest_route($namespace, $route, $args = [], $override = false): bool
{
    $GLOBALS['rest_routes'][] = ['route' => '/' . trim($namespace, '/') . $route, 'endpoints' => $args];
    return true;
}

function rest_ensure_response($response)
{
    if ($response instanceof WP_REST_Response || is_wp_error($response)) {
        return $response;
    }
    return new WP_REST_Response($response);
}

function rest_convert_error_to_response($error): WP_REST_Response
{
    $data = $error->get_error_data();
    return new WP_REST_Response(['code' => $error->get_error_code(), 'message' => $error->get_error_message()], (int) ($data['status'] ?? 500));
}

function wp_verify_nonce($nonce, $action): int|false
{
    return 'valid-nonce' === $nonce ? 1 : false;
}

function fsr_check(bool $condition, string $label): void
{
    $GLOBALS['fsr_checks']++;
    if (!$condition) {
        $GLOBALS['fsr_failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

/** The response the way WordPress hands it on: the handler's answer, then the rest_post_dispatch filter. */
function fsr_serve(IARF_First_Steps_Controller $controller, callable $handler, WP_REST_Request $request): object
{
    $response = $handler($request);
    return $controller->set_no_store($response, null, $request);
}

function fsr_member(int $id, array $meta = []): void
{
    fs_user($id, $meta);
    $GLOBALS['fs']['meta'][$id]['iarf_approval_status'] = 'approved';
    $GLOBALS['fs']['meta'][$id]['iarf_approved_at'] = gmdate('Y-m-d H:i:s', time() - 3600);
}

function fsr_bus(): void
{
    $GLOBALS['iarf_admin_command_bus'] = new IARF_Admin_Command_Bus(
        new IARF_Webhook_Event_Store(new FSR_Repository()),
        new IARF_Admin_Command_Confirmation(str_repeat('x', 32))
    );
    IARF_Admin_Command_Registry::register_defaults($GLOBALS['iarf_admin_command_bus']);
}

function fsr_test_routes(IARF_First_Steps_Controller $controller): void
{
    fs_reset();
    $controller->register_routes();
    $found = [];
    foreach ($GLOBALS['rest_routes'] as $route) {
        foreach ($route['endpoints'] as $endpoint) {
            $found[$route['route'] . ' ' . $endpoint['methods']] = $endpoint;
        }
    }
    $expected = ['/iarf/v1/members/me/first-steps GET', '/iarf/v1/members/me/first-steps POST', '/iarf/v1/admin/new-member-groups GET', '/iarf/v1/admin/new-member-groups PUT'];
    fsr_check(array_keys($found) === $expected, 'the four routes are registered, in the member and administrator groups');
    fsr_check(array_key_exists('/iarf/v1/members/me/first-steps GET', $found)
        && $found['/iarf/v1/members/me/first-steps GET']['permission_callback'] === [$controller, 'can_use'], 'the member reads are guarded by the approved-account check');
    fsr_check($found['/iarf/v1/admin/new-member-groups PUT']['permission_callback'] === [$controller, 'can_administer'], 'the administrator writes are guarded by manage_options');
    fsr_check(['email', 'all'] === $found['/iarf/v1/members/me/first-steps POST']['args']['done']['enum'], 'the step is one of two values');
    $group_args = $found['/iarf/v1/admin/new-member-groups PUT']['args']['group_ids'];
    fsr_check('array' === $group_args['type'] && true === $group_args['required'] && 20 === $group_args['maxItems'], 'the group list is required and at most 20');
    fsr_check(4 === count(array_filter($found, static fn(array $endpoint): bool => is_string($endpoint['iarf_mcp']['summary'] ?? null) && '' !== $endpoint['iarf_mcp']['summary']))
        , 'every route has an iarf_mcp summary');
    fsr_check(in_array([$controller, 'set_no_store'], $GLOBALS['fs']['hooks']['rest_post_dispatch'][10] ? array_column($GLOBALS['fs']['hooks']['rest_post_dispatch'][10], 0) : [], true), 'the no-store filter is attached');
}

function fsr_test_permissions(IARF_First_Steps_Controller $controller): void
{
    fs_reset();
    fs_user(1, [], ['manage_options']);
    $GLOBALS['fs']['meta'][1]['iarf_approval_status'] = 'approved';
    fs_user(2, ['iarf_approval_status' => 'pending']);
    fsr_member(12);

    $GLOBALS['fs']['current'] = 0;
    fsr_check(!$controller->can_use() && !$controller->can_administer(), 'a visitor may use neither the first steps nor the administrator routes');
    $GLOBALS['fs']['current'] = 2;
    fsr_check(!$controller->can_use() && !$controller->can_administer(), 'a pending account may use neither');
    $GLOBALS['fs']['current'] = 12;
    fsr_check($controller->can_use() && !$controller->can_administer(), 'an approved member may use the first steps but not the administrator routes');
    $GLOBALS['fs']['current'] = 1;
    fsr_check($controller->can_use() && $controller->can_administer(), 'an administrator may use both');
}

function fsr_test_member_routes(IARF_First_Steps_Controller $controller): void
{
    fs_reset();
    fs_group(19, 'Test', 'public', 'test');
    fsr_member(12, ['iarf_registration_incomplete' => '0']);
    $GLOBALS['fs']['current'] = 12;
    update_option(IARF_New_Member_Groups::OPTION, [19], false);
    IARF_New_Member_Groups::welcome(12);

    $get = new WP_REST_Request('/iarf/v1/members/me/first-steps');
    $response = fsr_serve($controller, [$controller, 'get_steps'], $get);
    $data = $response->get_data();
    fsr_check(array_keys($data) === ['show', 'photo', 'groups', 'email'], 'the first steps have the four parts, in order');
    fsr_check(true === $data['show'] && false === $data['photo'], 'a new member with no photo sees the first steps');
    fsr_check([['id' => 19, 'name' => 'Test', 'link' => '/network/groups/test']] === $data['groups']['joined'], 'the groups joined at approval are named with their links');
    fsr_check(['done' => false, 'frequency' => 'immediate'] === ['done' => $data['email']['done'], 'frequency' => $data['email']['frequency']], 'the mail step is not done and the frequency is the default');
    fsr_check('private, no-store, max-age=0' === ($response->headers['Cache-Control'] ?? ''), 'the first steps are private and never cached');

    $before = get_user_meta(12, IARF_New_Member_Groups::META, true);
    $refused = fsr_serve($controller, [$controller, 'post_step'], new WP_REST_Request('/iarf/v1/members/me/first-steps', ['done' => 'photo']));
    fsr_check($refused->get_status() === 503 && 'first_steps_unavailable' === $refused->get_data()['code'], 'a step that is not one of the two is refused with 503');
    fsr_check($before === get_user_meta(12, IARF_New_Member_Groups::META, true), 'a refused step saves nothing');
    fsr_check('private, no-store, max-age=0' === ($refused->headers['Cache-Control'] ?? ''), 'a refusal is private and never cached too');

    $done = fsr_serve($controller, [$controller, 'post_step'], new WP_REST_Request('/iarf/v1/members/me/first-steps', ['done' => 'email']));
    fsr_check(200 === $done->get_status() && true === $done->get_data()['email']['done'], 'marking the mail step answers with the first steps');
    fsr_check([19] === array_column($done->get_data()['groups']['joined'], 'id'), 'marking a step keeps the joined groups');

    $hidden = fsr_serve($controller, [$controller, 'post_step'], new WP_REST_Request('/iarf/v1/members/me/first-steps', ['done' => 'all']));
    fsr_check(false === $hidden->get_data()['show'], 'hiding the first steps takes them away');
}

/** The headers an administrator's write carries: the REST nonce and a key of its own, as the command bus requires. */
function fsr_admin_headers(): array
{
    static $sent = 0;
    return ['x-wp-nonce' => 'valid-nonce', 'idempotency-key' => 'fsr-admin-write-' . str_pad((string) ++$sent, 4, '0', STR_PAD_LEFT)];
}

function fsr_test_administrator_routes(IARF_First_Steps_Controller $controller): void
{
    fs_reset();
    fsr_bus();
    fs_group(19, 'Test', 'public', 'test');
    fs_group(4, 'Second', 'private', 'second');
    fs_group(7, 'Hidden', 'hidden', 'hidden');
    fs_user(1, [], ['manage_options']);
    $GLOBALS['fs']['meta'][1]['iarf_approval_status'] = 'approved';
    $GLOBALS['fs']['current'] = 1;

    $get = fsr_serve($controller, [$controller, 'get_admin'], new WP_REST_Request('/iarf/v1/admin/new-member-groups'));
    fsr_check([] === $get->get_data()['chosen'] && 3 === count($get->get_data()['groups']), 'the administrator reads the list and every group, hidden ones too');
    fsr_check('private, no-store, max-age=0' === ($get->headers['Cache-Control'] ?? ''), 'the administrator read is private and never cached');

    $saved = fsr_serve($controller, [$controller, 'put_admin'], new WP_REST_Request('/iarf/v1/admin/new-member-groups', [], ['group_ids' => [19, 4, 19]], fsr_admin_headers()));
    fsr_check(200 === $saved->get_status() && [19, 4] === $saved->get_data()['chosen'], 'a list is saved in the order given, a repeated number counted once');
    fsr_check([19, 4] === get_option(IARF_New_Member_Groups::OPTION), 'the saved list is what the option holds');

    $cases = [
        'an unknown group' => [['group_ids' => [19, 999]], 400],
        'more than 20 groups' => [['group_ids' => range(1, 21)], 400],
        'a word for a number' => [['group_ids' => [19, 'four']], 400],
        'an extra key' => [['group_ids' => [19], 'feed_image_style' => 'half'], 400],
        'no list at all' => [[], 400],
    ];
    foreach ($cases as $label => [$json, $status]) {
        $refused = fsr_serve($controller, [$controller, 'put_admin'], new WP_REST_Request('/iarf/v1/admin/new-member-groups', [], $json, fsr_admin_headers()));
        fsr_check(is_object($refused) && $refused->get_status() === $status, "a list with {$label} is refused with {$status}");
        fsr_check([19, 4] === get_option(IARF_New_Member_Groups::OPTION), "a list with {$label} saves nothing");
    }

    $digits = fsr_serve($controller, [$controller, 'put_admin'], new WP_REST_Request('/iarf/v1/admin/new-member-groups', [], ['group_ids' => ['7']], fsr_admin_headers()));
    fsr_check(200 === $digits->get_status() && [7] === get_option(IARF_New_Member_Groups::OPTION), 'a number sent as text is read as a number');

    $no_nonce = fsr_serve($controller, [$controller, 'put_admin'], new WP_REST_Request('/iarf/v1/admin/new-member-groups', [], ['group_ids' => [19]], ['idempotency-key' => 'fsr-admin-no-nonce-0001']));
    fsr_check(403 === $no_nonce->get_status() && [7] === get_option(IARF_New_Member_Groups::OPTION), 'a write without the REST nonce is refused and saves nothing');

    $GLOBALS['fs']['current'] = 12;
    fsr_member(12);
    $member_write = fsr_serve($controller, [$controller, 'put_admin'], new WP_REST_Request('/iarf/v1/admin/new-member-groups', [], ['group_ids' => [19]], fsr_admin_headers()));
    fsr_check(403 === $member_write->get_status() && [7] === get_option(IARF_New_Member_Groups::OPTION), 'a member cannot change the list through the command bus either');
    fsr_check('private, no-store, max-age=0' === ($member_write->headers['Cache-Control'] ?? ''), 'a refused administrator write is private and never cached');
}

$controller = new IARF_First_Steps_Controller();
fsr_test_routes($controller);
fsr_test_permissions($controller);
fsr_test_member_routes($controller);
fsr_test_administrator_routes($controller);

@unlink($GLOBALS['fsr_log']);
if ($GLOBALS['fsr_failures'] > 0) {
    fwrite(STDERR, "FAIL First steps routes: {$GLOBALS['fsr_checks']} checks, {$GLOBALS['fsr_failures']} failed\n");
    exit(1);
}
echo "PASS First steps routes: {$GLOBALS['fsr_checks']} checks\n";
