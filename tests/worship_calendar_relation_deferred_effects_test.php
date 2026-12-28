<?php
/**
 * Focused contract for deferred worship-relation side effects.
 *
 * The relation rows belong to the caller's transaction, but the public cache
 * bump and the change action do not. This test drives the explicit scope with a
 * stateful fake database: effects must stay queued while the caller owns the
 * transaction, disappear after a verified rollback, and run only after a
 * confirmed commit. Callers that never open a scope must keep the synchronous
 * behaviour.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

if (!class_exists('WP_Error')) {
    class WP_Error {
        public $code;
        public $message;
        public $data;
        public function __construct($code = '', $message = '', $data = array()) {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
}

if (!function_exists('is_wp_error')) {
    function is_wp_error($thing) { return $thing instanceof WP_Error; }
}
if (!function_exists('__')) {
    function __($text, $domain = null) { return $text; }
}
if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value, ...$args) { return $value; }
}
if (!function_exists('do_action')) {
    function do_action($hook, ...$args) {
        $GLOBALS['wd_hooks'][] = array('hook' => $hook, 'args' => $args, 'in_transaction' => $GLOBALS['wd_db']->in_transaction);
        if (in_array((int) ($args[0] ?? 0), $GLOBALS['wd_throwing_event_ids'], true)) {
            throw new RuntimeException('Injected listener failure for event ' . (int) $args[0]);
        }
        return null;
    }
}
if (!function_exists('iarf_cal_bump_public_cache_version')) {
    function iarf_cal_bump_public_cache_version() {
        $GLOBALS['wd_cache_bumps'][] = array('bumped' => true, 'in_transaction' => $GLOBALS['wd_db']->in_transaction);
        return 'version-' . count($GLOBALS['wd_cache_bumps']);
    }
}

final class Worship_Deferred_Transaction_Control {
    private $database;
    public function __construct($database) { $this->database = $database; }
    public function transaction_state() { return $this->database->in_transaction; }
    public function run_query($sql) {
        if ('START TRANSACTION' === $sql) {
            $this->database->control_calls[] = 'START';
            $this->database->in_transaction = true;
            return 0;
        }
        if ('COMMIT AND NO CHAIN NO RELEASE' === $sql) {
            $this->database->control_calls[] = 'COMMIT';
            $this->database->in_transaction = false;
            return 0;
        }
        if ('ROLLBACK AND NO CHAIN NO RELEASE' === $sql) {
            $this->database->control_calls[] = 'ROLLBACK';
            $this->database->in_transaction = false;
            return 0;
        }
        return false;
    }
}
class_alias('Worship_Deferred_Transaction_Control', 'IARF_Database_Transaction_Control');

final class Worship_Deferred_Fake_Wpdb {
    public string $prefix = 'wp_';
    public bool $in_transaction = false;
    public array $control_calls = array();
    public array $writes = array();
    public bool $fail_writes = false;

    public function delete($table, $where, $format = null) {
        if ($this->fail_writes) {
            return false;
        }
        $this->writes[] = array('delete', (string) $table, $where);
        return 1;
    }

    public function insert($table, $data, $format = null) {
        if ($this->fail_writes) {
            return false;
        }
        $this->writes[] = array('insert', (string) $table, $data);
        return 1;
    }
}

function wd_assert($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "Worship deferred-effects contract failed: {$message}\n");
        exit(1);
    }
}

function wd_reset($in_transaction = false) {
    $GLOBALS['wd_db'] = new Worship_Deferred_Fake_Wpdb();
    $GLOBALS['wd_db']->in_transaction = $in_transaction;
    $GLOBALS['wpdb'] = $GLOBALS['wd_db'];
    $GLOBALS['wd_hooks'] = array();
    $GLOBALS['wd_cache_bumps'] = array();
    $GLOBALS['wd_throwing_event_ids'] = array();
    IARF_Cal_Worship_Relation::discard_deferred_relation_effects();
}

function wd_links($offering = 'live-en') {
    return array(array('entity_id' => 100, 'offering_id' => $offering, 'languages' => null));
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-relation.php';

// ---- 1. Legacy caller outside a transaction keeps the synchronous path ------
wd_reset(false);
wd_assert(true === IARF_Cal_Worship_Relation::replace_event_links(11, wd_links()), 'legacy call failed');
wd_assert(array('START', 'COMMIT') === $GLOBALS['wd_db']->control_calls, 'legacy call did not own one transaction');
wd_assert(1 === count($GLOBALS['wd_cache_bumps']), 'legacy call did not bump the cache once');
wd_assert(1 === count($GLOBALS['wd_hooks']), 'legacy call did not dispatch the change action once');
wd_assert(false === $GLOBALS['wd_hooks'][0]['in_transaction'], 'legacy hook ran inside the transaction');

// ---- 2. Legacy caller joining a transaction is unchanged -------------------
wd_reset(true);
wd_assert(true === IARF_Cal_Worship_Relation::replace_event_links(11, wd_links()), 'legacy joined call failed');
wd_assert(array() === $GLOBALS['wd_db']->control_calls, 'legacy joined call controlled a transaction it did not own');
wd_assert(1 === count($GLOBALS['wd_cache_bumps']), 'legacy joined call did not bump the cache');
wd_assert(1 === count($GLOBALS['wd_hooks']), 'legacy joined call did not dispatch the change action');

// ---- 3. Deferred joined writes stay silent until a confirmed commit --------
wd_reset(true);
wd_assert(true === IARF_Cal_Worship_Relation::begin_deferred_relation_effects(), 'scope did not open');
wd_assert(true === IARF_Cal_Worship_Relation::replace_event_links(11, wd_links('live-en')), 'deferred write 11 failed');
wd_assert(true === IARF_Cal_Worship_Relation::replace_event_links(12, wd_links('live-fr')), 'deferred write 12 failed');
// A second write of event 11 replaces the queued payload.
wd_assert(true === IARF_Cal_Worship_Relation::replace_event_links(11, wd_links('live-fr')), 'deferred rewrite 11 failed');
wd_assert(array() === $GLOBALS['wd_db']->control_calls, 'deferred writes controlled a transaction they did not own');
wd_assert(array() === $GLOBALS['wd_cache_bumps'], 'cache bumped before commit');
wd_assert(array() === $GLOBALS['wd_hooks'], 'hook dispatched before commit');

// The caller confirms the commit, then flushes.
$GLOBALS['wd_db']->in_transaction = false;
$failures = IARF_Cal_Worship_Relation::flush_deferred_relation_effects();
wd_assert(array() === $failures, 'a clean flush reported failures');
wd_assert(1 === count($GLOBALS['wd_cache_bumps']), 'flush did not bump the cache exactly once');
wd_assert(false === $GLOBALS['wd_cache_bumps'][0]['in_transaction'], 'cache bumped while the transaction was still open');
wd_assert(2 === count($GLOBALS['wd_hooks']), 'flush did not dispatch exactly one hook per event');
$hook_events = array_map(static fn($entry) => (int) $entry['args'][0], $GLOBALS['wd_hooks']);
sort($hook_events);
wd_assert(array(11, 12) === $hook_events, 'flush dispatched the wrong events');
$hook_11 = array_values(array_filter($GLOBALS['wd_hooks'], static fn($entry) => 11 === (int) $entry['args'][0]))[0];
wd_assert('live-fr' === ($hook_11['args'][1][0]['offering_id'] ?? null), 'coalesced hook did not use the latest links');
wd_assert(false === $hook_11['in_transaction'], 'hook dispatched inside the transaction');

// ---- 4. Discard after a verified rollback drops everything -----------------
wd_reset(true);
wd_assert(true === IARF_Cal_Worship_Relation::begin_deferred_relation_effects(), 'discard scope did not open');
wd_assert(true === IARF_Cal_Worship_Relation::replace_event_links(21, wd_links()), 'discard write failed');
IARF_Cal_Worship_Relation::discard_deferred_relation_effects();
$GLOBALS['wd_db']->in_transaction = false;
wd_assert(array() === IARF_Cal_Worship_Relation::flush_deferred_relation_effects(), 'discarded scope flushed effects');
wd_assert(array() === $GLOBALS['wd_cache_bumps'], 'discarded scope bumped the cache');
wd_assert(array() === $GLOBALS['wd_hooks'], 'discarded scope dispatched a hook');

// ---- 5. Nested scopes fail closed without disturbing the open scope --------
wd_reset(true);
wd_assert(true === IARF_Cal_Worship_Relation::begin_deferred_relation_effects(), 'outer scope did not open');
$nested = IARF_Cal_Worship_Relation::begin_deferred_relation_effects();
wd_assert(is_wp_error($nested), 'nested scope was not refused');
wd_assert('iarf_cal_worship_deferred_scope_nested' === $nested->get_error_code(), 'nested scope refused with the wrong code');
wd_assert(true === IARF_Cal_Worship_Relation::replace_event_links(31, wd_links()), 'write after a refused nested scope failed');
$GLOBALS['wd_db']->in_transaction = false;
wd_assert(array() === IARF_Cal_Worship_Relation::flush_deferred_relation_effects(), 'outer scope did not survive a refused nested begin');
wd_assert(1 === count($GLOBALS['wd_hooks']), 'outer scope lost its queued effect');

// ---- 6. Queue and payload bounds fail closed before any write --------------
wd_reset(true);
wd_assert(true === IARF_Cal_Worship_Relation::begin_deferred_relation_effects(), 'bounded scope did not open');
for ($event_id = 1001; $event_id < 1001 + IARF_Cal_Worship_Relation::MAX_DEFERRED_EVENTS; $event_id++) {
    wd_assert(true === IARF_Cal_Worship_Relation::replace_event_links($event_id, wd_links()), 'bounded fill failed at ' . $event_id);
}
$writes_before = count($GLOBALS['wd_db']->writes);
$overflow = IARF_Cal_Worship_Relation::replace_event_links(2001, wd_links());
wd_assert(is_wp_error($overflow), 'queue overflow was accepted');
wd_assert('iarf_cal_worship_deferred_queue_full' === $overflow->get_error_code(), 'queue overflow used the wrong code');
wd_assert($writes_before === count($GLOBALS['wd_db']->writes), 'queue overflow wrote before failing');
IARF_Cal_Worship_Relation::discard_deferred_relation_effects();

wd_reset(true);
IARF_Cal_Worship_Relation::begin_deferred_relation_effects();
$too_many = array_fill(0, IARF_Cal_Worship_Relation::MAX_LINKS + 1, array('entity_id' => 100, 'offering_id' => 'live-en'));
$unbounded = IARF_Cal_Worship_Relation::replace_event_links(41, $too_many);
wd_assert(is_wp_error($unbounded), 'oversized link payload was accepted');
wd_assert('iarf_cal_worship_deferred_links_unbounded' === $unbounded->get_error_code(), 'oversized payload used the wrong code');
wd_assert(array() === $GLOBALS['wd_db']->writes, 'oversized payload wrote before failing');
IARF_Cal_Worship_Relation::discard_deferred_relation_effects();

// ---- 7. Post-commit failures are reported without payloads -----------------
wd_reset(true);
IARF_Cal_Worship_Relation::begin_deferred_relation_effects();
IARF_Cal_Worship_Relation::replace_event_links(51, wd_links('secret-offering-51'));
IARF_Cal_Worship_Relation::replace_event_links(52, wd_links('secret-offering-52'));
$GLOBALS['wd_throwing_event_ids'] = array(52);
$GLOBALS['wd_db']->in_transaction = false;
$failures = IARF_Cal_Worship_Relation::flush_deferred_relation_effects();
wd_assert(1 === count($GLOBALS['wd_cache_bumps']), 'a failing hook suppressed the cache bump');
wd_assert(2 === count($GLOBALS['wd_hooks']), 'a failing hook stopped the remaining dispatch');
wd_assert(array(array('event_id' => 52, 'effect' => 'hook')) === $failures, 'the post-commit failure was not reported exactly');
$encoded = json_encode($failures);
wd_assert(false === strpos($encoded, 'secret-offering'), 'a failure report leaked link payloads');
wd_assert(false === strpos($encoded, 'Injected listener failure'), 'a failure report leaked a captured error message');

// ---- 8. Flushing without a scope is a no-op --------------------------------
wd_reset(false);
wd_assert(array() === IARF_Cal_Worship_Relation::flush_deferred_relation_effects(), 'empty flush reported failures');
wd_assert(array() === $GLOBALS['wd_cache_bumps'], 'empty flush bumped the cache');
wd_assert(array() === $GLOBALS['wd_hooks'], 'empty flush dispatched a hook');

// A later legacy write is immediate again after a scope closes.
wd_assert(true === IARF_Cal_Worship_Relation::replace_event_links(61, wd_links()), 'post-scope legacy write failed');
wd_assert(1 === count($GLOBALS['wd_cache_bumps']), 'post-scope legacy write was still deferred');
wd_assert(1 === count($GLOBALS['wd_hooks']), 'post-scope legacy write did not dispatch');

echo "Worship relation deferred-effects contract passed.\n";
