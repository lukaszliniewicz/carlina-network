<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

function home_url($path = '/') {
    return 'https://example.test' . ('/' === $path ? '/' : '/' . ltrim($path, '/'));
}

function add_query_arg($args, $url) {
    return $url . (false === strpos($url, '?') ? '?' : '&') . http_build_query($args, '', '&', PHP_QUERY_RFC3986);
}

function sanitize_email($email) {
    return trim((string) $email);
}

function is_email($email) {
    return false !== filter_var($email, FILTER_VALIDATE_EMAIL);
}

function sanitize_text_field($value) {
    return trim((string) $value);
}

function sanitize_key($value) {
    return strtolower(preg_replace('/[^a-z0-9_-]/', '', (string) $value));
}

function absint($value) {
    return abs((int) $value);
}

function wp_generate_password($length = 32, $special = true) {
    return str_repeat('A', (int) $length);
}

// The worship query registers its cache-invalidation hooks at load time; this
// harness only exercises the unsubscribe behaviour, so they are ignored.
function add_action(...$args) { unset($args); }

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-notification-reminders.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

class Calendar_Unsubscribe_Test_Harness {
    use IARF_Cal_Notification_Reminders_Trait;
}

final class Calendar_Unsubscribe_Fake_Wpdb {
    public $prefix = 'wp_';
    public $rows = [];
    public $updates = [];
    public $last_table = '';
    public $insert_id = 0;

    public function prepare($query, ...$args) {
        if (1 === count($args) && is_array($args[0])) {
            $args = $args[0];
        }
        foreach ($args as $arg) {
            $replacement = is_int($arg) ? (string) $arg : "'" . addslashes((string) $arg) . "'";
            $query = preg_replace('/%[sd]/', $replacement, $query, 1);
        }
        return $query;
    }

    public function get_var($query) {
        preg_match('/FROM\s+(\S+)/i', $query, $table_match);
        $table = $table_match[1] ?? '';
        if (preg_match('/id\s*=\s*(\d+)/i', $query, $id_match)) {
            foreach ($this->rows[$table] ?? [] as $row) {
                if ((int) $row->id === (int) $id_match[1] && (!str_contains($query, "status = 'active'") || 'active' === $row->status)) return $row->id;
            }
        }
        return null;
    }

    public function insert($table, $data) {
        foreach ($this->rows[$table] ?? [] as $row) {
            if (isset($data['token_hash'], $data['action']) && $row->token_hash === $data['token_hash'] && $row->action === $data['action']) return false;
        }
        $this->insert_id++;
        $data['id'] = $this->insert_id;
        $this->rows[$table][] = (object) $data;
        return 1;
    }

    public function get_row($query) {
        preg_match('/FROM\s+(\S+)/i', $query, $table_match);
        $table = $table_match[1] ?? '';
        $this->last_table = $table;
        if (str_contains($table, 'unsubscribe_tokens')) {
            preg_match("/token_hash\s*=\s*'([^']+)'/i", $query, $hash_match);
            preg_match("/action\s*=\s*'([^']+)'/i", $query, $action_match);
            foreach ($this->rows[$table] ?? [] as $row) {
                if ($row->token_hash === stripslashes($hash_match[1] ?? '') && $row->action === stripslashes($action_match[1] ?? '')) return clone $row;
            }
            return null;
        }
        if (preg_match('/id\s*=\s*(\d+)/i', $query, $id_match)) {
            foreach ($this->rows[$table] ?? [] as $row) if ((int) $row->id === (int) $id_match[1]) return clone $row;
        }
        return null;
    }

