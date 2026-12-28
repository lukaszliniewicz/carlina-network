<?php
if ( ! defined( 'ABSPATH' ) ) exit;
// The Library vendors the same pinned helper; whichever plugin loads first defines it.
if ( ! class_exists( 'IARF_Translation_Contract_V1', false ) ) {
	require_once dirname( __DIR__ ) . '/translation-v1/class-translation-contract-v1.php';
}
require_once dirname( __DIR__ ) . '/services/activity/class-activity-thread-fence.php';

if ( ! class_exists( 'IARF_Translation_Language_Policy', false ) ) {
	require_once __DIR__ . '/class-translation-language-policy.php';
}

/** Only a checked native source-read diagnostic may create this internal signal. */
final class IARF_Activity_Translation_Source_Read_Conflict extends RuntimeException {}

/** Fresh native source authority; at most two bounded bulk read families. */
final class IARF_Activity_Translation_Source {
    private $db;
    private string $activity;
    private string $meta;
    private string $groups;

    public function __construct( $database = null ) {
        global $wpdb;
        $this->db = $database ?? $wpdb;
        $bp = buddypress();
        $this->activity = (string) $bp->activity->table_name;
        $this->meta = (string) $bp->activity->table_name_meta;
        $this->groups = isset( $bp->groups->table_name ) ? (string) $bp->groups->table_name : $wpdb->prefix . 'bp_groups';
    }

    public function snapshot( int $id, string $source_language, int $actor, bool $locked = false, bool $for_run = false ): array|WP_Error {
        $all = $this->snapshots( [ $id ], $source_language, $actor, $locked, $for_run );
        return is_wp_error( $all ) ? $all : $all[$id];
    }

    public function snapshots( array $ids, string $source_language, int $actor, bool $locked = false, bool $for_run = false ): array|WP_Error {
        return $this->collect( $ids, $source_language, $actor, $locked, false, $for_run );
    }

    /**
     * The sources among these that an anonymous visitor may read, keyed by id: the review
     * routes' visibility rule (every item they list, and contract section 7.6 for suggestions)
     * and the feed's `suggestible` flag both ask here. One bulk read; any failure reads as none.
     *
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    public function publicly_readable( array $ids ): array {
        if ( [] === $ids ) return [];
        $collected = $this->snapshots_with_errors( $ids, IARF_Translation_Language_Policy::source_language(), 0 );
        return is_wp_error( $collected ) ? [] : (array) ( $collected['units'] ?? [] );
    }

    /** Bulk management reads may report unavailable units without their content. */
    public function snapshots_with_errors( array $ids, string $source_language, int $actor, bool $locked = false, bool $for_run = false ): array|WP_Error {
        return $this->collect( $ids, $source_language, $actor, $locked, true, $for_run );
    }

