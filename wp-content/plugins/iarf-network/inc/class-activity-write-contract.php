<?php
/**
 * Canonical request and discovery contract for activity creation.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-course-tags.php';

final class IARF_Activity_Write_Contract {
    public const MAX_TITLE_LENGTH = 200;
    public const MAX_NOTIFICATION_SUBJECT_LENGTH = 160;
    public const MAX_CONTENT_LENGTH = 100000;
    public const MAX_ATTACHMENTS = 20;
    public const MAX_POLL_OPTIONS = 100;
    public const MAX_POLL_TEXT_LENGTH = 500;
    public const IDEMPOTENCY_PATTERN = '^[A-Za-z0-9_.:-]{16,128}$';

    private const SUPPORTED_TYPES = [
        'activity_update',
        'activity_comment',
        'activity_share',
        'poll',
        'iarf_poll',
        'new_recommendation',
        'new_scheduling_poll',
        'new_course',
    ];

    private const ALLOWED_FIELDS = [
        'content',
        'type',
        'attachments',
        'group_id',
        'component',
        'item_id',
        'primary_item_id',
        'secondary_item_id',
        'title',
        'notification_subject',
        'iarf_topic_title',
        'theme',
        'tags',
        'poll',
        'notification_audience',
        'notification_mode',
        'idempotency_key',
        'hide_sitewide',
        'dry_run',
        'grant_guest_access',
    ];

    public static function create_args(): array {
        return [
            'content' => [
                'type'        => 'string',
                'maxLength'   => self::MAX_CONTENT_LENGTH,
                'description' => 'Semantic rich HTML, including tables and canonical Mermaid figures; not raw Markdown. Read iarf://editorial/rich-content-guidance. Required unless a supported attachment/card type supplies the visible content.',
            ],
            'title' => [
                'type'        => 'string',
                'maxLength'   => self::MAX_TITLE_LENGTH,
                'description' => 'Dedicated editorial title for the post or discussion. Stored as the topic title and displayed separately from BuddyPress activity_action.',
            ],
            'notification_subject' => [
                'type'        => 'string',
                'maxLength'   => self::MAX_NOTIFICATION_SUBJECT_LENGTH,
                'description' => 'Optional plain-text email subject override for notifications caused by this activity. Empty uses the normal generated subject; replies never inherit it from their root.',
            ],
            'group_id' => [
                'type'             => 'integer',
                'minimum'          => 1,
                'description'      => 'Canonical destination group ID for a new root group post. The group is resolved and permission-checked; never use primary_item_id to target a group.',
            ],
            'type' => [
                'type'        => 'string',
                'enum'        => self::SUPPORTED_TYPES,
                'default'     => 'activity_update',
                'description' => 'activity_update creates a root post; activity_comment creates a reply; activity_share shares an existing post; poll creates an inline poll. Resource-owned card types cannot be manually created.',
            ],
            'primary_item_id' => [
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Root activity ID for type=activity_comment only. It is rejected for root posts and never identifies a group.',
            ],
            'secondary_item_id' => [
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Parent reply ID for activity_comment or original activity ID for activity_share. Rejected when the selected type does not use it.',
            ],
            'theme' => [
                'type'        => 'string',
                'maxLength'   => 100,
                'description' => 'Optional configured broad editorial lane used for feed navigation and theme subscriptions. For a group, first read GET /iarf/v1/groups/{group_id}/settings forum_themes; for sitewide activity read GET /iarf/v1/admin/settings/global forum_themes. Use an exact returned slug, or omit for General. Never invent a slug.',
            ],
            'tags' => [
                'type'        => [ 'array', 'string' ],
                'items'       => [ 'type' => 'string', 'maxLength' => 100 ],
                'maxItems'    => 50,
                'description' => 'Optional tags as an array of strings or a legacy comma-separated string.',
            ],
            'attachments' => [
                'type'        => 'array',
                'maxItems'    => self::MAX_ATTACHMENTS,
                'default'     => [],
                'description' => 'Existing activity-media attachments owned by the actor. Upload binaries separately through the supported UI/API before referencing them here.',
                'items'       => [
                    'type'       => [ 'integer', 'object' ],
                    'properties' => [
                        'attachment_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                        'id'            => [ 'type' => 'integer', 'minimum' => 1, 'deprecated' => true ],
                        'url'           => [ 'type' => 'string', 'format' => 'uri' ],
                        'name'          => [ 'type' => 'string', 'maxLength' => 255 ],
                    ],
                ],
            ],
            'notification_mode' => [
                'type'        => 'string',
                'enum'        => [ 'normal', 'none', 'notify_all' ],
                'default'     => 'normal',
                'description' => 'Explicit delivery policy. normal follows preferences and topic settings; none suppresses initial/reply/mention delivery for this activity; notify_all requires group-administrator or site-administrator authority and is consequential.',
            ],
            'notification_audience' => [
                'type'        => 'object',
                'description' => 'Optional immutable selective audience. Use only with notification_mode=normal. Selected users must already be able to view the resolved destination.',
                'properties'  => [
                    'mode' => [
                        'type' => 'string',
                        'enum' => [ 'normal', 'only', 'except' ],
                    ],
                    'user_ids' => [
                        'type'     => 'array',
                        'maxItems' => 100,
                        'items'    => [ 'type' => 'integer', 'minimum' => 1 ],
                    ],
                ],
                'additionalProperties' => false,
            ],
            'idempotency_key' => [
                'type'        => 'string',
                'minLength'   => 16,
                'maxLength'   => 128,
                'pattern'     => self::IDEMPOTENCY_PATTERN,
                'description' => 'Optional caller-stable retry key. Identical retries by the same actor return the original activity; changed input conflicts.',
            ],
            'dry_run' => [
                'type'        => 'boolean',
                'default'     => false,
                'description' => 'When true, validate and render a non-mutating preview with the resolved destination, title, action, content, and notification policy.',
            ],
            'poll' => [
                'type'        => 'object',
                'description' => 'Inline poll definition for type=poll.',
                'properties'  => [
                    'question'          => [ 'type' => 'string', 'maxLength' => self::MAX_POLL_TEXT_LENGTH ],
                    'options'           => [
                        'type'     => 'array',
                        'minItems' => 2,
                        'maxItems' => self::MAX_POLL_OPTIONS,
                        'items'    => [ 'type' => 'string', 'maxLength' => self::MAX_POLL_TEXT_LENGTH ],
                    ],
                    'is_anonymous'      => [
                        'type'        => 'boolean',
                        'default'     => false,
                        'description' => 'Hide ballot choices from member identity. Voters must still be authenticated; anonymous ballots are final and cannot be changed.',
                    ],
                    'is_multiple'       => [ 'type' => 'boolean', 'default' => false ],
                    'max_choices'       => [ 'type' => 'integer', 'minimum' => 0 ],
                    'allow_vote_change' => [
                        'type'        => 'boolean',
                        'default'     => false,
                        'description' => 'Allow an identified voter to replace their ballot. Must be false when is_anonymous=true.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            'component' => [
                'type'        => 'string',
                'enum'        => [ 'activity', 'groups' ],
                'deprecated'  => true,
                'description' => 'Legacy destination assertion retained for the Network frontend. MCP clients should omit it and use group_id for group posts. On a reply, a supplied value is checked against the resolved root rather than used as a destination.',
            ],
            'item_id' => [
                'type'        => 'integer',
                'minimum'     => 0,
                'deprecated'  => true,
                'description' => 'Legacy group destination paired with component=groups. MCP clients should use group_id.',
            ],
            'iarf_topic_title' => [
                'type'        => 'string',
                'maxLength'   => self::MAX_TITLE_LENGTH,
                'deprecated'  => true,
                'description' => 'Legacy alias for title retained for the Network frontend. Conflicting title values are rejected.',
            ],
            'hide_sitewide' => [
                'type'        => 'boolean',
                'deprecated'  => true,
                'description' => 'Legacy visibility hint. Course feeds and private or hidden group destinations are always hidden sitewide by the server.',
            ],
            'grant_guest_access' => [
                'type'        => 'boolean',
                'default'     => false,
                'description' => 'Answer to the question asked before mentioning someone who is not a member of a private group. true lets each mentioned non-member read and reply in this discussion, past and future posts included. Without it the mention is posted as text and grants nothing. Access is given with the invitation, so notification_mode=none gives none.',
            ],
        ];
    }

    public static function move_args(): array {
        return [
            'id' => [
                'type'        => 'integer',
                'minimum'     => 1,
                'description' => 'Activity or reply ID to re-parent.',
            ],
            'topic' => [
                'type'        => 'string',
                'required'    => true,
                'maxLength'   => self::MAX_TITLE_LENGTH,
                'description' => 'Existing destination topic title within the activity current group or site context. This never changes the owning group.',
            ],
            'flatten' => [
                'type'        => 'boolean',
                'default'     => true,
                'deprecated'  => true,
                'description' => 'Compatibility flag. The operation always moves the activity subtree into the existing topic and does not move it between groups.',
            ],
        ];
    }

    public static function normalize( $raw ) {
        if ( ! is_array( $raw ) ) {
            return new WP_Error( 'invalid_activity_body', 'Activity input must be a JSON object.', [ 'status' => 400 ] );
        }

        $unknown = array_values( array_diff( array_keys( $raw ), self::ALLOWED_FIELDS ) );
        if ( $unknown ) {
            sort( $unknown, SORT_STRING );
            return new WP_Error(
                'unknown_activity_fields',
                'Unknown or unsupported activity fields: ' . implode( ', ', $unknown ) . '. Discover the route schema and send only documented fields.',
                [ 'status' => 400, 'fields' => $unknown ]
            );
        }

        $params = $raw;
        $type = sanitize_key( (string) ( $params['type'] ?? 'activity_update' ) );
        if ( ! in_array( $type, self::SUPPORTED_TYPES, true ) ) {
            return new WP_Error(
                'invalid_activity_type',
                'Unsupported activity type. Discover the route schema for the allowed values.',
                [ 'status' => 400, 'path' => '/type' ]
            );
        }
        $params['type'] = $type;

        if ( isset( $params['content'] ) && ! is_string( $params['content'] ) ) {
            return new WP_Error( 'invalid_activity_content', 'content must be a string.', [ 'status' => 400, 'path' => '/content' ] );
        }
        $params['content'] = (string) ( $params['content'] ?? '' );

        if ( array_key_exists( 'notification_subject', $params ) && ! is_string( $params['notification_subject'] ) ) {
            return new WP_Error(
                'invalid_notification_subject',
                'notification_subject must be a string.',
                [ 'status' => 400, 'path' => '/notification_subject' ]
            );
        }
        $notification_subject = sanitize_text_field( (string) ( $params['notification_subject'] ?? '' ) );
        if ( self::text_length( $notification_subject ) > self::MAX_NOTIFICATION_SUBJECT_LENGTH ) {
            return new WP_Error(
                'notification_subject_too_long',
                'notification_subject may contain at most 160 characters.',
                [ 'status' => 400, 'path' => '/notification_subject' ]
            );
        }
        $params['notification_subject'] = $notification_subject;

        // Stored titles are trim(sanitize_text_field(...)) everywhere: the source
        // normalises that way, and the queue's SQL digest hashes the raw meta.
        $title = trim( sanitize_text_field( (string) ( $params['title'] ?? '' ) ) );
        $legacy_title = trim( sanitize_text_field( (string) ( $params['iarf_topic_title'] ?? '' ) ) );
        if ( $title !== '' && $legacy_title !== '' && $title !== $legacy_title ) {
            return new WP_Error(
                'conflicting_activity_title',
                'title and legacy iarf_topic_title must match when both are supplied.',
                [ 'status' => 400, 'paths' => [ '/title', '/iarf_topic_title' ] ]
            );
        }
        $title = $title !== '' ? $title : $legacy_title;
        $params['title'] = $title;
        $params['iarf_topic_title'] = $title;

        foreach ( [ 'group_id', 'item_id', 'primary_item_id', 'secondary_item_id' ] as $numeric_field ) {
            if ( array_key_exists( $numeric_field, $params ) ) {
                $params[ $numeric_field ] = (int) $params[ $numeric_field ];
            }
        }

        $component_supplied = array_key_exists( 'component', $params );
        $component = sanitize_key( (string) ( $params['component'] ?? 'activity' ) );
        $group_id = max( 0, (int) ( $params['group_id'] ?? 0 ) );
        $item_id = max( 0, (int) ( $params['item_id'] ?? 0 ) );

        if ( 'activity_comment' === $type ) {
            if ( $group_id > 0 || $item_id > 0 ) {
                return new WP_Error(
                    'invalid_reply_destination',
                    'Replies inherit their destination from primary_item_id. Do not send group_id or item_id.',
                    [ 'status' => 400 ]
                );
            }
            if ( $component_supplied && ! in_array( $component, [ 'activity', 'groups' ], true ) ) {
                return new WP_Error(
                    'invalid_activity_component',
                    'component must be activity or groups when supplied as a legacy reply-context assertion.',
                    [ 'status' => 400, 'path' => '/component' ]
                );
            }
            if ( (int) ( $params['primary_item_id'] ?? 0 ) <= 0 ) {
                return new WP_Error( 'missing_root', 'primary_item_id is required for an activity_comment reply.', [ 'status' => 400, 'path' => '/primary_item_id' ] );
            }
            if ( $title !== '' || ! empty( $params['theme'] ) || ! empty( $params['tags'] ) || ! empty( $params['poll'] ) ) {
                return new WP_Error(
                    'invalid_reply_metadata',
                    'Replies inherit title, theme, tags, and topic context from their root activity.',
                    [ 'status' => 400 ]
                );
            }
            // Old Network clients sent the visible root component with reply
            // requests. Preserve it as an assertion so the service can verify
            // it against the resolved root; an omitted value stays empty.
            $params['component'] = $component_supplied ? $component : '';
            $params['group_id'] = 0;
            $params['item_id'] = 0;
        } else {
            if ( array_key_exists( 'primary_item_id', $params ) ) {
                return new WP_Error(
                    'primary_item_id_reserved',
                    'primary_item_id is reserved for activity_comment replies and cannot target a root post. Use group_id for a group destination.',
                    [ 'status' => 400, 'path' => '/primary_item_id' ]
                );
            }

            if ( $group_id > 0 ) {
                if ( $component_supplied && 'groups' !== $component ) {
                    return new WP_Error(
                        'conflicting_activity_destination',
                        'group_id conflicts with component. Omit component or use component=groups.',
                        [ 'status' => 400 ]
                    );
                }
                if ( $item_id > 0 && $item_id !== $group_id ) {
                    return new WP_Error(
                        'conflicting_activity_destination',
                        'group_id and legacy item_id identify different groups.',
                        [ 'status' => 400 ]
                    );
                }
                $component = 'groups';
                $item_id = $group_id;
            } elseif ( 'groups' === $component ) {
                if ( $item_id <= 0 ) {
                    return new WP_Error( 'missing_group_id', 'A group root post requires group_id.', [ 'status' => 400, 'path' => '/group_id' ] );
                }
                $group_id = $item_id;
            } elseif ( 'activity' === $component || '' === $component ) {
                if ( $item_id > 0 ) {
                    return new WP_Error(
                        'orphan_activity_item_id',
                        'item_id is not a valid sitewide destination. Use group_id for a group post.',
                        [ 'status' => 400, 'path' => '/item_id' ]
                    );
                }
                $component = 'activity';
                $item_id = 0;
            } else {
                return new WP_Error( 'invalid_activity_component', 'component must be activity or groups.', [ 'status' => 400, 'path' => '/component' ] );
            }

            $params['component'] = $component;
            $params['group_id'] = $group_id;
            $params['item_id'] = $item_id;
        }

        $secondary_item_id = max( 0, (int) ( $params['secondary_item_id'] ?? 0 ) );
        $secondary_types = [ 'activity_comment', 'activity_share', 'new_scheduling_poll', 'new_course' ];
        if ( $secondary_item_id > 0 && ! in_array( $type, $secondary_types, true ) ) {
            return new WP_Error(
                'secondary_item_id_reserved',
                'secondary_item_id is not used by this activity type.',
                [ 'status' => 400, 'path' => '/secondary_item_id' ]
            );
        }
        if ( 'activity_share' === $type && $secondary_item_id <= 0 ) {
            return new WP_Error( 'missing_original', 'secondary_item_id is required for activity_share.', [ 'status' => 400, 'path' => '/secondary_item_id' ] );
        }
        $params['secondary_item_id'] = $secondary_item_id;

        if ( isset( $params['attachments'] ) && ! is_array( $params['attachments'] ) ) {
            return new WP_Error( 'invalid_activity_attachments', 'attachments must be an array.', [ 'status' => 400, 'path' => '/attachments' ] );
        }
        $params['attachments'] = array_values( (array) ( $params['attachments'] ?? [] ) );
        if ( count( $params['attachments'] ) > self::MAX_ATTACHMENTS ) {
            return new WP_Error( 'too_many_attachments', 'A post may contain at most 20 attachments.', [ 'status' => 400, 'path' => '/attachments' ] );
        }

        // BuddyPress requires a reply body even when separate files are selected.
        // Ignore empty editor markup, but retain existing inline-media replies.
        if ( 'activity_comment' === $type ) {
            $reply_text = html_entity_decode( strip_tags( $params['content'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            $reply_text = preg_replace( '/[\s\x{00a0}\x{200b}\x{feff}]+/u', '', $reply_text );
            $has_inline_media = preg_match( '/<(?:iframe|img|video|audio)\b/i', $params['content'] );
            if ( empty( $params['content'] ) || ( '' === (string) $reply_text && ! $has_inline_media ) ) {
                return new WP_Error( 'missing_reply_content', 'Add a short message before replying.', [ 'status' => 400, 'path' => '/content' ] );
            }
        }

        if ( isset( $params['notification_audience'] ) && ! is_array( $params['notification_audience'] ) ) {
            return new WP_Error(
                'invalid_notification_audience',
                'notification_audience must be an object.',
                [ 'status' => 400, 'path' => '/notification_audience' ]
            );
        }
        $notification_mode = sanitize_key( (string) ( $params['notification_mode'] ?? 'normal' ) );
        if ( ! in_array( $notification_mode, [ 'normal', 'none', 'notify_all' ], true ) ) {
            return new WP_Error(
                'invalid_notification_mode',
                'notification_mode must be normal, none, or notify_all.',
                [ 'status' => 400, 'path' => '/notification_mode' ]
            );
        }
        $params['notification_mode'] = $notification_mode;

        if ( 'normal' !== $notification_mode && ! empty( $params['notification_audience'] ) ) {
            $audience_mode = sanitize_key( (string) ( $params['notification_audience']['mode'] ?? 'normal' ) );
            $audience_ids = array_filter( array_map( 'intval', (array) ( $params['notification_audience']['user_ids'] ?? [] ) ) );
            if ( 'normal' !== $audience_mode || $audience_ids ) {
                return new WP_Error(
                    'conflicting_notification_policy',
                    'Selective notification_audience may be used only with notification_mode=normal.',
                    [ 'status' => 400 ]
                );
            }
        }

        $idempotency_key = trim( (string) ( $params['idempotency_key'] ?? '' ) );
        if ( $idempotency_key !== '' && ! preg_match( '/' . self::IDEMPOTENCY_PATTERN . '/', $idempotency_key ) ) {
            return new WP_Error(
                'invalid_activity_idempotency_key',
                'idempotency_key must contain 16-128 letters, numbers, dots, underscores, colons, or hyphens.',
                [ 'status' => 400, 'path' => '/idempotency_key' ]
            );
        }
        $params['idempotency_key'] = $idempotency_key;
        $params['dry_run'] = ! empty( $params['dry_run'] );
        $params['hide_sitewide'] = ! empty( $params['hide_sitewide'] );
        // Only a JSON true answers the question: a string such as "false" grants nothing.
        $params['grant_guest_access'] = true === ( $params['grant_guest_access'] ?? null );
        // Authorize the same sanitized tags that will be persisted, not raw input.
        $raw_tags = $params['tags'] ?? '';
        if ( ! is_string( $raw_tags ) && ! is_array( $raw_tags ) ) {
            return new WP_Error( 'invalid_activity_tags', 'tags must be a string or an array of strings.', [ 'status' => 400, 'path' => '/tags' ] );
        }
        $tag_values = [];
        foreach ( (array) $raw_tags as $raw_tag ) {
            if ( ! is_string( $raw_tag ) ) {
                return new WP_Error( 'invalid_activity_tags', 'Every tag must be a string.', [ 'status' => 400, 'path' => '/tags' ] );
            }
            foreach ( explode( ',', sanitize_text_field( $raw_tag ) ) as $tag ) {
                $tag = trim( $tag );
                if ( '' !== $tag ) $tag_values[] = $tag;
            }
        }
        $destination_tags = implode( ',', array_unique( $tag_values ) );
        if ( array_key_exists( 'tags', $params ) ) $params['tags'] = $destination_tags;
        // Course destinations must not rely on a client-supplied visibility hint.
        if ( IARF_Course_Tags::course_ids( $destination_tags ) ) {
            $params['hide_sitewide'] = true;
        }
        $params['theme'] = sanitize_key( (string) ( $params['theme'] ?? '' ) );

        if ( 'poll' === $type ) {
            if ( ! isset( $params['poll'] ) || ! is_array( $params['poll'] ) ) {
                return new WP_Error( 'invalid_poll', 'A poll definition is required for type=poll.', [ 'status' => 400, 'path' => '/poll' ] );
            }

            $poll = $params['poll'];
            if ( ! isset( $poll['question'] ) || ! is_string( $poll['question'] ) ) {
                return new WP_Error( 'invalid_poll', 'A poll question is required.', [ 'status' => 400, 'path' => '/poll/question' ] );
            }
            if ( ! isset( $poll['options'] ) || ! is_array( $poll['options'] ) ) {
                return new WP_Error( 'invalid_poll', 'Poll options must be an array.', [ 'status' => 400, 'path' => '/poll/options' ] );
            }

            $question = sanitize_text_field( $poll['question'] );
            if ( '' === $question ) {
                return new WP_Error( 'invalid_poll', 'A poll question is required.', [ 'status' => 400, 'path' => '/poll/question' ] );
            }
            if ( self::text_length( $question ) > self::MAX_POLL_TEXT_LENGTH ) {
                return new WP_Error( 'poll_text_too_long', 'A poll question may contain at most 500 characters.', [ 'status' => 400, 'path' => '/poll/question' ] );
            }

            $options = [];
            $seen_options = [];
            foreach ( $poll['options'] as $index => $raw_option ) {
                if ( ! is_string( $raw_option ) ) {
                    return new WP_Error( 'invalid_poll', 'Every poll option must be a string.', [ 'status' => 400, 'path' => '/poll/options/' . $index ] );
                }
                $option = sanitize_text_field( $raw_option );
                if ( '' === $option ) continue;
                if ( self::text_length( $option ) > self::MAX_POLL_TEXT_LENGTH ) {
                    return new WP_Error( 'poll_text_too_long', 'Each poll option may contain at most 500 characters.', [ 'status' => 400, 'path' => '/poll/options/' . $index ] );
                }
                if ( isset( $seen_options[ $option ] ) ) {
                    return new WP_Error( 'duplicate_poll_options', 'Poll options must be unique.', [ 'status' => 400, 'path' => '/poll/options/' . $index ] );
                }
                $seen_options[ $option ] = true;
                $options[] = $option;
            }

            if ( count( $options ) < 2 ) {
                return new WP_Error( 'invalid_poll', 'A poll requires at least two non-empty options.', [ 'status' => 400, 'path' => '/poll/options' ] );
            }
            if ( count( $options ) > self::MAX_POLL_OPTIONS ) {
                return new WP_Error( 'too_many_poll_options', 'A poll may contain at most 100 options.', [ 'status' => 400, 'path' => '/poll/options' ] );
            }

            $is_anonymous = ! empty( $poll['is_anonymous'] );
            $allow_vote_change = ! empty( $poll['allow_vote_change'] );
            if ( $is_anonymous && $allow_vote_change ) {
                return new WP_Error(
                    'anonymous_vote_change_unsupported',
                    'Anonymous ballots are final. Disable vote changes or turn off anonymous voting.',
                    [ 'status' => 400, 'paths' => [ '/poll/is_anonymous', '/poll/allow_vote_change' ] ]
                );
            }

            $params['poll'] = [
                'question'          => $question,
                'options'           => $options,
                'is_anonymous'      => $is_anonymous,
                'is_multiple'       => ! empty( $poll['is_multiple'] ),
                'max_choices'       => max( 0, (int) ( $poll['max_choices'] ?? 0 ) ),
                'allow_vote_change' => $allow_vote_change,
            ];
        }

        return $params;
    }

    public static function payload_hash( array $params ): string {
        $payload = $params;
        unset( $payload['idempotency_key'], $payload['dry_run'], $payload['component'], $payload['item_id'], $payload['iarf_topic_title'] );
        self::sort_recursive( $payload );
        return hash( 'sha256', (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
    }

    public static function key_hash( int $actor_id, string $key ): string {
        return hash( 'sha256', $actor_id . '|' . $key );
    }

    private static function sort_recursive( array &$value ): void {
        if ( ! array_is_list( $value ) ) {
            ksort( $value, SORT_STRING );
        }
        foreach ( $value as &$child ) {
            if ( is_array( $child ) ) self::sort_recursive( $child );
        }
        unset( $child );
    }

    private static function text_length( string $value ): int {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
    }
}
