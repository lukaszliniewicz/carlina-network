<?php
/**
 * Prelude for the Network's preset tests: the native profile fields and the catalogue they produce, with the neutral
 * example preset. Tests that need a preset load this file instead of a site's preset.
 */

declare(strict_types=1);

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}
require_once __DIR__ . '/iarf_registration_composition.php';
define('IARF_PROFILE_FOUNDATION_FIXTURE_ONLY', true);
require __DIR__ . '/../profile_foundation_contract_test.php';
require_once dirname(__DIR__, 2) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require_once __DIR__ . '/example-profile-preset.php';
require dirname(__DIR__, 2) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-answer-validator.php';
require dirname(__DIR__, 2) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-service.php';
function get_option($key, $default = false) { return $key === 'iarf_profile_preset_v1' ? ($GLOBALS['preset_enabled'] ?? '1') : $default; }
function add_filter($key, $callback): void { $GLOBALS['profile_foundation_filters'][$key] = $callback; }
function sanitize_user($value, $strict = false): string { return (string) preg_replace('/[^a-zA-Z0-9_.@-]/', '', $value); }
function validate_username($value): bool { return is_string($value) && $value !== '' && sanitize_user($value) === $value; }
function is_email($value): bool { return is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false; }
function sanitize_email($value): string { return (string) filter_var($value, FILTER_SANITIZE_EMAIL); }
$assertions = 0;
function preset_assert(bool $condition, string $name): void {
    global $assertions;
    $assertions++;
    if (!$condition) throw new RuntimeException($name);
}
profile_foundation_setup_native();
$data = Example_Profile_Preset::data();
$literals = Example_Profile_Preset::membership_literals();
$pronoun_choices = ['She', 'He', 'They'];
$app_choices = ['WhatsApp', 'Messenger', 'Telegram'];
preset_assert($data['membership'] === $literals && ['individual','values','invited_organisation','invited_chapter','chapter_only','organisation_only','legacy_chapter_only'] === array_keys($literals), 'membership answers are public preset data');
preset_assert($data['countries'] === IARF_Profile_Choice_Sources::countries() && count($data['countries']) === 194, 'legacy preset data continues exposing the exact shared country list');
$specs = [
    ['name', 'display_name', 'textbox', true, []],
    ['country', 'country', 'textbox', true, []],
    ['pronouns', 'pronouns', 'multiselectbox', false, $pronoun_choices],
    ['organisation', 'organisation', 'selectbox', true, array_merge($data['organisations'], [$literals['individual'], $literals['invited_organisation'], $literals['chapter_only'], $literals['values']])],
    ['chapter', 'chapter', 'selectbox', true, array_merge($data['chapters'], [$literals['individual'], $literals['invited_chapter'], $literals['organisation_only'], $literals['values']])],
    ['function', 'function', 'textbox', false, []],
    ['bio', 'bio', 'wp-biography', false, []],
    ['profile_email', 'profile_email', 'textbox', false, []],
    ['phone', 'phone', 'telephone', false, []],
    ['apps', 'apps', 'multiselectbox', false, $app_choices],
];
$GLOBALS['profile_foundation_fields'] = [];
$GLOBALS['profile_foundation_fields_by_type'] = [];
$GLOBALS['profile_foundation_root_field_rows'] = [];
$GLOBALS['profile_foundation_choice_rows'] = [];
$GLOBALS['profile_foundation_field_meta_rows'] = [];
$GLOBALS['profile_foundation_meta'] = [];
$GLOBALS['profile_foundation_object_cache'] = [];
$bindings = $policies = [];
foreach ($specs as $order => [$key,$role,$type,$required,$choices]) {
    $id = 401 + $order; // Deliberately not the ids a live site uses.
    $type_object = new ProfileFoundationNativeType($type, $choices !== [], $type === 'wp-biography' ? 'description' : '');
    $native = new ProfileFoundationNativeField($id, $type, $type_object, $key, $order, $required, ['required' => $type !== 'wp-biography']);
    $GLOBALS['profile_foundation_fields'][$id] = $native;
    $GLOBALS['profile_foundation_fields_by_type'][$type] = $native;
    $GLOBALS['profile_foundation_types'][$type] = true;
    $GLOBALS['profile_foundation_root_field_rows'][] = (object) [
        'id' => (string)$id, 'group_id' => '1', 'parent_id' => '0', 'type' => $type,
        'name' => $key, 'description' => '', 'is_required' => (string)(int)$required,
        'order_by' => 'custom', 'field_order' => (string)$order, 'option_order' => '0',
        'can_delete' => '1', 'is_default_option' => '0',
    ];
    foreach ($choices as $position => $choice) {
        $GLOBALS['profile_foundation_choice_rows'][] = (object) [
            'id' => 10000 + $order * 1000 + $position, 'parent_id' => $id,
            'name' => $choice, 'option_order' => $position, 'is_default_option' => 0,
        ];
    }
    $bindings['iarf.'.$key] = ['provider' => 'buddypress', 'field_id' => $id, 'semantic_role' => $role];
    $policies['iarf.'.$key] = profile_foundation_policy(['edit_contexts' => ['registration','profile','admin'],
        'validation' => ['format' => $key === 'profile_email' ? 'email' : 'native']]);
}
$GLOBALS['profile_foundation_groups'] = [(object)['id' => 1,'name' => 'Profile','group_order' => 0,'fields' => array_values($GLOBALS['profile_foundation_fields'])]];
$database = new ProfileFoundationDatabase();
$database->set_raw(json_encode(profile_foundation_config($bindings, $policies)));
$GLOBALS['wpdb'] = $database;
$store = new IARF_Profile_Configuration_Store($database);
$adapter = new IARF_BuddyPress_Field_Adapter();
$catalogue = (new IARF_Profile_Field_Catalogue($store, $adapter))->snapshot();
preset_assert(!is_wp_error($catalogue), 'The native definitions produce a catalogue');