    public function query($query) {
        if (preg_match('/^(START TRANSACTION|COMMIT|ROLLBACK)$/i', trim($query))) return 1;
        if (preg_match("/INSERT IGNORE INTO\s+(\S+).*?SELECT SHA2\(token, 256\),\s*'([^']+)',\s*id.*?FROM\s+(\S+)/is", $query, $match)) {
            $target = $match[1];
            $action = $match[2];
            $source = $match[3];
            $counts = [];
            foreach ($this->rows[$source] ?? [] as $row) {
                $legacy = (string) ($row->token ?? '');
                if (1 === preg_match('/\A[A-Za-z0-9_-]{32,64}\z/', $legacy)) $counts[$legacy] = ($counts[$legacy] ?? 0) + 1;
            }
            $inserted = 0;
            foreach ($this->rows[$source] ?? [] as $row) {
                $legacy = (string) ($row->token ?? '');
                if (($counts[$legacy] ?? 0) !== 1) continue;
                $hash = hash('sha256', $legacy);
                $exists = false;
                foreach ($this->rows[$target] ?? [] as $capability) {
                    if ($capability->token_hash === $hash && $capability->action === $action) $exists = true;
                }
                if ($exists) continue;
                $this->insert_id++;
                $this->rows[$target][] = (object) [
                    'id' => $this->insert_id,
                    'token_hash' => $hash,
                    'action' => $action,
                    'subscription_id' => (int) $row->id,
                    'expires_at' => gmdate('Y-m-d H:i:s', time() + 7 * 86400),
                    'consumed_at' => null,
                    'created_at' => gmdate('Y-m-d H:i:s'),
                ];
                $inserted++;
            }
            return $inserted;
        }
        if (preg_match("/UPDATE\s+(\S+)\s+AS legacy_row\s+INNER JOIN\s+(\S+)\s+AS capability.*?capability\.action\s*=\s*'([^']+)'.*?SET legacy_row\.token\s*=\s*''/is", $query, $match)) {
            $source = $match[1];
            $target = $match[2];
            $action = $match[3];
            $cleared = 0;
            foreach ($this->rows[$source] ?? [] as $row) {
                $legacy = (string) ($row->token ?? '');
                foreach ($this->rows[$target] ?? [] as $capability) {
                    if ($capability->action === $action && (int) $capability->subscription_id === (int) $row->id && $capability->token_hash === hash('sha256', $legacy)) {
                        $row->token = '';
                        $cleared++;
                        break;
                    }
                }
            }
            return $cleared;
        }
        if (preg_match('/UPDATE\s+(\S+)\s+SET\s+consumed_at\s*=\s*UTC_TIMESTAMP\(\)\s+WHERE\s+id\s*=\s*(\d+)\s+AND\s+consumed_at\s+IS\s+NULL/i', $query, $match)) {
            foreach ($this->rows[$match[1]] ?? [] as $row) {
                if ((int) $row->id === (int) $match[2] && empty($row->consumed_at)) {
                    $row->consumed_at = gmdate('Y-m-d H:i:s');
                    return 1;
                }
            }
            return 0;
        }
        return 0;
    }

    public function update($table, $data, $where, $data_formats = [], $where_formats = []) {
        $this->updates[] = [$table, $data, $where];
        $changed = 0;
        foreach ($this->rows[$table] ?? [] as $row) {
            if ((int) $row->id !== (int) ($where['id'] ?? 0)) continue;
            if (isset($where['email']) && (string) $row->email !== (string) $where['email']) continue;
            foreach ($data as $key => $value) $row->{$key} = $value;
            $changed++;
        }
        return $changed;
    }
}

function calendar_unsubscribe_assert($condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar unsubscribe privacy test failed: {$message}\n");
        exit(1);
    }
}

$token = str_repeat('a', 64);
$email = 'recipient@example.test';
$event_url = Calendar_Unsubscribe_Test_Harness::get_unsubscribe_url('sensitive@example.test', $token);
$reminder_url = Calendar_Unsubscribe_Test_Harness::get_unsubscribe_reminders_url('sensitive@example.test', $token);
calendar_unsubscribe_assert(false !== strpos($event_url, 'token=' . $token), 'event URL carries the existing opaque token');
calendar_unsubscribe_assert(false !== strpos($reminder_url, 'token=' . $token), 'reminder URL carries the existing opaque token');
calendar_unsubscribe_assert(false === strpos($event_url, 'email='), 'event URL contains no email parameter');
calendar_unsubscribe_assert(false === strpos($reminder_url, 'email='), 'reminder URL contains no email parameter');
calendar_unsubscribe_assert(false === strpos($event_url, hash('sha256', 'sensitive@example.test')), 'event URL contains no email hash');
calendar_unsubscribe_assert('' === Calendar_Unsubscribe_Test_Harness::get_unsubscribe_url($email, 'too-short'), 'malformed tokens are not generated into URLs');

