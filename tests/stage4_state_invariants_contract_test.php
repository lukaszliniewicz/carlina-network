<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$root = dirname( __DIR__ );
require $root . '/wp-content/plugins/iarf-network/inc/security/class-policy-action.php';
require $root . '/wp-content/plugins/iarf-network/inc/security/class-route-policy-inventory.php';
require $root . '/wp-content/plugins/iarf-network/inc/security/class-cache-classification-matrix.php';

function stage4_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['stage4_passes'] = $passes;
}

$inventory = IARF_Route_Policy_Inventory::from_file(
    $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json'
);
$matrix = IARF_Cache_Classification_Matrix::from_file(
    $root . '/wp-content/plugins/iarf-network/config/cache-classification-matrix.json'
);
$errors = $matrix->validate_inventory( $inventory );
stage4_assert( $errors === [], 'the cache matrix covers every managed route' );
// The reviewed manifest owns the route count; adding a classified route must not
// leave a second hard-coded total stale. Runtime route/schema drift is checked
// separately against the registered REST surface before promotion.
$manifest = json_decode(
    (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ),
    true,
    512,
    JSON_THROW_ON_ERROR
);
stage4_assert( $inventory->validate() === [], 'every managed route has a valid, unique policy classification' );
stage4_assert(
    is_int( $manifest['route_count'] ?? null ) && $manifest['route_count'] > 0,
    'the reviewed manifest declares a non-empty route count'
);
stage4_assert(
    $inventory->count() === $manifest['route_count'],
    'all declared managed route handlers receive a cache contract'
);

foreach ( $inventory->entries() as $entry ) {
    $contract = $matrix->resolve( $entry );
    $label = implode( ' ', [ implode( ',', $entry['methods'] ), $entry['path'] ] );
    stage4_assert( $contract['route_id'] === $entry['id'], "cache contract retains route identity: {$label}" );
    stage4_assert( isset( $contract['stampede']['strategy'] ), "cache contract defines stampede behavior: {$label}" );
    stage4_assert( is_array( $contract['invalidation'] ), "cache contract defines invalidation: {$label}" );
    if ( $entry['cache_policy'] === 'shared' ) {
        stage4_assert( $contract['classification'] === 'public', "shared cache is public: {$label}" );
        stage4_assert( (int) $contract['shared_ttl'] > 0, "shared cache has a bounded TTL: {$label}" );
        stage4_assert( in_array( 'etag', $contract['validators'], true ), "shared cache has a validator: {$label}" );
    } elseif ( $entry['cache_policy'] === 'private' ) {
        stage4_assert( (int) $contract['shared_ttl'] === 0, "private cache has no edge TTL: {$label}" );
        stage4_assert( in_array( 'viewer_user_id', $contract['key_dimensions'], true ), "private cache keys include the viewer: {$label}" );
    } else {
        stage4_assert( $contract['validators'] === [], "no-store response has no reusable validator: {$label}" );
        stage4_assert( (int) $contract['shared_ttl'] === 0, "no-store response has no edge TTL: {$label}" );
    }
}

$enrollment_service = (string) file_get_contents(
    $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-enrollment-service.php'
);
$lms_installer = (string) file_get_contents(
    $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php'
);
$chat_core = (string) file_get_contents(
    $root . '/wp-content/plugins/iarf-network/inc/chat-core.php'
);
$chat_migration = (string) file_get_contents(
    $root . '/wp-content/plugins/iarf-network/inc/class-chat-migration-command.php'
);
$messaging = (string) file_get_contents(
    $root . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php'
);

