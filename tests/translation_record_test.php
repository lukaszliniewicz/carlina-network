<?php
/** The shared translation record: passages, fingerprints, digests and the person rule. */
declare(strict_types=1);
define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

final class WP_Error {
    public function __construct(private string $code = '', private string $message = '', private array $data = []) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function apply_filters($hook, $value, ...$args) { return $value; }
function wp_is_serving_rest_request(): bool { return (bool) ($GLOBALS['record_rest'] ?? false); }
function get_current_user_id(): int { return (int) ($GLOBALS['record_user'] ?? 0); }
function wp_validate_auth_cookie($cookie = '', $scheme = '') { return (int) ($GLOBALS['record_cookie_user'] ?? 0); }
function wp_verify_nonce($nonce, $action): bool { return 'wp_rest' === $action && 'record-nonce' === $nonce; }

final class Translation_Record_Test_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $versions = [];
    public array $last = ['sql' => '', 'args' => []];

    public function prepare(string $query, ...$args): string {
        if (1 === count($args) && is_array($args[0])) $args = $args[0];
        $index = 0;
        $sql = preg_replace_callback('/%([isd])/i', function ($matches) use (&$index, $args) {
            $value = $args[$index++] ?? '';
            if ('i' === strtolower($matches[1])) return '`' . str_replace('`', '``', (string) $value) . '`';
            if ('d' === strtolower($matches[1])) return (string) (int) $value;
            return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], (string) $value) . "'";
        }, $query);
        $this->last = ['sql' => $sql, 'args' => $args];
        return $sql;
    }

    public function get_row(string $sql, $output = null) {
        $this->last_error = '';
        $args = $this->last['sql'] === $sql ? $this->last['args'] : [];
        [, $kind, $key, $language] = $args;
        $matches = array_values(array_filter($this->versions, static fn($row) => $row['source_kind'] === $kind && $row['source_key'] === $key && $row['target_language'] === $language && (null !== $row['written_by'] || null !== $row['accepted_by'])));
        usort($matches, static fn($a, $b) => $b['id'] <=> $a['id']);
        return $matches[0] ?? null;
    }
}

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-record.php';

function record_assert(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    $GLOBALS['record_assertions'] = ($GLOBALS['record_assertions'] ?? 0) + 1;
}
function record_person_globals(bool $person): void {
    $GLOBALS['record_rest'] = true;
    $GLOBALS['record_user'] = 7;
    $GLOBALS['record_cookie_user'] = $person ? 7 : 0;
    $GLOBALS['wp_rest_auth_cookie'] = $person;
    $GLOBALS['wp_rest_application_password_uuid'] = $person ? '' : '00000000-0000-4000-8000-000000000001';
    $_SERVER['HTTP_X_WP_NONCE'] = 'record-nonce';
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['PHP_AUTH_USER']);
    $_REQUEST = [];
}

/* Passages and fingerprints */
record_assert(['title' => ['field' => 'title', 'format' => 'plain'], 'body' => ['field' => 'html', 'format' => 'html']] === IARF_Translation_Record::PASSAGES['activity'], 'an activity has a plain title passage and an HTML body passage');
record_assert(['title', 'description'] === array_keys(IARF_Translation_Record::PASSAGES['cal_event']), 'an event has a plain title and an HTML description');
record_assert('plain' === IARF_Translation_Record::PASSAGES['cal_event']['title']['format'] && 'html' === IARF_Translation_Record::PASSAGES['cal_event']['description']['format'], 'event passage formats');
record_assert(IARF_Translation_Record::fingerprint('html', '<p>Hi</p>') === IARF_Translation_Contract_V1::fingerprint(['format' => 'html', 'text' => '<p>Hi</p>']), 'fingerprint delegates to the contract');
record_assert(1 === preg_match('/^[a-f0-9]{64}$/D', IARF_Translation_Record::fingerprint('plain', 'Tytuł')), 'fingerprint is 64 hex');
record_assert(['body' => IARF_Translation_Record::fingerprint('html', '<p>Hi</p>')] === IARF_Translation_Record::unit_hashes('activity', ['body' => '<p>Hi</p>']), 'activity unit hashes');
record_assert([] === IARF_Translation_Record::unit_hashes('activity', ['body' => '']), 'empty English is left out');
record_assert(['title' => IARF_Translation_Record::fingerprint('plain', 'Tytuł'), 'body' => IARF_Translation_Record::fingerprint('html', '<p>Hi</p>')] === IARF_Translation_Record::unit_hashes('activity', ['title' => 'Tytuł', 'body' => '<p>Hi</p>']), 'activity unit hashes carry the title fingerprint in its plain format');
record_assert(['body' => IARF_Translation_Record::fingerprint('html', '<p>Hi</p>')] === IARF_Translation_Record::unit_hashes('activity', ['title' => '', 'body' => '<p>Hi</p>']), 'an empty activity title is left out of the unit hashes');
record_assert(['title', 'description'] === array_keys(IARF_Translation_Record::unit_hashes('cal_event', ['title' => 'T', 'description' => '<p>D</p>'])), 'event unit hashes');
record_assert(['description' => IARF_Translation_Record::fingerprint('html', '<p>D</p>')] === IARF_Translation_Record::unit_hashes('cal_event', ['title' => '', 'description' => '<p>D</p>']), 'an empty event title is left out');

