<?php
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/identity/class-email-challenge.php';

$assertions = 0;
function challenge_assert(bool $condition, string $name): void {
    global $assertions;
    $assertions++;
    if (!$condition) throw new RuntimeException($name);
}

$now = 1_800_000_000;
$token = IARF_Email_Challenge::token();
challenge_assert(1 === preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $token), 'a token is 43 URL-safe characters');
challenge_assert($token !== IARF_Email_Challenge::token(), 'each token is new');
$record = IARF_Email_Challenge::record($token, $now + 600);
challenge_assert($record === ['hash' => hash('sha256', $token), 'expires_at' => $now + 600], 'only the hash and the expiry are recorded');
challenge_assert(!str_contains(json_encode($record), $token), 'the token itself is not stored');
challenge_assert(IARF_Email_Challenge::accepts($token, $record, $now), 'the right token is accepted before expiry');
challenge_assert(!IARF_Email_Challenge::accepts($token, $record, $now + 600), 'the token is refused at its expiry time');
challenge_assert(!IARF_Email_Challenge::accepts(IARF_Email_Challenge::token(), $record, $now), 'another token is refused');
challenge_assert(!IARF_Email_Challenge::accepts(substr($token, 0, 42), $record, $now), 'a short token is refused');
challenge_assert(!IARF_Email_Challenge::accepts($token . '=', $record, $now), 'padding is refused');
challenge_assert(!IARF_Email_Challenge::accepts($token, null, $now), 'a missing record is refused');
challenge_assert(!IARF_Email_Challenge::accepts($token, ['expires_at' => $now + 600], $now), 'a record without a hash is refused');
challenge_assert(!IARF_Email_Challenge::accepts($token, ['hash' => $record['hash'], 'expires_at' => '9999999999'], $now), 'a text expiry is refused');

echo "E-mail challenge helper fixtures passed ($assertions assertions).\n";
