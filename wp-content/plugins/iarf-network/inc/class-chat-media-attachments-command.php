<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Controlled migration of legacy chat media URLs into structured metadata.
 *
 *   wp iarf-chat media-attachments preflight
 *   wp iarf-chat media-attachments apply --yes
 *   wp iarf-chat media-attachments verify
 */
final class IARF_Chat_Media_Attachments_Command {
    private const BATCH_SIZE = 500;
    private const UUID_PATTERN = '/\A[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/i';

    public function preflight( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->run_readonly_operation();
        if ( is_wp_error( $report ) ) WP_CLI::error( 'Chat media attachment preflight could not be completed.' );
        $this->print_report( $report );
        WP_CLI::success( 'Chat media attachment preflight completed without changing data.' );
    }

    public function apply( $args, $assoc_args ) {
        unset( $args );
        if ( empty( $assoc_args['yes'] ) ) {
            WP_CLI::error( 'Refusing to mutate chat media attachments without the explicit --yes flag.' );
        }

        if ( ! function_exists( 'iarf_chat_acquire_schema_lock' ) || ! iarf_chat_acquire_schema_lock( 30 ) ) {
            WP_CLI::error( 'Chat media attachment migration could not acquire its database lock.' );
        }

        $report = null;
        try {
            $report = $this->scan( true );
        } catch ( Throwable $error ) {
            $report = new WP_Error( 'chat_media_attachment_scan_failed', __( 'The chat media attachment scan failed.', 'iarf-network' ) );
        } finally {
            if ( function_exists( 'iarf_chat_release_schema_lock' ) ) iarf_chat_release_schema_lock();
        }

        if ( is_wp_error( $report ) ) WP_CLI::error( 'Chat media attachment migration could not be completed.' );
        $this->print_report( $report );
        if ( (int) $report['failures'] > 0 ) {
            WP_CLI::error( 'Chat media attachment migration completed with failures.' );
        }
        WP_CLI::success( 'Chat media attachments migrated.' );
    }

    public function verify( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->run_readonly_operation();
        if ( is_wp_error( $report ) ) WP_CLI::error( 'Chat media attachment verification could not be completed.' );
        $this->print_report( $report );
        if (
            (int) $report['eligible'] > 0
            || (int) $report['invalid'] > 0
            || (int) $report['missing_object'] > 0
            || (int) $report['owner_mismatch'] > 0
        ) {
            WP_CLI::error( 'Chat media attachment verification failed.' );
        }
        WP_CLI::success( 'Chat media attachment verification passed.' );
    }

    private function run_readonly_operation() {
        if ( ! function_exists( 'iarf_chat_acquire_schema_lock' ) || ! iarf_chat_acquire_schema_lock( 30 ) ) {
            return new WP_Error( 'chat_media_attachment_lock_failed', __( 'The chat media attachment operation could not acquire its database lock.', 'iarf-network' ) );
        }

        try {
            return $this->scan( false );
        } catch ( Throwable $error ) {
            return new WP_Error( 'chat_media_attachment_scan_failed', __( 'The chat media attachment scan failed.', 'iarf-network' ) );
        } finally {
            if ( function_exists( 'iarf_chat_release_schema_lock' ) ) iarf_chat_release_schema_lock();
        }
    }

    /**
     * Return aggregate counters only. Never put message text, names, users or
     * UUIDs in this report or in a CLI error.
     */
    private function scan( $apply ) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_chat_messages';
        $report = [
            'scanned'          => 0,
            'candidates'       => 0,
            'eligible'         => 0,
            'already_structured' => 0,
            'invalid'          => 0,
            'missing_object'   => 0,
            'owner_mismatch'   => 0,
            'migrated'         => 0,
            'skipped'          => 0,
            'failures'         => 0,
        ];