/* Digests match the stored source hashes and the queue SQL */
$content = '<p>Hello</p>';
record_assert(hash('sha256', $content) === IARF_Translation_Record::activity_digest($content), 'activity digest equals the source hash');
record_assert(hash('sha256', $content) === IARF_Translation_Record::activity_digest($content, ''), 'an untitled post keeps the body-only digest stored translations were made against');
record_assert(hash('sha256', $content . "\n" . 'Faith > Fear') === IARF_Translation_Record::activity_digest($content, 'Faith > Fear'), 'a titled post digest covers body, newline and title');
record_assert(hash('sha256', $content . "\n" . 'Tytuł ęę') === IARF_Translation_Record::activity_digest($content, 'Tytuł ęę'), 'a multi-byte title digests by its bytes');
record_assert(hash('sha256', "Title\n<p>Body</p>") === IARF_Translation_Record::event_digest('Title', '<p>Body</p>'), 'event digest covers title, newline and description');
$activity_topic_sql = "(SELECT m.meta_value FROM wp_bp_activity_meta m WHERE m.activity_id = r.id AND m.meta_key = 'iarf_topic_title' ORDER BY m.id ASC LIMIT 1)";
record_assert("SHA2(CASE WHEN a.type = 'activity_comment' OR {$activity_topic_sql} IS NULL OR {$activity_topic_sql} = '' THEN a.content ELSE CONCAT(a.content, CHAR(10 USING utf8mb4), {$activity_topic_sql}) END, 256)" === IARF_Translation_Record::activity_digest_sql('wp_bp_activity_meta'), 'activity digest SQL joins the root topic title for posts and leaves replies on their body');
record_assert("SHA2(CONCAT(COALESCE(e.title, ''), CHAR(10 USING utf8mb4), COALESCE(e.description, '')), 256)" === IARF_Translation_Record::EVENT_DIGEST_SQL, 'event digest SQL');
record_assert('wp_iarf_translation_versions' === IARF_Translation_Record::versions_table(new Translation_Record_Test_DB()), 'versions table identity');

