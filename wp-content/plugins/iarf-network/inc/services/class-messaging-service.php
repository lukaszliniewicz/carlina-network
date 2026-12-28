<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/plain-text.php';
require_once __DIR__ . '/class-messaging-notice.php';

class IARF_Messaging_Service {

    /** Messages one member may send in a minute, across all of their conversations. */
    private const SEND_BURST_PER_MINUTE = 20;

    /**
     * The end of the sentence a departure stored before departures kept their name as a value. Its presence
     * keeps a message from reopening the conversation, for those notices and for the stored value alike.
     */
    private const DEPARTURE_NOTICE_SUFFIX = ' left the conversation';

    /**
     * Request-local physical schema audit results, keyed by the fully qualified
     * chat threads table. This deliberately has no persistent positive cache:
     * each HTTP request rechecks the database so a schema rollback or drift
     * cannot leave participant-key operations open.
     *
     * @var array<string, bool>
     */
    private static $chat_schema_physical_checks = [];

    /**
     * The primary effect boundary for the current send request. A message row
     * (or the transaction that commits its new thread) is durable once marked
     * `durable`; `ambiguous` also retains throttling because durability cannot
     * be ruled out safely.
     *
     * @var 'pre_primary'|'durable'|'ambiguous'
     */
    private $message_primary_effect_state = 'pre_primary';

    /**
     * Refuse participant-identity operations until the controlled chat
     * migration has installed and verified the current schema.
     *
     * The migration flag defaults to pending so an absent option fails closed
     * on an existing installation. Runtime also verifies the participant-key
     * column and its unique index once per request: deployment markers alone
     * are not proof that a live database still has the required shape.
     */
    private function chat_schema_readiness_error() {
        $target_version = defined( 'IARF_CHAT_DB_VERSION' )
            ? (string) IARF_CHAT_DB_VERSION
            : '';
        $schema_version = (string) get_option( 'iarf_chat_db_version', '' );
        $migration_pending = get_option( 'iarf_chat_schema_migration_pending', '1' );

        if (
            $target_version === ''
            || $schema_version !== $target_version
            || (string) $migration_pending !== '0'
            || ! $this->chat_schema_is_physically_ready()
        ) {
            return new WP_Error(
                'chat_migration_pending',
                __( 'Messaging is temporarily unavailable while chat data is being upgraded. Please ask an administrator to run the chat migration and verification commands.', 'iarf-network' ),
                [ 'status' => 503 ]
            );
        }

        return null;
    }