$GLOBALS['preset_enabled'] = '1';
$registry = Example_Profile_Preset::registration_integrations(['choice_sources' => [], 'controls' => [], 'consents' => []]);
preset_assert(['org','chapter','individual','invited'] === array_column($registry['controls']['iarf.membership']['choices'], 'value'), 'The legacy integration path keeps its four-choice membership control');
$transformers = $registry['transformers'];
unset($registry['transformers']);
$compiler = new IARF_Registration_Form_Compiler();
$schema = $compiler->compile(iarf_test_registration_composition(), $catalogue, $registry);
preset_assert(!is_wp_error($schema), 'The composition compiles with existing native required membership fields');
$outputs = $compiler->profile_outputs($schema, $catalogue, $registry);
preset_assert($outputs === ['iarf.membership' => ['iarf.organisation','iarf.chapter']], 'exact private two-field output contract');
preset_assert($catalogue['fields']['iarf.organisation']['native_required'] && $catalogue['fields']['iarf.chapter']['native_required'], 'Native required flags remain enabled');
preset_assert(!isset($schema['profile_outputs']) && !str_contains(json_encode($schema), 'field_id'), 'public form exposes no private output/Native IDs');
$validator = new IARF_Profile_Value_Validator($adapter);
$answers = new IARF_Registration_Answer_Validator($compiler, $validator);
$context = ['schema' => $schema, 'catalogue' => $catalogue, 'profile_outputs' => $outputs];
$service = (new ReflectionClass(IARF_Registration_Service::class))->newInstanceWithoutConstructor();
(new ReflectionProperty($service, 'validator'))->setValue($service, $validator);
(new ReflectionProperty($service, 'transformers'))->setValue($service, $transformers);
$transform = new ReflectionMethod($service, 'transform_profiles');
$base = ['account-username' => 'synthetic-member', 'account-email' => 'synthetic@example.test',
    'account-password' => 'Synthetic-test-3!', 'account-confirm-password' => 'Synthetic-test-3!',
    'name' => 'Synthetic Member', 'country' => 'Japan', 'bio' => 'Synthetic biography'];
$branches = [
    [['org'], $data['organisations'][0], null, $data['organisations'][0], $literals['organisation_only']],
    [['chapter'], null, $data['chapters'][0], $literals['chapter_only'], $data['chapters'][0]],
    [['org','chapter'], $data['organisations'][0], $data['chapters'][0], $data['organisations'][0], $data['chapters'][0]],
    [['individual'], null, null, $literals['individual'], $literals['individual']],
    [['invited'], null, null, $literals['invited_organisation'], $literals['invited_chapter']],
];
foreach ($branches as [$membership,$organisation,$chapter,$expected_org,$expected_chapter]) {
    $input = $base + ['membership' => $membership];
    if ($organisation !== null) $input['organisation'] = $organisation;
    if ($chapter !== null) $input['chapter'] = $chapter;
    $validated = $answers->validate($schema, $catalogue, $input);
    preset_assert(!is_wp_error($validated), 'valid membership branch passes actual answer validation');
    preset_assert($validated['consents']['newsletter'] === false, 'missing newsletter consent defaults to false');
    $profiles = $transform->invoke($service, $validated, $context);
    preset_assert(!is_wp_error($profiles) && $profiles['iarf.organisation'] === $expected_org && $profiles['iarf.chapter'] === $expected_chapter, 'legacy membership strings survive actual profile validation');
}
foreach ([['org','invited'],['individual','chapter']] as $invalid) {
    $input = $base + ['membership' => $invalid];
    if (in_array('org', $invalid, true)) $input['organisation'] = $data['organisations'][0];
    if (in_array('chapter', $invalid, true)) $input['chapter'] = $data['chapters'][0];
    $validated = $answers->validate($schema, $catalogue, $input);
    preset_assert(!is_wp_error($validated), 'individual choices are syntactically valid before business validation');
    $result = $transform->invoke($service, $validated, $context);
    preset_assert(is_wp_error($result) && $result->get_error_data()['status'] === 400 && isset($result->get_error_data()['errors']['membership']), 'exclusive membership combination returns an item-addressed 400');
}
$validated = $answers->validate($schema, $catalogue, $base + ['membership' => ['individual']]);
foreach ([[], ['iarf.organisation' => ''], ['iarf.organisation' => '', 'iarf.chapter' => '', 'extra' => 'canary'], ['iarf.organisation' => 'invalid', 'iarf.chapter' => 'invalid']] as $bad_output) {
    (new ReflectionProperty($service, 'transformers'))->setValue($service, ['iarf.membership' => static fn() => $bad_output]);
    $result = $transform->invoke($service, $validated, $context);
    preset_assert(is_wp_error($result) && $result->get_error_data()['status'] === 503, 'broken integration output fails before admission');
}
(new ReflectionProperty($service, 'transformers'))->setValue($service, []);
$result = $transform->invoke($service, $validated, $context);
preset_assert(is_wp_error($result) && $result->get_error_data()['status'] === 503, 'missing transformer fails closed');
preset_assert($database->update_count === 0 && $database->insert_count === 0
    && $GLOBALS['profile_foundation_setter_calls'] === [] && $GLOBALS['profile_foundation_actions'] === []
    && $GLOBALS['profile_foundation_raw_reads'] === [] && $GLOBALS['profile_foundation_wp_reads'] === [], 'compile and branch validation perform no option/member/provider writes or profile reads');
