<?php
/** Native Zoom read schemas and generated route-policy agreement. */
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
$root = dirname(__DIR__);
require $root . '/wp-content/plugins/iarf-network/inc/api/class-admin-zoom-read-controller.php';
$routes = [];
foreach (['read' => IARF_Admin_Zoom_Read_Controller::read_properties(), 'transcript' => IARF_Admin_Zoom_Read_Controller::transcript_properties()] as $kind => $properties) {
    $args = [];
    foreach ($properties as $key => $property) {
        $args[$key] = ['required' => $key === ($kind === 'read' ? 'action' : 'meeting_id'), 'type' => $property['type']];
        foreach (['enum', 'minimum', 'maximum', 'minLength', 'maxLength', 'pattern', 'format'] as $constraint) {
            if (isset($property[$constraint])) $args[$key][$constraint] = $property[$constraint];
        }
    }
    ksort($args);
    $routes[] = ['namespace' => 'iarf/v1', 'path' => '/iarf/v1/admin/zoom/' . $kind, 'methods' => ['GET'], 'callback' => 'IARF_Admin_Zoom_Read_Controller::' . $kind, 'permission_callback' => 'IARF_Admin_Zoom_Read_Controller::can_manage', 'args' => $args];
}
if (in_array('--export', $argv, true)) {
    echo json_encode(['routes' => $routes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit;
}
$inventory = json_decode(file_get_contents($root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($routes as $route) {
    $matches = array_values(array_filter($inventory['routes'], static fn($entry) => $entry['path'] === $route['path'] && $entry['methods'] === ['GET']));
    if (count($matches) !== 1) throw new RuntimeException('Missing or duplicate Zoom read policy: ' . $route['path']);
    $entry = $matches[0];
    foreach (['auth_class' => 'role_capability', 'required_capability' => 'manage_options', 'data_class' => 'administrator', 'cache_policy' => 'no-store', 'rate_policy' => 'administrator-read'] as $key => $expected) {
        if ($entry[$key] !== $expected) throw new RuntimeException('Unsafe Zoom policy: ' . $key);
    }
    if ($entry['schema']['request'] !== $route['args']) throw new RuntimeException('Zoom schema drift: ' . $route['path']);
}
echo "Zoom native schemas and administrator policies match.\n";