    private function collect( array $ids, string $source_language, int $actor, bool $locked, bool $detailed, bool $for_run = false ): array|WP_Error {
        try {
            $ids = $this->ids( $ids );
            $language = IARF_Translation_Contract_V1::normalize_language( $source_language );
            if ( $actor < 0 ) return self::error( 'translation_source_unavailable', 404 );
            $slots = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $suffix = $locked ? ' FOR UPDATE' : '';
            // Root and immediate parent are the only context units. All rows are fresh.
            $sql = "SELECT a.*,g.status AS translation_group_status FROM %i a LEFT JOIN %i r ON r.id=IF(a.type='activity_comment',a.item_id,a.id) LEFT JOIN %i g ON g.id=r.item_id AND r.component='groups' WHERE a.id IN ($slots) OR a.id IN (SELECT item_id FROM %i WHERE id IN ($slots) AND type='activity_comment') OR a.id IN (SELECT secondary_item_id FROM %i WHERE id IN ($slots) AND type='activity_comment') ORDER BY a.id" . $suffix;
            $rows = $this->read( $sql, array_merge( [ $this->activity, $this->activity, $this->groups ], $ids, [ $this->activity ], $ids, [ $this->activity ], $ids ) );
            $by_id = [];
            foreach ( $rows as $row ) $by_id[(int) $row['id']] = $row;
            if ( count( $by_id ) > 300 ) return self::error( 'translation_source_limit', 422 );
            $all_ids = array_keys( $by_id );
            if ( ! $all_ids ) {
                if ( ! $detailed ) return self::error( 'translation_source_unavailable', 404 );
                return [ 'units' => [], 'errors' => array_fill_keys( $ids, [ 'code' => 'translation_source_unavailable', 'status' => 404 ] ) ];
            }
            $meta_slots = implode( ',', array_fill( 0, count( $all_ids ), '%d' ) );
            $metadata = $this->read( "SELECT activity_id,meta_key,meta_value FROM %i WHERE activity_id IN ($meta_slots) ORDER BY activity_id,id" . $suffix, array_merge( [ $this->meta ], $all_ids ) );
            $meta = [];
            foreach ( $metadata as $row ) $meta[(int) $row['activity_id']][(string) $row['meta_key']][] = (string) $row['meta_value'];
            // BuddyPress's native policy reads this same metadata cache. Prime from
            // the current raw rows, never a prior object-cache authorization result.
            foreach ( $all_ids as $id ) if ( function_exists( 'wp_cache_set' ) ) wp_cache_set( $id, $meta[$id] ?? [], 'activity_meta' );
            $result = []; $authorized = []; $errors = []; $analyzed = []; $groups_refreshed = [];
            foreach ( $ids as $id ) {
                $unit = ( function () use ( $id, $by_id, $meta, $language, $actor, &$authorized, &$analyzed, &$groups_refreshed ) {
                $row = $by_id[$id] ?? null;
                if ( ! $row ) return self::error( 'translation_source_unavailable', 404 );
                if ( ! in_array( $row['type'], [ 'activity_update', 'activity_comment' ], true ) || ! empty( $row['is_spam'] ) ) return self::error( 'translation_source_unsupported', 422 );
                $root_id = 'activity_comment' === $row['type'] ? (int) $row['item_id'] : $id;
                $root = $by_id[$root_id] ?? null;
                // Public main-feed activity only: group posts of any status are refused.
                if ( ! $root || 'activity_update' !== $root['type'] || 'activity' !== $root['component'] || 0 !== (int) $root['hide_sitewide'] || ! empty( $root['is_spam'] ) ) return self::error( 'translation_source_unsupported', 422 );
                if ( 'activity_comment' === $row['type'] && 0 !== (int) $row['hide_sitewide'] ) return self::error( 'translation_source_unsupported', 422 );
                $parent_id = 'activity_comment' === $row['type'] ? (int) $row['secondary_item_id'] : 0;
                if ( 'activity_comment' === $row['type'] && $parent_id < 1 ) return self::error( 'translation_source_drift', 409 );
                $parent = $parent_id ? ( $by_id[$parent_id] ?? null ) : null;
                if ( $parent_id && ( ! $parent || ( $parent_id !== $root_id && ( 'activity_comment' !== $parent['type'] || (int) $parent['item_id'] !== $root_id ) ) || ! empty( $parent['is_spam'] ) ) ) return self::error( 'translation_source_drift', 409 );
                foreach ( array_unique( [ $id, $root_id, $parent_id ] ) as $evidence_id ) {
                    if ( ! $evidence_id ) continue;
                    $tags = implode( ',', $meta[$evidence_id]['iarf_activity_tags'] ?? [] );
                    if ( preg_match( '/\bcourse-\d+\b|\blms\b/i', $tags ) || ! empty( $meta[$evidence_id]['iarf_meeting_id'] ) || ! empty( $meta[$evidence_id]['iarf_lms_course_id'] ) ) return self::error( 'translation_source_unsupported', 422 );
                }
                if ( ! array_key_exists( $root_id, $authorized ) ) {
                    $group_id = (int) $root['item_id'];
                    if ( ! isset( $groups_refreshed[$group_id] ) ) {
                        if ( function_exists( 'wp_cache_delete' ) ) wp_cache_delete( $group_id, 'bp_groups' );
                        $groups_refreshed[$group_id] = true;
                    }
                    $authorized[$root_id] = function_exists( 'iarf_user_can_view_activity' ) && iarf_user_can_view_activity( (object) $root, $actor );
                }
                if ( ! $authorized[$root_id] ) return self::error( 'translation_source_unavailable', 404 );
                $topic_values = array_values( array_unique( $meta[$root_id]['iarf_topic_title'] ?? [] ) );
                if ( count( $topic_values ) > 1 ) return self::error( 'translation_source_drift', 409 );
                $topic = $topic_values[0] ?? '';
                if ( function_exists( 'iarf_topic_access_normalize_title' ) ) $topic = iarf_topic_access_normalize_title( $topic );
                $binding = [ 'activity_id' => $id, 'root_id' => $root_id, 'parent_id' => $parent_id, 'group_id' => (int) $root['item_id'], 'component' => (string) $row['component'], 'type' => (string) $row['type'], 'root_component' => (string) $root['component'], 'root_type' => (string) $root['type'], 'group_status' => (string) ( $root['translation_group_status'] ?? '' ), 'hide_sitewide' => (int) $root['hide_sitewide'], 'source_hide_sitewide' => (int) $row['hide_sitewide'], 'topic_identity_hash' => IARF_Translation_Contract_V1::fingerprint( [ 'group_id' => (int) $root['item_id'], 'title' => $topic ] ) ];
                // The topic identity stays in the binding array so a stored pre-TR-51
                // binding hash can still be recognised, but it no longer feeds
                // binding_hash: the title has its own fingerprint (title_source_hash
                // on a root post), so editing it must not fence the body translation.
                $binding_for_hash = $binding;
                unset( $binding_for_hash['topic_identity_hash'] );
                $context = [];
                foreach ( array_unique( [ $root_id, $parent_id ] ) as $context_id ) {
                    if ( ! $context_id || $context_id === $id ) continue;
                    $html = (string) $by_id[$context_id]['content'];
                    $context[] = [ 'activity_id' => $context_id, 'source_hash' => hash( 'sha256', $html ), 'html' => $html ];
                }
                // Posts and contexts are read whole, for readers and runs alike: the size limit belongs to the packet, where a run cuts over-long context and ends an over-budget unit too_large at planning. A reader only compares hashes and text.
                // Analyze context too: source markup must never enter a packet silently stripped.
                foreach ( array_merge( [ (string) $row['content'] ], array_column( $context, 'html' ) ) as $html ) {
                    $hash = hash( 'sha256', $html );
                    if ( ! isset( $analyzed[$hash] ) ) $analyzed[$hash] = IARF_Activity_Translation_Content::analyze( $html );
                    if ( is_wp_error( $analyzed[$hash] ) ) return self::error( 'translation_source_unsupported', 422 );
                }
                $unit = [ 'activity_id' => $id, 'source_language' => $language, 'source_hash' => hash( 'sha256', (string) $row['content'] ), 'source_html' => (string) $row['content'], 'binding' => $binding, 'binding_hash' => IARF_Translation_Contract_V1::fingerprint( $binding_for_hash ), 'context' => $context, 'context_hash' => IARF_Translation_Contract_V1::fingerprint( $context ) ];
                // Root posts only: a reply carries no title passage. One native key,
                // `title`, from here through the snapshot, adapter, service and feed.
                if ( $id === $root_id && '' !== $topic ) {
                    $unit['title'] = $topic;
                    $unit['title_source_hash'] = IARF_Translation_Contract_V1::fingerprint( [ 'format' => 'plain', 'text' => $topic ] );
                }
                return $unit;
                } )();
                if ( is_wp_error( $unit ) ) {
                    if ( ! $detailed ) return $unit;
                    $errors[$id] = [ 'code' => $unit->get_error_code(), 'status' => $unit->get_error_data()['status'] ];
                } else $result[$id] = $unit;
            }
            return $detailed ? [ 'units' => $result, 'errors' => $errors ] : $result;
        } catch ( IARF_Activity_Translation_Source_Read_Conflict $error ) {
            return self::read_conflict();
        } catch ( InvalidArgumentException $error ) {
            return self::error( 'translation_source_invalid', 400 );
        } catch ( Throwable $error ) {
            return self::error( 'translation_database_unavailable', 503 );
        }
    }

