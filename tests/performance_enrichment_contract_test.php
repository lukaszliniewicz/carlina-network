<?php

declare(strict_types=1);

$root = dirname(__DIR__);

$checks = [
    'api enrichment has activity meta cache' => [
        'file' => 'wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php',
        'pattern' => '/private\s+array\s+\$activity_meta_cache/i',
    ],
    'api enrichment has user favorite cache' => [
        'file' => 'wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php',
        'pattern' => '/private\s+array\s+\$user_favorites_cache/i',
    ],
    'api enrichment uses cached favorite helper' => [
        'file' => 'wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php',
        'pattern' => '/current_user_favorites\s*\(/i',
    ],
    'api enrichment uses cached group meta helper' => [
        'file' => 'wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php',
        'pattern' => '/group_meta\s*\(\s*\$group_id/i',
    ],
    'activity service has favorite cache' => [
        'file' => 'wp-content/plugins/iarf-network/inc/services/class-activity-service.php',
        'pattern' => '/private\s+array\s+\$user_favorites_cache/i',
    ],
    'activity service formats with cached favorite helper' => [
        'file' => 'wp-content/plugins/iarf-network/inc/services/class-activity-service.php',
        'pattern' => '/\$this->current_user_favorites\s*\(/i',
    ],
];

$failures = [];

foreach ($checks as $name => $check) {
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $check['file']);
    $contents = is_file($path) ? file_get_contents($path) : false;

    if ($contents === false || !preg_match($check['pattern'], $contents)) {
        $failures[] = $name . ' missing in ' . $check['file'];
    }
}

if ($failures) {
    fwrite(STDERR, "Enrichment performance contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Enrichment performance contract passed (" . count($checks) . " checks).\n";
