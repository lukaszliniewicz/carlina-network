<?php
if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! class_exists( 'IARF_Translation_Contract_V1', false ) ) {
    require_once dirname( __DIR__ ) . '/translation-v1/class-translation-contract-v1.php';
}
if ( ! class_exists( 'IARF_Translation_Review_V1', false ) ) {
    require_once dirname( __DIR__ ) . '/review-v1/class-translation-review-v1.php';
}

/**
 * What both translation stores share: passages, fingerprints, digests, the
 * person rule and the append-only version history.
 *
 * A version is never rewritten. The newest version written or accepted by a
 * person protects its passage until a model's write replaces it deliberately.
 */
final class IARF_Translation_Record {
    /** The version history table, owned by the activity store beside the run journal. */
    public const VERSIONS = 'iarf_translation_versions';

    /** Passage key to its stored field and format. */
    public const PASSAGES = [
        'activity' => [
            'title' => [ 'field' => 'title', 'format' => 'plain' ],
            'body' => [ 'field' => 'html', 'format' => 'html' ],
        ],
        'cal_event' => [
            'title' => [ 'field' => 'title', 'format' => 'plain' ],
            'description' => [ 'field' => 'html', 'format' => 'html' ],
        ],
    ];

    /**
     * The SQL form of activity_digest() over the review queue's aliases (`a` the
     * item, `r` its root): a root post's topic title from its meta row rides after
     * the body, a reply's digest is its body alone (replies carry no title passage).
     *
     * This hashes the raw stored meta bytes, while the PHP digest hashes
     * trim(sanitize_text_field(raw)). The two agree only because every write
     * path stores the title already normalised that way (see the activity
     * write contract and adapters); a title stored any other way would make
     * the queue's digest diverge from the stored slot digests.
     */
    public static function activity_digest_sql( string $meta_table ): string {
        $topic = "(SELECT m.meta_value FROM {$meta_table} m WHERE m.activity_id = r.id AND m.meta_key = 'iarf_topic_title' ORDER BY m.id ASC LIMIT 1)";
        return "SHA2(CASE WHEN a.type = 'activity_comment' OR {$topic} IS NULL OR {$topic} = '' THEN a.content ELSE CONCAT(a.content, CHAR(10 USING utf8mb4), {$topic}) END, 256)";
    }

    /** The same for an event row, over its raw title and description columns. */
    public const EVENT_DIGEST_SQL = "SHA2(CONCAT(COALESCE(e.title, ''), CHAR(10 USING utf8mb4), COALESCE(e.description, '')), 256)";

    /** The contract fingerprint of one passage in its declared format. */
    public static function fingerprint( string $format, string $text ): string {
        return IARF_Translation_Contract_V1::fingerprint( [ 'format' => $format, 'text' => $text ] );
    }

    /**
     * Fingerprints of the English each passage was made against.
     *
     * @param array<string,string> $english Passage key to English text.
     * @return array<string,string>
     */
    public static function unit_hashes( string $kind, array $english ): array {
        $hashes = [];
        foreach ( self::passages( $kind ) as $key => $passage ) {
            $text = (string) ( $english[$key] ?? '' );
            if ( '' !== $text ) $hashes[$key] = self::fingerprint( $passage['format'], $text );
        }
        return $hashes;
    }

    /**
     * The activity's source digest: sha256 over the body, plus a root post's topic
     * title after a newline so a title-only edit selects the post. An untitled
     * post keeps the body-only digest its stored translations were made against.
     */
    public static function activity_digest( string $content, string $title = '' ): string {
        return '' === $title ? hash( 'sha256', $content ) : hash( 'sha256', $content . "\n" . $title );
    }

    /** An event's source digest: sha256 over the raw title and description columns. */
    public static function event_digest( string $title, string $description ): string {
        return hash( 'sha256', $title . "\n" . $description );
    }

    /** Whether a translation run is writing, which is never a person's act. */
    private static int $model_write = 0;

    /**
     * Run a callback as a model's write, whatever credential the request carries.
     *
     * A translation run may be submitted from a signed-in browser; the run's own
     * writes are still a model's. This is a scoped override for the run adapters,
     * never something a request can ask for.
     */
    public static function as_model( callable $callback ) {
        ++self::$model_write;
        try {
            return $callback();
        } finally {
            --self::$model_write;
        }
    }

    /** Whether this request is a person's, never a token's, a run's or a CLI act. */
    public static function is_person(): bool {
        if ( self::$model_write > 0 ) return false;
        if ( ! function_exists( 'iarf_translation_review_ready_v1' ) ) return false;
        if ( ! iarf_translation_review_ready_v1( 1, [ 'is_person_request' ] ) ) return false;
        return true === IARF_Translation_Review_V1::is_person_request();
    }

