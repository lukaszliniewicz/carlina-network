<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Messaging_Controller {
    private const IDEMPOTENCY_KEY_MIN_LENGTH = 16;
    private const IDEMPOTENCY_KEY_MAX_LENGTH = 128;
    private const IDEMPOTENCY_KEY_PATTERN = '^[A-Za-z0-9_.:-]{16,128}$';
    private $service;

    public function __construct( IARF_Messaging_Service $service ) {
        $this->service = $service;
    }

    public function register_routes() {
        $ns = 'iarf/v1';

        register_rest_route($ns, '/messages/thread-with/(?P<ids>[\d,]+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_thread_by_participants'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'ids' => [
                    'type' => 'string',
                    'required' => true,
                    'pattern' => '^[1-9][0-9]*(,[1-9][0-9]*)*$',
                    'description' => 'Comma-separated participant user IDs; the current actor is included automatically.',
                ],
            ],
        ]);

        register_rest_route($ns, '/messages/all', [
            'methods' => 'GET',
            'callback' => [$this, 'get_all_threads'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'before' => [
                    'type' => 'string',
                    'required' => false,
                    'description' => 'Position after the last conversation of the previous page: its updated_at, a pipe, and its thread id.',
                ],
                'search' => [
                    'type' => 'string',
                    'required' => false,
                    'description' => 'Matches the subject, the last message or a member name.',
                ],
            ],
        ]);

        register_rest_route($ns, '/messages/unread-count', [
            'methods' => 'GET',
            'callback' => [$this, 'get_unread_count'],
            'permission_callback' => function() { return is_user_logged_in(); }
        ]);

        register_rest_route($ns, '/messages/(?P<id>\d+)/like', [
            'methods' => 'POST',
            'callback' => [$this, 'toggle_message_like'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'id' => [
                    'type' => 'integer',
                    'required' => true,
                    'minimum' => 1,
                    'description' => 'Message ID.',
                ],
            ],
        ]);

        register_rest_route($ns, '/messages/(?P<id>\d+)', [
            'methods' => 'POST',
            'callback' => [$this, 'update_message_content'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'id' => [
                    'type' => 'integer',
                    'required' => true,
                    'minimum' => 1,
                    'description' => 'Message ID.',
                ],
                'message' => [
                    'type' => 'string',
                    'required' => false,
                    'description' => 'Complete replacement text or HTML; omitted means empty. Include the current text when changing only an attachment.',
                ],
                'attachment_id' => [
                    'type' => ['integer', 'null'],
                    'required' => false,
                    'minimum' => 0,
                ],
            ],
        ]);

        register_rest_route($ns, '/messages/(?P<id>\d+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'delete_single_message'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'id' => [
                    'type' => 'integer',
                    'required' => true,
                    'minimum' => 1,
                    'description' => 'Message ID.',
                ],
            ],
        ]);

        register_rest_route($ns, '/messages', [
            'methods' => 'POST',
            'callback' => [$this, 'send_message_custom'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                // Validation stays enabled; preserve raw JSON value representations and key presence for retry hashing.
                'message' => [
                    'type' => 'string',
                    'required' => false,
                    'sanitize_callback' => null,
                    'validate_callback' => 'rest_validate_request_arg',
                    'description' => 'Message text or HTML. Required unless a positive attachment_id is supplied; use an empty string for an attachment-only message.',
                ],
                'id' => [
                    'type' => ['integer', 'null'],
                    'required' => false,
                    'sanitize_callback' => null,
                    'validate_callback' => 'rest_validate_request_arg',
                    'minimum' => 0,
                    'description' => 'Existing conversation ID. Use the returned thread_id as body.id. Omit, use null, or use 0 when supplying recipients.',
                ],
                'recipients' => [
                    'type' => 'array',
                    'required' => false,
                    'sanitize_callback' => null,
                    'validate_callback' => 'rest_validate_request_arg',
                    'items' => [
                        'type' => 'integer',
                        'minimum' => 1,
                    ],
                    'description' => 'Positive member user IDs. Required and non-empty when id is absent or 0. Omit when replying to an existing conversation.',
                ],
                'attachment_id' => [
                    'type' => ['integer', 'null'],
                    'required' => false,
                    'sanitize_callback' => null,
                    'validate_callback' => 'rest_validate_request_arg',
                    'minimum' => 0,
                    'description' => 'Ready protected message attachment owned by the actor. Positive for an attachment-only message; null or 0 means no attachment.',
                ],
                'idempotency_key' => [
                    'type' => 'string',
                    'required' => false,
                    'sanitize_callback' => null,
                    'validate_callback' => 'rest_validate_request_arg',
                    'minLength' => self::IDEMPOTENCY_KEY_MIN_LENGTH,
                    'maxLength' => self::IDEMPOTENCY_KEY_MAX_LENGTH,
                    'pattern' => self::IDEMPOTENCY_KEY_PATTERN,
                    'description' => 'Optional caller-stable retry key. It may also be supplied as the Idempotency-Key HTTP header. Identical retries replay the original sent message; changed input conflicts. Generic MCP calls must use body.idempotency_key because they do not expose custom HTTP headers.',
                ],
            ],
            'iarf_mcp' => [
                'summary' => 'Immediately send one message with canonical message, id, recipients, attachment_id, and idempotency_key fields. Use body.id for replies to a returned thread_id, or recipients to start a conversation.',
                'side_effects' => 'Immediately creates one message, updates participant unread state, emits one realtime event, and queues message notifications.',
                'idempotency' => 'Optional body.idempotency_key or Idempotency-Key header. Reuse the same key only for the same message request. Generic MCP calls must use body.idempotency_key because they do not expose custom HTTP headers. A retry is valid only for an identical payload.',
            ],
        ]);

        register_rest_route($ns, '/messages/thread/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_single_thread'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'id' => [
                    'type' => 'integer',
                    'required' => true,
                    'minimum' => 1,
                    'description' => 'Conversation ID.',
                ],
                'before_id' => [
                    'type' => 'integer',
                    'required' => false,
                    'minimum' => 0,
                    'description' => 'Return messages older than this message ID. Omit or use 0 for the latest page.',
                ],
                'mark_read' => [
                    'type' => 'integer',
                    'required' => false,
                    'minimum' => 0,
                    'maximum' => 1,
                    'validate_callback' => 'rest_validate_request_arg',
                    'description' => 'Pass 0 to read the messages without marking the conversation read; the app then calls the read route once the conversation is in view. Omitted or 1 marks the latest page read, as before.',
                ],
            ],
        ]);

        register_rest_route($ns, '/messages/thread/(?P<id>\d+)/read', [
            'methods' => 'POST',
            'callback' => [$this, 'mark_thread_read'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'id' => [
                    'type' => 'integer',
                    'required' => true,
                    'minimum' => 1,
                    'description' => 'Conversation ID.',
                ],
            ],
        ]);

        register_rest_route($ns, '/messages/thread/(?P<id>\d+)', [
            'methods' => 'DELETE',
            'callback' => [$this, 'delete_thread'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'id' => [
                    'type' => 'integer',
                    'required' => true,
                    'minimum' => 1,
                    'description' => 'Conversation ID.',
                ],
            ],
        ]);

        register_rest_route($ns, '/messages/thread/(?P<id>\d+)/subject', [
            'methods' => 'POST',
            'callback' => [$this, 'update_thread_subject'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'id' => [
                    'type' => 'integer',
                    'required' => true,
                    'minimum' => 1,
                    'description' => 'Conversation ID.',
                ],
                'subject' => [
                    'type' => 'string',
                    'required' => false,
                    'description' => 'Complete conversation subject; an empty string clears it.',
                ],
            ],
        ]);

        register_rest_route($ns, '/messages/thread/(?P<id>\d+)/leave', [
            'methods' => 'POST',
            'callback' => [$this, 'leave_thread'],
            'permission_callback' => function() { return is_user_logged_in(); },
            'args' => [
                'id' => [
                    'type' => 'integer',
                    'required' => true,
                    'minimum' => 1,
                    'description' => 'Conversation ID.',
                ],
            ],
        ]);

        register_rest_route('iarf/v1', '/inbound-reply', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_inbound_python_reply'],
            'permission_callback' => [$this, 'verify_inbound_reply_request']
        ]);
    }

    public function get_thread_by_participants( $request ) {
        $ids_str = $request['ids'];
        $current_user_id = get_current_user_id();
        return $this->service->get_thread_by_participants( $ids_str, $current_user_id );
    }

    public function get_all_threads( $request ) {
        $user_id = get_current_user_id();
        return $this->service->get_all_threads(
            $user_id,
            (string) $request->get_param( 'before' ),
            (string) $request->get_param( 'search' )
        );
    }

    public function get_unread_count( $request ) {
        $user_id = get_current_user_id();
        return $this->service->get_unread_count( $user_id );
    }

    public function toggle_message_like( $request ) {
        $msg_id = (int)$request['id'];
        $user_id = get_current_user_id();
        return $this->service->toggle_message_like( $msg_id, $user_id );
    }

    public function update_message_content( $request ) {
        $msg_id = (int)$request['id'];
        $user_id = get_current_user_id();
        $params = $request->get_json_params();
        $params = is_array( $params ) ? $params : [];
        $content = isset($params['message']) ? $params['message'] : '';
        if ( array_key_exists( 'attachment_id', $params ) ) {
            return $this->service->update_message_content_with_attachment( $msg_id, $user_id, $content, $params['attachment_id'] );
        }
        return $this->service->update_message_content( $msg_id, $user_id, $content );
    }

    public function delete_single_message( $request ) {
        $msg_id = (int)$request['id'];
        $user_id = get_current_user_id();
        return $this->service->delete_single_message( $msg_id, $user_id );
    }

    public function send_message_custom( $request ) {
        $params = $request->get_json_params();
        if ( ! is_array( $params ) ) {
            return new WP_Error(
                'invalid_message_request',
                __( 'Provide a JSON object containing message and either id or recipients.', 'iarf-network' ),
                [ 'status' => 400 ]
            );
        }
        if ( $params !== [] && array_keys( $params ) === range( 0, count( $params ) - 1 ) ) {
            return new WP_Error(
                'invalid_message_request',
                __( 'Provide a JSON object containing message and either id or recipients.', 'iarf-network' ),
                [ 'status' => 400 ]
            );
        }

        $user_id = get_current_user_id();
        $key = IARF_Request_Idempotency_Store::key_from_request( $request, $params );
        if ( is_wp_error( $key ) ) return $key;
        if ( $key !== '' ) $params['idempotency_key'] = $key;
        return $this->service->send_message_custom( $user_id, $params );
    }

    public function get_single_thread( $request ) {
        $thread_id = (int)$request['id'];
        $user_id = get_current_user_id();
        $before_id = 0;
        if ( is_object( $request ) && method_exists( $request, 'get_query_params' ) ) {
            $query_params = $request->get_query_params();
            if ( is_array( $query_params ) && array_key_exists( 'before_id', $query_params ) ) {
                $before_id = (int) $query_params['before_id'];
            }
        } elseif ( is_array( $request ) && array_key_exists( 'before_id', $request ) ) {
            $before_id = (int) $request['before_id'];
        } elseif ( $request instanceof ArrayAccess && isset( $request['before_id'] ) ) {
            $before_id = (int) $request['before_id'];
        } elseif ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
            $param = $request->get_param( 'before_id' );
            if ( $param !== null ) $before_id = (int) $param;
        }
        $mark_read = true;
        if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
            $param = $request->get_param( 'mark_read' );
            if ( $param !== null ) $mark_read = (int) $param === 1;
        } elseif ( is_array( $request ) && array_key_exists( 'mark_read', $request ) ) {
            $mark_read = (int) $request['mark_read'] === 1;
        }
        return $this->service->get_single_thread( $thread_id, $user_id, $before_id, $mark_read );
    }

    public function mark_thread_read( $request ) {
        $thread_id = (int)$request['id'];
        $user_id = get_current_user_id();
        return $this->service->mark_thread_read( $thread_id, $user_id );
    }

    public function delete_thread( $request ) {
        $thread_id = (int)$request['id'];
        $user_id = get_current_user_id();
        return $this->service->delete_thread( $thread_id, $user_id );
    }

    public function update_thread_subject( $request ) {
        $thread_id = (int)$request['id'];
        $user_id = get_current_user_id();
        $params = $request->get_json_params();
        $subject = sanitize_text_field($params['subject'] ?? '');
        return $this->service->update_thread_subject( $thread_id, $user_id, $subject );
    }

    public function leave_thread( $request ) {
        $thread_id = (int)$request['id'];
        $user_id = get_current_user_id();
        return $this->service->leave_thread( $thread_id, $user_id );
    }

    public function handle_inbound_python_reply( $request ) {
        $params = $request->get_json_params();
        if ( ! is_array( $params ) ) {
            return new WP_Error( 'invalid_inbound_reply', __( 'The inbound reply payload is invalid.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $keys = array_keys( $params );
        sort( $keys );
        $legacy_keys = [ 'address', 'sender', 'source_id', 'text' ];
        $versioned_keys = [ 'address', 'content_format', 'parser_version', 'sender', 'source_id', 'text' ];
        $is_versioned = $keys === $versioned_keys;
        if ( $keys !== $legacy_keys && ! $is_versioned ) {
            return new WP_Error(
                'invalid_inbound_reply_schema',
                __( 'The inbound reply payload contains unsupported fields.', 'iarf-network' ),
                [ 'status' => 400 ]
            );
        }
        foreach ( $keys as $key ) {
            if ( ! is_string( $params[ $key ] ) ) {
                return new WP_Error( 'invalid_inbound_reply_schema', __( 'The inbound reply payload is invalid.', 'iarf-network' ), [ 'status' => 400 ] );
            }
        }

        $address = trim( $params['address'] );
        $reply_address_file = dirname( __DIR__ ) . '/notifications/email/class-email-reply-address.php';
        if ( ! class_exists( 'IARF_Email_Reply_Address' ) && is_readable( $reply_address_file ) ) {
            require_once $reply_address_file;
        }
        $parsed_reply_address = class_exists( 'IARF_Email_Reply_Address' )
            ? IARF_Email_Reply_Address::parse( $address )
            : false;
        $address = is_array( $parsed_reply_address ) ? $parsed_reply_address['address'] : '';
        $sender = strtolower( trim( $params['sender'] ) );
        $source_id = strtolower( trim( $params['source_id'] ) );
        $reply_text = str_replace( [ "\r\n", "\r" ], "\n", $params['text'] );
        $content_format = $is_versioned ? strtolower( trim( $params['content_format'] ) ) : 'plain';
        $parser_version = $is_versioned ? strtolower( trim( $params['parser_version'] ) ) : 'legacy';
        $contains_html_document = preg_match(
            '/(?:^\s*(?:<!doctype\s+html\b|<html\b|<body\b)|<\/(?:html|body)\s*>)/i',
            $reply_text
        );
        if ( $contains_html_document ) {
            return new WP_Error(
                'inbound_reply_requires_parser_upgrade',
                __( 'The inbound reply must be normalized to plain text before delivery.', 'iarf-network' ),
                [ 'status' => $is_versioned ? 400 : 425 ]
            );
        }
        if (
            ! is_array( $parsed_reply_address )
            || ! filter_var( $sender, FILTER_VALIDATE_EMAIL )
            || strlen( $sender ) > 254
            || ! preg_match( '/^email:[a-f0-9]{64}$/', $source_id )
            || $content_format !== 'plain'
            || ! preg_match( '/^(?:legacy|mailbox-v[1-9][0-9]{0,2})$/', $parser_version )
            || $reply_text === ''
            || strlen( $reply_text ) > 20000
            || preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $reply_text )
            || preg_match( '//u', $reply_text ) !== 1
            || substr_count( $reply_text, "\n" ) > 1000
        ) {
            return new WP_Error(
                'invalid_inbound_reply',
                __( 'The inbound reply payload is invalid or too large.', 'iarf-network' ),
                [ 'status' => strlen( $reply_text ) > 20000 ? 413 : 400 ]
            );
        }

        return $this->service->handle_inbound_python_reply(
            $address,
            trim( $reply_text ),
            $source_id,
            $sender,
            [
                'content_format' => $content_format,
                'parser_version' => $parser_version,
            ]
        );
    }

    public function verify_inbound_reply_request( $request ) {
        if ( ! function_exists( 'iarf_verify_service_request' ) ) {
            return new WP_Error( 'integration_not_configured', __( 'Inbound email is unavailable.', 'iarf-network' ), [ 'status' => 503 ] );
        }
        return iarf_verify_service_request(
            $request,
            'IARF_INBOUND_EMAIL_SERVICE_SECRET',
            'inbound_email',
            65536
        );
    }
}