stage4_assert(
    str_contains( $lms_installer, 'UNIQUE KEY user_course (user_id,course_id)' ),
    'the database enforces one enrollment per user and course'
);
stage4_assert(
    str_contains( $lms_installer, 'migrate_enrollment_uniqueness' )
        && str_contains( $lms_installer, "HAVING COUNT(*) > 1" ),
    'the controlled LMS upgrade consolidates legacy enrollment duplicates'
);
stage4_assert(
    str_contains( $lms_installer, 'ensure_enrollment_unique_index' )
        && str_contains( $lms_installer, 'ALTER TABLE {$table} ADD UNIQUE KEY user_course' ),
    'the controlled upgrade explicitly replaces the same-named legacy index'
);
stage4_assert(
    str_contains( $enrollment_service, "'START TRANSACTION'" )
        && str_contains( $enrollment_service, 'FOR UPDATE' )
        && str_contains( $enrollment_service, 'max_enrollment' ),
    'enrollment capacity is checked inside a row-locked transaction'
);
$enroll_method_start = strpos( $enrollment_service, 'public function enroll_user(' );
$enroll_method_end = strpos( $enrollment_service, 'public function leave_user(', $enroll_method_start );
$enroll_method = false !== $enroll_method_start
    ? substr( $enrollment_service, $enroll_method_start, $enroll_method_end - $enroll_method_start )
    : '';
$enroll_commit_call = strpos( $enroll_method, '$commit_error = $this->commit_transaction(' );
$enroll_commit_guard = strpos( $enroll_method, 'if ( is_wp_error( $commit_error ) )' );
$enroll_side_effect = strpos( $enroll_method, "do_action( 'iarf_lms_user_enrolled'" );
$commit_helper_start = strpos( $enrollment_service, 'private function commit_transaction(' );
$commit_helper_end = strpos( $enrollment_service, 'private function rollback_transaction(', $commit_helper_start );
$commit_helper = false !== $commit_helper_start
    ? substr( $enrollment_service, $commit_helper_start, $commit_helper_end - $commit_helper_start )
    : '';
stage4_assert(
    false !== $enroll_commit_call
        && false !== $enroll_commit_guard
        && false !== $enroll_side_effect
        && $enroll_commit_call < $enroll_commit_guard
        && $enroll_commit_guard < $enroll_side_effect
        && str_contains( $commit_helper, "\$wpdb->query( 'COMMIT' )" ),
    'enrollment side effects run only after a successful commit'
);
stage4_assert(
    str_contains( $chat_core, 'participant_key char(64) DEFAULT NULL' )
        && str_contains( $chat_core, 'UNIQUE KEY participant_key (participant_key)' ),
    'chat threads have a unique canonical participant-set identity'
);
stage4_assert(
    str_contains( $chat_core, 'iarf_chat_schema_migration_pending' )
        && str_contains( $chat_core, 'iarf_chat_schema_migration_target_version' )
        && str_contains( $chat_core, 'GET_LOCK' )
        && str_contains( $chat_core, 'RELEASE_LOCK' )
        && str_contains( $chat_core, 'iarf_chat_schema_' )
        && str_contains( $chat_core, "WP_CLI::add_command( 'iarf-chat migration'" ),
    'existing chat schemas use a controlled, serialized WP-CLI migration gate'
);
$chat_init_start = strpos( $chat_core, 'function iarf_chat_ensure_schema()' );
$chat_init = false !== $chat_init_start ? substr( $chat_core, $chat_init_start ) : '';
$chat_lock_acquire = strpos( $chat_init, 'iarf_chat_acquire_schema_lock( 0 )' );
$chat_first_option_read = strpos( $chat_init, 'get_option(' );
$chat_target_option_read = strpos( $chat_init, "\$target_version = (string) get_option( 'iarf_chat_schema_migration_target_version', '' );" );
$chat_lock_release = strpos( $chat_init, 'iarf_chat_release_schema_lock();' );
$chat_upgrade_start = strpos( $chat_init, "    } elseif (" );
$chat_upgrade_end = strpos( $chat_init, "\n    } finally {", $chat_upgrade_start );
$chat_upgrade = false !== $chat_upgrade_start
    ? substr( $chat_init, $chat_upgrade_start, $chat_upgrade_end - $chat_upgrade_start )
    : '';
