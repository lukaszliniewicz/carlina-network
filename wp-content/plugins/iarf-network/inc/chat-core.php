<?php
if ( ! defined( 'ABSPATH' ) ) exit;

const IARF_CHAT_DB_VERSION = '1.2.0';

/**
 * Return an installation-scoped advisory-lock name safe for GET_LOCK.
 *
 * The database identity and table prefix distinguish installations without
 * putting either value (or any secret) into the lock name itself.
 */
function iarf_chat_schema_lock_name() {
    global $wpdb;
    $database = defined( 'DB_NAME' ) ? DB_NAME : ( $wpdb->dbname ?? '' );
    $identity = implode( '|', [ (string) $database, (string) ( $wpdb->prefix ?? '' ) ] );
    return 'iarf_chat_schema_' . substr( hash( 'sha256', $identity ), 0, 40 );
}

/**
 * Acquire the chat schema advisory lock on the current wpdb connection.
 */
function iarf_chat_acquire_schema_lock( $timeout_seconds = 0 ) {
    global $wpdb;
    $timeout_seconds = max( 0, min( 30, (int) $timeout_seconds ) );
    $result = $wpdb->get_var( $wpdb->prepare(
        'SELECT GET_LOCK(%s, %d)',
        iarf_chat_schema_lock_name(),
        $timeout_seconds
    ) );
    return (string) $result === '1';
}

/**
 * Release the chat schema advisory lock on the current wpdb connection.
 */
function iarf_chat_release_schema_lock() {
    global $wpdb;
    $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', iarf_chat_schema_lock_name() ) );
}

/**
 * Schema Installation for Custom Chat
 */
function iarf_chat_install() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );

    // Threads: Represents a conversation context
    $table_threads = $wpdb->prefix . 'iarf_chat_threads';
    $sql_threads = "CREATE TABLE $table_threads (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        subject text,
        type varchar(20) DEFAULT 'private',
        participant_key char(64) DEFAULT NULL,
        updated_at datetime DEFAULT CURRENT_TIMESTAMP,
        last_message_preview text,
        last_sender_id bigint(20) DEFAULT 0,
        PRIMARY KEY  (id),
        UNIQUE KEY participant_key (participant_key),
        KEY updated_at (updated_at)
    ) $charset_collate;";
    dbDelta( $sql_threads );

    // Participants: Who is in the thread and their read status
    $table_participants = $wpdb->prefix . 'iarf_chat_participants';
    $sql_participants = "CREATE TABLE $table_participants (
        thread_id bigint(20) NOT NULL,
        user_id bigint(20) NOT NULL,
        is_deleted tinyint(1) DEFAULT 0,
        last_read_at datetime DEFAULT '1970-01-01 00:00:00',
        unread_count int(11) DEFAULT 0,
        PRIMARY KEY  (thread_id, user_id),
        KEY user_deleted (user_id, is_deleted)
    ) $charset_collate;";
    dbDelta( $sql_participants );

    // Messages: The actual content
    $table_messages = $wpdb->prefix . 'iarf_chat_messages';
    $sql_messages = "CREATE TABLE $table_messages (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        thread_id bigint(20) NOT NULL,
        sender_id bigint(20) NOT NULL,
        content longtext,
        type varchar(20) DEFAULT 'text',
        meta json,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        is_edited tinyint(1) DEFAULT 0,
        PRIMARY KEY  (id),
        KEY thread_id_id (thread_id, id),
        KEY thread_created (thread_id, created_at),
        KEY sender_id (sender_id)
    ) $charset_collate;";
    dbDelta( $sql_messages );
}

/**
 * Migration Routine from BuddyPress Messages
 */
