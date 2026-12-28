<?php

declare(strict_types=1);

$root = dirname(__DIR__);

$read = static function (string $path): string {
    if (!is_file($path)) {
        fwrite(STDERR, "Missing required Stage 3 file: {$path}\n");
        exit(1);
    }

    $contents = file_get_contents($path);
    if ($contents === false) {
        fwrite(STDERR, "Unable to read Stage 3 file: {$path}\n");
        exit(1);
    }

    return $contents;
};

$files = [
    'offline' => $root . '/frontend/public/offline.html',
    'sw' => $root . '/frontend/src/sw.ts',
    'api' => $root . '/frontend/src/api/client.ts',
    'socket' => $root . '/frontend/src/shared/context/SocketContext.tsx',
    'layout' => $root . '/frontend/src/shared/components/Layout.tsx',
    'app' => $root . '/frontend/src/App.tsx',
    'sidebar' => $root . '/frontend/src/shared/components/sidebar/SidebarFrame.tsx',
    'sign_out' => $root . '/frontend/src/shared/push/leavePushDevice.ts',
    'plugin' => $root . '/wp-content/plugins/iarf-network/iarf-network.php',
    'pwa_worker_client' => $root . '/wp-content/plugins/iarf-network/assets/pwa/service-worker-client.js',
    'media_storage_manager' => $root . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-manager.php',
    'media_private_folder' => $root . '/wp-content/plugins/iarf-network/inc/services/class-media-private-folder.php',
    'protected_media_ingest' => $root . '/wp-content/plugins/iarf-network/inc/services/class-protected-media-ingest-service.php',
    'image_import_service' => $root . '/wp-content/plugins/iarf-network/inc/services/class-image-import-service.php',
];

$contents = [];
foreach ($files as $name => $path) {
    $contents[$name] = $read($path);
}

$checks = [
    'offline document is explicitly localized and neutral' => preg_match(
        '/<html[^>]+lang=["\'][a-z-]+["\'][\s\S]*You(?:&#039;|\x27|’)re offline/i',
        $contents['offline']
    ) === 1,
    'offline document contains no user bootstrap or authentication material' => preg_match(
        '/IARF_Settings|wp_rest|nonce|socket[_-]?token|user[_-]?id|profile|initial_groups/i',
        $contents['offline']
    ) !== 1,
    'service worker uses the static neutral fallback' => str_contains(
        $contents['sw'],
        'const OFFLINE_FALLBACK_URL = `${distBase}offline.html`;'
    ),
    'service worker never precaches authenticated Network HTML' => !str_contains(
        $contents['sw'],
        '/network/?offline=true'
    ),
    'service worker does not cache Community Tours API responses' => !str_contains(
        $contents['sw'],
        "cacheName: 'tour-api-cache'"
    ),
    'service worker bounds map tile entries and age' => preg_match(
        '/cacheName:\s*[\'"]tour-map-tiles[\'"][\s\S]*ExpirationPlugin\s*\(\s*\{[\s\S]*maxEntries:[\s\S]*maxAgeSeconds:/',
        $contents['sw']
    ) === 1,
    'service worker removes legacy private caches' => preg_match(
        '/tour-api-cache[\s\S]*html-pages-cache|html-pages-cache[\s\S]*tour-api-cache/',
        $contents['sw']
    ) === 1,
    'service worker constrains notification targets to its own origin' => preg_match(
        '/url\.origin\s*!==\s*self\.location\.origin|candidateUrl\.origin\s*!==\s*self\.location\.origin/',
        $contents['sw']
    ) === 1,
    'service worker does not log raw push payloads or notification objects' => preg_match(
        '/Push Data Raw|Push Event Received|Notification Clicked|Showing Notification/',
        $contents['sw']
    ) !== 1,
    'root service worker bypasses the HTTP cache during updates' => preg_match(
        '/serviceWorker\.register\([\s\S]*updateViaCache:\s*[\'"]none[\'"]/',
        $contents['pwa_worker_client']
    ) === 1,
    'API client has a bounded default timeout' =>
        preg_match('/const\s+DEFAULT_API_TIMEOUT_MS\s*=\s*(?:1[0-9]|2[0-9]|30)\s*\*\s*1000/', $contents['api']) === 1
        && preg_match('/config\.timeout = isFormBody\([^)]*\)\s*\?\s*UPLOAD_REQUEST_TIMEOUT_MS\s*:\s*DEFAULT_API_TIMEOUT_MS;/', $contents['api']) === 1,
    'API client classifies offline, timeout, cancellation, and policy failures' => preg_match(
        '/offline[\s\S]*timeout[\s\S]*(?:cancel|aborted)[\s\S]*(?:session|approval|forbidden)/i',
        $contents['api']
    ) === 1,
    'API client propagates a server correlation identifier' => preg_match(
        '/x-(?:request|correlation)-id/i',
        $contents['api']
    ) === 1,
    'realtime provider exposes a visible connection state' => preg_match(
        '/realtimeStatus|connectionStatus/',
        $contents['socket']
    ) === 1 && preg_match(
        '/RealtimeStatus|realtime.*(?:reconnect|degraded)/i',
        $contents['layout']
    ) === 1,
    'notification sound no longer requests the missing asset' => !str_contains(
        $contents['socket'],
        '/assets/notification.mp3'
    ),
    'invalid application routes render a real not-found state' => !preg_match(
        '/<Route\s+path=["\']\*["\']\s+element=\{null\}/',
        $contents['app']
    ) && preg_match('/NotFound|Page not found/i', $contents['app']) === 1,
    'both logout surfaces clear private browser state first' => str_contains(
        $contents['sidebar'],
        'signOutFromLink('
    ) && str_contains(
        $contents['sign_out'],
        'clearOnSignOut()'
    ),
    'private media staging blocks wrong-owner creation' => (
        str_contains($contents['media_storage_manager'], 'function work_dir_health')
        && str_contains($contents['media_storage_manager'], 'function prepare_work_dir')
        && str_contains($contents['media_private_folder'], 'posix_geteuid()')
        && str_contains($contents['protected_media_ingest'], "prepare_work_dir( 'imports' )")
        && str_contains($contents['image_import_service'], "prepare_work_dir( 'imports' )")
    ),
];

$failures = array_keys(array_filter($checks, static fn(bool $passed): bool => !$passed));
if ($failures) {
    fwrite(STDERR, "Stage 3 runtime/delivery contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo 'Stage 3 runtime/delivery contract passed (' . count($checks) . " checks).\n";