    public function transactional_tables(): array { return [ $this->activity, $this->meta, $this->groups ]; }

    public function with_locks( array $ids, callable $callback ) {
        try {
            if ( [] === $ids ) return $callback();
            $ids = $this->ids( $ids );
            $slots = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $rows = $this->read( "SELECT id,type,item_id FROM %i WHERE id IN ($slots) ORDER BY id", array_merge( [ $this->activity ], $ids ) );
            $roots = [];
            foreach ( $rows as $row ) $roots[(int) $row['id']] = 'activity_comment' === $row['type'] ? (int) $row['item_id'] : (int) $row['id'];
            $guarded = function () use ( $ids, $roots, $slots, $callback ) {
                $fresh = $this->read( "SELECT id,type,item_id FROM %i WHERE id IN ($slots) ORDER BY id", array_merge( [ $this->activity ], $ids ) );
                foreach ( $fresh as $row ) if ( ( $roots[(int) $row['id']] ?? null ) !== ( 'activity_comment' === $row['type'] ? (int) $row['item_id'] : (int) $row['id'] ) ) return self::error( 'translation_source_drift', 409 );
                return $callback();
            };
            return $roots ? ( new IARF_Activity_Thread_Fence( $this->db, $this->activity ) )->run( array_values( $roots ), $guarded ) : $guarded();
        } catch ( IARF_Activity_Translation_Source_Read_Conflict $error ) {
            return self::read_conflict();
        } catch ( InvalidArgumentException $error ) {
            return self::error( 'translation_source_invalid', 400 );
        } catch ( Throwable $error ) {
            return self::error( 'translation_database_unavailable', 503 );
        }
    }

