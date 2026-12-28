<?php
/**
 * TR-32b: `translations.reviewer` in the app's settings, which shows the
 * Translations entry. It follows the review provider's own rule (its
 * permission callback): signed in, the provider ready, and staff or a
 * review role in a served language. Anything it cannot establish is false:
 * the entry hides, and the provider still decides every request.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');

$GLOBALS['iarf_test_user'] = 0;
function add_filter(...$args): void {}
function add_action(...$args): void {}
function apply_filters(string $hook, $value, ...$args) { return $value; }
function home_url(string $path = ''): string { return 'https://iarf.example' . $path; }
function esc_url_raw($url): string { return is_string($url) ? trim($url) : ''; }
function is_user_logged_in(): bool { return $GLOBALS['iarf_test_user'] > 0; }
function get_current_user_id(): int { return $GLOBALS['iarf_test_user']; }
function get_user_meta(...$args) { return ''; }
function get_user_locale($user_id = 0): string { return 'en_US'; }
function determine_locale(): string { return 'en_US'; }
function load_plugin_textdomain(...$args): void {}
function plugin_basename($file): string { return basename(dirname($file)) . '/' . basename($file); }

$root = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
require_once $root . '/inc/localisation.php';

$failures = [];
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    if (!$condition) $failures[] = $message;
};

// Without the provider (a site where it never loaded) nobody is a reviewer.
$GLOBALS['iarf_test_user'] = 7;
$assert(false === iarf_network_translation_reviewer(), 'no provider class: not a reviewer');

// A stand-in for the provider's public rule, driven by the test.
$GLOBALS['iarf_test_provider'] = [
    'ready' => true,
    'staff' => [],
    'languages' => ['pl', 'de', 'ja'],
    // user id => language => access answer (null: none)
    'access' => [],
    'asked' => [],
    'throw' => false,
];
if (!class_exists('IARF_Translation_Review_Provider', false)) {
    final class IARF_Translation_Review_Provider {
        public static function ready(): bool {
            if ($GLOBALS['iarf_test_provider']['throw']) throw new RuntimeException('database gone');
            return $GLOBALS['iarf_test_provider']['ready'];
        }
        public static function is_staff(int $user_id = 0): bool {
            return in_array($user_id, $GLOBALS['iarf_test_provider']['staff'], true);
        }
        public static function served_languages(): array {
            return $GLOBALS['iarf_test_provider']['languages'];
        }
        public static function access(int $user_id, string $language): ?array {
            $GLOBALS['iarf_test_provider']['asked'][] = $language;
            return $GLOBALS['iarf_test_provider']['access'][$user_id][$language] ?? null;
        }
    }
}
$provider = &$GLOBALS['iarf_test_provider'];

// A stand-in for the shared helper's grants: who holds any review grant at all.
$GLOBALS['iarf_test_grants'] = [];
if (!class_exists('IARF_Translation_Review_V1', false)) {
    final class IARF_Translation_Review_V1 {
        public static function grants(int $user_id, ?int $now = null): array {
            return $GLOBALS['iarf_test_grants'][$user_id] ?? [];
        }
    }
}
$grant = static fn(int $user) => $GLOBALS['iarf_test_grants'][$user] = [['language' => 'de', 'role' => 'reviewer', 'scope' => []]];

$GLOBALS['iarf_test_user'] = 0;
$assert(false === iarf_network_translation_reviewer(), 'signed out: not a reviewer');

$GLOBALS['iarf_test_user'] = 7;
$assert(false === iarf_network_translation_reviewer(), 'a member with no grant at all: not a reviewer');
$assert([] === $provider['asked'], 'a member with no grant is never asked per language');

$grant(7);
$assert(false === iarf_network_translation_reviewer(), 'a grant the provider does not honour: not a reviewer');
$assert(['pl', 'de', 'ja'] === $provider['asked'], 'a grant holder is asked every served language before no');

$provider['asked'] = [];
$provider['access'][7]['de'] = ['role' => 'reviewer', 'kinds' => ['activity'], 'refs' => []];
$assert(true === iarf_network_translation_reviewer(), 'a reviewer for German is a reviewer');
$assert(['pl', 'de'] === $provider['asked'], 'it stops at the first language with access');

$provider['access'][8]['ja'] = ['role' => 'reviewer', 'kinds' => ['course'], 'refs' => []];
$grant(8);
$assert(true === iarf_network_translation_reviewer(8), 'an explicit user id is answered for that user');
$grant(9);
$assert(false === iarf_network_translation_reviewer(9), 'another user without access is not');

$provider['asked'] = [];
$provider['staff'] = [1];
$assert(true === iarf_network_translation_reviewer(1), 'staff are reviewers');
$assert([] === $provider['asked'], 'staff need no per-language reads');

$provider['ready'] = false;
$assert(false === iarf_network_translation_reviewer(1), 'a provider that is not ready answers no, staff included');
$provider['ready'] = true;

$provider['throw'] = true;
$assert(false === iarf_network_translation_reviewer(7), 'a failure while asking answers no');
$provider['throw'] = false;

$provider['languages'] = [];
$assert(false === iarf_network_translation_reviewer(7), 'no served language: no reviewer but staff');

// The settings the app receives carry it beside the workbench URL.
$main = (string) file_get_contents($root . '/iarf-network.php');
$assert(
    str_contains($main, "'reviewer' => iarf_network_translation_reviewer()"),
    'the frontend settings carry translations.reviewer from the helper',
);

if ($failures) {
    foreach ($failures as $failure) fwrite(STDERR, "FAIL: {$failure}\n");
    exit(1);
}
echo "Translation reviewer flag test passed ({$checks} checks).\n";