function iarf_chat_run_migration() {
    global $wpdb;
    $bp = buddypress();

    // The import keeps the BuddyPress thread ids. Once a conversation exists, an old
    // thread would take the people of a conversation started since, so the import refuses.
    if ( null !== $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}iarf_chat_threads LIMIT 1" ) ) {
        error_log( 'iarf-network: Migration Refused: conversations already exist.' );
        return new WP_Error( 'chat_migration_conversations_exist', __( 'The BuddyPress message import does not run once conversations exist.', 'iarf-network' ), [ 'status' => 409 ] );
    }

    // 1. Identify Source Tables (with Fallbacks)
    $t_messages = isset($bp->messages->table_name_messages) ? $bp->messages->table_name_messages : $wpdb->prefix . 'bp_messages_messages';
    $t_recipients = isset($bp->messages->table_name_recipients) ? $bp->messages->table_name_recipients : $wpdb->prefix . 'bp_messages_recipients';

    error_log("iarf-network: Migration: Using tables: $t_messages, $t_recipients");

    // 2. Verify Critical Tables Exist
    if ( $wpdb->get_var("SHOW TABLES LIKE '$t_messages'") != $t_messages ) {
        error_log("iarf-network: Migration Critical: Messages table '$t_messages' not found. Aborting.");
        return;
    }

    // --- PHASE A: RECONSTRUCT THREADS & MIGRATE MESSAGES ---
    
    // Fetch all messages ordered by thread and date
    // We grab EVERYTHING to rebuild the missing thread index in memory
    $raw_messages = $wpdb->get_results( "SELECT * FROM {$t_messages} ORDER BY thread_id ASC, date_sent ASC" );
    
    error_log("iarf-network: Migration: Found " . count($raw_messages) . " messages.");

    $threads_map = []; // [ thread_id => { updated_at, subject, preview, type } ]

    foreach ( $raw_messages as $msg ) {
        $tid = $msg->thread_id;

        // 1. Build Thread Summary (In Memory)
        if ( ! isset( $threads_map[$tid] ) ) {
            $threads_map[$tid] = [
                'id' => $tid,
                'subject' => $msg->subject, // First message subject becomes thread subject
                'updated_at' => $msg->date_sent,
                'last_message_preview' => '',
                'type' => 'private' // Default, will verify via recipient count later
            ];
        }
        
        // Update running totals for thread
        $threads_map[$tid]['updated_at'] = $msg->date_sent; // Keep updating to find the latest date
        $threads_map[$tid]['last_message_preview'] = wp_trim_words( strip_tags( $msg->message ), 20 );

        // 2. Migrate Message
        $exists_msg = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}iarf_chat_messages WHERE id = %d", $msg->id ) );
        if ( ! $exists_msg ) {
            $wpdb->insert( $wpdb->prefix . 'iarf_chat_messages', [
                'id' => $msg->id,
                'thread_id' => $tid,
                'sender_id' => $msg->sender_id,
                'content' => $msg->message,
                'created_at' => $msg->date_sent,
                'type' => 'text'
            ] );
        }
    }

    // --- PHASE B: INSERT THREADS ---
    
    foreach ( $threads_map as $thread ) {
        $exists_thread = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}iarf_chat_threads WHERE id = %d", $thread['id'] ) );
        if ( ! $exists_thread ) {
            $wpdb->insert( $wpdb->prefix . 'iarf_chat_threads', [
                'id' => $thread['id'],
                'subject' => $thread['subject'],
                'updated_at' => $thread['updated_at'],
                'last_message_preview' => $thread['last_message_preview'],
                'type' => 'private' // We assume private, update to group if >2 participants below
            ] );
        }
    }
    
    error_log("iarf-network: Migration: Reconstructed " . count($threads_map) . " threads.");

    // --- PHASE C: MIGRATE PARTICIPANTS ---
    
    if ( $wpdb->get_var("SHOW TABLES LIKE '$t_recipients'") == $t_recipients ) {
        $raw_recipients = $wpdb->get_results( "SELECT * FROM {$t_recipients}" );
        
        // Track participant counts to determine Group vs Private
        $thread_counts = [];
        $now_gmt = current_time('mysql', 1);

        foreach ( $raw_recipients as $r ) {
            $exists_part = $wpdb->get_var( $wpdb->prepare( 
                "SELECT thread_id FROM {$wpdb->prefix}iarf_chat_participants WHERE thread_id = %d AND user_id = %d", 
                $r->thread_id, $r->user_id 
            ));

            if ( ! $exists_part ) {
                $wpdb->insert( $wpdb->prefix . 'iarf_chat_participants', [
                    'thread_id' => $r->thread_id,
                    'user_id' => $r->user_id,
                    'is_deleted' => $r->is_deleted,
                    'unread_count' => $r->unread_count,
                    'last_read_at' => ($r->unread_count == 0) ? $now_gmt : '1970-01-01 00:00:00' 
                ] );
            }

            if (!isset($thread_counts[$r->thread_id])) $thread_counts[$r->thread_id] = 0;
            $thread_counts[$r->thread_id]++;
        }

        // Fix Thread Types (Private vs Group)
        foreach ($thread_counts as $tid => $count) {
            if ($count > 2) {
                $wpdb->update( 
                    $wpdb->prefix . 'iarf_chat_threads', 
                    ['type' => 'group'], 
                    ['id' => $tid] 
                );
            }
        }
    }

    update_option( 'iarf_chat_migration_complete_v1', true );
    error_log("iarf-network: Migration: Complete Success.");
}