    /**
     * Check the physical dependencies of participant-key lookups. The result
     * is intentionally limited to a request-local static cache, which bounds
     * SHOW queries without retaining a positive result across schema drift.
     */
    private function chat_schema_is_physically_ready() {
        global $wpdb;

        $threads_table = $wpdb->prefix . 'iarf_chat_threads';
        if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $threads_table ) ) {
            return false;
        }
        if ( isset( self::$chat_schema_physical_checks[ $threads_table ] ) ) {
            return self::$chat_schema_physical_checks[ $threads_table ];
        }

        $columns = $wpdb->get_results( "SHOW COLUMNS FROM `{$threads_table}` LIKE 'participant_key'" );
        $has_participant_key = false;
        foreach ( (array) $columns as $column ) {
            if ( isset( $column->Field ) && (string) $column->Field === 'participant_key' ) {
                $has_participant_key = true;
                break;
            }
        }

        if ( ! $has_participant_key ) {
            self::$chat_schema_physical_checks[ $threads_table ] = false;
            return false;
        }

        $indexes = $wpdb->get_results( "SHOW INDEX FROM `{$threads_table}` WHERE Key_name = 'participant_key'" );
        $has_unique_participant_key = count( (array) $indexes ) === 1;
        $index = $has_unique_participant_key ? reset( $indexes ) : null;
        $has_unique_participant_key = $index
            && isset( $index->Key_name, $index->Non_unique, $index->Column_name, $index->Seq_in_index )
            && (string) $index->Key_name === 'participant_key'
            && (int) $index->Non_unique === 0
            && (string) $index->Column_name === 'participant_key'
            && (int) $index->Seq_in_index === 1;

        self::$chat_schema_physical_checks[ $threads_table ] = $has_unique_participant_key;
        return $has_unique_participant_key;
    }

    private function begin_message_primary_effect() {
        $this->message_primary_effect_state = 'pre_primary';
    }

    private function mark_message_primary_effect_durable() {
        $this->message_primary_effect_state = 'durable';
    }

    private function mark_message_primary_effect_ambiguous() {
        $this->message_primary_effect_state = 'ambiguous';
    }

    private function message_transaction_readiness_error( $new_thread, $has_attachment ) {
        global $wpdb;

        $required_suffixes = $new_thread
            ? [ 'iarf_chat_threads', 'iarf_chat_participants', 'iarf_chat_messages' ]
            : [ 'iarf_chat_messages' ];
        if ( $has_attachment ) {
            $required_suffixes[] = 'iarf_media_references';
            $required_suffixes[] = 'iarf_media_objects';
        }
        $table_names = [];
        foreach ( $required_suffixes as $suffix ) $table_names[] = (string) $wpdb->prefix . $suffix;

        $unavailable = new WP_Error(
            'chat_transaction_unavailable',
            __( 'Messaging could not verify safe transactional storage. Please ask an administrator to check the chat database tables.', 'iarf-network' ),
            [ 'status' => 503 ]
        );

        $wpdb->last_error = '';
        try {
            // Repeated names preserve smaller IN sets with five fixed placeholders.
            // A failed prepare returns null; wpdb then returns no result rows.
            $bound_names = array_pad( $table_names, 5, $table_names[0] );
            $rows = $wpdb->get_results( $wpdb->prepare(
                'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s, %s, %s)',
                $bound_names[0],
                $bound_names[1],
                $bound_names[2],
                $bound_names[3],
                $bound_names[4]
            ) );
        } catch ( Throwable $throwable ) {
            return $unavailable;
        }
        if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) || count( $rows ) !== count( $table_names ) ) {
            return $unavailable;
        }

        $found = [];
        foreach ( $rows as $row ) {
            if ( ! is_object( $row ) || ! property_exists( $row, 'TABLE_NAME' ) || ! property_exists( $row, 'ENGINE' ) ) {
                return $unavailable;
            }
            if ( ! is_string( $row->TABLE_NAME ) || ! is_string( $row->ENGINE ) || '' === $row->TABLE_NAME || '' === $row->ENGINE ) {
                return $unavailable;
            }
            if ( ! in_array( $row->TABLE_NAME, $table_names, true ) || isset( $found[ $row->TABLE_NAME ] ) || 0 !== strcasecmp( $row->ENGINE, 'InnoDB' ) ) {
                return $unavailable;
            }
            $found[ $row->TABLE_NAME ] = true;
        }
        foreach ( $table_names as $table_name ) if ( ! isset( $found[ $table_name ] ) ) return $unavailable;

        return null;
    }

    private function cleanup_message_after_safe_failure( $error, $idempotency_claim ) {
        if ( $this->message_primary_effect_state !== 'pre_primary' ) return $error;

        $release_failed = $idempotency_claim
            && ! ( new IARF_Request_Idempotency_Store() )->release_without_effects( $idempotency_claim );

        if ( $release_failed ) {
            return new WP_Error(
                'idempotency_release_failed',
                __( 'The message was not sent, but its retry record could not be released. Retry with the same key; if it remains blocked, request recovery.', 'iarf-network' ),
                [
                    'status'            => 503,
                    'claim_id'          => $idempotency_claim->id(),
                    'recovery_required' => true,
                ]
            );
        }

        return $error;
    }

    /**
     * Emit only allowlisted machine tokens for unexpected persistence faults.
     * This must never include message text, identities, SQL, or driver errors.
     */
    private function log_persistence_failure( $operation, $stage, $category = 'database_failure' ) {
        $allowed_operations = [ 'conversation_create', 'message_send' ];
        $allowed_stages = [ 'transaction_begin', 'thread_insert', 'participant_insert', 'message_insert', 'reference_upsert', 'reference_delete', 'commit' ];
        $allowed_categories = [ 'database_failure', 'commit_uncertain', 'exception' ];

        if (
            ! in_array( $operation, $allowed_operations, true )
            || ! in_array( $stage, $allowed_stages, true )
            || ! in_array( $category, $allowed_categories, true )
        ) {
            return;
        }

        error_log( sprintf(
            '[IARF messaging persistence] operation=%s stage=%s category=%s',
            $operation,
            $stage,
            $category
        ) );
        /**
         * Fires when saving a conversation or message fails unexpectedly, so that monitoring can record it.
         * Only fixed codes are passed, never message text or identities.
         */
        do_action( 'iarf_messaging_persistence_failure', $operation, $stage, $category );
    }

    /** Whether BuddyPress's messages part is on. Where BuddyPress is not loaded, nothing says that it is off. */
    private static function messages_part_on(): bool {
        return ! function_exists( 'bp_is_active' ) || bp_is_active( 'messages' );
    }

    public function user_can_access_thread( $thread_id, $user_id ) {
        return function_exists( 'iarf_chat_user_can_access_thread' )
            && iarf_chat_user_can_access_thread( $user_id, $thread_id );
    }

    private function user_can_manage_options( $user_id ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) return false;
        if ( function_exists( 'user_can' ) ) {
            return (bool) user_can( $user_id, 'manage_options' );
        }

        // Lightweight test doubles may not provide user_can(). The fallback
        // remains actor-bound and only uses current_user_can() when the
        // supplied actor is the authenticated REST user.
        return function_exists( 'get_current_user_id' )
            && $user_id === (int) get_current_user_id()
            && function_exists( 'current_user_can' )
            && current_user_can( 'manage_options' );
    }

    private function normalize_attachment_id_input( $value ) {
        if ( null === $value ) return null;
        if ( is_int( $value ) ) {
            return $value < 0 ? new WP_Error( 'attachment_invalid', __( 'The attachment is invalid.', 'iarf-network' ), [ 'status' => 400 ] ) : $value;
        }
        if ( is_string( $value ) && preg_match( '/\\A-?[0-9]+\\z/', $value ) ) {
            $id = (int) $value;
            return $id < 0 ? new WP_Error( 'attachment_invalid', __( 'The attachment is invalid.', 'iarf-network' ), [ 'status' => 400 ] ) : $id;
        }

        return new WP_Error( 'attachment_invalid', __( 'The attachment is invalid.', 'iarf-network' ), [ 'status' => 400 ] );
    }

    /**
     * Normalize a positive ID without accepting PHP's lossy numeric coercions.
     * Floats at PHP_INT_MAX's rounded double boundary are rejected on 64-bit
     * PHP because casting that value would overflow the integer range.
     */
    private function normalize_positive_message_id( $value ) {
        if ( is_int( $value ) ) {
            return $value > 0 ? $value : null;
        }

        if ( is_string( $value ) && preg_match( '/\\A[0-9]+\\z/', $value ) ) {
            $digits = ltrim( $value, '0' );
            if ( '' === $digits ) return null;

            $maximum = (string) PHP_INT_MAX;
            if (
                strlen( $digits ) > strlen( $maximum )
                || ( strlen( $digits ) === strlen( $maximum ) && strcmp( $digits, $maximum ) > 0 )
            ) {
                return null;
            }

            $normalized = (int) $digits;
            return $normalized > 0 ? $normalized : null;
        }

        if ( is_float( $value ) && is_finite( $value ) && floor( $value ) === $value && $value > 0 ) {
            $maximum = (float) PHP_INT_MAX;
            if ( PHP_INT_SIZE >= 8 ? $value >= $maximum : $value > $maximum ) return null;

            $normalized = (int) $value;
            return $normalized > 0 ? $normalized : null;
        }

        return null;
    }

    /**
     * Return whether an array has exactly the keys 0..count-1 in order.
     */
    private function message_array_is_sequential( array $values ) {
        $expected_key = 0;
        foreach ( $values as $key => $_value ) {
            if ( $key !== $expected_key ) return false;
            $expected_key++;
        }

        return true;
    }

    /**
     * Validate and derive send inputs before the request can inspect schema,
     * claim idempotency, touch transients, or access persistence. The caller's
     * original params array is deliberately left unchanged for the historical
     * idempotency payload hash.
     */
    private function validate_send_message_input( $params ) {
        if (
            ! is_array( $params )
            || ( count( $params ) > 0 && $this->message_array_is_sequential( $params ) )
        ) {
            return new WP_Error( 'invalid_message_parameters', __( 'Message parameters must be an object.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        if ( array_key_exists( 'thread_id', $params ) || array_key_exists( 'recipient_ids', $params ) ) {
            return new WP_Error(
                'invalid_message_destination',
                __( 'Use id for an existing conversation, or recipients as an array of user IDs.', 'iarf-network' ),
                [ 'status' => 400 ]
            );
        }

        $thread_id = 0;
        if ( array_key_exists( 'id', $params ) ) {
            $input_thread_id = $params['id'];
            $is_new_thread_sentinel = null === $input_thread_id
                || '' === $input_thread_id
                || ( is_int( $input_thread_id ) && 0 === $input_thread_id )
                || ( is_float( $input_thread_id ) && 0.0 === $input_thread_id )
                || '0' === $input_thread_id;

            if ( ! $is_new_thread_sentinel ) {
                $thread_id = $this->normalize_positive_message_id( $input_thread_id );
                if ( null === $thread_id ) {
                    return new WP_Error(
                        'invalid_message_thread',
                        __( 'id must be a positive conversation ID; omit it or use 0 when supplying recipients.', 'iarf-network' ),
                        [ 'status' => 400 ]
                    );
                }
            }
        }

        $recipients = [];
        if ( 0 === $thread_id ) {
            if (
                ! array_key_exists( 'recipients', $params )
                || ! is_array( $params['recipients'] )
                || empty( $params['recipients'] )
                || ! $this->message_array_is_sequential( $params['recipients'] )
            ) {
                return new WP_Error(
                    'invalid_message_recipients',
                    __( 'Provide recipients as a non-empty array of positive user IDs, or use id for an existing conversation.', 'iarf-network' ),
                    [ 'status' => 400 ]
                );
            }

            foreach ( $params['recipients'] as $recipient_id ) {
                $normalized_recipient_id = $this->normalize_positive_message_id( $recipient_id );
                if ( null === $normalized_recipient_id ) {
                    return new WP_Error(
                        'invalid_message_recipients',
                        __( 'Provide recipients as a non-empty array of positive user IDs, or use id for an existing conversation.', 'iarf-network' ),
                        [ 'status' => 400 ]
                    );
                }
                $recipients[] = $normalized_recipient_id;
            }
        }

        if ( array_key_exists( 'message', $params ) && ! is_string( $params['message'] ) ) {
            return new WP_Error( 'invalid_message_content', __( 'message must be a string.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        $content = wp_kses_post( array_key_exists( 'message', $params ) ? $params['message'] : '' );

        $attachment_id = null;
        if ( array_key_exists( 'attachment_id', $params ) ) {
            $attachment_id = $this->normalize_attachment_id_input( $params['attachment_id'] );
            if ( is_wp_error( $attachment_id ) ) return $attachment_id;
        }

        $idempotency_key = '';
        if ( array_key_exists( 'idempotency_key', $params ) && null !== $params['idempotency_key'] ) {
            if ( ! is_string( $params['idempotency_key'] ) ) {
                return new WP_Error( 'invalid_idempotency_key', __( 'idempotency_key must be a string.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            $idempotency_key = $params['idempotency_key'];
        }

        if ( '' === trim( $content ) && ( null === $attachment_id || $attachment_id <= 0 ) ) {
            return new WP_Error( 'missing_message_content', __( 'Provide a message or a valid attachment_id.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        return [
            'thread_id'       => $thread_id,
            'recipients'      => $recipients,
            'content'         => $content,
            'attachment_id'   => $attachment_id,
            'idempotency_key' => $idempotency_key,
        ];
    }

    /**
     * Resolve one authoritative legacy attachment into the persisted,
     * URL-free message metadata contract.
     */
    private function resolve_message_attachment( $attachment_id, $owner_user_id, $acting_user_id = null ) {
        $attachment_id = (int) $attachment_id;
        $owner_user_id = (int) $owner_user_id;
        $acting_user_id = null === $acting_user_id ? $owner_user_id : (int) $acting_user_id;
        if ( $attachment_id <= 0 ) return null;
        if ( ! class_exists( 'IARF_Media_Registry' ) ) {
            return new WP_Error( 'attachment_unavailable', __( 'The attachment is unavailable.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        if (
            ! is_array( $object )
            || (string) ( $object['state'] ?? '' ) !== 'ready'
            || (int) ( $object['id'] ?? 0 ) <= 0
            || (int) ( $object['legacy_attachment_id'] ?? 0 ) !== $attachment_id
            || ! preg_match( '/\A[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/i', (string) ( $object['uuid'] ?? '' ) )
        ) {
            return new WP_Error( 'attachment_unavailable', __( 'The attachment is unavailable.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        if ( ! $this->user_can_manage_options( $acting_user_id ) && (int) ( $object['owner_user_id'] ?? 0 ) !== $owner_user_id ) {
            return new WP_Error( 'attachment_forbidden', __( 'You cannot attach this media.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $mime_type = sanitize_mime_type( (string) ( $object['mime_type'] ?? '' ) );
        $name = (string) ( $object['original_name'] ?? '' );
        if ( '' === $mime_type || '' === $name ) {
            return new WP_Error( 'attachment_unavailable', __( 'The attachment is unavailable.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        return [
            'version'       => 1,
            'attachment_id' => $attachment_id,
            'object_id'     => (int) $object['id'],
            'uuid'          => strtolower( (string) $object['uuid'] ),
            'name'          => $name,
            'mime_type'     => $mime_type,
        ];
    }

    private function attachment_meta_json( $attachment ) {
        return wp_json_encode( [ 'attachment' => $attachment ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    private function decode_message_meta_attachment( $raw_meta ) {
        $meta = is_array( $raw_meta ) ? $raw_meta : json_decode( (string) $raw_meta, true );
        if ( ! is_array( $meta ) || ! array_key_exists( 'attachment', $meta ) ) return null;
        return is_array( $meta['attachment'] ) ? $meta['attachment'] : [ 'invalid' => true ];
    }

    private function attachment_projection( $raw_attachment, $viewer_user_id, $thread_id = 0, $message_id = 0, $sender_id = 0 ) {
        $raw_attachment = is_array( $raw_attachment ) ? $raw_attachment : [];
        $attachment_id = max( 0, (int) ( $raw_attachment['attachment_id'] ?? 0 ) );
        $object_id = max( 0, (int) ( $raw_attachment['object_id'] ?? 0 ) );
        $uuid = strtolower( (string) ( $raw_attachment['uuid'] ?? '' ) );
        $name = is_string( $raw_attachment['name'] ?? null ) ? (string) $raw_attachment['name'] : '';
        $mime_type = sanitize_mime_type( (string) ( $raw_attachment['mime_type'] ?? '' ) );
        $media_type = 0 === strpos( $mime_type, 'image/' ) ? 'image' : ( 0 === strpos( $mime_type, 'video/' ) ? 'video' : 'file' );
        $projection = [
            'attachment_id' => $attachment_id,
            'object_id'     => $object_id,
            'uuid'          => $uuid,
            'name'          => $name,
            'mime_type'     => $mime_type,
            'media_type'    => $media_type,
            'status'        => 'unavailable',
            'url'           => '',
            'original_url'  => '',
            'download_url'  => '',
        ];

        if (
            (int) ( $raw_attachment['version'] ?? 0 ) !== 1
            || $attachment_id <= 0
            || $object_id <= 0
            || ! preg_match( '/\A[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/', $uuid )
            || '' === $name
            || '' === $mime_type
        ) return $projection;
        if (
            ! class_exists( 'IARF_Media_Registry' )
            || ! method_exists( 'IARF_Media_Registry', 'get_references' )
            || ! class_exists( 'IARF_Media_Delivery_Service' )
            || ! method_exists( 'IARF_Media_Delivery_Service', 'url_for' )
            || ! method_exists( 'IARF_Media_Delivery_Service', 'download_url_for' )
            || ! class_exists( 'IARF_Media_Access_Policy' )
        ) return $projection;

        $object = IARF_Media_Registry::get_object( $object_id );
        if (
            ! is_array( $object )
            || (string) ( $object['state'] ?? '' ) !== 'ready'
            || (int) ( $object['legacy_attachment_id'] ?? 0 ) !== $attachment_id
            || (int) ( $object['id'] ?? 0 ) !== $object_id
            || strtolower( (string) ( $object['uuid'] ?? '' ) ) !== $uuid
            || (string) ( $object['original_name'] ?? '' ) !== $name
            || sanitize_mime_type( (string) ( $object['mime_type'] ?? '' ) ) !== $mime_type
        ) return $projection;

        // Delivery URLs authorize against all references on an object. A
        // message attachment is ready only when its exact chat reference is
        // still present; another public/user-library reference must not keep
        // stale message metadata deliverable.
        $has_exact_reference = false;
        foreach ( IARF_Media_Registry::get_references( $object_id ) as $reference ) {
            if (
                (int) ( $reference['object_id'] ?? 0 ) === $object_id
                && 'chat_thread' === sanitize_key( (string) ( $reference['reference_type'] ?? '' ) )
                && (int) ( $reference['reference_id'] ?? 0 ) === (int) $thread_id
                && (int) ( $reference['reference_sub_id'] ?? 0 ) === (int) $message_id
                && 'message_attachment' === sanitize_key( (string) ( $reference['role'] ?? '' ) )
                && 'chat_private' === sanitize_key( (string) ( $reference['visibility'] ?? '' ) )
                && (int) ( $reference['owner_user_id'] ?? 0 ) === (int) $sender_id
                && 0 === (int) ( $reference['group_id'] ?? 0 )
            ) {
                $has_exact_reference = true;
                break;
            }
        }
        if ( ! $has_exact_reference ) return $projection;

        $url = IARF_Media_Delivery_Service::url_for( $object, 'original', (int) $viewer_user_id );
        $download_url = IARF_Media_Delivery_Service::download_url_for( $object, (int) $viewer_user_id );
        if ( ! is_string( $url ) || '' === $url || ! is_string( $download_url ) || '' === $download_url ) return $projection;

        $projection['status'] = 'ready';
        $projection['url'] = $url;
        $projection['original_url'] = $url;
        $projection['download_url'] = $download_url;
        return $projection;
    }

    private function delete_message_references( $thread_id, $message_id ) {
        if ( ! class_exists( 'IARF_Media_Registry' ) ) return true;
        return IARF_Media_Registry::delete_references_by_context( 'chat_thread', (int) $thread_id, (int) $message_id, 'message_attachment' );
    }

    private function get_message_likes_map( $message_ids ) {
        global $wpdb;

        $message_ids = array_values( array_unique( array_filter( array_map( 'intval', $message_ids ) ) ) );
        if ( empty( $message_ids ) ) {
            return [];
        }

        $likes_by_message = [];
        foreach ( $message_ids as $message_id ) {
            $likes_by_message[ $message_id ] = [];
        }

        // Without the messages part BuddyPress has no meta table, and no reaction can have been stored.
        if ( ! self::messages_part_on() ) {
            return $likes_by_message;
        }

        $meta_table = $wpdb->prefix . 'bp_messages_meta';
        if ( function_exists( 'buddypress' ) ) {
            $bp = buddypress();
            if ( ! empty( $bp->messages->table_name_meta ) ) {
                $meta_table = $bp->messages->table_name_meta;
            }
        }

        $placeholders = implode( ',', array_fill( 0, count( $message_ids ), '%d' ) );
        $query_args = array_merge( $message_ids, [ 'iarf_likes' ] );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT message_id, meta_value FROM {$meta_table} WHERE message_id IN ($placeholders) AND meta_key = %s ORDER BY message_id ASC",
            ...$query_args
        ) );

        $seen_messages = [];
        foreach ( $rows as $row ) {
            $message_id = (int) $row->message_id;
            if ( ! isset( $likes_by_message[ $message_id ] ) || isset( $seen_messages[ $message_id ] ) ) {
                continue;
            }

            $likes = maybe_unserialize( $row->meta_value );
            $likes_by_message[ $message_id ] = is_array( $likes ) ? array_map( 'intval', $likes ) : [];
            $seen_messages[ $message_id ] = true;
        }

        return $likes_by_message;
    }

    /**
     * The HTML a member reads for a stored message. The stored text is not slashed, so BuddyPress's
     * stripslashes_deep on this filter would remove every backslash; it is taken off for this call
     * only, and the other display filters run as they are.
     */
    private function render_message_html( $content, string $type = 'message' ) {
        // A notice is written in the reader's language; the stored sentence of an older notice is shown as it was stored.
        $notice = IARF_Messaging_Notice::row_html( $type, $content );
        if ( null !== $notice ) {
            return $notice;
        }
        $strips_slashes = remove_filter( 'bp_get_the_thread_message_content', 'stripslashes_deep' );
        try {
            return apply_filters( 'bp_get_the_thread_message_content', (string) $content );
        } finally {
            if ( $strips_slashes ) {
                add_filter( 'bp_get_the_thread_message_content', 'stripslashes_deep' );
            }
        }
    }

    public function get_single_thread( $thread_id, $user_id, $before_id = 0, $mark_read = true ) {
        global $wpdb;
        $per_page = 20;

        if ( ! $this->user_can_access_thread( $thread_id, $user_id ) ) {
            return new WP_Error( 'not_found', __( 'Thread not found', 'iarf-network' ), [ 'status' => 404 ] );
        }
        
        if ($before_id === 0 && $mark_read) {
            $this->mark_thread_read_for_user( $thread_id, $user_id );
        }
        
        $msg_sql = "SELECT * FROM {$wpdb->prefix}iarf_chat_messages WHERE thread_id = %d";
        $msg_args = [$thread_id];

        if ($before_id > 0) {
            $msg_sql .= " AND id < %d";
            $msg_args[] = $before_id;
        }

        $msg_sql .= " ORDER BY id DESC LIMIT %d";
        $msg_args[] = $per_page;
        
        $msgs = $wpdb->get_results( $wpdb->prepare($msg_sql, ...$msg_args) );
        $msgs = array_reverse($msgs); 

        $message_ids = [];
        foreach ( $msgs as $message ) {
            $message_ids[] = (int) $message->id;
        }
        $likes_by_message = $this->get_message_likes_map( $message_ids );
        
        $formatted = [];
        foreach($msgs as $m) {
            $likes = $likes_by_message[ (int) $m->id ] ?? [];
            $attachment = $this->decode_message_meta_attachment( $m->meta ?? '' );
            $attachments = null === $attachment ? [] : [ $this->attachment_projection( $attachment, $user_id, (int) $m->thread_id, (int) $m->id, (int) $m->sender_id ) ];
            $message_text = ['rendered' => $this->render_message_html( $m->content, (string) $m->type )];
            // The author gets the stored markup, so an edit starts from what was typed and not from the rendered text.
            // Only the author's own text is edited from its stored markup, so a notice never carries it.
            if ( (int) $m->sender_id === (int) $user_id && 'system' !== (string) $m->type ) $message_text['raw'] = $m->content;
            $formatted[] = [
                'id' => (int)$m->id,
                'thread_id' => (int)$m->thread_id,
                'sender_id' => (int)$m->sender_id,
                'message' => $message_text,
                'date' => gmdate('c', strtotime($m->created_at)),
                'type' => $m->type,
                'is_edited' => (bool) $m->is_edited,
                'iarf_likes' => $likes,
                'attachments' => $attachments,
            ];
        }

        $others = $wpdb->get_results( $wpdb->prepare(
            "SELECT user_id, last_read_at FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d", 
            $thread_id
        ));
        // The members' pictures are primed in one pass, so each picture is not looked up on its own.
        if ( class_exists( 'IARF_User_Avatar_Media_Service' ) ) {
            IARF_User_Avatar_Media_Service::prime_user_avatars( array_map( static fn( $o ) => (int) $o->user_id, $others ), [ 'thumb' ] );
        }
        
        // A read time reaches a member only when both members send read receipts. A member's own time is always theirs.
        $viewer_sends_receipts = iarf_member_sends_read_receipts( $user_id );
        $recipients = [];
        foreach($others as $o) {
            $u = get_userdata($o->user_id);
            if($u) {
                $read_iso = '1970-01-01T00:00:00Z';
                $shares_read_time = (int) $o->user_id === (int) $user_id
                    || ( $viewer_sends_receipts && iarf_member_sends_read_receipts( (int) $o->user_id ) );
                if ( $shares_read_time && $o->last_read_at && !str_starts_with($o->last_read_at, '0000') && !str_starts_with($o->last_read_at, '1970') ) {
                    $read_iso = gmdate('c', strtotime($o->last_read_at));
                }

                $recipients[] = [
                    'user_id' => (int)$u->ID,
                    'name' => $u->display_name,
                    'slug' => $u->user_nicename,
                    'last_read_at' => $read_iso,
                    'user_avatars' => [ 'thumb' => get_avatar_url($u->ID) ]
                ];
            }
        }

        $thread_row = $wpdb->get_row($wpdb->prepare("SELECT subject, type FROM {$wpdb->prefix}iarf_chat_threads WHERE id = %d", $thread_id));
        return [
            'id' => $thread_id,
            'subject' => $thread_row ? $thread_row->subject : '',
            'type' => $thread_row ? $thread_row->type : 'private',
            'messages' => $formatted,
            'recipients' => $recipients
        ];
    }

    /**
     * Marks a conversation read for one participant: the unread count, the read time, the email
     * cooldown and the read receipt to the other participants.
     */
    private function mark_thread_read_for_user( $thread_id, $user_id ) {
        global $wpdb;
        $now_gmt = current_time('mysql', 1);

        $unread_count = $wpdb->get_var( $wpdb->prepare(
            "SELECT unread_count FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d AND user_id = %d",
            $thread_id, $user_id
        ));

        $wpdb->update(
            "{$wpdb->prefix}iarf_chat_participants",
            ['unread_count' => 0, 'last_read_at' => $now_gmt, 'is_deleted' => 0],
            ['thread_id' => $thread_id, 'user_id' => $user_id]
        );

        delete_user_meta( $user_id, 'iarf_chat_cooldown_' . $thread_id );
        delete_user_meta( $user_id, 'iarf_chat_last_notified_msg_' . $thread_id );

        if ( (int)$unread_count > 0 && function_exists('iarf_publish_socket_event')) {
            iarf_publish_socket_event('message_read', [
                'thread_id' => $thread_id,
                'user_id' => $user_id,
                'time' => gmdate('c'),
                'recipients' => [ (int) $user_id ],
            ]);
        }
    }

    /**
     * Marks a conversation read when the member has it in view. Reading the thread does not do
     * this by itself, so a page that is open in a hidden tab leaves the messages unread.
     */
    public function mark_thread_read( $thread_id, $user_id ) {
        if ( ! $this->user_can_access_thread( $thread_id, $user_id ) ) {
            return new WP_Error( 'not_found', __( 'Thread not found', 'iarf-network' ), [ 'status' => 404 ] );
        }
        $this->mark_thread_read_for_user( $thread_id, $user_id );
        return ['success' => true, 'thread_id' => (int) $thread_id];
    }

    /**
     * The text a stored message shows in the conversation list and in a notice.
     * Messages are markup, so the text is decoded once, after the cut.
     */
    public static function message_preview_text( $content, int $words = 10 ): string {
        $text = iarf_plain_text_excerpt( IARF_Quote_Heading::without_quotes( (string) $content ), $words, "\u{2026}" );
        return '' === $text ? __( 'Sent an attachment', 'iarf-network' ) : $text;
    }

    /**
     * The same text, escaped once for the list column, which the client reads as markup.
     */
    public static function message_preview_html( $content, int $words = 10 ): string {
        $text = iarf_plain_text_excerpt( IARF_Quote_Heading::without_quotes( (string) $content ), $words, "\u{2026}" );
        return '' === $text ? IARF_Messaging_Notice::encode( 'attachment' ) : self::escape_text( $text );
    }

    /**
     * Escapes text a member typed before it goes into a stored message. Entities
     * already in the text are escaped again, so the text reads back as typed.
     */
    private static function escape_text( $text ): string {
        return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
    }

    /**
     * Sets the conversation list's preview and sender from the thread's newest
     * message. Deleting and editing use it, so the list never keeps text that has
     * changed or gone.
     */
    public function refresh_thread_preview( $thread_id ) {
        global $wpdb;
        $thread_id = (int) $thread_id;
        $last_msg  = $wpdb->get_row( $wpdb->prepare(
            "SELECT content, type, sender_id, created_at FROM {$wpdb->prefix}iarf_chat_messages WHERE thread_id = %d ORDER BY created_at DESC LIMIT 1",
            $thread_id
        ));
        if ( $last_msg ) {
            // A notice keeps its kind and values in the list, so the list reads it in each member's language.
            $is_notice = 'system' === $last_msg->type && null !== IARF_Messaging_Notice::decode( $last_msg->content );
            $wpdb->update( "{$wpdb->prefix}iarf_chat_threads", [
                'last_message_preview' => $is_notice ? $last_msg->content : self::message_preview_html( $last_msg->content ),
                'last_sender_id'       => $last_msg->sender_id,
            ], ['id' => $thread_id] );
        } else {
            $wpdb->update( "{$wpdb->prefix}iarf_chat_threads", [
                'last_message_preview' => IARF_Messaging_Notice::encode( 'no_messages' ),
                'last_sender_id'       => 0,
            ], ['id' => $thread_id] );
        }
    }

    public function update_thread_subject( $thread_id, $user_id, $subject ) {
        global $wpdb;

        $is_participant = $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d AND user_id = %d",
            $thread_id, $user_id
        ));
        if ( ! $is_participant ) {
            return new WP_Error( 'not_found', __( 'Thread not found', 'iarf-network' ), [ 'status' => 404 ] );
        }

        $thread = $wpdb->get_row($wpdb->prepare("SELECT type, subject FROM {$wpdb->prefix}iarf_chat_threads WHERE id = %d", $thread_id));
        if (!$thread) return new WP_Error('not_found', __( 'Thread not found', 'iarf-network' ), ['status' => 404]);

        $wpdb->update("{$wpdb->prefix}iarf_chat_threads", ['subject' => $subject], ['id' => $thread_id]);

        $user = get_userdata($user_id);
        $user_name = $user ? (string) $user->display_name : '';
        $content = $subject
            ? IARF_Messaging_Notice::encode( 'subject_set', [ 'actor' => $user_name, 'subject' => (string) $subject ] )
            : IARF_Messaging_Notice::encode( 'subject_cleared', [ 'actor' => $user_name ] );
        
        $now_gmt = current_time('mysql', 1);
        $wpdb->insert("{$wpdb->prefix}iarf_chat_messages", [
            'thread_id' => $thread_id,
            'sender_id' => $user_id,
            'content' => $content,
            'type' => 'system',
            'created_at' => $now_gmt
        ]);
        $msg_id = $wpdb->insert_id;

        $wpdb->update("{$wpdb->prefix}iarf_chat_threads", [
            'updated_at' => $now_gmt,
            'last_message_preview' => $content,
            'last_sender_id' => $user_id
        ], ['id' => $thread_id]);

        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_chat_participants 
             SET unread_count = unread_count + 1, is_deleted = 0 
             WHERE thread_id = %d AND user_id != %d",
            $thread_id, $user_id
        ));
        
        $wpdb->update("{$wpdb->prefix}iarf_chat_participants", 
            ['unread_count' => 0, 'last_read_at' => $now_gmt, 'is_deleted' => 0],
            ['thread_id' => $thread_id, 'user_id' => $user_id]
        );

        if (function_exists('iarf_publish_socket_event')) {
            $message_obj = [
                'id' => $msg_id,
                'thread_id' => $thread_id,
                'sender_id' => $user_id,
                'message' => ['rendered' => IARF_Messaging_Notice::html( $content )],
                'date' => gmdate('c'),
                'type' => 'system',
                'iarf_likes' => []
            ];

            $recipients = $wpdb->get_col($wpdb->prepare("SELECT user_id FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d", $thread_id));

            iarf_publish_socket_event('new_message', [
                'thread_id' => $thread_id,
                'sender_id' => $user_id,
                'sender_name' => bp_core_get_user_displayname( $user_id ),
                'preview' => IARF_Messaging_Notice::snippet( 'system', $content, 20 ),
                'message' => $message_obj,
                'recipients' => array_map('intval', $recipients)
            ]);
        }

        if (function_exists('iarf_chat_trigger_notifications')) {
             iarf_chat_trigger_notifications($thread_id, $msg_id, $user_id);
        }

        return ['success' => true, 'subject' => $subject];
    }

    /** A notice such as "Anna left the conversation" says what happened, so the member it names cannot rewrite or remove it. */
    private function conversation_notice_error(): WP_Error {
        return new WP_Error( 'conversation_notice', __( 'A notice about the conversation itself cannot be changed.', 'iarf-network' ), [ 'status' => 403 ] );
    }

    public function delete_single_message( $msg_id, $user_id ) {
        global $wpdb;
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'message_delete_failed', __( 'The message could not be deleted.', 'iarf-network' ), [ 'status' => 500 ] );
        }
        try {
            $candidate = $wpdb->get_row( $wpdb->prepare(
                "SELECT thread_id FROM {$wpdb->prefix}iarf_chat_messages WHERE id = %d LIMIT 1",
                (int) $msg_id
            ) );
            if ( ! $candidate ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'not_found', __( 'Message not found', 'iarf-network' ), [ 'status' => 404 ] );
            }
            $thread_id = (int) $candidate->thread_id;
            $locked_thread = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}iarf_chat_threads WHERE id = %d FOR UPDATE",
                $thread_id
            ) );
            if ( $locked_thread !== $thread_id ) {
                throw new RuntimeException( 'Message thread is unavailable.' );
            }

            // Thread -> message -> references is the shared lifecycle lock
            // order. It serializes deletion with leave, replacement and the
            // legacy migration without leaving a late reference behind.
            $msg = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_chat_messages WHERE id = %d LIMIT 1 FOR UPDATE",
                (int) $msg_id
            ) );
            if ( ! $msg ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'not_found', __( 'Message not found', 'iarf-network' ), [ 'status' => 404 ] );
            }
            if ( (int) $msg->sender_id !== (int) $user_id && ! $this->user_can_access_thread( $thread_id, $user_id ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'not_found', __( 'Message not found', 'iarf-network' ), [ 'status' => 404 ] );
            }
            if ( (int) $msg->sender_id !== (int) $user_id && ! $this->user_can_manage_options( $user_id ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'forbidden', __( 'You can only delete your own messages', 'iarf-network' ), [ 'status' => 403 ] );
            }
            if ( 'system' === (string) ( $msg->type ?? '' ) && ! $this->user_can_manage_options( $user_id ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $this->conversation_notice_error();
            }

            if ( (int) $msg->thread_id !== $thread_id ) {
                throw new RuntimeException( 'Message thread changed.' );
            }
            if ( ! $this->delete_message_references( $thread_id, (int) $msg_id ) ) {
                $this->log_persistence_failure( 'message_send', 'reference_delete' );
                throw new RuntimeException( 'Message reference cleanup failed.' );
            }
            if ( false === $wpdb->delete( "{$wpdb->prefix}iarf_chat_messages", [ 'id' => $msg_id ], [ '%d' ] ) ) {
                throw new RuntimeException( 'Message deletion failed.' );
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'message_delete_failed', __( 'The message could not be committed.', 'iarf-network' ), [ 'status' => 500 ] );
            }
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'message_delete_failed', __( 'The message could not be deleted.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        $last_msg = $wpdb->get_row( $wpdb->prepare(
            "SELECT content, sender_id, created_at FROM {$wpdb->prefix}iarf_chat_messages WHERE thread_id = %d ORDER BY created_at DESC LIMIT 1",
            $thread_id
        ));

        $this->refresh_thread_preview( $thread_id );
        // Fires after a private message was deleted, with its ID and the ID of its conversation.
        do_action( 'iarf_chat_message_deleted', (int) $msg_id, $thread_id );

        if (function_exists('iarf_publish_socket_event')) {
            $recipients = $wpdb->get_col($wpdb->prepare(
                "SELECT user_id FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d",
                $thread_id
            ));
            iarf_publish_socket_event('message_deleted', [
                'thread_id' => $thread_id,
                'message_id' => $msg_id,
                'recipients' => array_map('intval', $recipients)
            ]);
        }

        return ['success' => true, 'id' => $msg_id];
    }

    public function delete_thread( $thread_id, $user_id ) {
        global $wpdb;
        if ( ! $this->user_can_access_thread( $thread_id, $user_id ) ) {
            return new WP_Error( 'not_found', __( 'Thread not found', 'iarf-network' ), [ 'status' => 404 ] );
        }
        $res = $wpdb->update(
            "{$wpdb->prefix}iarf_chat_participants",
            ['is_deleted' => 1, 'unread_count' => 0],
            ['thread_id' => $thread_id, 'user_id' => $user_id]
        );
        return ['success' => (bool)$res];
    }

    public function update_message_content( $msg_id, $user_id, $content, $attachment_id = '__iarf_attachment_omitted__' ) {
        return $this->update_message_content_with_attachment( $msg_id, $user_id, $content, $attachment_id );
    }

    /**
     * Update message content and, when explicitly requested, its one
     * structured attachment. The controller calls this method with the
     * fourth argument to distinguish omission from remove/replace.
     */
    public function update_message_content_with_attachment( $msg_id, $user_id, $content, $attachment_id = '__iarf_attachment_omitted__' ) {
        global $wpdb;
        $msg = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_chat_messages WHERE id = %d LIMIT 1", (int) $msg_id ) );
        if ( ! $msg ) return new WP_Error( 'not_found', __( 'Message not found', 'iarf-network' ), [ 'status' => 404 ] );
        // Leaving keeps the messages, so an edit needs a current place in the conversation even for the author.
        if ( ! $this->user_can_access_thread( (int) $msg->thread_id, $user_id ) ) {
            return new WP_Error( 'not_found', __( 'Message not found', 'iarf-network' ), [ 'status' => 404 ] );
        }
        if ( (int) $msg->sender_id !== (int) $user_id && ! $this->user_can_manage_options( $user_id ) ) {
            return new WP_Error( 'forbidden', __( 'You can only edit your own messages', 'iarf-network' ), [ 'status' => 403 ] );
        }
        if ( 'system' === (string) ( $msg->type ?? '' ) ) return $this->conversation_notice_error();

        $explicit_attachment = $attachment_id !== '__iarf_attachment_omitted__';
        $attachment = null;
        if ( $explicit_attachment ) {
            $attachment_id = $this->normalize_attachment_id_input( $attachment_id );
            if ( is_wp_error( $attachment_id ) ) return $attachment_id;
        }
        if ( $explicit_attachment && null !== $attachment_id && $attachment_id > 0 ) {
            $attachment = $this->resolve_message_attachment( $attachment_id, (int) $msg->sender_id, (int) $user_id );
            if ( is_wp_error( $attachment ) ) return $attachment;
        }

        $stored = wp_kses_post( $content );
        $data = [ 'content' => $stored, 'is_edited' => 1 ];
        if ( $explicit_attachment ) {
            $data['meta'] = is_array( $attachment ) ? $this->attachment_meta_json( $attachment ) : null;
        }
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'save_failed', __( 'Failed to update message', 'iarf-network' ), [ 'status' => 500 ] );
        }
        try {
            $locked_thread = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}iarf_chat_threads WHERE id = %d FOR UPDATE",
                (int) $msg->thread_id
            ) );
            if ( $locked_thread !== (int) $msg->thread_id ) {
                throw new RuntimeException( 'Message thread is unavailable.' );
            }
            $current = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_chat_messages WHERE id = %d LIMIT 1 FOR UPDATE",
                (int) $msg_id
            ) );
            if (
                ! $current
                || (int) $current->thread_id !== (int) $msg->thread_id
                || (int) $current->sender_id !== (int) $msg->sender_id
            ) {
                throw new RuntimeException( 'Message changed before it could be updated.' );
            }
            if ( false === $wpdb->update( "{$wpdb->prefix}iarf_chat_messages", $data, [ 'id' => (int) $msg_id ], null, [ '%d' ] ) ) {
                throw new RuntimeException( 'Message update failed.' );
            }
            if ( $explicit_attachment ) {
                if ( ! $this->delete_message_references( (int) $msg->thread_id, (int) $msg_id ) ) {
                    $this->log_persistence_failure( 'message_send', 'reference_delete' );
                    throw new RuntimeException( 'Message reference cleanup failed.' );
                }
                if ( is_array( $attachment ) ) {
                    $reference = IARF_Media_Registry::upsert_reference( (int) $attachment['object_id'], [
                        'reference_type'   => 'chat_thread',
                        'reference_id'     => (int) $msg->thread_id,
                        'reference_sub_id' => (int) $msg_id,
                        'role'             => 'message_attachment',
                        'visibility'       => 'chat_private',
                        'owner_user_id'    => (int) $msg->sender_id,
                        'group_id'         => 0,
                    ] );
                    if ( is_wp_error( $reference ) || ! $reference ) {
                        $this->log_persistence_failure( 'message_send', 'reference_upsert' );
                        throw new RuntimeException( 'Message reference write failed.' );
                    }
                }
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'save_failed', __( 'Failed to commit message update', 'iarf-network' ), [ 'status' => 500 ] );
            }
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'save_failed', __( 'Failed to update message', 'iarf-network' ), [ 'status' => 500 ] );
        }

        $this->refresh_thread_preview( (int) $msg->thread_id );
        $this->publish_message_edit( $msg );

        $message_text = [ 'rendered' => $this->render_message_html( $stored ) ];
        if ( (int) $msg->sender_id === (int) $user_id ) $message_text['raw'] = $stored;
        return [
            'success' => true,
            'message' => $message_text,
        ];
    }

    /**
     * Tells open windows that a message changed. The event carries the ids and
     * the members only, so no text is sent and each window refreshes silently.
     */
    private function publish_message_edit( $msg ) {
        global $wpdb;
        if ( ! function_exists( 'iarf_publish_socket_event' ) ) return;
        $thread_id  = (int) $msg->thread_id;
        $recipients = $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d",
            $thread_id
        ));
        iarf_publish_socket_event( 'message_updated', [
            'thread_id'  => $thread_id,
            'message_id' => (int) $msg->id,
            'recipients' => array_map( 'intval', $recipients ),
        ] );
    }

    public function toggle_message_like( $msg_id, $user_id ) {
        global $wpdb;
        $thread_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT thread_id FROM {$wpdb->prefix}iarf_chat_messages WHERE id = %d LIMIT 1",
            (int) $msg_id
        ) );
        if ( $thread_id <= 0 ) {
            return new WP_Error( 'not_found', __( 'Message not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }
        if ( ! $this->user_can_access_thread( $thread_id, $user_id ) ) {
            return new WP_Error( 'not_found', __( 'Message not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        if ( ! self::messages_part_on() ) {
            return new WP_Error( 'messages_unavailable', __( 'Messages are switched off on this site.', 'iarf-network' ), [ 'status' => 503 ] );
        }

        $likes = bp_messages_get_meta($msg_id, 'iarf_likes', true);
        if (!is_array($likes)) $likes = [];
        
        if (in_array($user_id, $likes)) {
            $likes = array_diff($likes, [$user_id]);
        } else {
            $likes[] = $user_id;
        }
        
        $likes = array_values($likes);
        bp_messages_update_meta($msg_id, 'iarf_likes', $likes);

        return ['success' => true, 'likes' => $likes];
    }

    private function get_participants_by_thread( $thread_ids ) {
        global $wpdb;

        $thread_ids = array_values( array_unique( array_filter( array_map( 'intval', $thread_ids ) ) ) );
        if ( empty( $thread_ids ) ) {
            return [];
        }

        $placeholders = implode( ',', array_fill( 0, count( $thread_ids ), '%d' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT thread_id, user_id FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id IN ($placeholders) ORDER BY thread_id ASC, user_id ASC",
            ...$thread_ids
        ) );

        $participants = [];
        foreach ( $rows as $row ) {
            $thread_id = (int) $row->thread_id;
            if ( ! isset( $participants[ $thread_id ] ) ) {
                $participants[ $thread_id ] = [];
            }

            $participants[ $thread_id ][] = (int) $row->user_id;
        }

        return $participants;
    }

    private function get_recipient_summaries( $user_ids ) {
        $user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
        if ( empty( $user_ids ) ) {
            return [];
        }

        if ( function_exists( 'cache_users' ) ) {
            cache_users( $user_ids );
        }
        if ( class_exists( 'IARF_User_Avatar_Media_Service' ) ) {
            IARF_User_Avatar_Media_Service::prime_user_avatars( $user_ids, [ 'thumb' ] );
        }

        $recipients = [];
        foreach ( $user_ids as $user_id ) {
            $user = get_userdata( $user_id );
            if ( ! $user ) {
                continue;
            }

            $recipients[ $user_id ] = [
                'user_id' => (int) $user->ID,
                'name' => $user->display_name,
                'avatar' => [ 'thumb' => get_avatar_url( $user->ID ) ],
            ];
        }

        return $recipients;
    }

    /**
     * One page of the inbox, newest first. `$before` is the position after the last
     * conversation of the previous page, written as its updated_at, a pipe and its
     * thread id. `$search` matches the subject, the last message or a member's name.
     * Without either, the first page is returned, as before.
     */
    public function get_all_threads( $user_id, $before = '', $search = '' ) {
        global $wpdb;
        $page_size = 50;
        $where = '';
        $args = [ (int) $user_id ];

        $before = (string) $before;
        if ( '' !== $before ) {
            if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|([1-9]\d*)$/', $before, $cursor ) ) {
                return new WP_Error( 'invalid_cursor', __( 'The position in the conversation list is not valid.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            $where .= " AND (t.updated_at < %s OR (t.updated_at = %s AND t.id < %d))";
            array_push( $args, $cursor[1], $cursor[1], (int) $cursor[2] );
        }

        $search = trim( (string) $search );
        if ( '' !== $search ) {
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            $where .= " AND (t.subject LIKE %s OR t.last_message_preview LIKE %s OR EXISTS (
                SELECT 1 FROM {$wpdb->prefix}iarf_chat_participants sp
                INNER JOIN {$wpdb->users} su ON su.ID = sp.user_id
                WHERE sp.thread_id = t.id AND su.display_name LIKE %s
            ))";
            array_push( $args, $like, $like, $like );
        }

        $sql = "
            SELECT t.*, p.unread_count
            FROM {$wpdb->prefix}iarf_chat_threads t
            JOIN {$wpdb->prefix}iarf_chat_participants p ON t.id = p.thread_id
            WHERE p.user_id = %d AND p.is_deleted = 0{$where}
            ORDER BY t.updated_at DESC, t.id DESC
            LIMIT {$page_size}
        ";

        $threads = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ) );

        $thread_ids = [];
        foreach ( $threads as $thread ) {
            $thread_ids[] = (int) $thread->id;
        }

        $participants_by_thread = $this->get_participants_by_thread( $thread_ids );
        $participant_user_ids = [];
        foreach ( $participants_by_thread as $thread_participant_ids ) {
            foreach ( $thread_participant_ids as $participant_user_id ) {
                $participant_user_ids[] = $participant_user_id;
            }
        }

        $recipient_summaries = $this->get_recipient_summaries( $participant_user_ids );

        foreach ($threads as &$t) {
            // A notice is sent as its sentence in both fields: a client that reads either one never sees the stored data.
            $t->last_message_preview = IARF_Messaging_Notice::html( $t->last_message_preview ) ?? $t->last_message_preview;
            $t->excerpt = $t->last_message_preview;
            $t->date = gmdate('c', strtotime($t->updated_at));

            $recipients = [];
            foreach ( $participants_by_thread[ (int) $t->id ] ?? [] as $participant_user_id ) {
                if ( isset( $recipient_summaries[ $participant_user_id ] ) ) {
                    $recipients[] = $recipient_summaries[ $participant_user_id ];
                }
            }

            $t->recipients = $recipients;
        }
        
        return rest_ensure_response($threads);
    }

    public function find_existing_thread( $user_ids ) {
        global $wpdb;

        $ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
        sort( $ids, SORT_NUMERIC );
        $count = count($ids);

        if ($count < 1) return 0;

        $participant_key = function_exists( 'iarf_chat_participant_key' )
            ? iarf_chat_participant_key( $ids )
            : '';
        if ( $participant_key !== '' ) {
            $thread_id = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT id
                 FROM {$wpdb->prefix}iarf_chat_threads
                 WHERE participant_key = %s
                 LIMIT 1",
                $participant_key
            ) );
            if ( $thread_id > 0 ) return $thread_id;
        }

        // Compatibility lookup for legacy threads that could not receive a
        // key because an older duplicate participant set already exists. It
        // reopens only a conversation of the same kind that nobody has left:
        // a departure is recorded as a notice in the conversation.
        $kind = $count > 2 ? 'group' : 'private';
        $ids_list = implode(',', $ids);

        $sql = "
            SELECT p.thread_id
            FROM {$wpdb->prefix}iarf_chat_participants p
            INNER JOIN {$wpdb->prefix}iarf_chat_threads t ON t.id = p.thread_id
            WHERE t.type = %s
            AND NOT EXISTS (
                SELECT 1 FROM {$wpdb->prefix}iarf_chat_messages m
                WHERE m.thread_id = p.thread_id
                AND m.type = 'system'
                AND (m.content LIKE %s OR m.content LIKE %s)
            )
            GROUP BY p.thread_id
            HAVING COUNT(p.user_id) = %d
            AND SUM(CASE WHEN p.user_id IN ($ids_list) THEN 1 ELSE 0 END) = %d
            ORDER BY p.thread_id ASC
            LIMIT 1
        ";

        return (int) $wpdb->get_var($wpdb->prepare(
            $sql,
            $kind,
            '%' . $wpdb->esc_like( self::DEPARTURE_NOTICE_SUFFIX ),
            '%' . $wpdb->esc_like( '"iarf-notice":"departure"' ) . '%',
            $count,
            $count
        ));
    }

    /**
     * Validate a new conversation participant set without requiring prior login.
     * Approved accounts are messageable immediately after approval, including
     * before BuddyPress has recorded any first-login/last-activity marker.
     */
    private function validate_new_conversation_participants( $user_ids ) {
        $ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $user_ids ) ) ) );
        foreach ( $ids as $user_id ) {
            if ( ! get_userdata( $user_id ) ) {
                return new WP_Error( 'invalid_recipient', __( 'One or more conversation recipients do not exist.', 'iarf-network' ), [ 'status' => 400, 'user_id' => $user_id ] );
            }
            if ( function_exists( 'iarf_user_is_approved' ) && ! iarf_user_is_approved( $user_id ) ) {
                return new WP_Error( 'recipient_not_approved', __( 'One or more conversation recipients are not approved for Network access.', 'iarf-network' ), [ 'status' => 403, 'user_id' => $user_id ] );
            }
        }
        return $ids;
    }

    private function create_thread_for_participants( $user_ids, $creator_user_id, $now_gmt, $content, $attachment = null ) {
        global $wpdb;
        $ids = $this->validate_new_conversation_participants( $user_ids );
        if ( is_wp_error( $ids ) ) return $ids;
        sort( $ids, SORT_NUMERIC );
        if ( count( $ids ) < 2 ) {
            return new WP_Error( 'invalid_recipients', __( 'A conversation requires at least two participants.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $participant_key = iarf_chat_participant_key( $ids );
        if ( $participant_key === '' ) {
            return new WP_Error( 'invalid_recipients', __( 'The participant set is invalid.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        $transaction_error = $this->message_transaction_readiness_error( true, is_array( $attachment ) );
        if ( is_wp_error( $transaction_error ) ) return $transaction_error;
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            $this->log_persistence_failure( 'conversation_create', 'transaction_begin' );
            return new WP_Error( 'thread_unavailable', __( 'The conversation could not be created.', 'iarf-network' ), [ 'status' => 503 ] );
        }

        $threads_table = $wpdb->prefix . 'iarf_chat_threads';
        $participants_table = $wpdb->prefix . 'iarf_chat_participants';
        $messages_table = $wpdb->prefix . 'iarf_chat_messages';
        $persistence_stage = 'thread_insert';
        try {
            $inserted = $wpdb->insert(
                $threads_table,
                [
                    'type'                 => count( $ids ) > 2 ? 'group' : 'private',
                    'participant_key'      => $participant_key,
                    'updated_at'           => $now_gmt,
                    'last_message_preview' => IARF_Messaging_Notice::encode( 'new_conversation' ),
                ],
                [ '%s', '%s', '%s', '%s' ]
            );
            $created = false !== $inserted;
            if ( false === $inserted ) {
                // The unique participant key is the cross-process mutex.
                // A concurrent winner is the successful idempotent thread.
                // Use a locking read so the current transaction observes it
                // after waiting for the winner to commit.
                $thread_id = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT id
                     FROM {$threads_table}
                     WHERE participant_key = %s
                     LIMIT 1
                     FOR UPDATE",
                    $participant_key
                ) );
                if ( $thread_id <= 0 ) {
                    if ( false === $wpdb->query( 'ROLLBACK' ) ) {
                        $this->mark_message_primary_effect_ambiguous();
                    }
                    $this->log_persistence_failure( 'conversation_create', 'thread_insert' );
                    return new WP_Error( 'thread_create_failed', __( 'The conversation could not be created.', 'iarf-network' ), [ 'status' => 500 ] );
                }
            } else {
                $thread_id = (int) $wpdb->insert_id;
            }

            if ( $created ) {
                $persistence_stage = 'participant_insert';
                foreach ( $ids as $uid ) {
                    if ( false === $wpdb->insert(
                        $participants_table,
                        [
                            'thread_id'    => $thread_id,
                            'user_id'      => $uid,
                            'last_read_at' => $uid === (int) $creator_user_id ? $now_gmt : '1970-01-01 00:00:00',
                        ],
                        [ '%d', '%d', '%s' ]
                    ) ) {
                        if ( false === $wpdb->query( 'ROLLBACK' ) ) {
                            $this->mark_message_primary_effect_ambiguous();
                        }
                        $this->log_persistence_failure( 'conversation_create', 'participant_insert' );
                        return new WP_Error( 'thread_create_failed', __( 'The conversation participants could not be saved.', 'iarf-network' ), [ 'status' => 500 ] );
                    }
                }
            }

            // The first message belongs to the creation transaction. A failed
            // message insert therefore cannot leave an empty canonical thread
            // or a partial participant set behind.
            $persistence_stage = 'message_insert';
            $message_data = [
                'thread_id' => $thread_id,
                'sender_id' => (int) $creator_user_id,
                'content'   => $content,
                'created_at'=> $now_gmt,
            ];
            $message_formats = [ '%d', '%d', '%s', '%s' ];
            if ( is_array( $attachment ) ) {
                $message_data['meta'] = $this->attachment_meta_json( $attachment );
                $message_formats[] = '%s';
            }
            if ( false === $wpdb->insert( $messages_table, $message_data, $message_formats ) ) {
                if ( false === $wpdb->query( 'ROLLBACK' ) ) {
                    $this->mark_message_primary_effect_ambiguous();
                }
                $this->log_persistence_failure( 'conversation_create', 'message_insert' );
                return new WP_Error( 'message_create_failed', __( 'The message could not be saved.', 'iarf-network' ), [ 'status' => 500 ] );
            }
            $message_id = (int) $wpdb->insert_id;

            if ( is_array( $attachment ) ) {
                $persistence_stage = 'reference_upsert';
                $reference = IARF_Media_Registry::upsert_reference( (int) $attachment['object_id'], [
                    'reference_type'   => 'chat_thread',
                    'reference_id'     => $thread_id,
                    'reference_sub_id' => $message_id,
                    'role'             => 'message_attachment',
                    'visibility'       => 'chat_private',
                    'owner_user_id'    => (int) $creator_user_id,
                    'group_id'         => 0,
                ] );
                if ( is_wp_error( $reference ) || ! $reference ) {
                    if ( false === $wpdb->query( 'ROLLBACK' ) ) $this->mark_message_primary_effect_ambiguous();
                    $this->log_persistence_failure( 'conversation_create', 'reference_upsert' );
                    return new WP_Error( 'message_create_failed', __( 'The message attachment could not be saved.', 'iarf-network' ), [ 'status' => 500 ] );
                }
            }

            $persistence_stage = 'commit';
            // Once COMMIT is issued, a thrown client/transport error cannot
            // prove whether the server committed. Treat that boundary as
            // ambiguous before making the call; a confirmed success promotes
            // it to durable immediately below.
            $this->mark_message_primary_effect_ambiguous();
            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $wpdb->query( 'ROLLBACK' );
                $this->log_persistence_failure( 'conversation_create', 'commit', 'commit_uncertain' );
                return new WP_Error( 'thread_create_failed', __( 'The conversation could not be committed.', 'iarf-network' ), [ 'status' => 500 ] );
            }
            $this->mark_message_primary_effect_durable();
            return [
                'thread_id'  => $thread_id,
                'message_id' => $message_id,
                'created'    => $created,
            ];
        } catch ( Throwable $error ) {
            if ( false === $wpdb->query( 'ROLLBACK' ) ) {
                $this->mark_message_primary_effect_ambiguous();
            }
            $this->log_persistence_failure( 'conversation_create', $persistence_stage, 'exception' );
            return new WP_Error( 'thread_create_failed', __( 'The conversation could not be created.', 'iarf-network' ), [ 'status' => 500 ] );
        }
    }

    public function get_thread_by_participants( $ids_str, $current_user_id ) {
        $schema_error = $this->chat_schema_readiness_error();
        if ( $schema_error ) return $schema_error;

        $ids = array_filter(array_map('intval', explode(',', $ids_str)));
        $ids[] = $current_user_id;
        
        $thread_id = $this->find_existing_thread($ids);

        return rest_ensure_response([
            'thread_id' => $thread_id ? (int)$thread_id : null
        ]);
    }

    public function send_message_custom( $user_id, $params = null ) {
        $validated_input = $this->validate_send_message_input( $params );
        if ( is_wp_error( $validated_input ) ) return $validated_input;

        $schema_error = $this->chat_schema_readiness_error();
        if ( $schema_error ) return $schema_error;

        global $wpdb;
        $this->begin_message_primary_effect();

        $idempotency_claim = null;
        $idempotency_key = $validated_input['idempotency_key'];
        if ( $idempotency_key !== '' ) {
            $idempotency_claim = ( new IARF_Request_Idempotency_Store() )->claim(
                (int) $user_id,
                'POST:/iarf/v1/messages',
                $idempotency_key,
                $params
            );
            if ( is_wp_error( $idempotency_claim ) ) return $idempotency_claim;
            if ( ! $idempotency_claim->is_fresh() ) {
                return ( new IARF_Request_Idempotency_Store() )->replay( $idempotency_claim );
            }
        }

        // A burst limit per sender, counted on every attempt that passes the
        // idempotency replay above. A replay of an earlier send never counts. The limiter
        // counts by the clock's minute, so the wait it leaves is the rest of that minute.
        $limited = $user_id > 0 && function_exists( 'iarf_rate_limit_identity' )
            ? iarf_rate_limit_identity( 'message_send', 'user:' . (int) $user_id, self::SEND_BURST_PER_MINUTE, MINUTE_IN_SECONDS )
            : false;
        if ( $limited ) {
            return $this->cleanup_message_after_safe_failure(
                new WP_Error(
                    'rate_limited',
                    __( 'You are sending messages too quickly. Please wait a moment and try again.', 'iarf-network' ),
                    [ 'status' => 429, 'retry_after' => MINUTE_IN_SECONDS - time() % MINUTE_IN_SECONDS ]
                ),
                $idempotency_claim
            );
        }

        $content = $validated_input['content'];
        $thread_id = $validated_input['thread_id'];
        $recipients = $validated_input['recipients'];
        $msg_id = 0;
        $now_gmt = current_time('mysql', 1);
        $attachment = null;
        $attachment_id = $validated_input['attachment_id'];
        if ( null !== $attachment_id && $attachment_id > 0 ) {
            $attachment = $this->resolve_message_attachment( $attachment_id, (int) $user_id );
            if ( is_wp_error( $attachment ) ) {
                return $this->cleanup_message_after_safe_failure( $attachment, $idempotency_claim );
            }
        }

        if ( $thread_id ) {
            $is_participant = $wpdb->get_var( $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d AND user_id = %d",
                $thread_id, $user_id
            ));
            if ( ! $is_participant ) {
                return $this->cleanup_message_after_safe_failure(
                    new WP_Error( 'not_found', __( 'Thread not found', 'iarf-network' ), [ 'status' => 404 ] ),
                    $idempotency_claim
                );
            }
            $others_present = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d AND user_id != %d",
                $thread_id,
                $user_id
            ) );
            if ( $others_present < 1 ) {
                return $this->cleanup_message_after_safe_failure(
                    new WP_Error( 'conversation_closed', __( 'Nobody else is left in this conversation, so it cannot be written to.', 'iarf-network' ), [ 'status' => 409 ] ),
                    $idempotency_claim
                );
            }
        } else {
            if ( [] === array_diff( $recipients, [ (int) $user_id ] ) ) {
                return $this->cleanup_message_after_safe_failure(
                    new WP_Error( 'invalid_message_recipients', __( 'Choose at least one other person.', 'iarf-network' ), [ 'status' => 400 ] ),
                    $idempotency_claim
                );
            }
            $lookup_list = array_merge([$user_id], $recipients);
            $thread_id = $this->find_existing_thread($lookup_list);
            
            if ( ! $thread_id ) {
                $creation = $this->create_thread_for_participants(
                    $lookup_list,
                    $user_id,
                    $now_gmt,
                    $content,
                    $attachment
                );
                if ( is_wp_error( $creation ) ) {
                    return $this->cleanup_message_after_safe_failure( $creation, $idempotency_claim );
                }
                $thread_id = (int) $creation['thread_id'];
                $msg_id = (int) $creation['message_id'];
            }
        }

        if ( $msg_id <= 0 ) {
            $message_data = [
                'thread_id' => $thread_id,
                'sender_id' => $user_id,
                'content'   => $content,
                'created_at'=> $now_gmt,
            ];
            $message_formats = [ '%d', '%d', '%s', '%s' ];
            if ( is_array( $attachment ) ) {
                $message_data['meta'] = $this->attachment_meta_json( $attachment );
                $message_formats[] = '%s';
            }

            if ( is_array( $attachment ) ) {
                $transaction_error = $this->message_transaction_readiness_error( false, true );
                if ( is_wp_error( $transaction_error ) ) {
                    return $this->cleanup_message_after_safe_failure( $transaction_error, $idempotency_claim );
                }
                if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
                    $this->log_persistence_failure( 'message_send', 'transaction_begin' );
                    return $this->cleanup_message_after_safe_failure(
                        new WP_Error( 'message_create_failed', __( 'The message could not be saved.', 'iarf-network' ), [ 'status' => 500 ] ),
                        $idempotency_claim
                    );
                }
                try {
                    if ( false === $wpdb->insert( "{$wpdb->prefix}iarf_chat_messages", $message_data, $message_formats ) ) {
                        throw new RuntimeException( 'Message insert failed.' );
                    }
                    $msg_id = (int) $wpdb->insert_id;
                    $reference = IARF_Media_Registry::upsert_reference( (int) $attachment['object_id'], [
                        'reference_type'   => 'chat_thread',
                        'reference_id'     => $thread_id,
                        'reference_sub_id' => $msg_id,
                        'role'             => 'message_attachment',
                        'visibility'       => 'chat_private',
                        'owner_user_id'    => (int) $user_id,
                        'group_id'         => 0,
                    ] );
                    if ( is_wp_error( $reference ) || ! $reference ) {
                        $this->log_persistence_failure( 'message_send', 'reference_upsert' );
                        throw new RuntimeException( 'Message reference failed.' );
                    }
                    $this->mark_message_primary_effect_ambiguous();
                    if ( false === $wpdb->query( 'COMMIT' ) ) {
                        $wpdb->query( 'ROLLBACK' );
                        $this->log_persistence_failure( 'message_send', 'commit', 'commit_uncertain' );
                        return $this->cleanup_message_after_safe_failure(
                            new WP_Error( 'message_create_failed', __( 'The message could not be committed.', 'iarf-network' ), [ 'status' => 500 ] ),
                            $idempotency_claim
                        );
                    }
                    $this->mark_message_primary_effect_durable();
                } catch ( Throwable $error ) {
                    if ( false === $wpdb->query( 'ROLLBACK' ) ) $this->mark_message_primary_effect_ambiguous();
                    $this->log_persistence_failure( 'message_send', 'message_insert', 'exception' );
                    return $this->cleanup_message_after_safe_failure(
                        new WP_Error( 'message_create_failed', __( 'The message attachment could not be saved.', 'iarf-network' ), [ 'status' => 500 ] ),
                        $idempotency_claim
                    );
                }
            } else {
                $message_inserted = $wpdb->insert( "{$wpdb->prefix}iarf_chat_messages", $message_data, $message_formats );
                if ( false === $message_inserted ) {
                    // An autocommit write failure can be a lost database response;
                    // without a transaction rollback there is no proof that the
                    // primary message effect did not become durable.
                    $this->mark_message_primary_effect_ambiguous();
                    $this->log_persistence_failure( 'message_send', 'message_insert' );
                    return $this->cleanup_message_after_safe_failure(
                        new WP_Error( 'message_create_failed', __( 'The message could not be saved.', 'iarf-network' ), [ 'status' => 500 ] ),
                        $idempotency_claim
                    );
                }
                $msg_id = (int) $wpdb->insert_id;
                $this->mark_message_primary_effect_durable();
            }
        }

        // The message row is the durable primary effect. Checkpoint it before
        // unread counters, socket publication, or notifications so a process
        // death cannot produce a second message on retry.
        $response = ['success' => true, 'id' => $msg_id, 'thread_id' => $thread_id, 'idempotency_replay' => false, 'replayed' => false];
        if ( $idempotency_claim && ! ( new IARF_Request_Idempotency_Store() )->checkpoint( $idempotency_claim, $response, 200 ) ) {
            return new WP_Error( 'idempotency_checkpoint_failed', __( 'The message was sent but its replay checkpoint could not be recorded.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        $preview = self::message_preview_text( $content );

        $wpdb->update("{$wpdb->prefix}iarf_chat_threads", [
            'updated_at' => $now_gmt,
            'last_message_preview' => self::message_preview_html( $content ),
            'last_sender_id' => $user_id
        ], ['id' => $thread_id]);

        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_chat_participants 
             SET unread_count = unread_count + 1, is_deleted = 0 
             WHERE thread_id = %d AND user_id != %d",
            $thread_id, $user_id
        ));
        
        $wpdb->update("{$wpdb->prefix}iarf_chat_participants", 
            ['unread_count' => 0, 'last_read_at' => $now_gmt, 'is_deleted' => 0],
            ['thread_id' => $thread_id, 'user_id' => $user_id]
        );

        if (function_exists('iarf_publish_socket_event')) {
            $message_obj = [
                'id' => $msg_id,
                'thread_id' => $thread_id,
                'sender_id' => $user_id,
                'message' => ['rendered' => $this->render_message_html( $content )],
                'date' => gmdate('c'),
                'iarf_likes' => [],
                'has_attachment' => is_array( $attachment ),
            ];

            $recipients = $wpdb->get_col($wpdb->prepare("SELECT user_id FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d", $thread_id));

            iarf_publish_socket_event('new_message', [
                'thread_id' => $thread_id,
                'sender_id' => $user_id,
                'sender_name' => bp_core_get_user_displayname( $user_id ),
                'preview' => $preview,
                'message' => $message_obj,
                'recipients' => array_map('intval', $recipients)
            ]);
        }

        if (function_exists('iarf_chat_trigger_notifications')) {
            iarf_chat_trigger_notifications($thread_id, $msg_id, $user_id);
        }

        if ( $idempotency_claim && ! ( new IARF_Request_Idempotency_Store() )->complete( $idempotency_claim, $response, 200 ) ) {
            return new WP_Error( 'idempotency_store_failed', __( 'The message was sent but its idempotent response could not be recorded.', 'iarf-network' ), [ 'status' => 500 ] );
        }
        return $response;
    }

    public function leave_thread( $thread_id, $user_id ) {
        $schema_error = $this->chat_schema_readiness_error();
        if ( $schema_error ) return $schema_error;

        global $wpdb;
        $thread_id = (int) $thread_id;
        $user_id = (int) $user_id;
        $left_notice = null;
        $threads_table = $wpdb->prefix . 'iarf_chat_threads';
        $participants_table = $wpdb->prefix . 'iarf_chat_participants';
        $messages_table = $wpdb->prefix . 'iarf_chat_messages';
        if ( $thread_id <= 0 || $user_id <= 0 || false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'leave_thread_failed', __( 'The conversation could not be left.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        try {
            // Serialize membership mutation with thread reuse. Only a
            // participant who was actually removed invalidates the canonical
            // participant-set key.
            $exists = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$threads_table} WHERE id = %d FOR UPDATE",
                $thread_id
            ) );
            if ( ! $exists ) {
                if ( false === $wpdb->query( 'COMMIT' ) ) {
                    throw new RuntimeException( 'Conversation lookup could not be committed.' );
                }
                return [ 'success' => true ];
            }

            $deleted = $wpdb->delete(
                $participants_table,
                [ 'thread_id' => $thread_id, 'user_id' => $user_id ],
                [ '%d', '%d' ]
            );
            if ( false === $deleted ) {
                throw new RuntimeException( 'Participant deletion failed.' );
            }
            if ( $deleted > 0 && false === $wpdb->update(
                $threads_table,
                [ 'participant_key' => null ],
                [ 'id' => $thread_id ],
                [ '%s' ],
                [ '%d' ]
            ) ) {
                throw new RuntimeException( 'Participant identity invalidation failed.' );
            }

            $remaining = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$participants_table} WHERE thread_id = %d",
                $thread_id
            ) );
            if ( $deleted > 0 && $remaining > 0 ) {
                // Those who stay see the departure in the conversation, as a change of
                // its name is shown, and in the same commit as the membership change.
                $leaver = get_userdata( $user_id );
                $leaver_name = $leaver && ! empty( $leaver->display_name ) ? (string) $leaver->display_name : '';
                $left_notice = [
                    'thread_id'  => $thread_id,
                    'sender_id'  => $user_id,
                    'content'    => IARF_Messaging_Notice::encode( 'departure', [ 'actor' => $leaver_name ] ),
                    'type'       => 'system',
                    'created_at' => current_time( 'mysql', 1 ),
                ];
                if ( false === $wpdb->insert( $messages_table, $left_notice, [ '%d', '%d', '%s', '%s', '%s' ] ) ) {
                    throw new RuntimeException( 'Departure notice failed.' );
                }
                $left_notice['id'] = (int) $wpdb->insert_id;
                if ( false === $wpdb->update(
                    $threads_table,
                    [
                        'updated_at'           => $left_notice['created_at'],
                        'last_message_preview' => $left_notice['content'],
                        'last_sender_id'       => $user_id,
                    ],
                    [ 'id' => $thread_id ]
                ) ) {
                    throw new RuntimeException( 'Departure preview update failed.' );
                }
                if ( false === $wpdb->query( $wpdb->prepare(
                    "UPDATE {$participants_table}
                     SET unread_count = unread_count + 1, is_deleted = 0
                     WHERE thread_id = %d AND user_id != %d",
                    $thread_id,
                    $user_id
                ) ) ) {
                    throw new RuntimeException( 'Departure unread update failed.' );
                }
            }
            if ( $remaining === 0 ) {
                if ( class_exists( 'IARF_Media_Registry' ) && ! IARF_Media_Registry::delete_references_by_context( 'chat_thread', $thread_id, null, 'message_attachment' ) ) {
                    $this->log_persistence_failure( 'conversation_create', 'reference_delete' );
                    throw new RuntimeException( 'Conversation attachment cleanup failed.' );
                }
                if (
                    false === $wpdb->delete( $messages_table, [ 'thread_id' => $thread_id ], [ '%d' ] )
                    || false === $wpdb->delete( $threads_table, [ 'id' => $thread_id ], [ '%d' ] )
                ) {
                    throw new RuntimeException( 'Empty conversation cleanup failed.' );
                }
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) {
                throw new RuntimeException( 'Conversation membership could not be committed.' );
            }
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'leave_thread_failed', __( 'The conversation could not be left.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        if ( $deleted > 0 && function_exists( 'iarf_revoke_socket_thread_access' ) ) {
            iarf_revoke_socket_thread_access( $user_id, $thread_id );
        }

        if ( null !== $left_notice && function_exists( 'iarf_publish_socket_event' ) ) {
            $stays = $wpdb->get_col( $wpdb->prepare(
                "SELECT user_id FROM {$participants_table} WHERE thread_id = %d",
                $thread_id
            ) );
            iarf_publish_socket_event( 'new_message', [
                'thread_id'   => $thread_id,
                'sender_id'   => $user_id,
                'sender_name' => bp_core_get_user_displayname( $user_id ),
                'preview'     => IARF_Messaging_Notice::snippet( 'system', $left_notice['content'], 20 ),
                'message'     => [
                    'id'         => $left_notice['id'],
                    'thread_id'  => $thread_id,
                    'sender_id'  => $user_id,
                    'message'    => [ 'rendered' => IARF_Messaging_Notice::html( $left_notice['content'] ) ],
                    'date'       => gmdate( 'c' ),
                    'type'       => 'system',
                    'iarf_likes' => [],
                ],
                'recipients'  => array_map( 'intval', (array) $stays ),
            ] );
        }

        return ['success' => true];
    }

    public function get_unread_count( $user_id ) {
        global $wpdb;
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(unread_count) FROM {$wpdb->prefix}iarf_chat_participants WHERE user_id = %d",
            $user_id
        ));
        return ['count' => (int)$count];
    }

    public function handle_inbound_python_reply( $address, $reply_text, $source_id = '', $sender = '', $parser_context = [] ) {
        $store = $GLOBALS['iarf_email_reply_capability_store'] ?? null;
        if ( ! $store instanceof IARF_Email_Reply_Capability_Store ) {
            return new WP_Error(
                'integration_not_configured',
                __( 'Inbound email is unavailable.', 'iarf-network' ),
                [ 'status' => 503 ]
            );
        }
        $parser_context = is_array( $parser_context ) ? $parser_context : [];
        $content_format = strtolower( trim( (string) ( $parser_context['content_format'] ?? 'plain' ) ) );
        $parser_version = strtolower( trim( (string) ( $parser_context['parser_version'] ?? 'legacy' ) ) );
        $reply_address_file = dirname( __DIR__ ) . '/notifications/email/class-email-reply-address.php';
        if ( ! class_exists( 'IARF_Email_Reply_Address' ) && is_readable( $reply_address_file ) ) {
            require_once $reply_address_file;
        }
        $parsed_reply_address = class_exists( 'IARF_Email_Reply_Address' )
            ? IARF_Email_Reply_Address::parse( $address )
            : false;
        if (
            ! is_array( $parsed_reply_address )
            || ! preg_match( '/^email:[a-f0-9]{64}$/', (string) $source_id )
            || ! filter_var( $sender, FILTER_VALIDATE_EMAIL )
            || $content_format !== 'plain'
            || ! preg_match( '/^(?:legacy|mailbox-v[1-9][0-9]{0,2})$/', $parser_version )
            || $reply_text === ''
            || strlen( (string) $reply_text ) > 20000
        ) {
            return new WP_Error( 'invalid_inbound_reply', __( 'The inbound reply is invalid.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $claim = $store->claim( $parsed_reply_address['token'], $source_id, $sender );
        if ( is_wp_error( $claim ) ) return $claim;
        if ( $claim->is_idempotent() ) return $claim->result();

        $user_id = $claim->user_id();
        $context = $claim->target_type();
        $item_id = $claim->target_id();

        $rate_error = function_exists( 'iarf_rate_limit_identity' )
            ? iarf_rate_limit_identity( 'inbound_reply_user', 'user:' . $user_id, 12, HOUR_IN_SECONDS )
            : false;
        if ( is_wp_error( $rate_error ) ) {
            $store->release( $claim );
            return $rate_error;
        }
        if ( preg_match_all( '#https?://#i', (string) $reply_text ) > 50 ) {
            return $this->reject_inbound_claim(
                $store,
                $claim,
                new WP_Error( 'inbound_reply_spam', __( 'The reply contains too many links.', 'iarf-network' ), [ 'status' => 422 ] )
            );
        }

        /**
         * Lets a moderation plugin accept or refuse a reply received by e-mail before it is posted.
         * Return true to accept it, or a WP_Error or any other value to refuse it.
         */
        $moderation = function_exists( 'apply_filters' )
            ? apply_filters(
                'iarf_inbound_email_moderation',
                true,
                [
                    'user_id'     => $user_id,
                    'target_type' => $context,
                    'target_id'   => $item_id,
                    'byte_count'  => strlen( (string) $reply_text ),
                    'content_format' => $content_format,
                    'parser_version' => $parser_version,
                ],
                $reply_text
            )
            : true;
        if ( is_wp_error( $moderation ) ) {
            return $this->reject_inbound_claim( $store, $claim, $moderation );
        }
        if ( $moderation !== true ) {
            return $this->reject_inbound_claim(
                $store,
                $claim,
                new WP_Error( 'inbound_reply_rejected', __( 'The reply was rejected by content policy.', 'iarf-network' ), [ 'status' => 422 ] )
            );
        }

        if ( ! $this->begin_inbound_transaction() ) {
            $store->release( $claim );
            return new WP_Error( 'inbound_reply_unavailable', __( 'The reply could not be processed.', 'iarf-network' ), [ 'status' => 503 ] );
        }

        global $wpdb;
        $result = null;
        $message_event = null;
        try {
            $user = get_userdata( $user_id );
            if ( ! $user ) {
                $this->rollback_inbound_transaction();
                return $this->reject_inbound_claim(
                    $store,
                    $claim,
                    new WP_Error( 'no_user', __( 'The intended user no longer exists.', 'iarf-network' ), [ 'status' => 404 ] )
                );
            }
            if ( function_exists( 'iarf_user_is_approved' ) && ! iarf_user_is_approved( $user_id ) ) {
                $this->rollback_inbound_transaction();
                return $this->reject_inbound_claim( $store, $claim, iarf_user_approval_error( $user_id ) );
            }

            $clean_html = wpautop( esc_html( (string) $reply_text ) );
            if ( $context === 'activity' ) {
                if ( ! class_exists( 'BP_Activity_Activity' ) || ! function_exists( 'bp_activity_new_comment' ) ) {
                    throw new RuntimeException( 'Activity service is unavailable.' );
                }
                require_once __DIR__ . '/activity/class-activity-mutation-coordinator.php';
                $bp = buddypress();
                $coordinator = new IARF_Activity_Mutation_Coordinator( $wpdb, $bp->activity->table_name, $bp->activity->table_name_meta );
                $admission = $coordinator->hold_for_activity( $item_id );
                if ( is_wp_error( $admission ) ) {
                    $this->rollback_inbound_transaction();
                    $store->release( $claim );
                    return $admission;
                }
                $parent = new BP_Activity_Activity( $item_id );
                if ( empty( $parent->id ) ) {
                    $this->rollback_inbound_transaction();
                    return $this->reject_inbound_claim(
                        $store,
                        $claim,
                        new WP_Error( 'not_found', __( 'The activity no longer exists.', 'iarf-network' ), [ 'status' => 404 ] )
                    );
                }
                if (
                    ! function_exists( 'iarf_user_can_reply_to_activity' )
                    || ! iarf_user_can_reply_to_activity( $parent, $user_id )
                ) {
                    $this->rollback_inbound_transaction();
                    return $this->reject_inbound_claim(
                        $store,
                        $claim,
                        new WP_Error( 'forbidden', __( 'You can no longer reply to this activity.', 'iarf-network' ), [ 'status' => 403 ] )
                    );
                }

                $root_id = $parent->type === 'activity_comment' ? (int) $parent->item_id : (int) $parent->id;
                $comment_id = bp_activity_new_comment( [
                    'content'     => $clean_html,
                    'user_id'     => $user_id,
                    'activity_id' => $root_id,
                    'parent_id'   => (int) $parent->id,
                    'error_type'  => 'wp_error',
                ] );
                if ( is_wp_error( $comment_id ) && iarf_activity_held_by_site_words( $comment_id ) ) {
                    // The same mail would be refused at every poll of the mailbox, so it is refused for good. The
                    // mailbox stops on 409 in every version of its script; 422 is not stopped on by older versions.
                    $this->rollback_inbound_transaction();
                    return $this->reject_inbound_claim(
                        $store,
                        $claim,
                        new WP_Error( 'inbound_reply_rejected', 'The reply was rejected by content policy.', [ 'status' => 409 ] )
                    );
                }
                if ( ! $comment_id || is_wp_error( $comment_id ) ) throw new RuntimeException( 'Activity reply creation failed.' );
                bp_activity_update_meta( $comment_id, 'source', 'email' );
                bp_activity_update_meta( $comment_id, 'iarf_email_reply_capability_id', $claim->id() );
                bp_activity_update_meta( $comment_id, 'iarf_email_content_format', $content_format );
                bp_activity_update_meta( $comment_id, 'iarf_email_parser_version', $parser_version );
                $result = [ 'success' => true, 'type' => 'comment', 'id' => (int) $comment_id ];
            } elseif ( $context === 'message' ) {
                if ( ! $this->user_can_access_thread( $item_id, $user_id ) ) {
                    $this->rollback_inbound_transaction();
                    return $this->reject_inbound_claim(
                        $store,
                        $claim,
                        new WP_Error( 'forbidden', __( 'You are no longer a participant in this conversation.', 'iarf-network' ), [ 'status' => 403 ] )
                    );
                }

                $now_gmt = current_time( 'mysql', true );
                $inserted = $wpdb->insert( "{$wpdb->prefix}iarf_chat_messages", [
                    'thread_id'  => $item_id,
                    'sender_id'  => $user_id,
                    'content'    => $clean_html,
                    'created_at' => $now_gmt,
                ] );
                if ( $inserted === false ) throw new RuntimeException( 'Message reply creation failed.' );
                $message_id = (int) $wpdb->insert_id;

                $thread_updated = $wpdb->update( "{$wpdb->prefix}iarf_chat_threads", [
                    'updated_at'           => $now_gmt,
                    'last_message_preview' => self::message_preview_html( $clean_html ),
                    'last_sender_id'       => $user_id,
                ], [ 'id' => $item_id ] );
                if ( $thread_updated === false ) throw new RuntimeException( 'Message thread update failed.' );
                $participants_updated = $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->prefix}iarf_chat_participants
                     SET unread_count = unread_count + 1, is_deleted = 0
                     WHERE thread_id = %d AND user_id != %d",
                    $item_id,
                    $user_id
                ) );
                if ( $participants_updated === false ) throw new RuntimeException( 'Message participant update failed.' );

                $result = [ 'success' => true, 'type' => 'message', 'id' => $message_id ];
                $message_event = [
                    'thread_id' => $item_id,
                    'message_id'=> $message_id,
                    'sender_id' => $user_id,
                    'content'   => $clean_html,
                    'created_at'=> $now_gmt,
                ];
            } else {
                throw new RuntimeException( 'Unsupported inbound reply target.' );
            }

            if ( ! $store->complete( $claim, $result ) ) {
                throw new RuntimeException( 'Reply capability completion failed.' );
            }
            if ( ! $this->commit_inbound_transaction() ) {
                throw new RuntimeException( 'Reply transaction commit failed.' );
            }
        } catch ( Throwable $error ) {
            $this->rollback_inbound_transaction();
            $store->release( $claim );
            if ( function_exists( 'iarf_security_audit_event' ) ) {
                iarf_security_audit_event( 'inbound_email_result', [
                    'actor_id' => $user_id,
                    'source'   => 'mailbox',
                    'result'   => 'failed',
                    'reason'   => 'domain_mutation',
                    'parser_version' => $parser_version,
                ] );
            }
            return new WP_Error( 'inbound_reply_failed', __( 'The reply could not be processed.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        if ( is_array( $message_event ) ) {
            if ( function_exists( 'iarf_chat_trigger_notifications' ) ) {
                iarf_chat_trigger_notifications(
                    $message_event['thread_id'],
                    $message_event['message_id'],
                    $message_event['sender_id']
                );
            }
            if ( function_exists( 'iarf_publish_socket_event' ) ) {
                $recipients = $wpdb->get_col( $wpdb->prepare(
                    "SELECT user_id FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d",
                    $message_event['thread_id']
                ) );
                iarf_publish_socket_event( 'new_message', [
                    'thread_id'   => $message_event['thread_id'],
                    'sender_id'   => $message_event['sender_id'],
                    'sender_name' => bp_core_get_user_displayname( $message_event['sender_id'] ),
                    'preview'     => self::message_preview_text( $message_event['content'] ),
                    'message'     => [
                        'id'      => $message_event['message_id'],
                        'user_id' => $message_event['sender_id'],
                        'message' => [ 'rendered' => $message_event['content'] ],
                        'date'    => gmdate( 'c', strtotime( $message_event['created_at'] . ' UTC' ) ),
                        'iarf_likes' => [],
                    ],
                    'recipients' => array_map( 'intval', $recipients ),
                ] );
            }
        }
        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'inbound_email_result', [
                'actor_id'    => $user_id,
                'source'      => 'mailbox',
                'result'      => 'consumed',
                'target_type' => $context,
                'parser_version' => $parser_version,
            ] );
        }
        return $result;
    }

    private function reject_inbound_claim( $store, $claim, $error ) {
        if ( $store->reject( $claim, $error ) ) return $error;
        $store->release( $claim );
        return new WP_Error( 'inbound_reply_unavailable', __( 'The reply could not be processed.', 'iarf-network' ), [ 'status' => 503 ] );
    }

    private function begin_inbound_transaction() {
        global $wpdb;
        return false !== $wpdb->query( 'START TRANSACTION' );
    }

    private function commit_inbound_transaction() {
        global $wpdb;
        return false !== $wpdb->query( 'COMMIT' );
    }

    private function rollback_inbound_transaction() {
        global $wpdb;
        return false !== $wpdb->query( 'ROLLBACK' );
    }
}