        $last_id = 0;
        do {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, thread_id, sender_id, content, meta
                 FROM {$table}
                 WHERE id > %d AND type <> 'system'
                 ORDER BY id ASC
                 LIMIT %d",
                $last_id,
                self::BATCH_SIZE
            ) );
            if ( null === $rows ) return new WP_Error( 'chat_media_attachment_scan_failed', __( 'The chat media attachment scan failed.', 'iarf-network' ) );

            foreach ( (array) $rows as $row ) {
                $last_id = max( $last_id, (int) $this->row_value( $row, 'id' ) );
                $report['scanned']++;
                if ( $this->has_structured_attachment( $this->row_value( $row, 'meta' ) ) ) {
                    $report['already_structured']++;
                    continue;
                }

                $uuids = $this->legacy_asset_tokens( (string) $this->row_value( $row, 'content' ) );
                if ( ! $uuids['found'] ) continue;
                $report['candidates']++;
                if ( $uuids['invalid'] || count( $uuids['valid'] ) !== 1 ) {
                    $report['invalid']++;
                    continue;
                }

                $object = $this->load_object_by_uuid( $uuids['valid'][0] );
                if ( ! $this->object_is_migratable( $object, $uuids['valid'][0] ) ) {
                    $report['missing_object']++;
                    continue;
                }
                if ( (int) ( $object['owner_user_id'] ?? 0 ) !== (int) $this->row_value( $row, 'sender_id' ) ) {
                    $report['owner_mismatch']++;
                    continue;
                }

                $report['eligible']++;
                if ( ! $apply ) continue;
                $result = $this->apply_one( $row, $object );
                if ( 'migrated' === $result ) {
                    $report['migrated']++;
                } elseif ( 'skipped' === $result ) {
                    $report['skipped']++;
                } else {
                    $report['failures']++;
                }
            }
        } while ( count( (array) $rows ) === self::BATCH_SIZE );

        return $report;
    }

    private function apply_one( $row, $object ) {
        global $wpdb;
        $message_id = (int) $this->row_value( $row, 'id' );
        $thread_id = (int) $this->row_value( $row, 'thread_id' );
        $sender_id = (int) $this->row_value( $row, 'sender_id' );
        $expected_uuid = strtolower( (string) ( is_array( $object ) ? ( $object['uuid'] ?? '' ) : '' ) );
        if ( $message_id <= 0 || $thread_id <= 0 || $sender_id <= 0 || ! preg_match( self::UUID_PATTERN, $expected_uuid ) ) return 'failed';

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) return 'failed';
        $locked_object_id = 0;
        try {
            // Match leave_thread()'s lock order and serialize the message with
            // edits/deletion. The batch row is only a candidate snapshot; it
            // is never authoritative once this transaction begins.
            $locked_thread = (int) $wpdb->get_var( $wpdb->prepare(
                'SELECT id FROM ' . $wpdb->prefix . 'iarf_chat_threads WHERE id = %d FOR UPDATE',
                $thread_id
            ) );
            if ( $locked_thread !== $thread_id ) {
                $wpdb->query( 'ROLLBACK' );
                return 'skipped';
            }
            $current = $wpdb->get_row( $wpdb->prepare(
                'SELECT id, thread_id, sender_id, type, content, meta FROM ' . $wpdb->prefix . 'iarf_chat_messages WHERE id = %d LIMIT 1 FOR UPDATE',
                $message_id
            ) );
            if (
                ! $current
                || (int) $this->row_value( $current, 'thread_id' ) !== $thread_id
                || (int) $this->row_value( $current, 'sender_id' ) !== $sender_id
                || 'system' === (string) $this->row_value( $current, 'type' )
                || $this->has_structured_attachment( $this->row_value( $current, 'meta' ) )
            ) {
                $wpdb->query( 'ROLLBACK' );
                return 'skipped';
            }

            $current_tokens = $this->legacy_asset_tokens( (string) $this->row_value( $current, 'content' ) );
            if (
                ! $current_tokens['found']
                || $current_tokens['invalid']
                || $current_tokens['valid'] !== [ $expected_uuid ]
            ) {
                $wpdb->query( 'ROLLBACK' );
                return 'skipped';
            }

            $object = $this->load_object_by_uuid( $expected_uuid, true );
            if (
                ! $this->object_is_migratable( $object, $expected_uuid )
                || (int) ( $object['owner_user_id'] ?? 0 ) !== $sender_id
            ) {
                $wpdb->query( 'ROLLBACK' );
                return 'skipped';
            }
            $locked_object_id = (int) $object['id'];
            $attachment = [
                'version'       => 1,
                'attachment_id' => (int) $object['legacy_attachment_id'],
                'object_id'     => (int) $object['id'],
                'uuid'          => strtolower( (string) $object['uuid'] ),
                'name'          => (string) $object['original_name'],
                'mime_type'     => sanitize_mime_type( (string) $object['mime_type'] ),
            ];
            $meta = wp_json_encode( [ 'attachment' => $attachment ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            if ( ! is_string( $meta ) || '' === $meta || 1 !== $wpdb->update(
                $wpdb->prefix . 'iarf_chat_messages',
                [ 'meta' => $meta ],
                [ 'id' => $message_id ],
                [ '%s' ],
                [ '%d' ]
            ) ) {
                throw new RuntimeException( 'message update failed' );
            }

            if ( ! class_exists( 'IARF_Media_Registry' ) ) throw new RuntimeException( 'media registry unavailable' );
            $reference = IARF_Media_Registry::upsert_reference( (int) $object['id'], [
                'reference_type'   => 'chat_thread',
                'reference_id'     => $thread_id,
                'reference_sub_id' => $message_id,
                'role'             => 'message_attachment',
                'visibility'       => 'chat_private',
                'owner_user_id'    => $sender_id,
                'group_id'         => 0,
            ] );
            if ( is_wp_error( $reference ) || ! $reference ) throw new RuntimeException( 'reference update failed' );
            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $wpdb->query( 'ROLLBACK' );
                return 'failed';
            }
            return 'migrated';
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return 'failed';
        } finally {
            if (
                $locked_object_id > 0
                && class_exists( 'IARF_Media_Registry' )
                && method_exists( 'IARF_Media_Registry', 'release_request_cache_for_object' )
            ) {
                IARF_Media_Registry::release_request_cache_for_object( $locked_object_id );
            }
        }
    }

    /**
     * CLI-only uncached lookup. Registry request caches are ideal for HTTP
     * requests but would otherwise retain every distinct migration candidate.
     */
    private function load_object_by_uuid( $uuid, $for_update = false ) {
        global $wpdb;
        $uuid = strtolower( (string) $uuid );
        if ( ! preg_match( self::UUID_PATTERN, $uuid ) ) return null;
        $sql = $wpdb->prepare(
            'SELECT id, uuid, legacy_attachment_id, owner_user_id, state, original_name, mime_type FROM '
                . $wpdb->prefix . 'iarf_media_objects WHERE uuid = %s LIMIT 1' . ( $for_update ? ' FOR UPDATE' : '' ),
            $uuid
        );
        $row = $wpdb->get_row( $sql, ARRAY_A );
        if ( ! is_array( $row ) ) return null;
        foreach ( [ 'id', 'legacy_attachment_id', 'owner_user_id' ] as $field ) {
            $row[ $field ] = (int) ( $row[ $field ] ?? 0 );
        }
        return $row;
    }

    private function object_is_migratable( $object, $expected_uuid ) {
        return is_array( $object )
            && (string) ( $object['state'] ?? '' ) === 'ready'
            && (int) ( $object['id'] ?? 0 ) > 0
            && (int) ( $object['legacy_attachment_id'] ?? 0 ) > 0
            && strtolower( (string) ( $object['uuid'] ?? '' ) ) === strtolower( (string) $expected_uuid )
            && '' !== (string) ( $object['original_name'] ?? '' )
            && '' !== sanitize_mime_type( (string) ( $object['mime_type'] ?? '' ) );
    }

    private function has_structured_attachment( $raw_meta ) {
        $meta = is_array( $raw_meta ) ? $raw_meta : json_decode( (string) $raw_meta, true );
        return is_array( $meta ) && array_key_exists( 'attachment', $meta );
    }

    private function legacy_asset_tokens( $content ) {
        $matches = [];
        preg_match_all( '~(?:^|/)assets/([^/]+?)/~i', (string) $content, $matches );
        $valid = [];
        $invalid = false;
        foreach ( (array) ( $matches[1] ?? [] ) as $candidate ) {
            $candidate = strtolower( (string) $candidate );
            if ( ! preg_match( self::UUID_PATTERN, $candidate ) ) {
                $invalid = true;
                continue;
            }
            if ( ! in_array( $candidate, $valid, true ) ) $valid[] = $candidate;
        }
        return [
            'found'   => ! empty( $matches[1] ),
            'valid'   => $valid,
            'invalid' => $invalid,
        ];
    }

    private function row_value( $row, $field ) {
        if ( is_array( $row ) ) return $row[ $field ] ?? null;
        return is_object( $row ) && isset( $row->{$field} ) ? $row->{$field} : null;
    }

    private function print_report( $report ) {
        $keys = [
            'scanned', 'candidates', 'eligible', 'already_structured',
            'invalid', 'missing_object', 'owner_mismatch', 'migrated', 'skipped', 'failures',
        ];
        $tokens = [];
        foreach ( $keys as $key ) $tokens[] = $key . '=' . (int) ( $report[ $key ] ?? 0 );
        WP_CLI::line( implode( ' ', $tokens ) );
    }
}
