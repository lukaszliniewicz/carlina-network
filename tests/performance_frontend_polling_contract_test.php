<?php

declare(strict_types=1);

$root = dirname(__DIR__);

$files = [
    'quick' => 'frontend/src/features/messaging/components/QuickMessagesWidget.tsx',
    'sidebar' => 'frontend/src/shared/components/sidebar/useSidebarCounts.ts',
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

$failures = [];

// The sidebar owns the single unread-count poll: every 60 seconds without the
// realtime socket, rarely with it. The quick widget polls only its threads
// list, by the same rule, and invalidates the shared query on refresh;
// it must not fetch the unread count itself.

if (!preg_match('/queryKey:\s*\[\s*[\'"]inbox-info[\'"]\s*\][\s\S]*?messages\/unread-count[\s\S]*?refetchInterval:\s*pollingInterval\(connected,\s*60000\)/', $contents['sidebar'])) {
    $failures[] = 'sidebar no longer owns unread-count polling at the shared 60-second cadence';
}

if (!preg_match('/queryKey:\s*\[\s*[\'"]threads[\'"]\s*\][\s\S]*?messages\/all[\s\S]*?refetchInterval:\s*pollingInterval\(connected,\s*15000\)/', $contents['quick'])) {
    $failures[] = 'quick messages widget no longer polls its threads list at the 15-second cadence';
}

if (preg_match('/messages\/unread-count/', $contents['quick'])) {
    $failures[] = 'quick messages widget still fetches the unread count instead of leaving it to the sidebar poll';
}

if (!preg_match('/invalidateQueries\(\{\s*queryKey:\s*\[\s*[\'"]inbox-info[\'"]\s*\]\s*\}\)/', $contents['quick'])) {
    $failures[] = 'quick messages widget no longer invalidates the shared unread-count query on refresh';
}

if ($failures) {
    fwrite(STDERR, "Frontend polling performance contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Frontend polling performance contract passed (4 checks).\n";