$calendar_source = file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php');
$trait_source = file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-notification-reminders.php');
calendar_unsubscribe_assert(false === strpos($calendar_source, "'GET' === \$method && '' !== \$email && '' !== \$token"), 'legacy email+token GET links no longer mutate');
calendar_unsubscribe_assert(false !== strpos($calendar_source, 'Historical email query parameters are ignored'), 'legacy email query values are ignored during confirmation');
calendar_unsubscribe_assert(false !== strpos($calendar_source, "if ('' !== \$token && IARF_Cal_Database::is_valid_unsubscribe_token(\$token))"), 'valid token-only and legacy GET links render confirmation');
calendar_unsubscribe_assert(false !== strpos($calendar_source, "if ('POST' === \$method)"), 'new token-only mutation is POST-gated');
calendar_unsubscribe_assert(false !== strpos($calendar_source, "iarf_cal_unsubscribe_request_value(\$_GET, 'token')"), 'POST clients may carry the opaque token in the token-bearing URL');
calendar_unsubscribe_assert(false !== strpos($calendar_source, "header('Cache-Control: no-store, private')"), 'unsubscribe responses are private and non-storable');
calendar_unsubscribe_assert(false !== strpos($calendar_source, "header('Referrer-Policy: no-referrer')"), 'unsubscribe responses never forward the bearer URL as a referrer');
calendar_unsubscribe_assert(false !== strpos($calendar_source, '<meta name="referrer" content="no-referrer">'), 'unsubscribe confirmation markup repeats the no-referrer policy');
calendar_unsubscribe_assert(false !== strpos($calendar_source, "header('X-Robots-Tag: noindex, nofollow')"), 'unsubscribe responses are hidden from crawlers');
calendar_unsubscribe_assert(false !== strpos($calendar_source, 'iarf_cal_unsubscribe_escape($token, true)'), 'confirmation form token is attribute escaped');
calendar_unsubscribe_assert(false === strpos($calendar_source, "successfully unsubscribed from new event notifications for '"), 'success page does not echo recipient identity');
calendar_unsubscribe_assert(false === strpos($trait_source, "subscriber ' . \$subscription->email"), 'reminder exception logs do not include subscriber email');
calendar_unsubscribe_assert(false === strpos($trait_source, '$e->getMessage()'), 'reminder exception logs do not include raw exception text');

$wpdb = new Calendar_Unsubscribe_Fake_Wpdb();
$wpdb->rows['wp_iarf_cal_subscriptions'] = [(object) ['id' => 7, 'email' => $email, 'token' => '', 'status' => 'active']];
$wpdb->rows['wp_iarf_cal_reminder_subscriptions'] = [(object) ['id' => 8, 'email' => $email, 'token' => '', 'status' => 'active']];
$publication_token = IARF_Cal_Database::issue_unsubscribe_token('publication', 7);
calendar_unsubscribe_assert(1 === preg_match('/\A[a-f0-9]{64}\z/', $publication_token), 'new event capability is 256 bits of lowercase hexadecimal entropy');
$stored_publication = $wpdb->rows['wp_iarf_cal_unsubscribe_tokens'][0] ?? null;
calendar_unsubscribe_assert($stored_publication && $stored_publication->token_hash === hash('sha256', $publication_token), 'only the event capability hash is persisted');
calendar_unsubscribe_assert(false === strpos(json_encode($stored_publication), $publication_token), 'raw event capability is absent from storage');
calendar_unsubscribe_assert(strtotime($stored_publication->expires_at . ' UTC') > time(), 'new event capability expires');
calendar_unsubscribe_assert(IARF_Cal_Database::unsubscribe_user_by_token($publication_token), 'token-only event POST consumes the matching capability');
calendar_unsubscribe_assert('unsubscribed' === $wpdb->rows['wp_iarf_cal_subscriptions'][0]->status, 'event scope is updated');
calendar_unsubscribe_assert(!empty($wpdb->rows['wp_iarf_cal_unsubscribe_tokens'][0]->consumed_at), 'event capability is marked consumed');
calendar_unsubscribe_assert(!IARF_Cal_Database::unsubscribe_user_by_token($publication_token), 'event capability replay is rejected without a second mutation');

$reminder_token = IARF_Cal_Database::issue_unsubscribe_token('reminder', 8);
calendar_unsubscribe_assert(IARF_Cal_Database::unsubscribe_reminder_user_by_token($reminder_token), 'reminder token-only mutation consumes a hash-only capability');
calendar_unsubscribe_assert('unsubscribed' === $wpdb->rows['wp_iarf_cal_reminder_subscriptions'][0]->status, 'reminder scope is updated separately');