$chat_target_condition = strpos( $chat_upgrade, '$target_version !== IARF_CHAT_DB_VERSION' );
$chat_target_write = strpos( $chat_upgrade, "update_option( 'iarf_chat_schema_migration_target_version', IARF_CHAT_DB_VERSION, false )" );
$chat_pending_write = strpos( $chat_upgrade, "update_option( 'iarf_chat_schema_migration_pending', '1', false )" );
stage4_assert(
    false !== $chat_lock_acquire
        && false !== $chat_first_option_read
        && false !== $chat_target_option_read
        && false !== $chat_lock_release
        && $chat_lock_acquire < $chat_first_option_read
        && $chat_lock_acquire < $chat_target_option_read
        && $chat_first_option_read < $chat_lock_release
        && str_contains( $chat_init, 'finally' )
        && false !== $chat_target_condition
        && false !== $chat_target_write
        && false !== $chat_pending_write
        && $chat_target_write < $chat_pending_write,
    'chat init re-reads state under a zero-timeout advisory lock and marks each target before pending'
);
stage4_assert(
    str_contains( $chat_migration, 'legacy_collisions' )
        && str_contains( $chat_migration, 'hash_equals' ),
    'chat backfill preserves legacy duplicates and verifies every stored key'
);
$migration_apply_start = strpos( $chat_migration, 'public function apply' );
$migration_verify_start = strpos( $chat_migration, 'public function verify', $migration_apply_start );
$migration_apply = false !== $migration_apply_start
    ? substr( $chat_migration, $migration_apply_start, $migration_verify_start - $migration_apply_start )
    : '';