function iarf_socket_event_error() {
    return new WP_Error(
        'invalid_socket_event',
        __( 'The realtime event is invalid.', 'iarf-network' ),
        [ 'status' => 500 ]
    );
}

/**
 * Stable identity for a participant set. This value contains no reversible
 * user data and is valid regardless of input order or duplicate IDs.
 */
function iarf_chat_participant_key( $user_ids ) {
    $ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $user_ids ) ) ) );
    sort( $ids, SORT_NUMERIC );
    if ( count( $ids ) < 2 ) return '';
    return hash( 'sha256', implode( ',', $ids ) );
}

/**
 * Who may read, write, rename, edit or delete in a conversation. Only those who
 * take part in it may, whatever their role. An administrator or moderator who is
 * not in the conversation gets the same answer as anyone else.
 */
function iarf_chat_user_can_access_thread( $user_id, $thread_id ) {
    $user_id = (int) $user_id;
    $thread_id = (int) $thread_id;
    if ( $thread_id <= 0 || $user_id <= 0 ) return false;

    global $wpdb;
    $takes_part = (bool) $wpdb->get_var( $wpdb->prepare(
        "SELECT 1
         FROM {$wpdb->prefix}iarf_chat_participants p
         INNER JOIN {$wpdb->prefix}iarf_chat_threads t ON t.id = p.thread_id
         WHERE p.thread_id = %d AND p.user_id = %d
         LIMIT 1",
        $thread_id,
        $user_id
    ) );
    if ( $takes_part ) return true;

    return function_exists( 'iarf_user_is_site_administrator' )
        && iarf_user_is_site_administrator( $user_id )
        && iarf_chat_admin_may_open_reported_thread( $user_id, $thread_id );
}

/**
 * The one place where an administrator or moderator may open a conversation
 * they do not take part in. It stays false. A reported message is decided on
 * as a copy of that one message (IARF_Report_Things), so the conversation stays
 * closed: opening it would let an administrator read the others, and write and
 * edit in it. The chat service, the live connection and the media policy all ask
 * here, so this one answer keeps all of them closed.
 */
function iarf_chat_admin_may_open_reported_thread( $user_id, $thread_id ) {
    return false;
}

function iarf_socket_event_positive_id( $value ) {
    return is_int( $value ) && $value > 0 ? $value : 0;
}

function iarf_socket_event_recipients( $value ) {
    if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < 1 || count( $value ) > 1000 ) {
        return false;
    }
    $recipients = [];
    foreach ( $value as $user_id ) {
        if ( ! is_int( $user_id ) || $user_id <= 0 ) return false;
        if ( ! in_array( $user_id, $recipients, true ) ) $recipients[] = $user_id;
    }
    return $recipients;
}

function iarf_socket_event_exact_keys( array $data, array $allowed ) {
    return array_diff( array_keys( $data ), $allowed ) === [];
}

