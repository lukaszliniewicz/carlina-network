<?php
/** Exercise the real route fact resolver and deterministic global gate together. */
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
$root = dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/security/';
foreach (['class-policy-action.php', 'class-access-context.php', 'class-resource-reference.php', 'class-policy-decision.php', 'class-service-authentication-context.php', 'class-policy-repository.php', 'class-policy-kernel.php'] as $file) require $root . $file;
function preview_pipeline_assert(bool $ok, string $message): void {
    if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
    $GLOBALS['preview_pipeline_assertions'] = ($GLOBALS['preview_pipeline_assertions'] ?? 0) + 1;
}
$state = ['user' => 9, 'account' => 'approved', 'active' => true, 'published' => false];
$facts = static function(int $id) use (&$state): array {
    return ['id' => $id, 'exists' => in_array($id, [42, 43], true), 'instructor' => false, 'student' => false,
        'draft_preview' => $state['active'] && $id === 42 && $state['user'] === 9,
        'overview_visibility' => $state['published'] ? 'public' : 'relationship',
        'content_visibility' => 'relationship', 'enrollable' => false];
};
$repository = new IARF_Policy_Repository([
    'current_user_id' => static function() use (&$state) { return $state['user']; },
    'account_state' => static function() use (&$state) { return $state['account']; },
    'capabilities' => static fn() => [],
    'course' => $facts,
    'course_by_slug' => static fn(string $slug) => $facts($slug === 'draft-item' ? 42 : 43),
]);
$kernel = new IARF_Policy_Kernel();
$base = ['action' => 'view', 'auth_class' => 'public', 'data_class' => 'public', 'projection' => 'course.public', 'cache_policy' => 'no-store', 'permission_model' => 'public', 'callback' => 'IARF_LMS_API_Controller::get_course', 'resource' => ['type' => 'course', 'resolver' => 'course:id', 'scope' => 'course_overview']];
$resolve = static function(array $entry, array $params) use ($repository, $kernel): array {
    $request = new class($params) {
        public function __construct(private array $params) {}
        public function get_param(string $key) { return $this->params[$key] ?? null; }
    };
    [$actor, $resource] = $repository->resolve($request, $entry);
    return [$kernel->decide($actor, $resource, $entry['action']), $actor, $resource];
};
foreach (['get_course', 'get_media_tracks', 'download_attachment', 'download_syllabus_file'] as $callback) {
    $entry = $base;
    $entry['callback'] = 'IARF_LMS_API_Controller::' . $callback;
    if ($callback !== 'get_course') $entry['resource']['scope'] = 'course_content';
    [$decision, $actor] = $resolve($entry, ['id' => 42, 'view' => 'working_draft']);
    preview_pipeline_assert($decision->is_allowed(), "$callback must permit a real named preview relationship");
    preview_pipeline_assert($decision->cache_policy() === 'no-store', "$callback preview must never be cached");
    preview_pipeline_assert(empty($actor->course_relationship(42)['student']) && empty($actor->course_relationship(42)['instructor']), 'preview cannot create enrollment or instructor relationships');
    [$plain] = $resolve($entry, ['id' => 42]);
    preview_pipeline_assert(!$plain->is_allowed(), "$callback grant cannot grant implicit draft access");
    [$other] = $resolve($entry, ['id' => 43, 'view' => 'working_draft']);
    preview_pipeline_assert(!$other->is_allowed(), "$callback must not inherit another course's grant");
    $state['active'] = false;
    [$revoked] = $resolve($entry, ['id' => 42, 'view' => 'working_draft']);
    preview_pipeline_assert(!$revoked->is_allowed(), "$callback must recheck withdrawn/expired relationship");
    $state['active'] = true;
}
$slug = $base; $slug['resource']['resolver'] = 'course_slug:slug';
[$decision] = $resolve($slug, ['slug' => 'draft-item', 'view' => 'working_draft']);
preview_pipeline_assert($decision->is_allowed(), 'slug and numeric preview routes share the same gate');
foreach (['get_course_activity', 'get_enrollments', 'get_course_languages', 'get_localizations'] as $callback) {
    $entry = $base; $entry['callback'] = 'IARF_LMS_API_Controller::' . $callback; $entry['auth_class'] = 'relationship';
    $entry['resource']['scope'] = 'course_participant';
    [$decision, , $resource] = $resolve($entry, ['id' => 42, 'view' => 'working_draft']);
    preview_pipeline_assert(!$resource->bool_attribute('course_preview_requested'), "$callback must not consume preview intent");
    preview_pipeline_assert(!$decision->is_allowed(), "$callback is outside the preview grant");
}
foreach (['edit', 'delete', 'manage', 'join'] as $action) {
    $entry = $base; $entry['action'] = $action;
    [$decision] = $resolve($entry, ['id' => 42, 'view' => 'working_draft']);
    preview_pipeline_assert(!$decision->is_allowed(), "preview does not permit $action");
}
foreach (['pending', 'suspended'] as $account) {
    $state['account'] = $account;
    [$decision] = $resolve($base, ['id' => 42, 'view' => 'working_draft']);
    preview_pipeline_assert(!$decision->is_allowed(), "$account accounts cannot use preview grants");
}
$state['account'] = 'approved'; $state['published'] = true; $state['active'] = false;
[$denied] = $resolve($base, ['id' => 42, 'view' => 'working_draft']);
preview_pipeline_assert(!$denied->is_allowed(), 'a public published course cannot make an unauthorized explicit preview public');
[$plain] = $resolve($base, ['id' => 42]);
preview_pipeline_assert($plain->is_allowed(), 'ordinary published overview remains public');
$state['user'] = 0; $state['account'] = 'anonymous';
[$preview] = $resolve($base, ['id' => 42, 'view' => 'working_draft']);
[$plain] = $resolve($base, ['id' => 42]);
preview_pipeline_assert(!$preview->is_allowed() && $plain->is_allowed(), 'anonymous published and draft variants cannot alias');
echo 'LMS preview global policy pipeline passed (' . $GLOBALS['preview_pipeline_assertions'] . " assertions).\n";
