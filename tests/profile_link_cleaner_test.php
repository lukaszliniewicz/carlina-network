<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

$GLOBALS['profile_link_type_filters'] = [];
function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
{
    if (isset($GLOBALS['profile_link_type_filters'][$hook])) {
        return ($GLOBALS['profile_link_type_filters'][$hook])($value, ...$args);
    }
    return $value;
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-link-types.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-link-cleaner.php';

$assertions = 0;
function link_cleaner_assert(bool $condition, string $message): void
{
    global $assertions;
    ++$assertions;
    if (!$condition) {
        fwrite(STDERR, "Profile link cleaner test failed: {$message}\n");
        exit(1);
    }
}

function link_cleaner_table(): array
{
    return [
        // Website: schemes, www, paths, query, fragments and encoding.
        ['website', 'example.org', 'https://example.org', null],
        ['website', 'www.example.org/about', 'https://www.example.org/about', null],
        ['website', '  example.org/path  ', 'https://example.org/path', null],
        ['website', 'https://example.org/path', 'https://example.org/path', null],
        ['website', 'http://example.org/path', 'http://example.org/path', null],
        ['website', 'HTTP://example.org/path', 'http://example.org/path', null],
        ['website', 'http://example.org', 'http://example.org', null],
        ['website', 'example.org/path', 'https://example.org/path', null],
        ['website', '//example.org/path', 'https://example.org/path', null],
        ['website', 'https://example.org', 'https://example.org', null],
        ['website', 'https://example.org/', 'https://example.org/', null],
        ['website', 'https://example.org/?utm_source=x&a=1&b=2#top', 'https://example.org/?a=1&b=2', null],
        ['website', 'https://example.org/?fbclid=1&igsh=2&si=3&gclid=4&q=test', 'https://example.org/?igsh=2&si=3&q=test', null],
        ['website', 'https://example.org/books?ref=shop&spm=a1&scid=7&feature=share&id=5', 'https://example.org/books?ref=shop&spm=a1&scid=7&feature=share&id=5', null],
        ['website', 'https://www.youtube.com/watch?v=abc123&feature=share&si=xyz&t=42', 'https://www.youtube.com/watch?v=abc123&t=42', null],
        ['website', 'https://open.spotify.com/track/1?si=abc', 'https://open.spotify.com/track/1', null],
        ['website', 'https://www.instagram.com/p/xyz/?igshid=abc&hl=en', 'https://www.instagram.com/p/xyz/?hl=en', null],
        ['website', 'https://x.com/someone?ref_src=twsrc%5Etfw&lang=en', 'https://x.com/someone?lang=en', null],
        ['website', 'https://example.org/page?UTM_Medium=email&x=a%20b', 'https://example.org/page?x=a%20b', null],
        ['website', 'https://example.org/café/日本', 'https://example.org/caf%C3%A9/%E6%97%A5%E6%9C%AC', null],
        ['website', 'https://example.org/caf%C3%A9/%E6%97%A5%E6%9C%AC', 'https://example.org/caf%C3%A9/%E6%97%A5%E6%9C%AC', null],
        ['website', 'https://example.org/a%2fb', 'https://example.org/a%2fb', null],
        ['website', 'https://example.org/100%25', 'https://example.org/100%25', null],
        ['website', 'https://example.org/%', 'https://example.org/%25', null],
        ['website', 'https://münchen.de/straße', 'https://xn--mnchen-3ya.de/stra%C3%9Fe', null],
        ['website', 'https://例え.jp/パス', 'https://xn--r8jz45g.jp/%E3%83%91%E3%82%B9', null],
        ['website', 'https://EXAMPLE.ORG/Path', 'https://example.org/Path', null],
        ['website', 'https://example.org./a', 'https://example.org/a', null],
        ['website', 'https://example.org:8443/a', 'https://example.org:8443/a', null],
        ['website', 'https://example.org/#frag', 'https://example.org/', null],
        ['website', 'https://example.org/?utm_source=x', 'https://example.org/', null],
        ['website', 'example.org?x=1', 'https://example.org?x=1', null],

        // LinkedIn: bare names, regional hosts, /in/ and /company/.
        ['linkedin', 'jane-doe', 'https://www.linkedin.com/in/jane-doe', null],
        ['linkedin', '@jane-doe', 'https://www.linkedin.com/in/jane-doe', null],
        ['linkedin', 'linkedin.com/in/jane-doe', 'https://www.linkedin.com/in/jane-doe', null],
        ['linkedin', 'https://nl.linkedin.com/in/jane-doe?trk=abc#x', 'https://www.linkedin.com/in/jane-doe', null],
        ['linkedin', 'http://www.linkedin.com/company/acme/', 'https://www.linkedin.com/company/acme/', null],
        ['linkedin', 'linkedin.com/in/jane-doe/', 'https://www.linkedin.com/in/jane-doe/', null],
        ['linkedin', 'https://www.linkedin.com/school/acme', 'https://www.linkedin.com/school/acme', null],
        ['linkedin', 'https://www.linkedin.com/school/', null, 'profile_link_invalid_path'],
        ['linkedin', 'jane.doe', 'https://www.linkedin.com/in/jane.doe', null],
        ['linkedin', 'linkedin.com', null, 'profile_link_missing_identifier'],
        ['linkedin', 'www.linkedin.com', null, 'profile_link_missing_identifier'],
        ['linkedin', 'linkedin.com.example.org', 'https://www.linkedin.com/in/linkedin.com.example.org', null],
        ['linkedin', 'https://www.linkedin.com:8443/in/jane', null, 'profile_link_invalid_port'],
        ['linkedin', 'josé', 'https://www.linkedin.com/in/jos%C3%A9', null],
        ['linkedin', 'https://www.linkedin.com/in/jane-doe?foo=bar', 'https://www.linkedin.com/in/jane-doe', null],
        ['linkedin', 'https://example.org/in/jane', null, 'profile_link_wrong_host'],
        ['linkedin', 'linkedin.com.example.org/in/jane', null, 'profile_link_wrong_host'],
        ['linkedin', 'linkedin.com@example.org', null, 'profile_link_credentials'],
        ['linkedin', 'https://notlinkedin.com/in/jane', null, 'profile_link_wrong_host'],
        ['linkedin', 'https://www.linkedin.com/jane', null, 'profile_link_invalid_path'],
        ['linkedin', 'https://www.linkedin.com/in/', null, 'profile_link_invalid_path'],
        ['linkedin', 'https://www.linkedin.com/in/jane/extra', null, 'profile_link_invalid_path'],

        // Facebook: bare names and mobile hosts.
        ['facebook', 'jane', 'https://www.facebook.com/jane', null],
        ['facebook', '@jane.doe', 'https://www.facebook.com/jane.doe', null],
        ['facebook', 'jane.doe', 'https://www.facebook.com/jane.doe', null],
        ['facebook', 'm.facebook.com/jane.doe', 'https://www.facebook.com/jane.doe', null],
        ['facebook', 'https://www.facebook.com/jane.doe?v=1#top', 'https://www.facebook.com/jane.doe', null],
        ['facebook', 'fb.com/jane', 'https://www.facebook.com/jane', null],
        ['facebook', 'https://www.facebook.com/profile.php?id=100012345678901', 'https://www.facebook.com/profile.php?id=100012345678901', null],
        ['facebook', 'https://m.facebook.com/profile.php?id=100012345678901&utm_source=x#top', 'https://www.facebook.com/profile.php?id=100012345678901', null],
        ['facebook', 'facebook.com/profile.php?id=100012345678901&foo=bar', 'https://www.facebook.com/profile.php?id=100012345678901', null],
        ['facebook', 'https://www.facebook.com/profile.php', null, 'profile_link_missing_identifier'],
        ['facebook', 'https://www.facebook.com/profile.php?foo=bar', null, 'profile_link_missing_identifier'],
        ['facebook', 'https://www.facebook.com/profile.php?id=', null, 'profile_link_missing_identifier'],
        ['facebook', 'https://www.facebook.com/profile.php?id=abc', null, 'profile_link_invalid_identifier'],
        ['facebook', 'https://www.facebook.com/people/Jane-Doe/100012345678901', 'https://www.facebook.com/people/Jane-Doe/100012345678901', null],
        ['facebook', 'https://m.facebook.com/people/Jane-Doe/100012345678901?x=1', 'https://www.facebook.com/people/Jane-Doe/100012345678901', null],
        ['facebook', 'https://www.facebook.com/share/1AbCdEf/?mibextid=x', 'https://www.facebook.com/share/1AbCdEf/', null],
        ['facebook', 'facebook.com', null, 'profile_link_missing_identifier'],
        ['facebook', 'https://www.facebook.com:443/jane', null, 'profile_link_invalid_port'],
        ['facebook', 'https://example.org/jane', null, 'profile_link_wrong_host'],

        // Instagram: bare names and tracking removal.
        ['instagram', '@jane.doe', 'https://www.instagram.com/jane.doe', null],
        ['instagram', 'jane.doe', 'https://www.instagram.com/jane.doe', null],
        ['instagram', 'instagram.com/jane.doe', 'https://www.instagram.com/jane.doe', null],
        ['instagram', 'http://instagram.com/jane.doe', 'https://www.instagram.com/jane.doe', null],
        ['instagram', 'https://www.instagram.com/jane.doe/?igsh=abc', 'https://www.instagram.com/jane.doe/', null],

        // YouTube: handle and channel paths.
        ['youtube', 'jane', 'https://www.youtube.com/@jane', null],
        ['youtube', 'jane.doe', 'https://www.youtube.com/@jane.doe', null],
        ['youtube', '@jane', 'https://www.youtube.com/@jane', null],
        ['youtube', 'youtube.com/@jane?si=xyz', 'https://www.youtube.com/@jane', null],
        ['youtube', 'https://m.youtube.com/channel/UC123', 'https://www.youtube.com/channel/UC123', null],
        ['youtube', 'https://www.youtube.com/c/Name', 'https://www.youtube.com/c/Name', null],
        ['youtube', 'https://www.youtube.com/user/Name', 'https://www.youtube.com/user/Name', null],
        ['youtube', 'https://www.youtube.com/watch?v=123', null, 'profile_link_invalid_path'],
        ['youtube', 'https://www.youtube.com/@', null, 'profile_link_invalid_path'],

        // X: x.com and twitter.com both canonicalize to x.com.
        ['x', '@jack', 'https://x.com/jack', null],
        ['x', 'jack', 'https://x.com/jack', null],
        ['x', 'twitter.com/jack', 'https://x.com/jack', null],
        ['x', 'https://www.twitter.com/jack?s=20', 'https://x.com/jack', null],
        ['x', 'https://x.com/jack/', 'https://x.com/jack/', null],
        ['x', 'https://x.com/', null, 'profile_link_missing_identifier'],
        ['x', 'https://x.com/jack/status/1', null, 'profile_link_invalid_path'],
        ['x', 'jane.doe', 'https://x.com/jane.doe', null],

        // Mastodon: @name@server and /@ paths on any public host.
        ['mastodon', '@jane@mastodon.social', 'https://mastodon.social/@jane', null],
        ['mastodon', 'https://mastodon.social/@jane', 'https://mastodon.social/@jane', null],
        ['mastodon', 'https://mastodon.social/@jane?utm_source=x', 'https://mastodon.social/@jane', null],
        ['mastodon', 'https://fosstodon.org/@someone@example.org', 'https://fosstodon.org/@someone@example.org', null],
        ['mastodon', '@jane@münchen.social', 'https://xn--mnchen-3ya.social/@jane', null],
        ['mastodon', 'https://mastodon.social:8443/@jane', 'https://mastodon.social:8443/@jane', null],
        ['mastodon', '@jane@mastodon.social:8443', 'https://mastodon.social:8443/@jane', null],
        ['mastodon', '@jane', null, 'profile_link_invalid_identifier'],
        ['mastodon', 'https://mastodon.social/jane', null, 'profile_link_invalid_path'],

        // Bluesky: handles and bsky.app profile paths.
        ['bluesky', '@alice.bsky.social', 'https://bsky.app/profile/alice.bsky.social', null],
        ['bluesky', 'alice.bsky.social', 'https://bsky.app/profile/alice.bsky.social', null],
        ['bluesky', 'https://bsky.app/profile/alice.bsky.social', 'https://bsky.app/profile/alice.bsky.social', null],
        ['bluesky', 'https://www.bsky.app/profile/alice.bsky.social?x=1', 'https://bsky.app/profile/alice.bsky.social', null],
        ['bluesky', 'https://example.org/profile/alice', null, 'profile_link_wrong_host'],
        ['bluesky', 'https://bsky.app/', null, 'profile_link_missing_identifier'],
        ['bluesky', 'alice', null, 'profile_link_invalid_identifier'],
        ['bluesky', '@alice', null, 'profile_link_invalid_identifier'],

        // ORCID: bare/hyphenated iDs and checksum validation.
        ['orcid', '0000-0002-1825-0097', 'https://orcid.org/0000-0002-1825-0097', null],
        ['orcid', '0000000218250097', 'https://orcid.org/0000-0002-1825-0097', null],
        ['orcid', '0000-0002-1694-233X', 'https://orcid.org/0000-0002-1694-233X', null],
        ['orcid', 'https://orcid.org/0000-0002-1825-0097', 'https://orcid.org/0000-0002-1825-0097', null],
        ['orcid', 'www.orcid.org/0000-0002-1825-0097?lang=en', 'https://orcid.org/0000-0002-1825-0097', null],
        ['orcid', '0000-0002-1825-0098', null, 'profile_link_invalid_checksum'],
        ['orcid', '1234-5678', null, 'profile_link_invalid_identifier'],
        ['orcid', 'https://orcid.org/0000-0002-1825-0097/extra', null, 'profile_link_invalid_path'],

        // ResearchGate and Academia.
        ['researchgate', 'Jane-Doe', 'https://www.researchgate.net/profile/Jane-Doe', null],
        ['researchgate', 'researchgate.net/profile/Jane-Doe', 'https://www.researchgate.net/profile/Jane-Doe', null],
        ['researchgate', 'https://www.researchgate.net/Jane-Doe', null, 'profile_link_invalid_path'],
        ['academia', 'https://independent.academia.edu/Jane-Doe', 'https://independent.academia.edu/Jane-Doe', null],
        ['academia', 'https://www.academia.edu/Jane-Doe', 'https://www.academia.edu/Jane-Doe', null],
        ['academia', 'Jane-Doe', null, 'profile_link_full_address_required'],
        ['academia', 'jane.doe', null, 'profile_link_full_address_required'],

        // Refusals shared across types.
        ['tiktok', 'jane', null, 'profile_link_unknown_type'],
        ['website', '', null, 'profile_link_empty'],
        ['website', '   ', null, 'profile_link_empty'],
        ['website', str_repeat('a', 2001), null, 'profile_link_too_long'],
        ['website', 'https://example.org/' . str_repeat('ж', 400), null, 'profile_link_too_long'],
        ['website', "https://example.org/\n", null, 'profile_link_invalid_characters'],
        ['website', "https://example.org/\x00", null, 'profile_link_invalid_characters'],
        ['website', "\xff", null, 'profile_link_invalid_characters'],
        ['website', 'https://example.org/a b', null, 'profile_link_contains_spaces'],
        ['website', 'javascript:alert(1)', null, 'profile_link_scheme_not_allowed'],
        ['website', 'data:text/html,hello', null, 'profile_link_scheme_not_allowed'],
        ['website', 'ftp://example.org/file', null, 'profile_link_scheme_not_allowed'],
        ['website', 'mailto:jane@example.org', null, 'profile_link_scheme_not_allowed'],
        ['website', 'https://user:pass@example.org/', null, 'profile_link_credentials'],
        ['website', 'https://user@example.org/', null, 'profile_link_credentials'],
        ['website', 'https://127.0.0.1/', null, 'profile_link_ip_address'],
        ['website', 'https://[::1]/', null, 'profile_link_ip_address'],
        ['website', 'https://2130706433/', null, 'profile_link_ip_address'],
        ['website', 'https://localhost/', null, 'profile_link_local_host'],
        ['website', 'https://intranet/path', null, 'profile_link_local_host'],
        ['website', 'https://printer.local/', null, 'profile_link_local_host'],
        ['website', 'https://example.org:99999/', null, 'profile_link_invalid_port'],
        ['website', 'https://example.org:abc/', null, 'profile_link_invalid_port'],
        ['website', 'https://-example.org/', null, 'profile_link_invalid_host'],
        ['website', 'https://example..org/', null, 'profile_link_invalid_host'],
        ['website', 'https://exa_mple.org/', null, 'profile_link_invalid_host'],
        ['website', 'http://', null, 'profile_link_missing_host'],
        ['website', '/path', null, 'profile_link_missing_host'],
    ];
}

$types = IARF_Profile_Link_Types::all();
$expected_keys = ['website', 'linkedin', 'facebook', 'instagram', 'youtube', 'x', 'mastodon', 'bluesky', 'orcid', 'researchgate', 'academia'];
link_cleaner_assert(array_keys($types) === $expected_keys, 'The data file provides the eleven link types in order.');
foreach ($types as $key => $type) {
    link_cleaner_assert(($type['key'] ?? null) === $key, "The {$key} type declares its matching key.");
    link_cleaner_assert(is_string($type['name'] ?? null) && '' !== $type['name'], "The {$key} type has a display name.");
    link_cleaner_assert(($type['role'] ?? null) === 'link.' . $key, "The {$key} type declares its role.");
    link_cleaner_assert(is_array($type['hosts'] ?? null), "The {$key} type declares allowed hosts.");
    link_cleaner_assert(array_key_exists('bare', $type), "The {$key} type declares how bare names expand.");
    link_cleaner_assert(is_string($type['example'] ?? null) && '' !== $type['example'], "The {$key} type has an example.");
    link_cleaner_assert(!str_contains(json_encode($type), 'IARF'), "The {$key} type has no user-visible IARF text.");
}

$cleaner = new IARF_Profile_Link_Cleaner();
foreach ($types as $key => $type) {
    $example = $type['example'];
    $result = $cleaner->clean($key, $example);
    link_cleaner_assert(($result['ok'] ?? false) === true && ($result['value'] ?? null) === $example, "The {$key} example is a fixed point.");
}

$table = link_cleaner_table();
link_cleaner_assert(count($table) >= 60, 'The cleaner table has at least sixty inputs.');
$accepted = 0;
foreach ($table as [$type, $input, $expected, $expected_code]) {
    $first = $cleaner->clean($type, $input);
    $label = $type . ':' . (is_string($input) ? $input : gettype($input));
    if (null === $expected) {
        link_cleaner_assert(($first['ok'] ?? null) === false, "{$label} must be refused.");
        link_cleaner_assert(is_string($first['code'] ?? null) && '' !== $first['code'], "{$label} refusal must carry a code.");
        link_cleaner_assert($first['code'] === $expected_code, "{$label} must use {$expected_code}, got {$first['code']}.");
        $again = $cleaner->clean($type, $input);
        link_cleaner_assert($again === $first, "{$label} refusal code must be stable.");
    } else {
        ++$accepted;
        link_cleaner_assert(($first['ok'] ?? false) === true, "{$label} must be accepted.");
        link_cleaner_assert(($first['value'] ?? null) === $expected, "{$label} must become {$expected}, got " . var_export($first['value'] ?? null, true));
        $second = $cleaner->clean($type, $first['value']);
        link_cleaner_assert(($second['ok'] ?? false) === true && $second['value'] === $first['value'], "{$label} cleaning twice must return the same value.");
        link_cleaner_assert($cleaner->stored_value_is_valid($type, $first['value']) === true, "{$label} cleaned value must be a valid stored value.");
        link_cleaner_assert($cleaner->stored_value_is_valid($type, $input) === false || $input === $first['value'], "{$label} uncleaned input must not pass the stored-value check.");
    }
}
link_cleaner_assert($accepted >= 50, 'The cleaner table covers accepted values for every type.');
link_cleaner_assert($cleaner->stored_value_is_valid('website', '') === true, 'An empty stored value is valid for a link type.');
link_cleaner_assert($cleaner->stored_value_is_valid('website', 'http://example.org') === true, 'A website stored with an explicit http scheme remains valid.');
link_cleaner_assert($cleaner->stored_value_is_valid('website', 'http://EXAMPLE.org') === false, 'A non-canonical stored host is not a valid stored value.');
link_cleaner_assert($cleaner->stored_value_is_valid('website', 'https://example.org/?utm_source=x') === false, 'A stored tracking parameter is not a valid stored value.');
link_cleaner_assert($cleaner->stored_value_is_valid('unknown', 'https://example.org') === false, 'An unknown type has no valid stored values.');

// One neutral filter extends the type registry; an invalid filter falls back.
$GLOBALS['profile_link_type_filters']['profile_link_types'] = static function (array $types): array {
    $types['threads'] = [
        'key' => 'threads',
        'name' => 'Threads',
        'role' => 'link.threads',
        'hosts' => ['threads.net'],
        'bare' => 'https://www.threads.net/@{name}',
        'canonical_host' => 'www.threads.net',
        'paths' => ['/@*', '/t/*'],
        'example' => 'https://www.threads.net/@jane',
    ];
    return $types;
};
$extended = new IARF_Profile_Link_Cleaner();
$extended_result = $extended->clean('threads', 'threads.net/@jane');
link_cleaner_assert(($extended_result['ok'] ?? false) === true && $extended_result['value'] === 'https://www.threads.net/@jane', 'The single filter registers another type for the cleaner.');
$extended_second = $extended->clean('threads', 'threads.net/t/jane.doe?utm_source=x');
link_cleaner_assert(($extended_second['ok'] ?? false) === true && $extended_second['value'] === 'https://www.threads.net/t/jane.doe', 'A filtered type matches its second path template.');
$extended_bare = $extended->clean('threads', 'jane.doe');
link_cleaner_assert(($extended_bare['ok'] ?? false) === true && $extended_bare['value'] === 'https://www.threads.net/@jane.doe', 'A filtered type accepts a bare dotted name.');
$extended_bad = $extended->clean('threads', 'threads.net/other/jane');
link_cleaner_assert(($extended_bad['ok'] ?? null) === false && $extended_bad['code'] === 'profile_link_invalid_path', 'A filtered type refuses a path outside both templates.');
$GLOBALS['profile_link_type_filters']['profile_link_types'] = static fn(array $types): array => [
    'broken' => [
        'key' => 'broken',
        'name' => 'Broken',
        'role' => 'link.broken',
        'hosts' => ['example.org'],
        'bare' => null,
        'paths' => ['no-leading-slash'],
        'example' => 'https://example.org/broken',
    ],
];
link_cleaner_assert(array_keys(IARF_Profile_Link_Types::all()) === $expected_keys, 'An invalid filter result keeps the built-in types.');
link_cleaner_assert(($extended->clean('linkedin', 'linkedin.com/in/jane')['value'] ?? null) === 'https://www.linkedin.com/in/jane', 'The built-in cleaner remains usable after an invalid filter.');
unset($GLOBALS['profile_link_type_filters']['profile_link_types']);

fwrite(STDOUT, 'Profile link cleaner acceptance checks passed (' . $assertions . " assertions).\n");
