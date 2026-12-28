<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

final class WP_Error {
    public function __construct(public string $code, public string $message = '', public array $data = []) {}
}

function sanitize_key($value) {
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value));
}

function sanitize_mime_type($value) {
    return strtolower(trim((string) $value));
}

function user_can($user_id, $capability) {
    return 'manage_options' === $capability && 99 === (int) $user_id;
}

$thread_access = [7 => [11, 12]];
function iarf_chat_user_can_access_thread($user_id, $thread_id) {
    global $thread_access;
    return in_array((int) $user_id, $thread_access[(int) $thread_id] ?? [], true);
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-media-registry.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-media-access-policy.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/class-chat-media-attachments-command.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Chat media attachment contract failed: {$message}\n");
        exit(1);
    }
};

$registry_method = new ReflectionMethod(IARF_Media_Registry::class, 'normalize_storage_key');
$registry_method->setAccessible(true);
$normalize_key = static fn($value): string => (string) $registry_method->invoke(null, $value);
$assert('dir/cc/file.bin' === $normalize_key('dir//./cc/file.bin'), 'two-character hex segments are preserved');
$assert('dir/cc/file.bin' === $normalize_key("dir\\cc\\file.bin"), 'backslashes normalize only as separators');
$assert('' === $normalize_key('../file.bin'), 'parent traversal is rejected');
$assert('' === $normalize_key('dir/../file.bin'), 'embedded parent traversal is rejected');
$assert('' === $normalize_key("dir/é/file.bin"), 'unicode segments are rejected');
$assert('' === $normalize_key('dir/file name.bin'), 'space-containing segments are rejected');
$assert('' === $normalize_key(' dir/file.bin'), 'outer whitespace is not silently trimmed');

$chat_reference = [
    'reference_type' => 'chat_thread',
    'reference_id' => 7,
    'reference_sub_id' => 101,
    'role' => 'message_attachment',
    'visibility' => 'chat_private',
    'owner_user_id' => 11,
    'group_id' => 0,
];
$media_object = ['id' => 1, 'owner_user_id' => 11, 'state' => 'ready'];
$assert(IARF_Media_Access_Policy::can_view_object($media_object, [$chat_reference], 11), 'chat participant can view chat-private media');
$assert(!IARF_Media_Access_Policy::can_view_object($media_object, [$chat_reference], 13), 'chat outsider cannot view chat-private media');
$assert(!IARF_Media_Access_Policy::can_view_object($media_object, [$chat_reference], 99), 'site administrator outside the conversation cannot view its chat-private media');
$thread_access[7][] = 99;
$assert(IARF_Media_Access_Policy::can_view_object($media_object, [$chat_reference], 99), 'site administrator inside the conversation can view its chat-private media');
$wrong_reference = $chat_reference;
$wrong_reference['reference_type'] = 'user_library';
$assert(!IARF_Media_Access_Policy::can_view_object($media_object, [$wrong_reference], 13), 'chat-private visibility does not grant non-chat references');
$wrong_role = $chat_reference;
$wrong_role['role'] = 'attachment';
$assert(!IARF_Media_Access_Policy::can_view_object(['id' => 2, 'owner_user_id' => 88, 'state' => 'ready'], [$wrong_role], 11), 'chat-private visibility requires the dedicated message role');
$missing_message = $chat_reference;
$missing_message['reference_sub_id'] = 0;
$assert(!IARF_Media_Access_Policy::can_view_object(['id' => 3, 'owner_user_id' => 88, 'state' => 'ready'], [$missing_message], 11), 'chat-private visibility requires an exact message identity');

$service = new IARF_Messaging_Service();
$attachment_input = new ReflectionMethod(IARF_Messaging_Service::class, 'normalize_attachment_id_input');
$attachment_input->setAccessible(true);
$assert(null === $attachment_input->invoke($service, null), 'null attachment input means removal/no attachment');
$assert(0 === $attachment_input->invoke($service, 0), 'zero attachment input means removal/no attachment');
$assert(12 === $attachment_input->invoke($service, '12'), 'decimal attachment identifiers are accepted');
$assert($attachment_input->invoke($service, -1) instanceof WP_Error, 'negative attachment identifiers are rejected');
$assert($attachment_input->invoke($service, 'not-a-number') instanceof WP_Error, 'non-numeric attachment identifiers are rejected');

$command_method = new ReflectionMethod(IARF_Chat_Media_Attachments_Command::class, 'legacy_asset_tokens');
$command_method->setAccessible(true);
$command = new IARF_Chat_Media_Attachments_Command();
$uuid = '11111111-1111-4111-8111-111111111111';
$tokens = $command_method->invoke($command, "legacy /assets/{$uuid}/original");
$assert($tokens['found'] && !$tokens['invalid'] && [$uuid] === $tokens['valid'], 'one valid legacy asset UUID is eligible for inspection');
$tokens = $command_method->invoke($command, "/assets/{$uuid}/a /assets/22222222-2222-4222-8222-222222222222/b");
$assert(!$tokens['invalid'] && 2 === count($tokens['valid']), 'multiple UUID candidates are rejected');
$tokens = $command_method->invoke($command, '/assets/not-a-uuid/original');
$assert($tokens['found'] && $tokens['invalid'], 'invalid legacy UUID candidates are rejected');

$service_source = file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php');
$command_source = file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/class-chat-media-attachments-command.php');
$chat_source = file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/chat-core.php');
$assert(str_contains($service_source, "'role'             => 'message_attachment'"), 'message references use the dedicated attachment role');
$assert(str_contains($service_source, "'visibility'       => 'chat_private'"), 'message references use chat-private visibility');
$assert(str_contains($service_source, 'START TRANSACTION'), 'message attachment writes are transactional');
$assert(str_contains($service_source, 'has_attachment'), 'socket messages expose only the attachment boolean');
$assert(!str_contains($chat_source, "'url' =>") && !str_contains($chat_source, "'download_url' =>"), 'chat socket envelope has no URL fields');
$assert(str_contains($command_source, "WP_CLI::error( 'Chat media attachment verification failed.' )"), 'CLI verify has a failing exit path');
$assert(str_contains($command_source, 'iarf_chat_acquire_schema_lock'), 'CLI shares the chat advisory lock');
$assert(str_contains($command_source, "'meta' => " . '$meta'), 'CLI updates structured metadata only');
$assert(!str_contains($command_source, "'content' =>"), 'CLI does not rewrite legacy message content');

echo "Chat media attachment contract passed (key validation, access, lifecycle inputs, CLI candidates, and no-URL socket checks).\n";
