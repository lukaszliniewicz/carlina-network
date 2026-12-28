<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

final class WP_Error
{
    public function __construct(private string $code = '', private string $message = '', private array $data = []) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error(mixed $value): bool
{
    return $value instanceof WP_Error;
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-policy.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/rules/class-registration-rule-engine.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-configuration-store.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-link-types.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-semantic-roles.php';

$assertions = 0;
function semantic_roles_assert(bool $condition, string $message): void
{
    global $assertions;
    ++$assertions;
    if (!$condition) {
        fwrite(STDERR, "Profile semantic roles test failed: {$message}\n");
        exit(1);
    }
}

$policy = [
    'enabled' => true,
    'archived' => false,
    'edit_contexts' => ['profile', 'admin'],
    'validation' => ['format' => 'native'],
    'retired_choices' => [],
];
$configuration = [
    'schema_version' => 1,
    'bindings' => [
        'profile.linkedin' => ['provider' => 'buddypress', 'field_id' => 11, 'semantic_role' => 'link.linkedin'],
        'profile.country' => ['provider' => 'buddypress', 'field_id' => 12, 'semantic_role' => 'country'],
    ],
    'policies' => [
        'profile.linkedin' => $policy,
        'profile.country' => $policy,
    ],
    'registration' => ['draft' => null, 'active_revision' => null],
];
$store = new IARF_Profile_Configuration_Store();
semantic_roles_assert([] === $store->validate($configuration), 'The existing configuration store validator accepts link roles in the unchanged binding shape.');
semantic_roles_assert(['provider', 'field_id', 'semantic_role'] === array_keys($configuration['bindings']['profile.linkedin']), 'A binding keeps its existing three keys.');
semantic_roles_assert(str_contains(json_encode($configuration, JSON_UNESCAPED_SLASHES), '"semantic_role":"link.linkedin"'), 'The stored role is still a plain JSON string.');
$duplicate = $configuration;
$duplicate['bindings']['profile.other'] = ['provider' => 'buddypress', 'field_id' => 13, 'semantic_role' => 'link.linkedin'];
$duplicate['policies']['profile.other'] = $policy;
semantic_roles_assert([] !== $store->validate($duplicate), 'The store validator still refuses duplicate roles.');
$bad_pattern = $configuration;
$bad_pattern['bindings']['profile.linkedin']['semantic_role'] = 'Link.LinkedIn';
semantic_roles_assert([] !== $store->validate($bad_pattern), 'The store validator keeps the role pattern.');

$fields = [
    'profile.name' => ['semantic_role' => 'display_name'],
    'profile.country' => ['semantic_role' => 'country'],
    'profile.linkedin' => ['semantic_role' => 'link.linkedin'],
];
$choices = IARF_Profile_Semantic_Roles::choices($fields);
$by_role = array_column($choices, null, 'role');
foreach (['country', 'chapter', 'organisation', 'function', 'bio', 'display_name', 'pronouns', 'profile_email', 'phone', 'apps'] as $role) {
    semantic_roles_assert(isset($by_role[$role]) && is_string($by_role[$role]['label']) && '' !== $by_role[$role]['label'], "Existing role {$role} is offered with a label.");
}
foreach (['website', 'linkedin', 'facebook', 'instagram', 'youtube', 'x', 'mastodon', 'bluesky', 'orcid', 'researchgate', 'academia'] as $type) {
    semantic_roles_assert(isset($by_role['link.' . $type]), "The {$type} link role is offered.");
}
semantic_roles_assert('profile.country' === $by_role['country']['field_key'] && 'profile.linkedin' === $by_role['link.linkedin']['field_key'] && null === $by_role['link.website']['field_key'], 'Role choices name the field currently holding each role.');
semantic_roles_assert(!str_contains(json_encode($choices), 'IARF'), 'Role choices contain no IARF text.');

$own = IARF_Profile_Semantic_Roles::validate_assignment('link.linkedin', 'url', 'profile.linkedin', $configuration);
semantic_roles_assert(true === $own, 'A field may keep its own role.');
$duplicate_error = IARF_Profile_Semantic_Roles::validate_assignment('link.linkedin', 'url', 'profile.new', $configuration);
semantic_roles_assert(is_wp_error($duplicate_error) && 'profile_management_invalid' === $duplicate_error->get_error_code() && str_contains($duplicate_error->get_error_message(), 'profile.linkedin'), 'A duplicate role error names the field that holds it.');
semantic_roles_assert(is_wp_error(IARF_Profile_Semantic_Roles::validate_assignment('link.linkedin', 'text', 'profile.new', $configuration)), 'A link role is refused on a non-URL field.');
semantic_roles_assert(is_wp_error(IARF_Profile_Semantic_Roles::validate_assignment('link.tiktok', 'url', 'profile.new', $configuration)), 'An unknown link type is refused.');
semantic_roles_assert(is_wp_error(IARF_Profile_Semantic_Roles::validate_assignment('Bad Role', 'url', 'profile.new', $configuration)), 'A role outside the store pattern is refused.');
semantic_roles_assert(true === IARF_Profile_Semantic_Roles::validate_assignment('bio', 'text', 'profile.new', $configuration), 'An existing non-link role remains assignable to a text field.');
semantic_roles_assert(true === IARF_Profile_Semantic_Roles::validate_assignment(null, 'url', 'profile.new', $configuration), 'A null role clears the assignment.');

fwrite(STDOUT, 'Profile semantic roles checks passed (' . $assertions . " assertions).\n");
