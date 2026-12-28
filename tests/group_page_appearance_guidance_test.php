<?php
// Exercise the actual MCP resource registry and read handler in a fresh process.
define('ABSPATH', __DIR__);
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/class-mcp-server.php';
$reflection = new ReflectionClass('IARF_MCP_Server');
$read = $reflection->getMethod('read_resource');
$result = $read->invoke(null, ['uri' => 'iarf://groups/page-appearance-guidance']);
$text = $result['contents'][0]['text'] ?? '';
foreach (['--iarf-appearance-surface', 'data-iarf-mode', 'expected_revision', 'opaque-origin', 'prefers-color-scheme', 'published page', 'iarf-appearance-change'] as $needle) {
    if (!str_contains($text, $needle)) { throw new RuntimeException('Missing contract: ' . $needle); }
}
$list = $reflection->getMethod('resource_definitions')->invoke(null);
// The MCP handler wraps the resource list in its response envelope.
$resources = $list['resources'] ?? $list;
if (!in_array('iarf://groups/page-appearance-guidance', array_column($resources, 'uri'), true)) {
    throw new RuntimeException('Appearance guidance is not discoverable');
}
echo "Group page appearance guidance passed.\n";
