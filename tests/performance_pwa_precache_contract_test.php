<?php

declare(strict_types=1);

$root = dirname(__DIR__);

$files = [
    'vite' => 'frontend/vite.config.js',
    'sw' => 'frontend/src/sw.ts',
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

$checks = [
    'vite limits precache through manifest transform' => [
        'source' => 'vite',
        'pattern' => '/manifestTransforms\s*:\s*\[\s*filterAppShellPrecacheEntries\s*\]/',
    ],
    'vite derives shell assets from built html' => [
        'source' => 'vite',
        'pattern' => '/readAppShellAssetUrls\s*\(/',
    ],
    'vite keeps only app-shell asset patterns' => [
        'source' => 'vite',
        'pattern' => '/appShellPrecacheUrlPatterns/',
    ],
    'service worker runtime-caches built assets' => [
        'source' => 'sw',
        'pattern' => '/startsWith\(`\$\{distBase\}assets\/`\)/',
    ],
    'service worker bounds runtime asset cache' => [
        'source' => 'sw',
        'pattern' => '/ExpirationPlugin\s*\(\s*\{[\s\S]*maxEntries/s',
    ],
    'service worker uses a named static asset cache' => [
        'source' => 'sw',
        'pattern' => '/cacheName:\s*[\'"]iarf-static-assets[\'"]/',
    ],
];

$failures = [];

foreach ($checks as $name => $check) {
    if (!preg_match($check['pattern'], $contents[$check['source']])) {
        $failures[] = $name;
    }
}

if ($failures) {
    fwrite(STDERR, "PWA precache performance contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "PWA precache performance contract passed (" . count($checks) . " checks).\n";
