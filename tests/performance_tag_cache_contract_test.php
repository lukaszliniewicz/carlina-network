<?php

declare(strict_types=1);

$root = dirname(__DIR__);

$files = [
    'service' => 'wp-content/plugins/iarf-network/inc/services/class-activity-service.php',
    'controller' => 'wp-content/plugins/iarf-network/inc/api/class-activity-controller.php',
];

$contents = [];
foreach ($files as $key => $file) {
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file);
    $contents[$key] = is_file($path) ? file_get_contents($path) : false;

    if ($contents[$key] === false) {
        fwrite(STDERR, "Cannot read {$file}\n");
        exit(1);
    }
}

$topicEndpoints = file_get_contents(
    $root . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-topic-endpoints.php'
);
if ( false === $topicEndpoints ) {
    fwrite(STDERR, "Cannot read Activity topic endpoints\n");
    exit(1);
}
$contents['service'] .= "\n" . $topicEndpoints;

$checks = [
    'activity service defines tag cache key' => [
        'source' => 'service',
        'pattern' => '/private\s+const\s+ACTIVITY_TAGS_CACHE_KEY/',
    ],
    'activity service reads tag list transient' => [
        'source' => 'service',
        'pattern' => '/get_transient\s*\(\s*self::ACTIVITY_TAGS_CACHE_KEY\s*\)/',
    ],
    'activity service stores tag list transient' => [
        'source' => 'service',
        'pattern' => '/set_transient\s*\(\s*self::ACTIVITY_TAGS_CACHE_KEY/',
    ],
    'activity service exposes tag cache invalidation' => [
        'source' => 'service',
        'pattern' => '/public\s+function\s+invalidate_activity_tags_cache\s*\(/',
    ],
    'activity tag writes use shared save helper' => [
        'source' => 'service',
        'pattern' => '/save_activity_tags_meta\s*\(/',
    ],
    'REST field update invalidates tag cache through service' => [
        'source' => 'controller',
        'pattern' => '/\$this->service->save_activity_tags_meta\s*\(/',
    ],
];

$failures = [];

foreach ($checks as $name => $check) {
    if (!preg_match($check['pattern'], $contents[$check['source']])) {
        $failures[] = $name;
    }
}

if ($failures) {
    fwrite(STDERR, "Tag cache performance contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Tag cache performance contract passed (" . count($checks) . " checks).\n";