$apply_marker_start = strpos( $migration_apply, "update_option( 'iarf_chat_schema_migration_target_version', IARF_CHAT_DB_VERSION, false )" );
$apply_pending_start = strpos( $migration_apply, "update_option( 'iarf_chat_schema_migration_pending', '1', false )" );
$apply_backfill = strpos( $migration_apply, '$result = $this->backfill_participant_keys();' );
$apply_db_version = strpos( $migration_apply, "update_option( 'iarf_chat_db_version', IARF_CHAT_DB_VERSION, true )", $apply_backfill );
$apply_marker_end = strpos( $migration_apply, "update_option( 'iarf_chat_schema_migration_target_version', IARF_CHAT_DB_VERSION, false )", $apply_db_version );
$apply_pending_end = strpos( $migration_apply, "update_option( 'iarf_chat_schema_migration_pending', '0', false )", $apply_marker_end );
$apply_lock_acquire = strpos( $migration_apply, 'iarf_chat_acquire_schema_lock( 30 )' );
$apply_lock_release = strrpos( $migration_apply, 'iarf_chat_release_schema_lock();' );
$apply_before_audit = strpos( $migration_apply, '$before_publish = $this->audit();' );
$apply_physical_check = strpos( $migration_apply, "! \$before_publish['physical_schema_ready']", $apply_before_audit );
$apply_final_audit = strpos( $migration_apply, '$after = $this->audit();' );
$apply_failure_report = strpos( $migration_apply, 'WP_CLI::error( $failure );' );
stage4_assert(
    false !== $apply_lock_acquire
        && false !== $apply_lock_release
        && $apply_lock_acquire < $apply_marker_start
        && $apply_lock_release > $apply_final_audit
        && false !== $apply_marker_start
        && false !== $apply_pending_start
        && false !== $apply_backfill
        && false !== $apply_db_version
        && false !== $apply_marker_end
        && false !== $apply_pending_end
        && false !== $apply_before_audit
        && false !== $apply_physical_check
        && false !== $apply_final_audit
        && false !== $apply_failure_report
        && $apply_marker_start < $apply_pending_start
        && $apply_backfill < $apply_before_audit
        && $apply_before_audit < $apply_physical_check
        && $apply_physical_check < $apply_db_version
        && $apply_backfill < $apply_db_version
        && $apply_db_version < $apply_marker_end
        && $apply_marker_end < $apply_pending_end
        && $apply_pending_end < $apply_final_audit
        && $apply_final_audit < $apply_failure_report,
    'chat apply holds the advisory lock, audits before publication, clears pending last, and releases before CLI errors'
);
stage4_assert(
    str_contains( $chat_migration, "'version_ready'" )
        && str_contains( $chat_migration, "(string) get_option( 'iarf_chat_schema_migration_pending', '1' ) !== '0'" )
        && str_contains( $chat_migration, "'physical_schema_ready'" )
        && str_contains( $chat_migration, "! \$report['version_ready']" ),
    'chat audit and verification require exact version and pending semantics shared with runtime'
);
stage4_assert(
    str_contains( $messaging, 'create_thread_for_participants' )
        && str_contains( $messaging, "'START TRANSACTION'" )
        && str_contains( $messaging, "'participant_key'      => " . '$participant_key' ),
    'thread creation relies on the unique participant key inside a transaction'
);
$thread_creation_start = strpos( $messaging, 'private function create_thread_for_participants' );
$thread_lookup_start = strpos( $messaging, 'public function get_thread_by_participants', $thread_creation_start );
$thread_creation = substr( $messaging, $thread_creation_start, $thread_lookup_start - $thread_creation_start );
stage4_assert(
    str_contains( $thread_creation, '$messages_table' )
        && strpos( $thread_creation, "'content'   => " . '$content' ) < strrpos( $thread_creation, "'COMMIT'" )
        && str_contains( $thread_creation, "'message_id' => " . '$message_id' ),
    'the first message commits atomically with its canonical thread and participants'
);
stage4_assert(
    str_contains( $messaging, "return new WP_Error( 'message_create_failed'" ),
    'message inserts fail explicitly instead of returning false success'
);
stage4_assert(
    str_contains( $messaging, 'private function chat_schema_readiness_error' )
        && str_contains( $messaging, "IARF_CHAT_DB_VERSION" )
        && str_contains( $messaging, "iarf_chat_db_version" )
        && str_contains( $messaging, "iarf_chat_schema_migration_pending" )
        && str_contains( $messaging, "'chat_migration_pending'" )
        && str_contains( $messaging, "'status' => 503" ),
    'messaging exposes a stable 503 guard while the chat schema migration is pending'
);
foreach ( [ 'get_thread_by_participants', 'send_message_custom', 'leave_thread' ] as $guarded_method ) {
    $method_start = strpos( $messaging, 'public function ' . $guarded_method );
    $method_end = strpos( $messaging, '    public function ', $method_start + 1 );
    $method_source = false !== $method_start
        ? substr( $messaging, $method_start, false !== $method_end ? $method_end - $method_start : null )
        : '';
    $guard_call = '$schema_error = $this->chat_schema_readiness_error();';
    stage4_assert(
        str_contains( $method_source, $guard_call ),
        "{$guarded_method} checks chat schema readiness before doing work"
    );
    $guard_position = strpos( $method_source, $guard_call );
    $first_db_boundary = strpos( $method_source, 'global $wpdb;' );
    if ( $guarded_method === 'get_thread_by_participants' ) {
        $first_db_boundary = strpos( $method_source, '$this->find_existing_thread' );
    }
    stage4_assert(
        false !== $first_db_boundary && $guard_position < $first_db_boundary,
        "{$guarded_method} guards before participant-key database work"
    );
}
stage4_assert(
    str_contains( $messaging, 'Participant identity invalidation failed.' )
        && str_contains( $messaging, 'WHERE id = %d FOR UPDATE' )
        && str_contains( $messaging, 'Conversation membership could not be committed.' ),
    'leaving a thread invalidates its participant identity inside the locked transaction'
);

echo 'Stage 4 state/cache contract checks passed: ' . $GLOBALS['stage4_passes'] . PHP_EOL;
