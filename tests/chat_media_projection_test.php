<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

function sanitize_key($value): string {
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value));
}

function sanitize_mime_type($value): string {
    return strtolower(trim((string) $value));
}

final class IARF_Media_Registry {
    public static array $objects = [];
    public static array $references = [];

    public static function get_object($id) {
        return self::$objects[(int) $id] ?? null;
    }
    public static function get_references($id): array {
        return self::$references[(int) $id] ?? [];
    }
}

final class IARF_Media_Delivery_Service {
    public static function url_for($object, $profile, $viewer): string {
        return 'signed://' . (int) $object['id'] . '/' . (string) $profile . '/' . (int) $viewer;
    }
    public static function download_url_for($object, $viewer): string {
        return 'signed-download://' . (int) $object['id'] . '/' . (int) $viewer;
    }
}

final class IARF_Media_Access_Policy {}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Chat media projection test failed: {$message}\n");
        exit(1);
    }
};

$uuid = '11111111-1111-4111-8111-111111111111';
IARF_Media_Registry::$objects[41] = [
    'id' => 41,
    'uuid' => $uuid,
    'legacy_attachment_id' => 501,
    'owner_user_id' => 7,
    'state' => 'ready',
    'original_name' => 'photo.png',
    'mime_type' => 'image/png',
];

$raw = [
    'version' => 1,
    'attachment_id' => 501,
    'object_id' => 41,
    'uuid' => $uuid,
    'name' => 'photo.png',
    'mime_type' => 'image/png',
];

$service = new IARF_Messaging_Service();
$projection = new ReflectionMethod(IARF_Messaging_Service::class, 'attachment_projection');
$projection->setAccessible(true);

$missing_reference = $projection->invoke($service, $raw, 11, 9, 101, 7);
$assert('unavailable' === $missing_reference['status'], 'missing exact chat reference is unavailable');
$assert('' === $missing_reference['url'] && '' === $missing_reference['download_url'], 'missing reference never receives URLs');

IARF_Media_Registry::$references[41] = [[
    'object_id' => 41,
    'reference_type' => 'chat_thread',
    'reference_id' => 9,
    'reference_sub_id' => 101,
    'role' => 'message_attachment',
    'visibility' => 'chat_private',
    'owner_user_id' => 7,
    'group_id' => 0,
]];
$ready = $projection->invoke($service, $raw, 11, 9, 101, 7);
$assert('ready' === $ready['status'], 'exact chat reference yields a ready projection');
$assert('signed://41/original/11' === $ready['url'], 'projection URL is generated for the supplied viewer');
$assert('signed-download://41/11' === $ready['download_url'], 'download URL is viewer-bound');

$wrong_message_reference = IARF_Media_Registry::$references[41];
$wrong_message_reference[0]['reference_sub_id'] = 102;
IARF_Media_Registry::$references[41] = $wrong_message_reference;
$stale = $projection->invoke($service, $raw, 11, 9, 101, 7);
$assert('unavailable' === $stale['status'], 'reference for another message cannot authorize stale metadata');

echo "Chat media projection test passed (fresh viewer URLs require the exact message reference).\n";
