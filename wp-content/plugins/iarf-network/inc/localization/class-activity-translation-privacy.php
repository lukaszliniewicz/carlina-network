<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-activity-translation-schema.php';
require_once __DIR__ . '/class-content-translation-schema.php';

/** Metadata-only privacy exports and checked erasure of LOC-01 persistence. */
final class IARF_Activity_Translation_Privacy {
    private const PAGE_SIZE = 50;
    private const ACTOR_PATHS = [ '$.working.actor_id', '$.working.provenance.actor_id', '$.working.written_by', '$.working.accepted_by', '$.working.machine_check.by', '$.working.handed_in.by', '$.working.returned.by', '$.active.actor_id', '$.active.provenance.actor_id', '$.active.written_by', '$.active.accepted_by', '$.active.machine_check.by', '$.active.handed_in.by' ];
    /** Event translations keep the same attribution under `published` for their live text. */
    private const EVENT_ACTOR_PATHS = [ '$.working.actor_id', '$.working.provenance.actor_id', '$.working.written_by', '$.working.accepted_by', '$.working.machine_check.by', '$.working.handed_in.by', '$.working.returned.by', '$.published.actor_id', '$.published.provenance.actor_id', '$.published.written_by', '$.published.accepted_by', '$.published.machine_check.by', '$.published.handed_in.by' ];