    /** @return array<string,array{field:string,format:string}> */
    public static function passages( string $kind ): array {
        return self::PASSAGES[$kind] ?? [];
    }

    /** The live slot of a kind: activity activation, event publication. */
    public static function live_slot( string $kind, array $state ): ?array {
        $live = 'activity' === $kind ? ( $state['active'] ?? null ) : ( $state['published'] ?? null );
        return is_array( $live ) ? $live : null;
    }

    /** @return array<string,string> Passage key to its text in one stored slot. */
    public static function texts( string $kind, array $slot ): array {
        $texts = [];
        foreach ( self::passages( $kind ) as $key => $passage ) $texts[$key] = (string) ( $slot[$passage['field']] ?? '' );
        return $texts;
    }

    /** A working text a person wrote. */
    public static function working_is_person( array $working ): bool {
        return 'person' === ( $working['written_as'] ?? null );
    }

    /** A saved working text that differs from the live text, or waits with nothing live. */
    public static function has_draft( string $kind, array $head ): int {
        $state = is_array( $head['state'] ?? null ) ? $head['state'] : [];
        $working = $state['working'] ?? null;
        if ( ! is_array( $working ) ) return 0;
        $live = self::live_slot( $kind, $state );
        if ( null === $live ) return 1;
        foreach ( self::texts( $kind, $working ) as $key => $text ) {
            if ( $text !== ( self::texts( $kind, $live )[$key] ?? '' ) ) return 1;
        }
        return 0;
    }

    /**
     * The section 2 columns, derived from a head in one place for both stores.
     *
     * @return array{working_status:?string,working_written_as:?string,working_source_digest:?string,has_draft:int,live_mode:?string,live_source_digest:?string,live_version_id:?int}
     */
    public static function columns( string $kind, array $head ): array {
        $state = is_array( $head['state'] ?? null ) ? $head['state'] : [];
        $working = is_array( $state['working'] ?? null ) ? $state['working'] : [];
        $live = self::live_slot( $kind, $state );
        return [
            'working_status' => isset( $working['status'] ) && is_string( $working['status'] ) ? $working['status'] : null,
            'working_written_as' => isset( $working['written_as'] ) && is_string( $working['written_as'] ) ? $working['written_as'] : null,
            'working_source_digest' => isset( $working['source_digest'] ) && is_string( $working['source_digest'] ) ? $working['source_digest'] : null,
            'has_draft' => self::has_draft( $kind, $head ),
            'live_mode' => is_array( $live ) && isset( $live['mode'] ) && is_string( $live['mode'] ) ? $live['mode'] : null,
            'live_source_digest' => is_array( $live ) && isset( $live['source_digest'] ) && is_string( $live['source_digest'] ) ? $live['source_digest'] : null,
            'live_version_id' => is_array( $live ) && isset( $live['version_id'] ) ? (int) $live['version_id'] : null,
        ];
    }

    /** The prefixed history table name. */
    public static function versions_table( $database = null ): string {
        global $wpdb;
        $database = $database ?? $wpdb;
        return $database->prefix . self::VERSIONS;
    }