/* has_draft and the mirrored columns */
$working = ['html' => '<p>B</p>', 'status' => 'draft', 'written_as' => 'person', 'written_by' => 7, 'source_digest' => str_repeat('a', 64)];
record_assert(1 === IARF_Translation_Record::has_draft('activity', ['state' => ['working' => $working, 'active' => null]]), 'a draft with nothing live has a draft');
record_assert(0 === IARF_Translation_Record::has_draft('activity', ['state' => ['working' => null, 'active' => null]]), 'no working text has no draft');
$live = ['html' => '<p>B</p>', 'mode' => 'review', 'source_digest' => $working['source_digest'], 'version_id' => 12];
record_assert(0 === IARF_Translation_Record::has_draft('activity', ['state' => ['working' => $working, 'active' => $live]]), 'a working text equal to the live text is no draft');
record_assert(1 === IARF_Translation_Record::has_draft('activity', ['state' => ['working' => ['html' => '<p>C</p>'] + $working, 'active' => $live]]), 'different live text is a draft');
record_assert(1 === IARF_Translation_Record::has_draft('activity', ['state' => ['working' => ['title' => 'Inny'] + $working, 'active' => $live]]), 'a different translated title is a draft over the same body');
record_assert(0 === IARF_Translation_Record::has_draft('cal_event', ['state' => ['working' => ['title' => 'T', 'html' => '<p>B</p>'], 'published' => ['title' => 'T', 'html' => '<p>B</p>']]]), 'an event draft equal to the publication is no draft');
record_assert(1 === IARF_Translation_Record::has_draft('cal_event', ['state' => ['working' => ['title' => 'Inny', 'html' => '<p>B</p>'], 'published' => ['title' => 'T', 'html' => '<p>B</p>']]]), 'a changed event title is a draft');
$columns = IARF_Translation_Record::columns('activity', ['state' => ['working' => $working, 'active' => $live]]);
record_assert('draft' === $columns['working_status'] && 'person' === $columns['working_written_as'] && $working['source_digest'] === $columns['working_source_digest'], 'working columns mirror the working text');
record_assert(0 === $columns['has_draft'] && 'review' === $columns['live_mode'] && $working['source_digest'] === $columns['live_source_digest'] && 12 === $columns['live_version_id'], 'live columns mirror the live text');
$empty = IARF_Translation_Record::columns('cal_event', ['state' => ['working' => null, 'published' => null]]);
record_assert(null === $empty['working_status'] && null === $empty['working_written_as'] && null === $empty['working_source_digest'] && 0 === $empty['has_draft'] && null === $empty['live_mode'] && null === $empty['live_source_digest'] && null === $empty['live_version_id'], 'an empty head mirrors nulls');
record_assert([] === IARF_Translation_Record::passages('unknown'), 'an unknown kind has no passages');

/* The person rule follows the served request and its credential */
$GLOBALS['record_rest'] = false;
record_assert(false === IARF_Translation_Record::is_person(), 'a non-REST act is not a person');
record_person_globals(true);
record_assert(true === IARF_Translation_Record::is_person(), 'a browser session with a REST nonce is a person');
record_person_globals(false);
record_assert(false === IARF_Translation_Record::is_person(), 'an application-password act is not a person');
record_person_globals(true);
$GLOBALS['wp_rest_application_password_uuid'] = '00000000-0000-4000-8000-000000000002';
record_assert(false === IARF_Translation_Record::is_person(), 'an exposed application password UUID is not a person');
record_person_globals(true);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer token';
record_assert(false === IARF_Translation_Record::is_person(), 'an Authorization header is not a person');
record_person_globals(true);
$_SERVER['HTTP_X_WP_NONCE'] = 'wrong';
record_assert(false === IARF_Translation_Record::is_person(), 'a missing REST nonce is not a person');
record_person_globals(true);
$_SERVER['HTTP_AUTHORIZATION'] = '';
$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = ' ';
$_SERVER['PHP_AUTH_USER'] = '';
record_assert(true === IARF_Translation_Record::is_person(), 'an empty Authorization, as nginx passes on every request, is no credential');
record_person_globals(true);
$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Basic dXNlcjpwYXNz';
record_assert(false === IARF_Translation_Record::is_person(), 'a redirected Authorization header is not a person');
record_person_globals(true);
record_assert(true === IARF_Translation_Record::is_person(), 'the person rule reads no request-supplied field');

