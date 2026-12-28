<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Controlled chat schema upgrade and participant-set backfill.
 *
 *   wp iarf-chat migration preflight
 *   wp iarf-chat migration apply --yes
 *   wp iarf-chat migration verify
 */
final class IARF_Chat_Migration_Command {
    public function preflight( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->audit();
        $this->print_report( $report );
        WP_CLI::success( 'Chat migration preflight completed without changing data.' );
    }

    public function apply( $args, $assoc_args ) {
        unset( $args );
        if ( empty( $assoc_args['yes'] ) ) {
            WP_CLI::error( 'Refusing to mutate chat data without the explicit --yes flag.' );
        }

        if ( ! iarf_chat_acquire_schema_lock( 30 ) ) {
            WP_CLI::error( 'Chat migration could not acquire its database lock. No chat data was changed; retry when the other migration operation has finished.' );
        }

        $failure = null;
        $result = null;
        $before_publish = null;
        $after = null;
        $published = false;
        try {
            // Mark the target before mutating the schema. The init hook uses
            // this monotonic marker while sharing this advisory lock.
            update_option( 'iarf_chat_schema_migration_target_version', IARF_CHAT_DB_VERSION, false );
            update_option( 'iarf_chat_schema_migration_pending', '1', false );
            iarf_chat_install();
            if ( ! get_option( 'iarf_chat_migration_complete_v1' ) ) {
                // A refused import leaves the schema change as it is and the old messages where they are.
                $imported = iarf_chat_run_migration();
                if ( is_wp_error( $imported ) ) {
                    WP_CLI::warning( $imported->get_error_message() );
                }
            }

            $result = $this->backfill_participant_keys();
            if ( is_wp_error( $result ) ) {
                $failure = $result;
            }

            // Audit the physical schema and stored participant keys while the
            // runtime remains blocked. A failed audit leaves the old version
            // and pending marker untouched for a safe retry.
            if ( ! $failure ) {
                $before_publish = $this->audit();
                if (
                    ! $before_publish['physical_schema_ready']
                    || $before_publish['invalid_keys'] > 0
                    || $before_publish['duplicate_keys'] > 0
                ) {
                    $failure = new WP_Error( 'chat_migration_verification_failed', __( 'Chat migration verification failed before publication.', 'iarf-network' ) );
                }
            }

            if ( ! $failure ) {
                // Publish readiness only after the physical/key audit passes;
                // pending is deliberately the final state write.
                update_option( 'iarf_chat_db_version', IARF_CHAT_DB_VERSION, true );
                update_option( 'iarf_chat_schema_migration_target_version', IARF_CHAT_DB_VERSION, false );
                // From this point onward, any exception must reassert pending.
                // An option hook may throw after persisting the value but
                // before update_option() returns, so mark publication first.
                $published = true;
                update_option( 'iarf_chat_schema_migration_pending', '0', false );

                $after = $this->audit();
                if (
                    ! $after['schema_ready']
                    || ! $after['version_ready']
                    || $after['migration_pending']
                    || $after['invalid_keys'] > 0
                    || $after['duplicate_keys'] > 0
                ) {
                    // Fail closed if the final readiness audit cannot prove
                    // agreement with the runtime guard.
                    update_option( 'iarf_chat_schema_migration_pending', '1', false );
                    $failure = new WP_Error( 'chat_migration_verification_failed', __( 'Chat migration verification failed after publication.', 'iarf-network' ) );
                }
            }
        } catch ( Throwable $error ) {
            if ( $published ) {
                update_option( 'iarf_chat_schema_migration_pending', '1', false );
            }
            $failure = new WP_Error( 'chat_migration_failed', __( 'Chat migration failed before it could be safely completed.', 'iarf-network' ) );
        } finally {
            iarf_chat_release_schema_lock();
        }

        if ( $failure ) {
            if ( $before_publish || $after ) {
                $this->print_report( [ 'applied' => $result, 'before_publish' => $before_publish, 'after' => $after ] );
            }
            WP_CLI::error( $failure );
        }

        $this->print_report( [ 'applied' => $result, 'before_publish' => $before_publish, 'after' => $after ] );
        WP_CLI::success( 'Chat schema and participant identities migrated.' );
    }

    public function verify( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->audit();
        $this->print_report( $report );
        if (
            ! $report['schema_ready']
            || ! $report['version_ready']
            || $report['invalid_keys'] > 0
            || $report['duplicate_keys'] > 0
            || $report['migration_pending']
        ) {
            WP_CLI::error( 'Chat migration verification failed.' );
        }
        WP_CLI::success( 'Chat schema verification passed.' );
    }