    /** Close the item's open version, if any, in the caller's transaction. */
    public static function close_live_version( $database, string $kind, string $key, string $language, string $at ): void {
        $sql = self::prepared( $database, 'UPDATE %i SET replaced_at=%s WHERE source_kind=%s AND source_key=%s AND target_language=%s AND replaced_at IS NULL', [ self::versions_table( $database ), $at, $kind, $key, $language ] );
        $database->query( $sql );
        if ( ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
    }

    /**
     * Append one version of the text that went live, in the caller's transaction.
     *
     * @param array<string,mixed> $slot The live slot.
     * @return int The new version id.
     */
    public static function insert_version( $database, string $kind, string $key, string $language, array $slot, ?int $actor, string $at ): int {
        $values = [
            'source_kind' => $kind,
            'source_key' => $key,
            'target_language' => $language,
            'title' => (string) ( $slot['title'] ?? '' ),
            'html' => (string) ( $slot['html'] ?? '' ),
            'unit_hashes' => is_array( $slot['unit_hashes'] ?? null ) ? wp_json_encode( $slot['unit_hashes'] ) : null,
            'source_hash' => (string) ( $slot['source_hash'] ?? '' ),
            'mode' => (string) ( $slot['mode'] ?? 'model' ),
            'written_by' => isset( $slot['written_by'] ) ? (int) $slot['written_by'] : null,
            'accepted_by' => isset( $slot['accepted_by'] ) ? (int) $slot['accepted_by'] : null,
            'accepted_at' => isset( $slot['accepted_at'] ) && is_string( $slot['accepted_at'] ) ? $slot['accepted_at'] : null,
            'accepted_via' => isset( $slot['accepted_via'] ) && is_string( $slot['accepted_via'] ) ? $slot['accepted_via'] : null,
            'published_by' => null === $actor ? null : $actor,
            'published_at' => $at,
            'replaced_at' => null,
            'machine_check' => is_array( $slot['machine_check'] ?? null ) ? wp_json_encode( $slot['machine_check'] ) : null,
            'worker' => isset( $slot['worker'] ) && is_string( $slot['worker'] ) ? $slot['worker'] : null,
        ];
        $columns = array_keys( $values );
        $placeholders = [];
        $args = [ self::versions_table( $database ) ];
        foreach ( $values as $value ) {
            if ( null === $value ) { $placeholders[] = 'NULL'; continue; }
            if ( is_int( $value ) ) { $placeholders[] = '%d'; $args[] = $value; continue; }
            $placeholders[] = '%s';
            $args[] = (string) $value;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed developer-owned column list; every value is a placeholder.
        $sql = self::prepared( $database, 'INSERT INTO %i (' . implode( ',', $columns ) . ') VALUES (' . implode( ',', $placeholders ) . ')', $args );
        $database->query( $sql );
        if ( ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        $id = (int) $database->insert_id;
        if ( $id < 1 ) throw new RuntimeException();
        return $id;
    }

    /**
     * The newest version a person wrote or accepted for one item and language.
     *
     * @return array<string,mixed>|null
     */
    public static function newest_person_version( $database, string $kind, string $key, string $language ): ?array {
        $sql = self::prepared( $database, 'SELECT id,title,html,unit_hashes,source_hash,mode,written_by,accepted_by FROM %i WHERE source_kind=%s AND source_key=%s AND target_language=%s AND (written_by IS NOT NULL OR accepted_by IS NOT NULL) ORDER BY id DESC LIMIT 1', [ self::versions_table( $database ), $kind, $key, $language ] );
        $row = $database->get_row( $sql, ARRAY_A );
        if ( ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        return is_array( $row ) ? $row : null;
    }

    /** The item's live version row, or null. */
    public static function current_version( $database, string $kind, string $key, string $language ): ?array {
        $sql = self::prepared( $database, 'SELECT * FROM %i WHERE source_kind=%s AND source_key=%s AND target_language=%s AND replaced_at IS NULL ORDER BY id DESC LIMIT 1', [ self::versions_table( $database ), $kind, $key, $language ] );
        $row = $database->get_row( $sql, ARRAY_A );
        if ( ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        return is_array( $row ) ? $row : null;
    }

    /** One version row of an item, or null. */
    public static function version( $database, string $kind, string $key, string $language, int $id ): ?array {
        $sql = self::prepared( $database, 'SELECT * FROM %i WHERE id=%d AND source_kind=%s AND source_key=%s AND target_language=%s', [ self::versions_table( $database ), $id, $kind, $key, $language ] );
        $row = $database->get_row( $sql, ARRAY_A );
        if ( ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        return is_array( $row ) ? $row : null;
    }

    /** Record an acceptance or a machine check on one version row. */
    public static function annotate_version( $database, int $id, ?array $accepted, ?array $check, ?string $worker = null ): void {
        $set = [];
        $args = [];
        if ( null !== $accepted ) {
            $set[] = 'accepted_by=%d'; $args[] = (int) $accepted['by'];
            $set[] = 'accepted_at=%s'; $args[] = (string) $accepted['at'];
            $set[] = 'accepted_via=%s'; $args[] = (string) $accepted['via'];
        }
        if ( null !== $check ) {
            $set[] = 'machine_check=%s'; $args[] = (string) wp_json_encode( $check );
        }
        if ( null !== $worker ) {
            $set[] = 'worker=%s'; $args[] = $worker;
        }
        if ( [] === $set ) return;
        $args = array_merge( [ self::versions_table( $database ) ], $args, [ $id ] );
        $sql = self::prepared( $database, 'UPDATE %i SET ' . implode( ',', $set ) . ' WHERE id=%d', $args );
        $result = $database->query( $sql );
        if ( ! is_int( $result ) || $result < 1 || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
    }

    /** The text a write lays its sent passages over: a slot made against the current English, else what its fingerprints carry. */
    public static function base( string $kind, array $working, ?array $live, array $english, string $purpose ): array {
        if ( 'publish_model' === $purpose ) {
            // A working slot whose texts are the live texts (has_draft 0: the
            // leftover copy a published text leaves behind) is never a newer
            // body than the live slot, so the live carry below wins over it.
            if ( [] !== $working && 'model' === ( $working['written_as'] ?? null ) && self::same_english( $kind, $working, $english ) && ( null === $live || self::texts( $kind, $working ) !== self::texts( $kind, $live ) ) ) return self::texts( $kind, $working );
        } elseif ( [] !== $working && self::same_english( $kind, $working, $english ) ) {
            return self::texts( $kind, $working );
        }
        if ( null !== $live && self::same_english( $kind, $live, $english ) ) return self::texts( $kind, $live );
        $carried = [];
        if ( 'publish_model' === $purpose ) {
            if ( null !== $live ) $carried = self::carry( $kind, $english, self::texts( $kind, $live ), self::hash_map( $live['unit_hashes'] ?? null ) );
            return $carried;
        }
        if ( [] !== $working ) $carried = self::carry( $kind, $english, self::texts( $kind, $working ), self::hash_map( $working['unit_hashes'] ?? null ) );
        if ( null !== $live ) $carried += self::carry( $kind, $english, self::texts( $kind, $live ), self::hash_map( $live['unit_hashes'] ?? null ) );
        return $carried;
    }

    /** Whether a stored text was made against the current English. */
    private static function same_english( string $kind, array $slot, array $english ): bool {
        $stored = self::hash_map( $slot['unit_hashes'] ?? null );
        if ( [] === $stored ) return false;
        // Text with no fingerprint was never bound to any English (a title a
        // re-stamp dropped the fingerprint for, say): it is not current, however
        // the fingerprinted passages line up.
        foreach ( self::texts( $kind, $slot ) as $key => $text ) if ( '' !== $text && ! isset( $stored[ $key ] ) ) return false;
        foreach ( $stored as $key => $hash ) {
            if ( ! isset( $english[$key] ) ) return false;
            $format = self::PASSAGES[ $kind ][ $key ]['format'] ?? 'html';
            if ( ! hash_equals( (string) $hash, self::fingerprint( $format, (string) $english[ $key ] ) ) ) return false;
        }
        return true;
    }

    /**
     * Text carried across an English change, by the fingerprints recorded with a stored text.
     *
     * @param array<string,string> $english Key to current English.
     * @param array<string,string> $texts   Key to stored text.
     * @param array<string,mixed>  $hashes  Key to the fingerprint that text was made against.
     * @return array<string,string>
     */
    public static function carry( string $kind, array $english, array $texts, array $hashes ): array {
        $by_fp = [];
        foreach ( $texts as $key => $text ) {
            if ( isset( $hashes[ $key ] ) && is_string( $hashes[ $key ] ) ) $by_fp[ $hashes[ $key ] ][] = (string) $key;
        }
        $carried = [];
        foreach ( self::PASSAGES[ $kind ] as $key => $passage ) {
            if ( ! isset( $english[ $key ] ) ) continue;
            $fp = self::fingerprint( $passage['format'], (string) $english[ $key ] );
            if ( isset( $texts[ $key ], $hashes[ $key ] ) && hash_equals( (string) $hashes[ $key ], $fp ) ) $carried[ $key ] = (string) $texts[ $key ];
            elseif ( isset( $by_fp[ $fp ] ) && 1 === count( $by_fp[ $fp ] ) ) $carried[ $key ] = (string) $texts[ $by_fp[ $fp ][0] ];
        }
        return $carried;
    }

    /**
     * Place sent passages on the current ones by key, else by fingerprint.
     *
     * @param array<string,string> $english Key to current English.
     * @param list<array{key:string,fingerprint:string,text:string}> $sent Sent passages.
     * @return array{placed:array<string,string>,refused:list<array{key:string,reason:string,text:?string,placed:?string}>}
     */
    public static function place( string $kind, array $english, array $sent ): array {
        $current = [];
        $by_fp = [];
        foreach ( self::PASSAGES[ $kind ] as $key => $passage ) {
            if ( ! isset( $english[ $key ] ) ) continue;
            $current[ $key ] = self::fingerprint( $passage['format'], (string) $english[ $key ] );
            $by_fp[ $current[ $key ] ][] = $key;
        }
        $placed = [];
        $refused = [];
        foreach ( $sent as $passage ) {
            $key = (string) $passage['key'];
            $fp = (string) $passage['fingerprint'];
            $to = null;
            if ( isset( $current[ $key ] ) ) {
                if ( hash_equals( $current[ $key ], $fp ) ) $to = $key;
                else {
                    $match = isset( $by_fp[ $fp ] ) && 1 === count( $by_fp[ $fp ] ) ? $by_fp[ $fp ][0] : null;
                    $refused[] = [ 'key' => $key, 'reason' => 'source_changed', 'text' => (string) $passage['text'], 'placed' => $match ];
                    continue;
                }
            } elseif ( isset( $by_fp[ $fp ] ) && 1 === count( $by_fp[ $fp ] ) ) {
                $to = $by_fp[ $fp ][0];
            } else {
                $refused[] = [ 'key' => $key, 'reason' => 'unknown_passage', 'text' => (string) $passage['text'], 'placed' => null ];
                continue;
            }
            if ( isset( $placed[ $to ] ) ) {
                $refused[] = [ 'key' => $key, 'reason' => 'unknown_passage', 'text' => (string) $passage['text'], 'placed' => $to ];
                continue;
            }
            $placed[ $to ] = (string) $passage['text'];
        }
        return [ 'placed' => $placed, 'refused' => $refused ];
    }

    /** A stored unit_hashes value as a map of key to hash. */
    public static function hash_map( $stored ): array {
        if ( ! is_string( $stored ) || '' === $stored ) return is_array( $stored ) ? $stored : [];
        $decoded = json_decode( $stored, true, 8 );
        return is_array( $decoded ) ? $decoded : [];
    }

    /** Whether a stored slot's passage is still a person's against the current English. */
    public static function passage_unchanged( string $kind, array $slot, string $key, array $english ): bool {
        $stored = self::hash_map( $slot['unit_hashes'] ?? null );
        if ( ! isset( $stored[ $key ] ) ) return true;
        $format = self::PASSAGES[ $kind ][ $key ]['format'] ?? 'html';
        return isset( $english[ $key ] ) && hash_equals( (string) $stored[ $key ], self::fingerprint( $format, (string) $english[ $key ] ) );
    }

    /**
     * Passage keys of a live text that are still a person's.
     *
     * A key is protected when the live text equals the newest person version's
     * text for it and the English is unchanged, or that version stored no
     * fingerprint for it. Without a readable fingerprint the rule fails closed.
     *
     * @param array<string,string> $live   Passage key to current live text.
     * @param array<string,string> $hashes Passage key to its current English fingerprint.
     * @return list<string>
     */
    public static function person_passages( $database, string $kind, string $key, string $language, array $live, array $hashes ): array {
        return self::person_passages_from_version( self::newest_person_version( $database, $kind, $key, $language ), $kind, $live, $hashes );
    }

    /**
     * The person-passage rule over an already-read newest person version.
     *
     * @param array<string,mixed>|null $version The newest person version row, or null.
     * @param array<string,string> $live   Passage key to current live text.
     * @param array<string,string> $hashes Passage key to its current English fingerprint.
     * @return list<string>
     */
    public static function person_passages_from_version( ?array $version, string $kind, array $live, array $hashes ): array {
        if ( null === $version ) return [];
        $stored = [];
        if ( is_string( $version['unit_hashes'] ?? null ) && '' !== $version['unit_hashes'] ) {
            $decoded = json_decode( $version['unit_hashes'], true, 8 );
            if ( is_array( $decoded ) ) $stored = $decoded;
        }
        $protected = [];
        foreach ( self::texts( $kind, $version ) as $passage => $text ) {
            // An empty passage text (a body-only version's missing title) is
            // nothing a person wrote, so it protects nothing.
            if ( '' === $text || ! array_key_exists( $passage, $live ) || $live[$passage] !== $text ) continue;
            if ( isset( $stored[$passage] ) && isset( $hashes[$passage] ) && ! hash_equals( (string) $stored[$passage], (string) $hashes[$passage] ) ) continue;
            $protected[] = $passage;
        }
        return $protected;
    }

    /** @phpstan-impure Clears diagnostics before preparing a checked statement. */
    private static function prepared( $database, string $format, array $params ): string {
        $database->last_error = '';
        $sql = $database->prepare( $format, ...$params );
        if ( ! is_string( $sql ) || ! self::clean( $database->last_error ?? null ) ) throw new RuntimeException();
        return $sql;
    }

    private static function clean( $diagnostic ): bool {
        return is_string( $diagnostic ) && '' === $diagnostic;
    }
}