/* A person's passage is the newest version a person wrote or accepted */
$db = new Translation_Record_Test_DB();
$db->versions[] = ['id' => 1, 'source_kind' => 'activity', 'source_key' => '11', 'target_language' => 'pl', 'title' => null, 'html' => '<p>Stara</p>', 'unit_hashes' => json_encode(['body' => IARF_Translation_Record::fingerprint('html', '<p>Hello</p>')]), 'source_hash' => str_repeat('a', 64), 'mode' => 'review', 'written_by' => 7, 'accepted_by' => 7];
record_assert([] === IARF_Translation_Record::person_passages($db, 'activity', '11', 'pl', ['body' => '<p>Nowa</p>'], ['body' => IARF_Translation_Record::fingerprint('html', '<p>Hello</p>')]), 'a different live text is not the person passage');
record_assert(['body'] === IARF_Translation_Record::person_passages($db, 'activity', '11', 'pl', ['body' => '<p>Stara</p>'], ['body' => IARF_Translation_Record::fingerprint('html', '<p>Hello</p>')]), 'the same text against the same English is the person passage');
record_assert([] === IARF_Translation_Record::person_passages($db, 'activity', '11', 'pl', ['body' => '<p>Stara</p>'], ['body' => IARF_Translation_Record::fingerprint('html', '<p>Hello again</p>')]), 'a changed English releases the passage');
record_assert([] === IARF_Translation_Record::person_passages($db, 'activity', '12', 'pl', ['body' => '<p>Stara</p>'], []), 'another item has no person version');
$db->versions[] = ['id' => 2, 'source_kind' => 'activity', 'source_key' => '13', 'target_language' => 'pl', 'title' => null, 'html' => '<p>Bez hasha</p>', 'unit_hashes' => null, 'source_hash' => str_repeat('b', 64), 'mode' => 'review', 'written_by' => null, 'accepted_by' => 9];
record_assert(['body'] === IARF_Translation_Record::person_passages($db, 'activity', '13', 'pl', ['body' => '<p>Bez hasha</p>'], ['body' => str_repeat('c', 64)]), 'a version with no fingerprint was accepted fails closed');
record_assert(['body'] === IARF_Translation_Record::person_passages($db, 'activity', '13', 'pl', ['body' => '<p>Bez hasha</p>'], []), 'an unreadable current English still protects the matching passage');
$db->versions[] = ['id' => 3, 'source_kind' => 'activity', 'source_key' => '13', 'target_language' => 'pl', 'title' => null, 'html' => '<p>Nowsza</p>', 'unit_hashes' => null, 'source_hash' => str_repeat('d', 64), 'mode' => 'model', 'written_by' => null, 'accepted_by' => null];
record_assert(['body'] === IARF_Translation_Record::person_passages($db, 'activity', '13', 'pl', ['body' => '<p>Bez hasha</p>'], []), 'a newer model version is not a person version');
$db->versions[] = ['id' => 4, 'source_kind' => 'activity', 'source_key' => '13', 'target_language' => 'pl', 'title' => null, 'html' => '<p>Nowa osoba</p>', 'unit_hashes' => null, 'source_hash' => str_repeat('e', 64), 'mode' => 'review', 'written_by' => 7, 'accepted_by' => 7];
record_assert([] === IARF_Translation_Record::person_passages($db, 'activity', '13', 'pl', ['body' => '<p>Bez hasha</p>'], []), 'the newest person version replaces the older person passage');
$db->versions[] = ['id' => 5, 'source_kind' => 'cal_event', 'source_key' => 'event:5', 'target_language' => 'pl', 'title' => 'Tytuł', 'html' => '<p>Opis</p>', 'unit_hashes' => null, 'source_hash' => str_repeat('f', 64), 'mode' => 'review', 'written_by' => null, 'accepted_by' => 9];
record_assert(['title', 'description'] === IARF_Translation_Record::person_passages($db, 'cal_event', 'event:5', 'pl', ['title' => 'Tytuł', 'description' => '<p>Opis</p>'], []), 'an event version without fingerprints protects both passages');
record_assert(['title'] === IARF_Translation_Record::person_passages($db, 'cal_event', 'event:5', 'pl', ['title' => 'Tytuł', 'description' => '<p>Inny opis</p>'], []), 'a changed event description is not the person passage while its title stays');
record_assert(true === IARF_Translation_Record::working_is_person(['written_as' => 'person']) && false === IARF_Translation_Record::working_is_person(['written_as' => 'model']) && false === IARF_Translation_Record::working_is_person([]), 'a working text is a person\'s only when marked so');
record_assert(['body'] === IARF_Translation_Record::person_passages($db, 'activity', '11', 'pl', ['title' => '', 'body' => '<p>Stara</p>'], ['body' => IARF_Translation_Record::fingerprint('html', '<p>Hello</p>')]), 'a body-only person version does not protect an empty title passage');

echo 'Translation record test passed (' . ($GLOBALS['record_assertions'] ?? 0) . " assertions).\n";