function iarf_build_socket_event_envelope(
    $type,
    $data,
    $secret,
    $key_id,
    $emitted_at = null,
    $event_id = null
) {
    $type = (string) $type;
    $data = is_array( $data ) ? $data : [];
    $secret = (string) $secret;
    $key_id = (string) $key_id;
    $emitted_at = $emitted_at === null ? time() : (int) $emitted_at;
    if ( $event_id === null ) {
        try {
            $event_id = bin2hex( random_bytes( 16 ) );
        } catch ( Throwable $error ) {
            return iarf_socket_event_error();
        }
    }
    if (
        strlen( $secret ) < 32
        || ! preg_match( '/\A[A-Za-z0-9_.:-]{1,128}\z/', $key_id )
        || ! preg_match( '/\A[a-f0-9]{32}\z/', (string) $event_id )
        || $emitted_at <= 0
    ) {
        return iarf_socket_event_error();
    }

    $event = [
        'schema'     => 'iarf.socket.event',
        'version'    => 1,
        'event_id'   => (string) $event_id,
        'emitted_at' => $emitted_at,
        'type'       => $type,
    ];
    if ( $type === 'policy_reset' ) {
        if (
            ! iarf_socket_event_exact_keys( $data, [ 'reason' ] )
            || ! is_string( $data['reason'] ?? null )
            || strlen( $data['reason'] ) < 1
            || strlen( $data['reason'] ) > 64
        ) return iarf_socket_event_error();
        $event['reason'] = sanitize_text_field( $data['reason'] );
    } elseif ( $type === 'user_access_revoked' ) {
        if (
            ! iarf_socket_event_exact_keys( $data, [ 'user_id', 'token_version' ] )
            || ! iarf_socket_event_positive_id( $data['user_id'] ?? null )
            || ! is_int( $data['token_version'] ?? null )
            || $data['token_version'] < 0
        ) return iarf_socket_event_error();
        $event['user_id'] = $data['user_id'];
        $event['token_version'] = $data['token_version'];
    } elseif ( $type === 'notification_changed' ) {
        if (
            ! iarf_socket_event_exact_keys( $data, [ 'user_id', 'notification_id', 'change' ] )
            || ! iarf_socket_event_positive_id( $data['user_id'] ?? null )
            || ! is_int( $data['notification_id'] ?? null )
            || $data['notification_id'] < 0
            || ! is_string( $data['change'] ?? null )
            || ! in_array( $data['change'], [ 'created', 'updated', 'deleted' ], true )
        ) return iarf_socket_event_error();
        $event['user_id'] = $data['user_id'];
        $event['notification_id'] = $data['notification_id'];
        $event['change'] = $data['change'];
    } elseif ( $type === 'presence_visibility_changed' ) {
        if (
            ! iarf_socket_event_exact_keys( $data, [ 'user_id', 'shows_online', 'sends_receipts' ] )
            || ! iarf_socket_event_positive_id( $data['user_id'] ?? null )
            || ! is_bool( $data['shows_online'] ?? null )
            || ! is_bool( $data['sends_receipts'] ?? null )
        ) return iarf_socket_event_error();
        $event['user_id'] = $data['user_id'];
        $event['shows_online'] = $data['shows_online'];
        $event['sends_receipts'] = $data['sends_receipts'];
    } elseif ( $type === 'task_board_activity_changed' ) {
        if (
            ! iarf_socket_event_exact_keys( $data, [ 'activity_id', 'group_id', 'change', 'promoted', 'recipients' ] )
            || ! iarf_socket_event_positive_id( $data['activity_id'] ?? null )
            || ! iarf_socket_event_positive_id( $data['group_id'] ?? null )
            || ! is_string( $data['change'] ?? null )
            || ! in_array( $data['change'], [ 'task_created', 'task_updated', 'task_completed', 'task_reopened', 'task_started', 'task_moved_in', 'task_moved_out', 'task_deleted', 'migrated', 'settings_updated' ], true )
            || ! is_bool( $data['promoted'] ?? null )
        ) return iarf_socket_event_error();
        $recipients = iarf_socket_event_recipients( $data['recipients'] ?? null );
        if ( $recipients === false ) return iarf_socket_event_error();
        $event['activity_id'] = $data['activity_id'];
        $event['group_id'] = $data['group_id'];
        $event['change'] = $data['change'];
        $event['promoted'] = $data['promoted'];
        $event['recipients'] = $recipients;
    } elseif ( $type === 'thread_access_revoked' ) {
        if (
            ! iarf_socket_event_exact_keys( $data, [ 'thread_id', 'user_id' ] )
            || ! iarf_socket_event_positive_id( $data['thread_id'] ?? null )
            || ! iarf_socket_event_positive_id( $data['user_id'] ?? null )
        ) return iarf_socket_event_error();
        $event['thread_id'] = $data['thread_id'];
        $event['user_id'] = $data['user_id'];
    } elseif ( $type === 'message_deleted' || $type === 'message_updated' ) {
        if (
            ! iarf_socket_event_exact_keys( $data, [ 'thread_id', 'message_id', 'recipients' ] )
            || ! iarf_socket_event_positive_id( $data['thread_id'] ?? null )
            || ! iarf_socket_event_positive_id( $data['message_id'] ?? null )
        ) return iarf_socket_event_error();
        $recipients = iarf_socket_event_recipients( $data['recipients'] ?? null );
        if ( $recipients === false ) return iarf_socket_event_error();
        $event['thread_id'] = $data['thread_id'];
        $event['message_id'] = $data['message_id'];
        $event['recipients'] = $recipients;
    } elseif ( $type === 'message_read' ) {
        if (
            ! iarf_socket_event_exact_keys( $data, [ 'thread_id', 'user_id', 'time', 'recipients' ] )
            || ! iarf_socket_event_positive_id( $data['thread_id'] ?? null )
            || ! iarf_socket_event_positive_id( $data['user_id'] ?? null )
            || ! is_string( $data['time'] ?? null )
            || strlen( $data['time'] ) < 1
            || strlen( $data['time'] ) > 64
        ) return iarf_socket_event_error();
        $recipients = iarf_socket_event_recipients( $data['recipients'] ?? null );
        if ( $recipients === false || ! in_array( $data['user_id'], $recipients, true ) ) return iarf_socket_event_error();
        $event['thread_id'] = $data['thread_id'];
        $event['user_id'] = $data['user_id'];
        $event['time'] = $data['time'];
        $event['recipients'] = $recipients;
    } elseif ( $type === 'new_message' ) {
        if (
            ! iarf_socket_event_exact_keys( $data, [ 'thread_id', 'sender_id', 'sender_name', 'preview', 'message', 'recipients' ] )
            || ! iarf_socket_event_positive_id( $data['thread_id'] ?? null )
            || ! iarf_socket_event_positive_id( $data['sender_id'] ?? null )
            || ! is_string( $data['sender_name'] ?? null )
            || strlen( $data['sender_name'] ) > 240
            || ! is_string( $data['preview'] ?? null )
            || strlen( $data['preview'] ) > 2000
            || ! is_array( $data['message'] ?? null )
        ) return iarf_socket_event_error();
        $recipients = iarf_socket_event_recipients( $data['recipients'] ?? null );
        $message = $data['message'];
        if (
            $recipients === false
            || ! in_array( $data['sender_id'], $recipients, true )
            || ! iarf_socket_event_exact_keys( $message, [ 'id', 'thread_id', 'sender_id', 'user_id', 'message', 'date', 'type', 'iarf_likes', 'has_attachment' ] )
            || ! iarf_socket_event_positive_id( $message['id'] ?? null )
            || ! is_array( $message['message'] ?? null )
            || array_keys( $message['message'] ) !== [ 'rendered' ]
            || ! is_string( $message['message']['rendered'] ?? null )
            || strlen( $message['message']['rendered'] ) > 131072
            || ! is_string( $message['date'] ?? null )
            || strlen( $message['date'] ) < 1
            || strlen( $message['date'] ) > 64
            || ! is_array( $message['iarf_likes'] ?? null )
            || count( $message['iarf_likes'] ) > 1000
            || ( array_key_exists( 'has_attachment', $message ) && ! is_bool( $message['has_attachment'] ) )
        ) return iarf_socket_event_error();
        if ( isset( $message['thread_id'] ) && (int) $message['thread_id'] !== $data['thread_id'] ) return iarf_socket_event_error();
        if ( isset( $message['sender_id'] ) && (int) $message['sender_id'] !== $data['sender_id'] ) return iarf_socket_event_error();
        if ( isset( $message['user_id'] ) && (int) $message['user_id'] !== $data['sender_id'] ) return iarf_socket_event_error();
        if ( isset( $message['type'] ) && ( ! is_string( $message['type'] ) || strlen( $message['type'] ) > 32 ) ) return iarf_socket_event_error();
        $normalized_message = [
            'id'         => $message['id'],
            'thread_id'  => $data['thread_id'],
            'sender_id'  => $data['sender_id'],
            'message'    => [ 'rendered' => $message['message']['rendered'] ],
            'date'       => $message['date'],
            'iarf_likes' => array_slice( array_values( $message['iarf_likes'] ), 0, 1000 ),
        ];
        if ( isset( $message['type'] ) ) $normalized_message['type'] = $message['type'];
        if ( array_key_exists( 'has_attachment', $message ) ) $normalized_message['has_attachment'] = $message['has_attachment'];
        $event['thread_id'] = $data['thread_id'];
        $event['sender_id'] = $data['sender_id'];
        $event['sender_name'] = substr( sanitize_text_field( $data['sender_name'] ), 0, 240 );
        $event['preview'] = substr( sanitize_text_field( wp_strip_all_tags( $data['preview'] ) ), 0, 2000 );
        $event['message'] = $normalized_message;
        $event['recipients'] = $recipients;
    } else {
        return iarf_socket_event_error();
    }

    $payload = wp_json_encode( $event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    if ( ! is_string( $payload ) || strlen( $payload ) > 240000 ) return iarf_socket_event_error();
    $envelope = wp_json_encode( [
        'schema'    => 'iarf.socket.envelope',
        'version'   => 1,
        'key_id'    => $key_id,
        'payload'   => $payload,
        'signature' => 'v1=' . hash_hmac( 'sha256', $payload, $secret ),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    return is_string( $envelope ) && strlen( $envelope ) <= 262144
        ? $envelope
        : iarf_socket_event_error();
}

/** Loopback names are reached over plain TCP on this machine. */
function iarf_socket_redis_host_is_local( string $host ): bool {
    return in_array( $host, [ '127.0.0.1', '::1', 'localhost' ], true );
}

/** A loopback name, an IP address or a host name. Any other host is a mistake, not a name to connect to. */
function iarf_socket_redis_host_valid( string $host ): bool {
    if ( iarf_socket_redis_host_is_local( $host ) || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) return true;
    return 1 === preg_match( '/\A(?=.{1,253}\z)[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\z/', $host );
}

/**
 * Why live updates cannot use Redis, as a reason code, or null when they can.
 * The publisher and Site Health apply the same rules.
 */
function iarf_socket_redis_problem(): ?string {
    if ( ! class_exists( 'Predis\Client' ) ) return 'client_library_missing';
    if ( ! defined( 'IARF_SOCKET_REDIS_HOST' ) || ! iarf_socket_redis_host_valid( (string) IARF_SOCKET_REDIS_HOST ) ) return 'host_invalid';
    if ( ! defined( 'IARF_SOCKET_REDIS_PUBLISH_USERNAME' ) || ! preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', (string) IARF_SOCKET_REDIS_PUBLISH_USERNAME ) ) return 'username_invalid';
    $password = function_exists( 'iarf_get_config_secret' )
        ? iarf_get_config_secret( 'IARF_SOCKET_REDIS_PUBLISH_PASSWORD' )
        : null;
    if ( is_wp_error( $password ) ) return 'password_missing';
    $port = defined( 'IARF_SOCKET_REDIS_PORT' ) ? (int) IARF_SOCKET_REDIS_PORT : 6379;
    if ( $port < 1 || $port > 65535 ) return 'port_invalid';
    $database = defined( 'IARF_SOCKET_REDIS_DATABASE' ) ? (int) IARF_SOCKET_REDIS_DATABASE : 0;
    if ( $database < 0 || $database > 15 ) return 'database_invalid';
    return null;
}

function iarf_get_redis() {
    static $initialized = false;
    static $client = null;
    if ( $initialized ) return $client;
    $initialized = true;
    if ( null !== iarf_socket_redis_problem() ) return null;
    $host = (string) IARF_SOCKET_REDIS_HOST;
    $parameters = [
        'scheme'   => iarf_socket_redis_host_is_local( $host ) ? 'tcp' : 'tls',
        'host'     => $host,
        'port'     => defined( 'IARF_SOCKET_REDIS_PORT' ) ? (int) IARF_SOCKET_REDIS_PORT : 6379,
        'database' => defined( 'IARF_SOCKET_REDIS_DATABASE' ) ? (int) IARF_SOCKET_REDIS_DATABASE : 0,
        'username' => (string) IARF_SOCKET_REDIS_PUBLISH_USERNAME,
        'password' => function_exists( 'iarf_get_config_secret' )
            ? iarf_get_config_secret( 'IARF_SOCKET_REDIS_PUBLISH_PASSWORD' )
            : null,
    ];
    // A server on another machine is reached only over TLS, and its certificate must match its name.
    if ( 'tls' === $parameters['scheme'] ) {
        $parameters['ssl'] = [ 'verify_peer' => true, 'verify_peer_name' => true ];
    }
    try {
        $client = new Predis\Client( $parameters );
    } catch ( Throwable $error ) {
        $client = null;
    }
    return $client;
}

function iarf_socket_redis_problem_message( string $reason ): string {
    $messages = [
        'client_library_missing' => __( 'The Redis client library is missing from this installation.', 'iarf-network' ),
        'host_invalid'           => __( 'IARF_SOCKET_REDIS_HOST must be a host name or an IP address.', 'iarf-network' ),
        'username_invalid'       => __( 'IARF_SOCKET_REDIS_PUBLISH_USERNAME must be a valid Redis user name.', 'iarf-network' ),
        'password_missing'       => __( 'The Redis password is missing from the protected configuration.', 'iarf-network' ),
        'port_invalid'           => __( 'IARF_SOCKET_REDIS_PORT must be a port number.', 'iarf-network' ),
        'database_invalid'       => __( 'IARF_SOCKET_REDIS_DATABASE must be between 0 and 15.', 'iarf-network' ),
        'client_failed'          => __( 'The Redis client could not be created.', 'iarf-network' ),
    ];
    return $messages[ $reason ] ?? $messages['client_failed'];
}

/**
 * The state of live updates, read by Site Health and the hourly log. A page never reads it.
 *
 * @return array{state:string,message:string}
 */
function iarf_socket_redis_status(): array {
    if ( ! defined( 'IARF_SOCKET_REDIS_HOST' ) ) {
        return [
            'state'   => 'not_configured',
            'message' => __( 'Live chat updates are off. Name a Redis server in IARF_SOCKET_REDIS_HOST in the configuration to turn them on.', 'iarf-network' ),
        ];
    }
    $problem = iarf_socket_redis_problem();
    $redis = null === $problem ? iarf_get_redis() : null;
    if ( null !== $problem || null === $redis ) {
        return [ 'state' => 'misconfigured', 'message' => iarf_socket_redis_problem_message( $problem ?? 'client_failed' ) ];
    }
    try {
        // Connecting authenticates and selects the database, which is what a publisher needs; PING is not
        // allowed to a publish-only user.
        $redis->connect();
        $redis->disconnect();
    } catch ( Throwable $error ) {
        return [
            'state'   => 'unreachable',
            'message' => __( 'The Redis server did not accept the connection. Check its address, TLS, and the user name and password.', 'iarf-network' ),
        ];
    }
    return [ 'state' => 'ready', 'message' => '' ];
}

add_action( 'admin_init', 'iarf_socket_redis_schedule_hourly' );

function iarf_socket_redis_schedule_hourly(): void {
    if ( defined( 'IARF_SOCKET_REDIS_HOST' ) && ! wp_next_scheduled( 'iarf_socket_redis_hourly' ) ) {
        wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'iarf_socket_redis_hourly' );
    }
}

add_action( 'iarf_socket_redis_hourly', 'iarf_socket_redis_hourly_log' );

/** Writes one line an hour while live updates are configured and do not work. */
function iarf_socket_redis_hourly_log( ?callable $write = null ): void {
    $status = iarf_socket_redis_status();
    if ( in_array( $status['state'], [ 'misconfigured', 'unreachable' ], true ) ) {
        ( $write ?? 'error_log' )( 'iarf-network: live chat updates: ' . $status['message'] );
    }
}

add_filter( 'site_status_tests', 'iarf_socket_redis_site_health_tests' );

function iarf_socket_redis_site_health_tests( array $tests ): array {
    $tests['direct']['iarf_network_live_updates'] = [
        'label' => /* translators: %s: name of the Network. */ sprintf( __( '%s live chat updates', 'iarf-network' ), iarf_network_name() ),
        'test'  => 'iarf_socket_redis_site_health',
    ];
    return $tests;
}

function iarf_socket_redis_site_health(): array {
    $status = iarf_socket_redis_status();
    if ( 'ready' === $status['state'] ) {
        $result = [
            'label'       => __( 'Live chat updates reach the Redis server', 'iarf-network' ),
            'status'      => 'good',
            'color'       => 'blue',
            'description' => __( 'Messages and notifications are sent live.', 'iarf-network' ),
        ];
    } elseif ( 'not_configured' === $status['state'] ) {
        $result = [
            'label'       => __( 'Live chat updates are off', 'iarf-network' ),
            'status'      => 'recommended',
            'color'       => 'orange',
            'description' => $status['message'],
        ];
    } else {
        $result = [
            'label'       => __( 'Live chat updates cannot reach the Redis server', 'iarf-network' ),
            'status'      => 'critical',
            'color'       => 'red',
            'description' => $status['message'],
        ];
    }
    return [
        'label'       => $result['label'],
        'status'      => $result['status'],
        'badge'       => [ 'label' => iarf_network_name(), 'color' => $result['color'] ],
        'description' => '<p>' . esc_html( $result['description'] ) . '</p>',
        'actions'     => '',
        'test'        => 'iarf_network_live_updates',
    ];
}

function iarf_publish_socket_event($type, $data) {
    $redis = iarf_get_redis();
    $gateway = $GLOBALS['iarf_integration_gateway'] ?? null;
    $provider = is_object( $gateway ) && method_exists( $gateway, 'secrets' )
        ? $gateway->secrets()
        : null;
    $secret = $provider instanceof IARF_Secret_Provider
        ? $provider->get( 'socket_event', 'current' )
        : new WP_Error( 'integration_not_configured', __( 'This integration is not configured.', 'iarf-network' ) );
    $channel = defined( 'IARF_SOCKET_REDIS_CHANNEL' ) ? (string) IARF_SOCKET_REDIS_CHANNEL : '';
    if (
        ! $redis
        || ! $secret instanceof IARF_Secret_Material
        || ! preg_match( '/\A[A-Za-z0-9:_-]{1,128}\z/', $channel )
    ) return false;
    $envelope = iarf_build_socket_event_envelope(
        $type,
        $data,
        $secret->reveal(),
        $secret->key_id()
    );
    if ( is_wp_error( $envelope ) ) return false;
    try {
        return (int) $redis->publish( $channel, $envelope ) > 0;
    } catch ( Throwable $error ) {
        if ( function_exists( 'iarf_security_audit_event' ) ) {
            iarf_security_audit_event( 'socket_event_publish_failed', [
                'source' => 'redis',
                'reason' => 'publish_failed',
                'result' => 'failed',
            ] );
        }
        return false;
    }
}

/** Stored when a new chat installation starts, and removed once all three of its tables are verified. */
const IARF_CHAT_INSTALL_STARTED_OPTION = 'iarf_chat_install_started';

/** Creates the chat tables of a new site; marks an older installation as waiting for its migration command. */
function iarf_chat_ensure_schema(): void {
    global $wpdb;
    if ( ! iarf_chat_acquire_schema_lock( 0 ) ) return;

    try {
        $threads_table = $wpdb->prefix . 'iarf_chat_threads';
        // A stopped installation stays new until its last table is verified, so the next request finishes it.
        $started       = (int) get_option( IARF_CHAT_INSTALL_STARTED_OPTION, 0 );
        $fresh_install = $started > 0 || $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $threads_table ) ) !== $threads_table;

        // Read the version and monotonic target marker only after acquiring
        // the lock. This closes the stale-request race with migration apply.
        $schema_version = (string) get_option( 'iarf_chat_db_version', '' );
        $target_version = (string) get_option( 'iarf_chat_schema_migration_target_version', '' );
        if ( $fresh_install ) {
            // A failed attempt is repeated a minute later, not on every request.
            if ( $started > 0 && time() - $started < MINUTE_IN_SECONDS ) return;
            if ( 0 === $started ) update_option( IARF_CHAT_INSTALL_STARTED_OPTION, time(), false );
            iarf_chat_install();
            // The version is stored only when all three tables are there, so a refused CREATE TABLE is tried again.
            if ( ! IARF_Schema_Migrator::tables_exist( $threads_table, $wpdb->prefix . 'iarf_chat_participants', $wpdb->prefix . 'iarf_chat_messages' ) ) {
                error_log( 'iarf-network: chat tables could not be created.' );
                return;
            }
            update_option( 'iarf_chat_db_version', IARF_CHAT_DB_VERSION, true );
            update_option( 'iarf_chat_schema_migration_target_version', IARF_CHAT_DB_VERSION, false );
            update_option( 'iarf_chat_schema_migration_pending', '0', false );
            delete_option( IARF_CHAT_INSTALL_STARTED_OPTION );
        } elseif (
            $schema_version !== IARF_CHAT_DB_VERSION
            && $target_version !== IARF_CHAT_DB_VERSION
        ) {
            // Existing installations are upgraded only by the controlled WP-CLI
            // command after a database backup and preflight. The target marker is
            // monotonic for this schema version, and both writes are serialized
            // with apply by the same advisory lock.
            update_option( 'iarf_chat_schema_migration_target_version', IARF_CHAT_DB_VERSION, false );
            update_option( 'iarf_chat_schema_migration_pending', '1', false );
        }
    } finally {
        iarf_chat_release_schema_lock();
    }
}
/**
 * Runs on every request. A stored version that matches the code was written only after the
 * tables were inspected and found complete, so an ordinary request takes no lock and runs no
 * SHOW query. Activation and site creation still run the full inspection in iarf_chat_ensure_schema().
 */
function iarf_chat_ensure_schema_on_init(): void {
    if ( IARF_Schema_Version::is_current( 'iarf_chat_db_version', IARF_CHAT_DB_VERSION ) ) return;
    iarf_chat_ensure_schema();
}
add_action( 'init', 'iarf_chat_ensure_schema_on_init' );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    require_once __DIR__ . '/class-chat-migration-command.php';
    WP_CLI::add_command( 'iarf-chat migration', 'IARF_Chat_Migration_Command' );
    require_once __DIR__ . '/class-chat-media-attachments-command.php';
    WP_CLI::add_command( 'iarf-chat media-attachments', 'IARF_Chat_Media_Attachments_Command' );
}