$wpdb->rows['wp_iarf_cal_subscriptions'][] = (object) ['id' => 9, 'email' => 'later@example.test', 'token' => '', 'status' => 'active'];
$expired_token = IARF_Cal_Database::issue_unsubscribe_token('publication', 9);
$expired_row = $wpdb->rows['wp_iarf_cal_unsubscribe_tokens'][2];
$expired_row->expires_at = gmdate('Y-m-d H:i:s', time() - 1);
calendar_unsubscribe_assert(!IARF_Cal_Database::unsubscribe_user_by_token($expired_token), 'expired event capability is rejected');
calendar_unsubscribe_assert('active' === $wpdb->rows['wp_iarf_cal_subscriptions'][1]->status, 'expired capability leaves the subscription unchanged');
calendar_unsubscribe_assert(!IARF_Cal_Database::unsubscribe_user_by_token(str_repeat('!', 32)), 'invalid token shape is rejected');

$database_source = file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php');
calendar_unsubscribe_assert(false !== strpos($database_source, 'iarf_cal_unsubscribe_tokens'), 'Calendar declares a dedicated capability table');
calendar_unsubscribe_assert(false !== strpos($database_source, 'SHA2(token, 256)') && false !== strpos($database_source, "SET legacy_row.token = ''"), 'legacy raw tokens receive a hashed grace migration and are erased');
calendar_unsubscribe_assert(false !== strpos($database_source, 'capability.subscription_id = legacy_row.id') && false !== strpos($database_source, 'capability.token_hash = SHA2(legacy_row.token, 256)'), 'legacy raw tokens are erased only after the exact source row is represented by a stored hash');
calendar_unsubscribe_assert(false === strpos($database_source, "UPDATE \$source_table SET token = '' WHERE token <> ''"), 'legacy migration never clears excluded or failed source tokens broadly');
calendar_unsubscribe_assert(false !== strpos($database_source, 'INTERVAL 7 DAY'), 'legacy capabilities have a bounded grace period');
calendar_unsubscribe_assert(false !== strpos($database_source, "revoke_unsubscribe_tokens('publication'") && false !== strpos($database_source, "revoke_unsubscribe_tokens('reminder'"), 'resubscription revokes prior Calendar capabilities');
calendar_unsubscribe_assert(false !== strpos($database_source, 'cleanup_unsubscribe_tokens') && false !== strpos($calendar_source, 'iarf_cal_cleanup_unsubscribe_tokens'), 'Calendar schedules bounded capability cleanup');

$wpdb = new Calendar_Unsubscribe_Fake_Wpdb();
$unique_legacy = str_repeat('u', 32);
$duplicate_legacy = str_repeat('d', 32);
$wpdb->rows['wp_iarf_cal_subscriptions'] = [
    (object) ['id' => 21, 'email' => 'unique@example.test', 'token' => $unique_legacy, 'status' => 'active'],
    (object) ['id' => 22, 'email' => 'duplicate-one@example.test', 'token' => $duplicate_legacy, 'status' => 'active'],
    (object) ['id' => 23, 'email' => 'duplicate-two@example.test', 'token' => $duplicate_legacy, 'status' => 'active'],
    (object) ['id' => 24, 'email' => 'malformed@example.test', 'token' => 'too-short', 'status' => 'active'],
];
$wpdb->rows['wp_iarf_cal_reminder_subscriptions'] = [
    (object) ['id' => 31, 'email' => 'malformed-reminder@example.test', 'token' => 'bad', 'status' => 'active'],
];
$migration = (new ReflectionClass(IARF_Cal_Database::class))->getMethod('migrate_legacy_unsubscribe_tokens');
$migration->setAccessible(true);
$migration->invoke(null);
calendar_unsubscribe_assert('' === $wpdb->rows['wp_iarf_cal_subscriptions'][0]->token, 'exactly migrated unique legacy token is erased from its source row');
calendar_unsubscribe_assert($duplicate_legacy === $wpdb->rows['wp_iarf_cal_subscriptions'][1]->token && $duplicate_legacy === $wpdb->rows['wp_iarf_cal_subscriptions'][2]->token, 'duplicate legacy tokens excluded from migration are retained for reconciliation');
calendar_unsubscribe_assert('too-short' === $wpdb->rows['wp_iarf_cal_subscriptions'][3]->token, 'malformed legacy publication token is not destroyed after a zero-or-partial insert');
calendar_unsubscribe_assert('bad' === $wpdb->rows['wp_iarf_cal_reminder_subscriptions'][0]->token, 'zero-insert reminder migration retains the excluded source token');
calendar_unsubscribe_assert(1 === count($wpdb->rows['wp_iarf_cal_unsubscribe_tokens'] ?? []), 'only the unique eligible legacy capability is stored');

echo "Calendar unsubscribe privacy test passed.\n";