    private function ids( array $ids ): array {
        if ( ! $ids || count( $ids ) > 100 ) throw new InvalidArgumentException();
        foreach ( $ids as $id ) if ( ! is_int( $id ) || $id < 1 ) throw new InvalidArgumentException();
        $ids = array_values( array_unique( $ids ) ); sort( $ids, SORT_NUMERIC );
        return $ids;
    }

    private function read( string $format, array $args ): array {
        $sql = $this->prepared( $format, $args );
        $rows = $this->db->get_results( $sql, ARRAY_A );
        if ( ! $this->clean( $this->db->last_error ?? null ) ) $this->failed_read();
        if ( ! is_array( $rows ) ) throw new RuntimeException();
        return $rows;
    }

    /** @phpstan-impure Reads a native numeric diagnostic only after a failed source read. */
    private function failed_read(): never {
        $failure = $this->db->last_error ?? null;
        if ( ! is_string( $failure ) || '' === $failure ) throw new RuntimeException();
        $this->db->last_error = '';
        $diagnostic = $this->db->get_row( 'SHOW ERRORS LIMIT 1', ARRAY_A );
        if ( $this->clean( $this->db->last_error ?? null ) && is_array( $diagnostic ) && in_array( $diagnostic['Code'] ?? null, [ 1020, '1020' ], true ) ) {
            throw new IARF_Activity_Translation_Source_Read_Conflict();
        }
        throw new RuntimeException();
    }

    private static function read_conflict(): WP_Error {
        return new WP_Error( 'translation_source_read_conflict', 'Translation source could not be read consistently.', [ 'status' => 409, 'retryable' => true ] );
    }

    /** @phpstan-impure Clears diagnostics before preparing a checked statement. */
    private function prepared( string $format, array $params ): string {
        $this->db->last_error = '';
        $sql = $this->db->prepare( $format, ...$params );
        if ( ! is_string( $sql ) || ! $this->clean( $this->db->last_error ?? null ) ) throw new RuntimeException();
        return $sql;
    }

    private function clean( $diagnostic ): bool {
        return is_string( $diagnostic ) && '' === $diagnostic;
    }

    private static function error( string $code, int $status ): WP_Error {
        return new WP_Error( $code, 'Translation source is unavailable under current native policy.', [ 'status' => $status ] );
    }
}
