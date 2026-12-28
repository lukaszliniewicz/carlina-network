<?php
/** Pure builder regression: ambiguous current registrations cannot be published. */
declare(strict_types=1);
$builder = dirname(__DIR__) . '/ops/build-route-policy-inventory.php';
$route = [
    'namespace' => 'iarf/v1', 'methods' => [ 'GET' ],
    'path' => '/iarf/v1/capture-capabilities',
    'callback' => 'IARF_Capture_Route_Handler::capabilities',
    'permission_callback' => 'IARF_Capture_Route_Handler::check_permission',
    'args' => [],
];
$run = static function ( array $routes ) use ( $builder ): array {
    $input = tempnam(sys_get_temp_dir(), 'iarf-route-duplicate-');
    try {
        file_put_contents($input, json_encode([ 'routes' => $routes ], JSON_THROW_ON_ERROR));
        $process = proc_open([ PHP_BINARY, $builder, $input ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Could not run builder fixture.');
        $output = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        return [ proc_close($process), $output, $error ];
    } finally { unlink($input); }
};
[$status, $output] = $run([$route]);
if ($status !== 0 || count(json_decode($output, true, 512, JSON_THROW_ON_ERROR)['routes']) !== 1) throw new RuntimeException('Single current route must build.');
foreach ([$route, array_replace($route, ['permission_callback' => 'Closure']), array_replace($route, ['args' => ['changed' => ['type' => 'string']]])] as $duplicate) {
    [$status, $output, $error] = $run([$route, $duplicate]);
    if ($status === 0 || $output !== '' || !str_contains($error, 'Duplicate route identity')) throw new RuntimeException('Duplicate identity must fail before producing a policy document.');
}
echo "PASS route-policy builder rejects exact and conflicting duplicate identities.\n";
