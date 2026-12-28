<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$file = 'frontend/src/features/messaging/components/QuickMessagesWidget.tsx';
$path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file);
$contents = is_file($path) ? file_get_contents($path) : false;

if ($contents === false) {
    fwrite(STDERR, "Cannot read {$file}\n");
    exit(1);
}

$checks = [
    'quick messages lazy-loads chat area' => '/const\s+ChatArea\s*=\s*React\.lazy\s*\(\s*\(\)\s*=>\s*loadChunkWithRecovery\s*\(\s*\(\)\s*=>\s*import\s*\(\s*[\'"]\.\/ChatArea[\'"]\s*\)\s*\)\s*\)/',
    'quick messages lazy-loads user search modal' => '/const\s+UserSearchModal\s*=\s*React\.lazy\s*\(\s*\(\)\s*=>\s*loadChunkWithRecovery\s*\(\s*\(\)\s*=>\s*import\s*\(\s*[\'"](?:\.\/|@\/shared\/members\/)UserSearchModal[\'"]\s*\)\s*\)\s*,\s*\)/',
    'quick messages renders lazy content in suspense' => '/<React\.Suspense\s+fallback=/',
];

$failures = [];

foreach ($checks as $name => $pattern) {
    if (!preg_match($pattern, $contents)) {
        $failures[] = $name;
    }
}

if (preg_match('/^import\s+ChatArea\s+from\s+[\'"]\.\/ChatArea[\'"];/m', $contents)) {
    $failures[] = 'quick messages still imports chat area eagerly';
}

if (preg_match('/^import\s+UserSearchModal\s+from\s+[\'"](?:\.\/|@\/shared\/members\/)UserSearchModal[\'"];/m', $contents)) {
    $failures[] = 'quick messages still imports user search eagerly';
}

if ($failures) {
    fwrite(STDERR, "Frontend lazy messages performance contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Frontend lazy messages performance contract passed (" . count($checks) . " checks).\n";
