<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$file = 'wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';
$path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file);
$contents = is_file($path) ? file_get_contents($path) : false;

if ($contents === false) {
    fwrite(STDERR, "Cannot read {$file}\n");
    exit(1);
}

$failures = [];

if (!preg_match('/private\s+function\s+get_participants_by_thread\s*\(/', $contents)) {
    $failures[] = 'messaging service should bulk-load thread participants through get_participants_by_thread';
}

if (!preg_match('/WHERE\s+thread_id\s+IN\s*\(\s*\$placeholders\s*\)/', $contents)) {
    $failures[] = 'thread participants should be loaded with a single WHERE IN query';
}

if (!preg_match('/function\s+get_all_threads\s*\([\s\S]*?get_participants_by_thread\s*\(/', $contents)) {
    $failures[] = 'get_all_threads should use the bulk participants map';
}

if (preg_match('/function\s+get_all_threads\s*\([\s\S]*?SELECT\s+user_id\s+FROM\s+\{\$wpdb->prefix\}iarf_chat_participants\s+WHERE\s+thread_id\s+=\s+%d[\s\S]*?foreach\s*\(\s*\$threads\s+as\s+&?\$t\s*\)/', $contents)) {
    $failures[] = 'get_all_threads still contains a per-thread participant lookup';
}

if (!preg_match('/function\s+get_recipient_summaries\s*\([\s\S]*?cache_users\s*\(/', $contents)) {
    $failures[] = 'recipient user records should be cache-primed in bulk before formatting';
}

if (!preg_match('/function\s+get_recipient_summaries\s*\([\s\S]*?prime_user_avatars\s*\(/', $contents)) {
    $failures[] = 'recipient pictures should be primed in one pass before they are formatted';
}

if ($failures) {
    fwrite(STDERR, "Messaging threads performance contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Messaging threads performance contract passed (6 checks).\n";