    public static function register_hooks() {
        // Register before default-priority native providers change source user_id,
        // including when the translation feature is disabled.
        add_filter( 'wp_privacy_personal_data_exporters', [ __CLASS__, 'register_exporters' ], 5 );
        add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'register_erasers' ], 5 );
        add_action( 'bp_activity_deleted_activities', [ __CLASS__, 'delete_source_data' ] );
    }

    public static function register_exporters( $exporters ) {
        return [ 'iarf-network-activity-translations' => [ 'exporter_friendly_name' => iarf_network_name() . ' activity translations', 'callback' => [ __CLASS__, 'export_data' ] ] ] + $exporters;
    }

    public static function register_erasers( $erasers ) {
        return [ 'iarf-network-activity-translations' => [ 'eraser_friendly_name' => iarf_network_name() . ' activity translations', 'callback' => [ __CLASS__, 'erase_data' ] ] ] + $erasers;
    }

    public static function export_data( $email, $page = 1 ) {
        global $wpdb;
        $user = get_user_by( 'email', $email );
        if ( ! $user ) return [ 'data' => [], 'done' => true ];
        try {
            $tables = self::available_tables();
            $offset = ( max( 1, (int) $page ) - 1 ) * self::PAGE_SIZE;
            $items = []; $done = true;
            if ( isset( $tables['translations'] ) ) {
                [ $condition, $args ] = self::actor_condition( (int) $user->ID );
                $rows = self::rows( 'SELECT activity_id,target_language,working_revision,active_revision,state_json,updated_at FROM %i WHERE ' . $condition . ' ORDER BY activity_id,target_language LIMIT 50 OFFSET %d', array_merge( [ $tables['translations'] ], $args, [ $offset ] ) );
                $done = count( $rows ) < self::PAGE_SIZE;
                foreach ( $rows as $row ) {
                    $state = self::target_state( $row['state_json'] );
                    self::language( $row['target_language'] );
                    $metadata = array_intersect_key( $row, array_flip( [ 'activity_id', 'target_language', 'working_revision', 'active_revision', 'updated_at' ] ) );
                    foreach ( [ 'working', 'active' ] as $head ) {
                        $metadata[$head] = self::head_metadata( $state[$head] ?? null, (int) $user->ID );
                    }
                    $items[] = self::item( 'translation-' . $row['activity_id'] . '-' . $row['target_language'], $metadata );
                }
            }
            if ( isset( $tables['runs'] ) ) {
                $rows = self::rows( 'SELECT id,actor_id,state_json,created_at,updated_at FROM %i WHERE actor_id=%d ORDER BY id LIMIT 50 OFFSET %d', [ $tables['runs'], (int) $user->ID, $offset ] );
                $done = count( $rows ) < self::PAGE_SIZE && $done;
                foreach ( $rows as $row ) {
                    $state = self::state( $row['state_json'] );
                    $metadata = array_intersect_key( $row, array_flip( [ 'id', 'actor_id', 'created_at', 'updated_at' ] ) );
                    if ( ! is_string( $state['status'] ?? null ) || ! in_array( $state['status'], [ 'open', 'cancelled' ], true ) ) throw new RuntimeException();
                    $metadata['status'] = $state['status'];
                    foreach ( [ 'source_language', 'target_language' ] as $key ) {
                        if ( ! is_string( $state[$key] ?? null ) ) throw new RuntimeException();
                        self::language( $state[$key] );
                        $metadata[$key] = $state[$key];
                    }
                    if ( isset( $state['intent'] ) ) {
                        if ( ! is_string( $state['intent'] ) || ! in_array( $state['intent'], [ 'draft', 'activate_private' ], true ) ) throw new RuntimeException();
                        $metadata['intent'] = $state['intent'];
                    } else {
                        foreach ( [ 'pass' => [ 'translate', 'check' ], 'ending' => [ 'draft', 'review', 'publish' ] ] as $key => $allowed ) {
                            if ( ! is_string( $state[$key] ?? null ) || ! in_array( $state[$key], $allowed, true ) ) throw new RuntimeException();
                            $metadata[$key] = $state[$key];
                        }
                        $workers = [];
                        foreach ( (array) ( $state['workers'] ?? [] ) as $worker ) {
                            if ( ! is_string( $worker ) ) throw new RuntimeException();
                            $workers[] = $worker;
                        }
                        $metadata['workers'] = $workers;
                    }
                    $counts = [ 'total' => 0, 'pending' => 0, 'leased' => 0, 'problem' => 0, 'saved' => 0, 'in_review' => 0, 'published' => 0, 'confirmed' => 0, 'corrected' => 0, 'doubted' => 0, 'skipped' => 0, 'refused' => 0, 'failed' => 0, 'cancelled' => 0, 'accepted' => 0, 'unavailable' => 0, 'activated' => 0 ];
                    if ( ! is_array( $state['units'] ?? null ) ) throw new RuntimeException();
                    foreach ( $state['units'] as $unit ) {
                        if ( ! is_array( $unit ) ) throw new RuntimeException();
                        ++$counts['total'];
                        $status = $unit['status'] ?? '';
                        if ( 'handed' === $status ) $status = 'pending';
                        if ( array_key_exists( $status, $counts ) ) ++$counts[$status];
                        $counts['saved'] += ! empty( $unit['outcome']['saved'] ) ? 1 : 0;
                        $counts['activated'] += ! empty( $unit['outcome']['activated'] ) ? 1 : 0;
                    }
                    $metadata['counts'] = $counts;
                    $items[] = self::item( 'run-' . $row['id'], $metadata );
                }
            }
            if ( isset( $tables['versions'] ) ) {
                $rows = self::rows( 'SELECT id,source_kind,source_key,target_language,published_at,mode,accepted_via,written_by,accepted_by,published_by,machine_check FROM %i WHERE written_by=%d OR accepted_by=%d OR published_by=%d OR JSON_UNQUOTE(JSON_EXTRACT(machine_check,\'$.by\'))=%d ORDER BY id LIMIT 50 OFFSET %d', [ $tables['versions'], (int) $user->ID, (int) $user->ID, (int) $user->ID, (int) $user->ID, $offset ] );
                $done = count( $rows ) < self::PAGE_SIZE && $done;
                foreach ( $rows as $row ) {
                    $metadata = array_intersect_key( $row, array_flip( [ 'id', 'source_kind', 'source_key', 'target_language', 'published_at', 'mode', 'accepted_via' ] ) );
                    self::language( (string) $row['target_language'] );
                    $check = is_string( $row['machine_check'] ?? null ) ? json_decode( $row['machine_check'], true ) : null;
                    $metadata['written_by_attributed_to_requester'] = self::is_actor( $row['written_by'] ?? null, (int) $user->ID );
                    $metadata['accepted_by_attributed_to_requester'] = self::is_actor( $row['accepted_by'] ?? null, (int) $user->ID );
                    $metadata['published_by_attributed_to_requester'] = self::is_actor( $row['published_by'] ?? null, (int) $user->ID );
                    $metadata['machine_check_attributed_to_requester'] = is_array( $check ) && self::is_actor( $check['by'] ?? null, (int) $user->ID );
                    $items[] = self::item( 'version-' . $row['id'], $metadata );
                }
            }
            if ( isset( $tables['suggestions'] ) ) {
                $rows = self::rows( 'SELECT id,source_kind,source_key,target_language,passage_key,state,suggested_by,decided_by,by_via,decided_via,created_at,decided_at,text,note FROM %i WHERE suggested_by=%d OR decided_by=%d ORDER BY id LIMIT 50 OFFSET %d', [ $tables['suggestions'], (int) $user->ID, (int) $user->ID, $offset ] );
                $done = count( $rows ) < self::PAGE_SIZE && $done;
                foreach ( $rows as $row ) {
                    $metadata = array_intersect_key( $row, array_flip( [ 'id', 'source_kind', 'source_key', 'target_language', 'passage_key', 'state', 'by_via', 'decided_via', 'created_at', 'decided_at' ] ) );
                    self::language( (string) $row['target_language'] );
                    $metadata['suggested_by_attributed_to_requester'] = self::is_actor( $row['suggested_by'] ?? null, (int) $user->ID );
                    $metadata['decided_by_attributed_to_requester'] = self::is_actor( $row['decided_by'] ?? null, (int) $user->ID );
                    if ( $metadata['suggested_by_attributed_to_requester'] ) {
                        // The requester's own words: the text they suggested and the note they wrote with it.
                        $metadata['suggested_text'] = (string) $row['text'];
                        $metadata['note'] = (string) $row['note'];
                    }
                    $items[] = self::item( 'suggestion-' . $row['id'], $metadata );
                }
            }
            return [ 'data' => $items, 'done' => $done ];
        } catch ( Throwable $error ) {
            return new WP_Error( 'translation_privacy_export_failed', 'Activity translation metadata export could not be completed.', [ 'status' => 503 ] );
        }
    }

    public static function erase_data( $email, $page = 1 ) {
        global $wpdb;
        $user = get_user_by( 'email', $email );
        if ( ! $user ) return self::erase_result( false, false, true );
        try {
            $tables = self::available_tables();
            if ( ! $tables ) return self::erase_result( false, false, true );
            return self::transaction( $tables, static function () use ( $tables, $user ) {
                $actor = (int) $user->ID; $removed = false; $retained = false; $done = true;
                if ( isset( $tables['runs'] ) ) {
                    $runs = self::rows( 'SELECT id,actor_id,resource_key,revision,state_json FROM %i WHERE actor_id=%d ORDER BY id LIMIT 50 FOR UPDATE', [ $tables['runs'], $actor ] );
                    // Freeze every admitted owner run under its row lock before
                    // removing a batch. Native claim/submit then reject cancelled
                    // state, so an unfinished erasure cannot grow new journals.
                    foreach ( $runs as $run ) {
                        $state = self::state( $run['state_json'] );
                        if ( ( $state['id'] ?? null ) !== $run['id'] || ( $state['actor_id'] ?? null ) !== $actor || ( $state['resource_key'] ?? null ) !== $run['resource_key'] || ( $state['revision'] ?? null ) !== (int) $run['revision'] || ! is_array( $state['ids'] ?? null ) || ! is_array( $state['units'] ?? null ) ) throw new RuntimeException();
                        if ( 'cancelled' !== ( $state['status'] ?? null ) ) {
                            $state['status'] = 'cancelled';
                            ++$state['revision'];
                            $json = wp_json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
                            if ( ! is_string( $json ) || 1 !== self::write( 'UPDATE %i SET state_json=%s,revision=%d,updated_at=%s WHERE id=%s AND actor_id=%d AND revision=%d AND BINARY state_json=%s', [ $tables['runs'], $json, $state['revision'], gmdate( 'Y-m-d H:i:s' ), $run['id'], $actor, (int) $run['revision'], $run['state_json'] ] ) ) throw new RuntimeException();
                            $removed = true;
                        }
                    }
                    if ( $runs && isset( $tables['batches'] ) ) {
                        $slots = implode( ',', array_fill( 0, count( $runs ), '%s' ) );
                        $batches = self::rows( 'SELECT id,run_id FROM %i WHERE run_id IN (' . $slots . ') ORDER BY run_id,id LIMIT 50 FOR UPDATE', array_merge( [ $tables['batches'] ], array_column( $runs, 'id' ) ) );
                        foreach ( $batches as $batch ) $removed = self::write( 'DELETE FROM %i WHERE id=%s AND run_id=%s', [ $tables['batches'], $batch['id'], $batch['run_id'] ] ) > 0 || $removed;
                    }
                    foreach ( $runs as $run ) {
                        $format = 'DELETE FROM %i WHERE id=%s AND actor_id=%d';
                        $args = [ $tables['runs'], $run['id'], $actor ];
                        if ( isset( $tables['batches'] ) ) {
                            $format .= ' AND NOT EXISTS (SELECT 1 FROM %i WHERE run_id=%s)';
                            $args[] = $tables['batches']; $args[] = $run['id'];
                        }
                        $deleted = self::write( $format, $args );
                        if ( 0 === $deleted ) $done = false;
                        $removed = $deleted > 0 || $removed;
                    }
                    if ( count( $runs ) >= self::PAGE_SIZE ) $done = false;
                } elseif ( isset( $tables['batches'] ) ) {
                    // Missing ownership table makes attribution of orphan journals unsafe.
                    if ( self::rows( 'SELECT id FROM %i LIMIT 1', [ $tables['batches'] ] ) ) throw new RuntimeException();
                }
                if ( isset( $tables['translations'] ) ) {
                    $activity = self::activity_table();
                    $sources = self::rows( 'SELECT t.activity_id,t.target_language FROM %i AS t INNER JOIN %i AS a ON a.id=t.activity_id WHERE a.user_id=%d ORDER BY t.activity_id,t.target_language LIMIT 50 FOR UPDATE', [ $tables['translations'], $activity, $actor ] );
                    $activity_ids = [];
                    foreach ( $sources as $row ) {
                        $removed = self::write( 'DELETE FROM %i WHERE activity_id=%d AND target_language=%s', [ $tables['translations'], $row['activity_id'], $row['target_language'] ] ) > 0 || $removed;
                        $activity_ids[(int) $row['activity_id']] = true;
                    }
                    // The deleted post's history holds its translated text too.
                    if ( isset( $tables['versions'] ) ) {
                        foreach ( array_keys( $activity_ids ) as $activity_id ) $removed = self::write( "DELETE FROM %i WHERE source_kind='activity' AND source_key=%s", [ $tables['versions'], (string) $activity_id ] ) > 0 || $removed;
                    }
                    if ( count( $sources ) >= self::PAGE_SIZE ) $done = false;
                    [ $condition, $args ] = self::actor_condition( $actor );
                    $budget = self::PAGE_SIZE - count( $sources );
                    $rows = $budget > 0 ? self::rows( 'SELECT activity_id,target_language,state_json FROM %i WHERE ' . $condition . ' ORDER BY activity_id,target_language LIMIT %d FOR UPDATE', array_merge( [ $tables['translations'] ], $args, [ $budget ] ) ) : [];
                    foreach ( $rows as $row ) {
                        $state = self::target_state( $row['state_json'] );
                        [ $state, $changed ] = self::zero_actor( $state, $actor, [ 'working', 'active' ] );
                        if ( ! $changed ) throw new RuntimeException();
                        $json = wp_json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
                        if ( ! is_string( $json ) ) throw new RuntimeException();
                        if ( 1 !== self::write( 'UPDATE %i SET state_json=%s WHERE activity_id=%d AND target_language=%s AND BINARY state_json=%s', [ $tables['translations'], $json, $row['activity_id'], $row['target_language'], $row['state_json'] ] ) ) throw new RuntimeException();
                        $removed = true;
                        $retained = true;
                    }
                    if ( $budget > 0 && count( $rows ) >= $budget ) $done = false;
                    // History names the same person; 0 keeps a person's version a person's.
                    if ( isset( $tables['versions'] ) ) {
                        foreach ( [ 'written_by', 'accepted_by', 'published_by' ] as $column ) {
                            $removed = self::write( 'UPDATE %i SET ' . $column . '=0 WHERE ' . $column . '=%d', [ $tables['versions'], $actor ] ) > 0 || $removed;
                        }
                        $checks = self::rows( "SELECT id,machine_check FROM %i WHERE machine_check IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(machine_check,'$.by'))=%d ORDER BY id LIMIT 50 FOR UPDATE", [ $tables['versions'], $actor ] );
                        foreach ( $checks as $check_row ) {
                            $check = json_decode( (string) $check_row['machine_check'], true );
                            if ( ! is_array( $check ) || ! self::is_actor( $check['by'] ?? null, $actor ) ) throw new RuntimeException();
                            $check['by'] = 0;
                            $json = wp_json_encode( $check, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
                            if ( ! is_string( $json ) || 1 !== self::write( 'UPDATE %i SET machine_check=%s WHERE id=%d AND BINARY machine_check=%s', [ $tables['versions'], $json, (int) $check_row['id'], $check_row['machine_check'] ] ) ) throw new RuntimeException();
                            $removed = true;
                        }
                        if ( count( $checks ) >= self::PAGE_SIZE ) $done = false;
                    }
                }
                if ( isset( $tables['events'] ) ) {
                    [ $condition, $args ] = self::actor_condition( $actor, self::EVENT_ACTOR_PATHS );
                    $events = self::rows( 'SELECT source_kind,source_key,target_language,state_json FROM %i WHERE ' . $condition . ' ORDER BY source_kind,source_key,target_language LIMIT %d FOR UPDATE', array_merge( [ $tables['events'] ], $args, [ self::PAGE_SIZE ] ) );
                    foreach ( $events as $row ) {
                        [ $state, $changed ] = self::zero_actor( self::event_state( $row['state_json'] ), $actor, [ 'working', 'published' ] );
                        if ( ! $changed ) throw new RuntimeException();
                        $json = wp_json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
                        if ( ! is_string( $json ) || 1 !== self::write( 'UPDATE %i SET state_json=%s WHERE source_kind=%s AND source_key=%s AND target_language=%s AND BINARY state_json=%s', [ $tables['events'], $json, $row['source_kind'], $row['source_key'], $row['target_language'], $row['state_json'] ] ) ) throw new RuntimeException();
                        $removed = true; $retained = true;
                    }
                    if ( count( $events ) >= self::PAGE_SIZE ) $done = false;
                }
                if ( isset( $tables['suggestions'] ) ) {
                    // A suggestion is its author's words, so it goes with its note and text. A decision they made
                    // stays on another person's suggestion, unattributed.
                    $removed = self::write( 'DELETE FROM %i WHERE suggested_by=%d', [ $tables['suggestions'], $actor ] ) > 0 || $removed;
                    $removed = self::write( 'UPDATE %i SET decided_by=NULL,decided_note=NULL WHERE decided_by=%d', [ $tables['suggestions'], $actor ] ) > 0 || $removed;
                }
                return self::erase_result( $removed, $retained, $done );
            } );
        } catch ( Throwable $error ) {
            return self::erase_result( false, true, false, [ 'Activity translation erasure requires reconciliation. Please retry.' ] );
        }
    }

    /** Native BuddyPress supplies actual deleted IDs. Verify absence before cleanup. */
    public static function delete_source_data( array $ids ) {
        global $wpdb;
        $borrowed = false;
        $idle = false;
        try {
            $control = new IARF_Database_Transaction_Control( $wpdb );
            $state = self::observe_transaction( $control );
            if ( null === $state ) throw new RuntimeException();
            $borrowed = true === $state;
            $idle = false === $state;
            foreach ( $ids as $id ) if ( ! is_int( $id ) && ! ( is_string( $id ) && ctype_digit( $id ) ) ) throw new RuntimeException();
            $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( $id ) => $id > 0 ) ) );
            if ( ! $ids ) return true;
            $tables = self::available_tables();
            if ( ! isset( $tables['translations'] ) ) return true;
            foreach ( array_chunk( $ids, 100 ) as $chunk ) {
                $cleanup = static function () use ( $tables, $chunk ) {
                    $slots = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
                    $live = self::rows( 'SELECT id FROM %i WHERE id IN (' . $slots . ') ORDER BY id FOR UPDATE', array_merge( [ self::activity_table() ], $chunk ) );
                    $gone = array_values( array_diff( $chunk, array_map( 'intval', array_column( $live, 'id' ) ) ) );
                    if ( $gone ) {
                        $slots = implode( ',', array_fill( 0, count( $gone ), '%d' ) );
                        self::write( 'DELETE FROM %i WHERE activity_id IN (' . $slots . ')', array_merge( [ $tables['translations'] ], $gone ) );
                        if ( isset( $tables['versions'] ) ) {
                            $keys = array_map( 'strval', $gone );
                            $version_slots = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
                            self::write( "DELETE FROM %i WHERE source_kind='activity' AND source_key IN (" . $version_slots . ')', array_merge( [ $tables['versions'] ], $keys ) );
                        }
                        if ( isset( $tables['suggestions'] ) ) {
                            $keys = array_map( 'strval', $gone );
                            $suggestion_slots = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
                            self::write( "DELETE FROM %i WHERE source_kind='activity' AND source_key IN (" . $suggestion_slots . ')', array_merge( [ $tables['suggestions'] ], $keys ) );
                        }
                    }
                    return true;
                };
                if ( $borrowed ) {
                    // Native deletion owns this transaction. Never start or end
                    // it; throw on failure so its owner can roll back the source.
                    if ( true !== self::observe_transaction( $control ) ) throw new RuntimeException();
                    $cleanup();
                    if ( true !== self::observe_transaction( $control ) ) throw new RuntimeException();
                } else {
                    self::transaction( $tables, $cleanup );
                }
            }
            return true;
        } catch ( Throwable $error ) {
            error_log( 'iarf-network: activity translation privacy reconciliation required.' );
            // Unknown ownership must also abort the native action; only a
            // positively idle caller can receive an owned-cleanup WP_Error.
            if ( ! $idle ) throw new RuntimeException( 'Activity translation cleanup requires reconciliation.' );
            return new WP_Error( 'translation_privacy_reconciliation_required', 'Activity translation cleanup requires reconciliation.', [ 'status' => 503 ] );
        }
    }

    /** @phpstan-impure Each observation reads mutable connection state afresh. */
    private static function observe_transaction( IARF_Database_Transaction_Control $control ): ?bool {
        return $control->transaction_state();
    }

    private static function is_actor( $value, int $actor ): bool { return ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && (int) $value === $actor; }

    /** Zeroes the requester's name in the named heads of one text state; reports whether any field named them. */
    private static function zero_actor( array $state, int $actor, array $heads ): array {
        $changed = false;
        foreach ( $heads as $head ) {
            if ( ! is_array( $state[$head] ?? null ) ) continue;
            foreach ( [ 'actor_id', 'written_by', 'accepted_by' ] as $field ) {
                if ( self::is_actor( $state[$head][$field] ?? null, $actor ) ) { $state[$head][$field] = 0; $changed = true; }
            }
            if ( self::is_actor( $state[$head]['provenance']['actor_id'] ?? null, $actor ) ) { $state[$head]['provenance']['actor_id'] = 0; $changed = true; }
            if ( self::is_actor( $state[$head]['machine_check']['by'] ?? null, $actor ) ) { $state[$head]['machine_check']['by'] = 0; $changed = true; }
            if ( self::is_actor( $state[$head]['handed_in']['by'] ?? null, $actor ) ) { $state[$head]['handed_in']['by'] = 0; $changed = true; }
            // A return note is the reviewer's own words, so it leaves with their name.
            if ( self::is_actor( $state[$head]['returned']['by'] ?? null, $actor ) ) { $state[$head]['returned']['by'] = 0; $state[$head]['returned']['note'] = ''; $changed = true; }
        }
        return [ $state, $changed ];
    }

    /** Event translations hold their live text under `published`; a malformed state fails closed. */
    private static function event_state( $json ): array {
        if ( ! is_string( $json ) ) throw new RuntimeException();
        $state = json_decode( $json, true, 64, JSON_THROW_ON_ERROR );
        if ( ! is_array( $state ) ) throw new RuntimeException();
        foreach ( [ 'working', 'published' ] as $head ) {
            if ( null !== ( $state[$head] ?? null ) && ! is_array( $state[$head] ) ) throw new RuntimeException();
            if ( isset( $state[$head]['provenance'] ) && ! is_array( $state[$head]['provenance'] ) ) throw new RuntimeException();
        }
        return $state;
    }

    /** Match only structured actor fields; malformed JSON must fail closed. */
    private static function actor_condition( int $actor, array $paths = self::ACTOR_PATHS ): array {
        $terms = [ 'JSON_VALID(state_json)=0' ]; $args = [];
        foreach ( $paths as $path ) {
            $terms[] = "JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(state_json),state_json,'{}'),%s))=%s";
            $args[] = $path; $args[] = (string) $actor;
        }
        return [ '(' . implode( ' OR ', $terms ) . ')', $args ];
    }

    private static function state( $json ): array {
        if ( ! is_string( $json ) ) throw new RuntimeException();
        $state = json_decode( $json, true, 64, JSON_THROW_ON_ERROR );
        if ( ! is_array( $state ) ) throw new RuntimeException();
        if ( array_key_exists( 'working', $state ) || array_key_exists( 'active', $state ) ) {
            foreach ( [ 'working', 'active' ] as $head ) {
                if ( ! array_key_exists( $head, $state ) || ( null !== $state[$head] && ! is_array( $state[$head] ) ) ) throw new RuntimeException();
                if ( isset( $state[$head]['provenance'] ) && ! is_array( $state[$head]['provenance'] ) ) throw new RuntimeException();
            }
        }
        return $state;
    }

    private static function target_state( $json ): array {
        $state = self::state( $json );
        if ( ! array_key_exists( 'working', $state ) || ! array_key_exists( 'active', $state ) || ! is_array( $state['receipts'] ?? null ) ) throw new RuntimeException();
        return $state;
    }

    private static function head_metadata( $head, int $actor ): array {
        if ( null === $head ) return [];
        if ( ! is_array( $head ) ) throw new RuntimeException();
        $metadata = array_intersect_key( $head, array_flip( [ 'status', 'source_language', 'activation_policy', 'active_working_revision' ] ) );
        foreach ( $metadata as $key => $value ) {
            if ( 'active_working_revision' === $key ) { if ( ! is_int( $value ) || $value < 0 ) throw new RuntimeException(); }
            elseif ( 'source_language' === $key ) self::language( $value );
            elseif ( 'status' === $key && ! in_array( $value, [ 'draft', 'in_review', 'approved' ], true ) ) throw new RuntimeException();
            elseif ( 'activation_policy' === $key && ! in_array( $value, [ 'human_approved', 'model_direct', 'validated_private_run' ], true ) ) throw new RuntimeException();
        }
        $metadata['attributed_to_requester'] = self::is_actor( $head['actor_id'] ?? null, $actor );
        $metadata['provenance_attributed_to_requester'] = self::is_actor( $head['provenance']['actor_id'] ?? null, $actor );
        $metadata['written_by_attributed_to_requester'] = self::is_actor( $head['written_by'] ?? null, $actor );
        $metadata['accepted_by_attributed_to_requester'] = self::is_actor( $head['accepted_by'] ?? null, $actor );
        $metadata['machine_check_attributed_to_requester'] = is_array( $head['machine_check'] ?? null ) && self::is_actor( $head['machine_check']['by'] ?? null, $actor );
        return $metadata;
    }

    private static function language( $value ) {
        if ( ! is_string( $value ) || ! preg_match( '/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/D', $value ) || strlen( $value ) > 35 ) throw new RuntimeException();
    }

    private static function item( string $id, array $metadata ): array {
        $data = [];
        foreach ( $metadata as $key => $value ) $data[] = [ 'name' => $key, 'value' => is_array( $value ) ? wp_json_encode( $value ) : (string) $value ];
        return [ 'group_id' => 'iarf-activity-translations', 'group_label' => iarf_network_name() . ' activity translations', 'item_id' => $id, 'data' => $data ];
    }

    private static function erase_result( bool $removed, bool $retained, bool $done, array $messages = [] ): array {
        if ( $retained && ! $messages ) $messages[] = 'Shared translated text was retained for the lifetime of its source content; matching operator attribution was anonymized. Operator runs and batches are deleted separately.';
        return [ 'items_removed' => $removed, 'items_retained' => $retained, 'messages' => $messages, 'done' => $done ];
    }

    private static function activity_table(): string {
        $bp = buddypress();
        $table = $bp->activity->table_name ?? null;
        if ( ! is_string( $table ) || '' === $table ) throw new RuntimeException();
        $rows = self::rows( 'SELECT TABLE_NAME AS table_name,ENGINE AS table_engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', [ $table ] );
        if ( 1 !== count( $rows ) || $rows[0]['table_name'] !== $table || 'InnoDB' !== $rows[0]['table_engine'] ) throw new RuntimeException();
        return $table;
    }

    private static function available_tables(): array {
        $available = [];
        $candidates = IARF_Activity_Translation_Schema::tables() + [ 'events' => IARF_Content_Translation_Schema::tables()['translations'] ];
        foreach ( $candidates as $kind => $table ) {
            $rows = self::rows( 'SELECT TABLE_NAME AS table_name,ENGINE AS table_engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', [ $table ] );
            if ( ! $rows ) continue;
            if ( 1 !== count( $rows ) || $rows[0]['table_name'] !== $table || 'InnoDB' !== $rows[0]['table_engine'] ) throw new RuntimeException();
            $available[$kind] = $table;
        }
        return $available;
    }

    private static function transaction( array $tables, callable $callback ) {
        global $wpdb;
        $control = new IARF_Database_Transaction_Control( $wpdb ); $owned = false;
        if ( false !== $control->transaction_state() ) throw new RuntimeException();
        try {
            $owned = true;
            [ $ok, $state ] = $control->run_control_and_observe( 'START TRANSACTION' );
            if ( ! $ok || true !== $state ) { if ( false === $state ) $owned = false; throw new RuntimeException(); }
            $result = $callback();
            [ $ok, $state ] = $control->run_control_and_observe( 'COMMIT AND NO CHAIN NO RELEASE' );
            if ( false === $state ) $owned = false;
            if ( ! $ok || false !== $state ) throw new RuntimeException();
            return $result;
        } finally {
            if ( $owned ) $control->run_control_and_observe( 'ROLLBACK AND NO CHAIN NO RELEASE' );
        }
    }

    private static function clean( $diagnostic ): bool { return is_string( $diagnostic ) && '' === $diagnostic; }

    /** @phpstan-impure Reset diagnostics before every checked database operation. */
    private static function prepared( string $format, array $args ): string {
        global $wpdb;
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Developer-owned formats only; identifiers and values are placeholder bindings.
        $sql = $wpdb->prepare( $format, ...$args );
        if ( ! is_string( $sql ) || ! self::clean( $wpdb->last_error ?? null ) ) throw new RuntimeException();
        return $sql;
    }

    private static function rows( string $format, array $args ): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Central checked prepare binds every identifier and value.
        $rows = $wpdb->get_results( self::prepared( $format, $args ), ARRAY_A );
        if ( ! is_array( $rows ) || ! self::clean( $wpdb->last_error ?? null ) ) throw new RuntimeException();
        return $rows;
    }

    private static function write( string $format, array $args ): int {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Central checked prepare binds every identifier and value.
        $count = $wpdb->query( self::prepared( $format, $args ) );
        if ( ! is_int( $count ) || $count < 0 || ! self::clean( $wpdb->last_error ?? null ) ) throw new RuntimeException();
        return $count;
    }
}
