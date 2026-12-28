<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

final class WP_Error
{
    public function __construct(private string $code = '', private string $message = '', private mixed $data = null) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): mixed { return $this->data; }
}

function __(string $text, string $domain): string
{
    return $text;
}

function is_wp_error(mixed $value): bool
{
    return $value instanceof WP_Error;
}

$GLOBALS['link_save_hooks'] = [];
function add_filter(string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1): bool
{
    $GLOBALS['link_save_hooks'][$hook][$priority][] = ['callback' => $callback, 'accepted_args' => $accepted_args];
    return true;
}

function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
{
    $callbacks = $GLOBALS['link_save_hooks'][$hook] ?? [];
    ksort($callbacks, SORT_NUMERIC);
    foreach ($callbacks as $entries) {
        foreach ($entries as $entry) {
            $arguments = array_slice(array_merge([$value], $args), 0, $entry['accepted_args']);
            $value = ($entry['callback'])(...$arguments);
        }
    }
    return $value;
}

$GLOBALS['link_save_store_result'] = ['ok' => true, 'configuration' => []];
final class IARF_Profile_Configuration_Store
{
    public function read(): array
    {
        return $GLOBALS['link_save_store_result'];
    }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-policy.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-link-types.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-link-cleaner.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-link-values.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-native-link-guard.php';

final class IARF_BuddyPress_Field_Adapter
{
    public function validate_native(array $definition, mixed $value, bool $required): mixed
    {
        return $value;
    }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-value-validator.php';

$assertions = 0;
function link_save_assert(bool $condition, string $message): void
{
    global $assertions;
    ++$assertions;
    if (!$condition) {
        fwrite(STDERR, "Profile link save test failed: {$message}\n");
        exit(1);
    }
}

$GLOBALS['link_save_store_result'] = ['ok' => true, 'configuration' => [
    'bindings' => [
        'profile.linkedin' => ['provider' => 'buddypress', 'field_id' => 10, 'semantic_role' => 'link.linkedin'],
        'profile.website' => ['provider' => 'buddypress', 'field_id' => 11, 'semantic_role' => 'link.website'],
        'profile.unknown' => ['provider' => 'buddypress', 'field_id' => 12, 'semantic_role' => 'link.tiktok'],
        'profile.plain' => ['provider' => 'buddypress', 'field_id' => 13, 'semantic_role' => 'display_name'],
    ],
]];

$GLOBALS['link_save_storage'] = [];
$GLOBALS['link_save_setter_calls'] = [];
function xprofile_set_field_data(int $field_id, int $user_id, mixed $value, bool $required = false): bool
{
    $GLOBALS['link_save_setter_calls'][] = [$field_id, $user_id, $value, $required];
    $result = apply_filters('bp_xprofile_set_field_data_pre_save', false, [
        'field_type_obj' => new stdClass(),
        'field' => (object) ['id' => $field_id],
        'user_id' => $user_id,
        'value' => $value,
        'is_required' => $required,
    ]);
    if (is_wp_error($result)) {
        return false;
    }
    if (true === $result) {
        return true;
    }
    $GLOBALS['link_save_storage'][$field_id][$user_id] = $value;
    return true;
}

IARF_Profile_Native_Link_Guard::register_hooks();
link_save_assert(isset($GLOBALS['link_save_hooks']['bp_xprofile_set_field_data_pre_save'][PHP_INT_MAX]), 'The native link guard registers on the pre-save hook.');

$GLOBALS['link_save_storage'] = [];
$GLOBALS['link_save_setter_calls'] = [];
link_save_assert(xprofile_set_field_data(10, 1, 'http://linkedin.com/in/jane?utm_source=x#frag'), 'A valid raw LinkedIn address is saved.');
link_save_assert(($GLOBALS['link_save_storage'][10][1] ?? null) === 'https://www.linkedin.com/in/jane', 'The native save stores the clean LinkedIn address.');
link_save_assert(2 === count($GLOBALS['link_save_setter_calls']) && 'https://www.linkedin.com/in/jane' === $GLOBALS['link_save_setter_calls'][1][2], 'The clean address is stored through one inner native write.');

link_save_assert(xprofile_set_field_data(11, 1, 'example.org/path?utm_source=x&a=1#frag'), 'A valid raw website is saved.');
link_save_assert(($GLOBALS['link_save_storage'][11][1] ?? null) === 'https://example.org/path?a=1', 'The native website save keeps non-tracking query parameters and drops tracking.');

link_save_assert(xprofile_set_field_data(10, 2, 'https://example.org/in/jane') === false, 'A wrong-host address is refused by the native guard.');
link_save_assert(!isset($GLOBALS['link_save_storage'][10][2]), 'A refused address is not stored.');

$refused = IARF_Profile_Native_Link_Guard::pre_save(false, [
    'field_type_obj' => new stdClass(),
    'field' => (object) ['id' => 10],
    'user_id' => 3,
    'value' => 'https://example.org/in/jane',
    'is_required' => false,
]);
link_save_assert(is_wp_error($refused) && 'profile_values_invalid' === $refused->get_error_code() && 400 === ($refused->get_error_data()['status'] ?? null), 'A refused native value returns the profile validation error.');
link_save_assert(isset($refused->get_error_data()['errors']['profile.linkedin']), 'A native refusal is keyed by the stable field key.');

$before = count($GLOBALS['link_save_setter_calls']);
link_save_assert(xprofile_set_field_data(10, 4, 'https://www.linkedin.com/in/jane') === true, 'An already clean address saves normally.');
link_save_assert($before + 1 === count($GLOBALS['link_save_setter_calls']) && ($GLOBALS['link_save_storage'][10][4] ?? null) === 'https://www.linkedin.com/in/jane', 'An already clean address does not trigger an inner rewrite.');

link_save_assert(xprofile_set_field_data(10, 5, '') === true && ($GLOBALS['link_save_storage'][10][5] ?? null) === '', 'An empty link value clears normally.');

$GLOBALS['link_save_store_result'] = ['ok' => true, 'configuration' => [
    'bindings' => [
        'profile.linkedin' => ['provider' => 'buddypress', 'field_id' => 10, 'semantic_role' => 'link.linkedin'],
    ],
]];
link_save_assert(xprofile_set_field_data(13, 6, 'https://example.org/plain') && ($GLOBALS['link_save_storage'][13][6] ?? null) === 'https://example.org/plain', 'A non-link role remains untouched by the link guard.');
link_save_assert(xprofile_set_field_data(99, 6, 'anything') && ($GLOBALS['link_save_storage'][99][6] ?? null) === 'anything', 'An unbound field remains untouched by the link guard.');

$GLOBALS['link_save_store_result'] = ['ok' => true, 'configuration' => [
    'bindings' => [
        'profile.unknown' => ['provider' => 'buddypress', 'field_id' => 12, 'semantic_role' => 'link.tiktok'],
    ],
]];
link_save_assert(xprofile_set_field_data(12, 7, 'https://example.org/foo') === false && !isset($GLOBALS['link_save_storage'][12][7]), 'An unknown link role refuses native values.');

$GLOBALS['link_save_store_result'] = ['ok' => false, 'configuration' => null];
link_save_assert(xprofile_set_field_data(10, 8, 'https://www.linkedin.com/in/jane') === false, 'Unavailable configuration fails closed before a native write.');
$GLOBALS['link_save_store_result'] = ['ok' => true, 'configuration' => [
    'bindings' => [
        'profile.linkedin' => ['provider' => 'buddypress', 'field_id' => 10, 'semantic_role' => 'link.linkedin'],
    ],
]];

$fields = [
    'profile.linkedin' => [
        'kind' => 'url',
        'semantic_role' => 'link.linkedin',
        'native_required' => false,
        'policy' => [
            'enabled' => true,
            'archived' => false,
            'edit_contexts' => ['profile'],
            'validation' => ['format' => 'native'],
            'retired_choices' => [],
        ],
    ],
    'profile.website' => [
        'kind' => 'url',
        'semantic_role' => 'link.website',
        'native_required' => false,
        'policy' => [
            'enabled' => true,
            'archived' => false,
            'edit_contexts' => ['profile'],
            'validation' => ['format' => 'native'],
            'retired_choices' => [],
        ],
    ],
];
$validator = new IARF_Profile_Value_Validator(new IARF_BuddyPress_Field_Adapter());

$cleaned = $validator->validate_values($fields, ['profile.linkedin' => 'linkedin.com/in/jane?utm_source=x'], 'profile');
link_save_assert(!is_wp_error($cleaned) && ($cleaned['profile.linkedin'] ?? null) === 'https://www.linkedin.com/in/jane', 'The profile value validator returns the clean LinkedIn value.');
$cleaned_website = $validator->validate_values($fields, ['profile.website' => 'http://example.org/a?utm_source=x&keep=1#frag'], 'profile');
link_save_assert(!is_wp_error($cleaned_website) && ($cleaned_website['profile.website'] ?? null) === 'http://example.org/a?keep=1', 'The profile value validator returns the clean website value.');

$bad_patch = $validator->validate_values($fields, ['profile.linkedin' => 'https://example.org/in/jane'], 'profile');
link_save_assert(is_wp_error($bad_patch) && 'profile_values_invalid' === $bad_patch->get_error_code() && isset($bad_patch->get_error_data()['errors']['profile.linkedin']), 'The profile value validator refuses a wrong host before any save.');
$bad_checksum = $validator->validate_values($fields, ['profile.linkedin' => 'linkedin.com.example.org/in/jane'], 'profile');
link_save_assert(is_wp_error($bad_checksum) && isset($bad_checksum->get_error_data()['errors']['profile.linkedin']), 'The profile value validator refuses a look-alike host.');

$empty_patch = $validator->validate_values($fields, ['profile.linkedin' => ''], 'profile');
link_save_assert(!is_wp_error($empty_patch) && ($empty_patch['profile.linkedin'] ?? null) === '', 'An optional link field may be cleared.');

link_save_assert(IARF_Profile_Link_Values::stored_value_is_valid('link.linkedin', 'https://www.linkedin.com/in/jane') === true, 'A canonical stored LinkedIn value remains valid for display.');
link_save_assert(IARF_Profile_Link_Values::stored_value_is_valid('link.linkedin', 'http://linkedin.com/in/jane') === false, 'A non-canonical stored value is not valid for display.');
link_save_assert(IARF_Profile_Link_Values::stored_value_is_valid('display_name', 'Jane') === false, 'A non-link role has no link validation.');

fwrite(STDOUT, 'Profile link save checks passed (' . $assertions . " assertions).\n");