    private function backfill_participant_keys() {
        global $wpdb;
        $threads = $wpdb->prefix . 'iarf_chat_threads';
        $participants = $wpdb->prefix . 'iarf_chat_participants';
        $thread_ids = array_map( 'intval', $wpdb->get_col(
            "SELECT id FROM {$threads} ORDER BY id ASC"
        ) );
        $updated = 0;
        $legacy_collisions = 0;

        foreach ( $thread_ids as $thread_id ) {
            $user_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
                "SELECT user_id FROM {$participants} WHERE thread_id = %d ORDER BY user_id ASC",
                $thread_id
            ) ) );
            $key = iarf_chat_participant_key( $user_ids );
            if ( $key === '' ) {
                $wpdb->update( $threads, [ 'participant_key' => null ], [ 'id' => $thread_id ] );
                continue;
            }

            $owner = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$threads} WHERE participant_key = %s AND id <> %d LIMIT 1",
                $key,
                $thread_id
            ) );
            if ( $owner > 0 ) {
                // Preserve both legacy conversations. Only the oldest thread
                // remains the canonical retry target.
                $wpdb->update( $threads, [ 'participant_key' => null ], [ 'id' => $thread_id ] );
                $legacy_collisions++;
                continue;
            }

            if ( false === $wpdb->update(
                $threads,
                [ 'participant_key' => $key ],
                [ 'id' => $thread_id ],
                [ '%s' ],
                [ '%d' ]
            ) ) {
                return new WP_Error( 'chat_participant_key_failed', __( 'A participant key could not be backfilled.', 'iarf-network' ) );
            }
            $updated++;
        }

        return [
            'threads_scanned'   => count( $thread_ids ),
            'keys_written'      => $updated,
            'legacy_collisions' => $legacy_collisions,
        ];
    }

    private function audit() {
        global $wpdb;
        $threads = $wpdb->prefix . 'iarf_chat_threads';
        $participants = $wpdb->prefix . 'iarf_chat_participants';
        $table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $threads ) ) === $threads;
        $columns = $table_exists ? array_map( static function( $row ) {
            return (string) $row->Field;
        }, $wpdb->get_results( "SHOW COLUMNS FROM {$threads}" ) ) : [];
        $indexes = $table_exists ? $wpdb->get_results( "SHOW INDEX FROM {$threads}" ) : [];
        $participant_key_indexes = array_values( array_filter( $indexes, static function( $index ) {
            return isset( $index->Key_name ) && (string) $index->Key_name === 'participant_key';
        } ) );
        $participant_key_index = count( $participant_key_indexes ) === 1
            ? $participant_key_indexes[0]
            : null;
        $unique_key = $participant_key_index
            && isset(
                $participant_key_index->Non_unique,
                $participant_key_index->Column_name,
                $participant_key_index->Seq_in_index
            )
            && (int) $participant_key_index->Non_unique === 0
            && (string) $participant_key_index->Column_name === 'participant_key'
            && (int) $participant_key_index->Seq_in_index === 1;

        $invalid_keys = 0;
        if ( $table_exists && in_array( 'participant_key', $columns, true ) ) {
            $rows = $wpdb->get_results(
                "SELECT t.id, t.participant_key,
                        GROUP_CONCAT(p.user_id ORDER BY p.user_id SEPARATOR ',') AS participant_ids
                 FROM {$threads} t
                 LEFT JOIN {$participants} p ON p.thread_id = t.id
                 WHERE t.participant_key IS NOT NULL
                 GROUP BY t.id, t.participant_key"
            );
            foreach ( $rows as $row ) {
                $ids = $row->participant_ids === null ? [] : explode( ',', $row->participant_ids );
                if ( ! hash_equals( iarf_chat_participant_key( $ids ), (string) $row->participant_key ) ) {
                    $invalid_keys++;
                }
            }
        }

        $duplicate_keys = $table_exists && in_array( 'participant_key', $columns, true )
            ? (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM (
                    SELECT participant_key
                    FROM {$threads}
                    WHERE participant_key IS NOT NULL
                    GROUP BY participant_key
                    HAVING COUNT(*) > 1
                 ) duplicate_participant_keys"
            )
            : 0;

        $version = (string) get_option( 'iarf_chat_db_version', '' );
        $target_version = (string) IARF_CHAT_DB_VERSION;
        $version_ready = $version === $target_version;
        $migration_pending = (string) get_option( 'iarf_chat_schema_migration_pending', '1' ) !== '0';
        $physical_schema_ready = $table_exists && in_array( 'participant_key', $columns, true ) && $unique_key;

        return [
            'version'               => $version,
            'target_version'        => $target_version,
            'version_ready'         => $version_ready,
            'physical_schema_ready' => $physical_schema_ready,
            'schema_ready'          => $physical_schema_ready && $version_ready && ! $migration_pending,
            'migration_pending'     => $migration_pending,
            'threads'            => $table_exists ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$threads}" ) : 0,
            'keyed_threads'      => $table_exists && in_array( 'participant_key', $columns, true )
                ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$threads} WHERE participant_key IS NOT NULL" )
                : 0,
            'invalid_keys'       => $invalid_keys,
            'duplicate_keys'     => $duplicate_keys,
        ];
    }

    private function print_report( $report ) {
        WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    }
}
