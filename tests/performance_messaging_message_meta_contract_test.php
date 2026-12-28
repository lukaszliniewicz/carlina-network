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
$singleThreadBody = '';
if (preg_match('/public\s+function\s+get_single_thread\s*\([\s\S]*?(?=\n\s+public\s+function\s+update_thread_subject\s*\()/s', $contents, $match)) {
    $singleThreadBody = $match[0];
} else {
    $failures[] = 'could not locate get_single_thread body';
}

if (!preg_match('/private\s+function\s+get_message_likes_map\s*\(/', $contents)) {
    $failures[] = 'messaging service should bulk-load message likes through get_message_likes_map';
}

if (!preg_match('/WHERE\s+message_id\s+IN\s*\(\s*\$placeholders\s*\)\s+AND\s+meta_key\s+=\s+%s/', $contents)) {
    $failures[] = 'message likes should be loaded with a single WHERE IN meta query';
}

if ($singleThreadBody && !preg_match('/get_message_likes_map\s*\(/', $singleThreadBody)) {
    $failures[] = 'get_single_thread should use the bulk likes map';
}

if ($singleThreadBody && preg_match('/bp_messages_get_meta\s*\(/', $singleThreadBody)) {
    $failures[] = 'get_single_thread still fetches message metadata inside the format loop';
}

if ($failures) {
    fwrite(STDERR, "Messaging message meta performance contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Messaging message meta performance contract passed (4 checks).\n";
