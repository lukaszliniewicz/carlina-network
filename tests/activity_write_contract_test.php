<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    private string $code;
    private string $message;
    private array $data;

    public function __construct( string $code, string $message, array $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function sanitize_key( $value ): string {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
function sanitize_text_field( $value ): string {
    return trim( strip_tags( (string) $value ) );
}
function wp_json_encode( $value, $flags = 0 ): string {
    return (string) json_encode( $value, (int) $flags );
}

function activity_contract_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Activity write contract test failed: {$message}\n" );
        exit( 1 );
    }
}

function activity_contract_error( $value, string $code ): void {
    activity_contract_assert( $value instanceof WP_Error, "expected {$code} to be an error" );
    activity_contract_assert( $value->get_error_code() === $code, "expected {$code}, got {$value->get_error_code()}" );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-activity-write-contract.php';

$canonical = IARF_Activity_Write_Contract::normalize( [
    'content' => '<p>Welcome.</p>',
    'title' => 'Welcome to the Garden Working Group',
    'group_id' => 12,
    'theme' => 'governance',
    'notification_mode' => 'normal',
    'idempotency_key' => 'bylaws-welcome-2026-v1',
] );
activity_contract_assert( is_array( $canonical ), 'canonical group post did not normalize' );
activity_contract_assert( $canonical['component'] === 'groups', 'group_id did not resolve component=groups' );
activity_contract_assert( $canonical['item_id'] === 12 && $canonical['group_id'] === 12, 'group_id did not resolve the BuddyPress item ID' );
activity_contract_assert( $canonical['title'] === 'Welcome to the Garden Working Group', 'dedicated title was not retained' );

// A written title equals its normalised form, trim(sanitize_text_field(...)):
// the translation source normalises that way and the queue digest hashes the raw meta.
$spaced = IARF_Activity_Write_Contract::normalize( [
    'content' => '<p>Spaced.</p>',
    'title' => '  Spaced title  ',
    'iarf_topic_title' => '  Spaced title  ',
] );
activity_contract_assert( is_array( $spaced ), 'a spaced title did not normalize' );
activity_contract_assert( $spaced['title'] === 'Spaced title' && $spaced['iarf_topic_title'] === 'Spaced title', 'a written title must equal its normalised form' );
activity_contract_assert( $spaced['title'] === trim( sanitize_text_field( '  Spaced title  ' ) ), 'the written title disagrees with trim(sanitize_text_field(...))' );
$spaced_unicode = IARF_Activity_Write_Contract::normalize( [
    'content' => '<p>Spaced.</p>',
    'title' => '  Tytuł ęę  ',
] );
activity_contract_assert( is_array( $spaced_unicode ) && $spaced_unicode['title'] === 'Tytuł ęę', 'a spaced multi-byte title must store trimmed' );

$subject = IARF_Activity_Write_Contract::normalize( [
    'content' => 'A post with a custom subject',
    'notification_subject' => 'Réunion 📣 <strong>notice</strong>',
] );
activity_contract_assert( is_array( $subject ), 'notification subject did not normalize' );
activity_contract_assert( $subject['notification_subject'] === 'Réunion 📣 notice', 'notification subject was not sanitized while preserving Unicode' );
activity_contract_assert( mb_strlen( $subject['notification_subject'], 'UTF-8' ) === 16, 'notification subject length is not measured in Unicode characters' );

$empty_subject = IARF_Activity_Write_Contract::normalize( [
    'content' => 'A post with the default subject',
    'notification_subject' => '',
] );
activity_contract_assert( is_array( $empty_subject ) && $empty_subject['notification_subject'] === '', 'an empty notification subject must retain the normal default behavior' );

activity_contract_error(
    IARF_Activity_Write_Contract::normalize( [
        'content' => 'Invalid subject type',
        'notification_subject' => [ 'not', 'a', 'string' ],
    ] ),
    'invalid_notification_subject'
);

activity_contract_error(
    IARF_Activity_Write_Contract::normalize( [
        'content' => 'Oversized subject',
        'notification_subject' => str_repeat( 'é', IARF_Activity_Write_Contract::MAX_NOTIFICATION_SUBJECT_LENGTH + 1 ),
    ] ),
    'notification_subject_too_long'
);

activity_contract_error(
    IARF_Activity_Write_Contract::normalize( [
        'content' => 'Wrong target',
        'group_id' => 12,
        'primary_item_id' => 12,
    ] ),
    'primary_item_id_reserved'
);

activity_contract_error(
    IARF_Activity_Write_Contract::normalize( [
        'content' => 'Unknown',
        'group_id' => 12,
        'primary_group_id' => 12,
    ] ),
    'unknown_activity_fields'
);

$legacy = IARF_Activity_Write_Contract::normalize( [
    'content' => '<p>Welcome.</p>',
    'iarf_topic_title' => 'Welcome to the Garden Working Group',
    'component' => 'groups',
    'item_id' => 12,
    'theme' => 'governance',
    'notification_mode' => 'normal',
    'idempotency_key' => 'bylaws-welcome-2026-v1',
] );
activity_contract_assert( is_array( $legacy ), 'frontend compatibility destination no longer normalizes' );
activity_contract_assert(
    IARF_Activity_Write_Contract::payload_hash( $canonical ) === IARF_Activity_Write_Contract::payload_hash( $legacy ),
    'canonical and compatibility forms do not share one idempotency payload'
);

activity_contract_error(
    IARF_Activity_Write_Contract::normalize( [
        'content' => 'Conflict',
        'group_id' => 12,
        'component' => 'groups',
        'item_id' => 13,
    ] ),
    'conflicting_activity_destination'
);

activity_contract_error(
    IARF_Activity_Write_Contract::normalize( [
        'content' => 'Conflict',
        'title' => 'One title',
        'iarf_topic_title' => 'Another title',
    ] ),
    'conflicting_activity_title'
);

$reply = IARF_Activity_Write_Contract::normalize( [
    'type' => 'activity_comment',
    'content' => 'A reply',
    'primary_item_id' => 4294,
    'secondary_item_id' => 4294,
    'notification_mode' => 'none',
] );
activity_contract_assert( is_array( $reply ) && $reply['primary_item_id'] === 4294, 'reply root did not normalize' );
activity_contract_assert( $reply['component'] === '', 'canonical reply acquired an unverified component' );

// A selected upload is not a BuddyPress comment body. Reject before any writes.
foreach ( [ '', '   ', '<p><br></p>', '<p>&nbsp;</p>' ] as $empty_body ) {
    $missing_reply = IARF_Activity_Write_Contract::normalize( [
        'type' => 'activity_comment', 'content' => $empty_body,
        'primary_item_id' => 4294, 'attachments' => [ 101 ],
    ] );
    activity_contract_error( $missing_reply, 'missing_reply_content' );
    activity_contract_assert( 400 === $missing_reply->get_error_data()['status'], 'empty reply must be a validation error' );
}
foreach ( [ '<p>Attached is the draft.</p>', '<iframe src="https://www.youtube.com/embed/abcdefghijk"></iframe>' ] as $reply_body ) {
    activity_contract_assert( is_array( IARF_Activity_Write_Contract::normalize( [
        'type' => 'activity_comment', 'content' => $reply_body,
        'primary_item_id' => 4294, 'attachments' => [ 101 ],
    ] ) ), 'text and existing embedded replies remain supported' );
}
activity_contract_assert( is_array( IARF_Activity_Write_Contract::normalize( [
    'type' => 'activity_update', 'content' => '', 'attachments' => [ 101 ],
] ) ), 'attachment-only root posts retain their existing contract' );

$legacy_group_reply = IARF_Activity_Write_Contract::normalize( [
    'type' => 'activity_comment',
    'content' => 'A reply from the current Network frontend',
    'primary_item_id' => 4294,
    'secondary_item_id' => 4294,
    'component' => 'groups',
] );
activity_contract_assert(
    is_array( $legacy_group_reply ) && $legacy_group_reply['component'] === 'groups',
    'legacy frontend reply component assertion no longer normalizes'
);

activity_contract_error(
    IARF_Activity_Write_Contract::normalize( [
        'type' => 'activity_comment',
        'content' => 'A reply',
        'primary_item_id' => 4294,
        'group_id' => 12,
    ] ),
    'invalid_reply_destination'
);

activity_contract_error(
    IARF_Activity_Write_Contract::normalize( [
        'content' => 'Conflicting delivery',
        'notification_mode' => 'notify_all',
        'notification_audience' => [ 'mode' => 'only', 'user_ids' => [ 7 ] ],
    ] ),
    'conflicting_notification_policy'
);

activity_contract_error(
    IARF_Activity_Write_Contract::normalize( [
        'content' => 'Weak retry key',
        'idempotency_key' => 'short',
    ] ),
    'invalid_activity_idempotency_key'
);

$legacy_sized_poll = IARF_Activity_Write_Contract::normalize( [
    'type' => 'poll',
    'group_id' => 12,
    'poll' => [
        'question' => 'Which priorities should we carry forward?',
        'options' => array_map( static fn( int $index ): string => "Option {$index}", range( 1, 29 ) ),
    ],
] );
activity_contract_assert( is_array( $legacy_sized_poll ), 'a legitimate 29-option poll no longer normalizes' );
activity_contract_assert( count( $legacy_sized_poll['poll']['options'] ) === 29, 'poll normalization discarded valid options' );

activity_contract_error(
    IARF_Activity_Write_Contract::normalize( [
        'type' => 'poll',
        'group_id' => 12,
        'poll' => [
            'question' => 'Too many?',
            'options' => array_map(
                static fn( int $index ): string => "Option {$index}",
                range( 1, IARF_Activity_Write_Contract::MAX_POLL_OPTIONS + 1 )
            ),
        ],
    ] ),
    'too_many_poll_options'
);

activity_contract_error(
    IARF_Activity_Write_Contract::normalize( [
        'type' => 'poll',
        'poll' => [ 'question' => 'Choose', 'options' => [ 'Same', 'Same' ] ],
    ] ),
    'duplicate_poll_options'
);

activity_contract_error(
    IARF_Activity_Write_Contract::normalize( [
        'type' => 'poll',
        'poll' => [
            'question' => 'Anonymous choice?',
            'options' => [ 'Yes', 'No' ],
            'is_anonymous' => true,
            'allow_vote_change' => true,
        ],
    ] ),
    'anonymous_vote_change_unsupported'
);

$anonymous_poll = IARF_Activity_Write_Contract::normalize( [
    'type' => 'poll',
    'poll' => [
        'question' => 'Anonymous choice?',
        'options' => [ 'Yes', 'No' ],
        'is_anonymous' => true,
        'allow_vote_change' => false,
    ],
] );
activity_contract_assert(
    is_array( $anonymous_poll )
    && true === $anonymous_poll['poll']['is_anonymous']
    && false === $anonymous_poll['poll']['allow_vote_change'],
    'anonymous final-ballot semantics did not normalize'
);

$schema = IARF_Activity_Write_Contract::create_args();
activity_contract_assert( isset( $schema['group_id'], $schema['title'], $schema['notification_subject'], $schema['theme'], $schema['notification_mode'], $schema['idempotency_key'], $schema['dry_run'] ), 'discovery schema is incomplete' );
activity_contract_assert( $schema['notification_subject']['maxLength'] === IARF_Activity_Write_Contract::MAX_NOTIFICATION_SUBJECT_LENGTH, 'notification subject schema limit is missing or diverged' );
activity_contract_assert( str_contains( $schema['primary_item_id']['description'], 'never identifies a group' ), 'primary_item_id targeting warning is missing' );
activity_contract_assert( str_contains( $schema['theme']['description'], 'Never invent a slug' ), 'theme discovery workflow is missing' );
activity_contract_assert(
    $schema['attachments']['items']['properties']['name']['type'] === 'string'
    && $schema['attachments']['items']['properties']['name']['maxLength'] === 255,
    'attachment display-name schema is missing or diverged'
);
activity_contract_assert( $schema['poll']['properties']['options']['maxItems'] === IARF_Activity_Write_Contract::MAX_POLL_OPTIONS, 'poll schema and normalized option limit diverged' );
activity_contract_assert(
    str_contains( $schema['poll']['properties']['is_anonymous']['description'], 'final' )
    && str_contains( $schema['poll']['properties']['allow_vote_change']['description'], 'Must be false' ),
    'anonymous ballot constraints are missing from the discovery schema'
);

$share_write_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-write-operations.php' );
activity_contract_assert( is_string( $share_write_source ), 'activity share write source could not be read' );
activity_contract_assert(
    false !== strpos( $share_write_source, "'iarf_notification_subject'" )
    && strpos( $share_write_source, "'iarf_notification_subject'" ) < strpos( $share_write_source, 'iarf_notification_mark_activity_publication_quiet' ),
    'notification subject metadata must be persisted before notification effects and the replay checkpoint'
);
$share_core_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/activity-share-core.php' );
activity_contract_assert( is_string( $share_core_source ), 'activity share source could not be read' );
activity_contract_assert(
    str_contains( $share_write_source, '$args[\'action\'] = iarf_activity_share_action( (object) $args' ),
    'share writes must build every headline through the shared builder'
);
activity_contract_assert(
    str_contains( $share_core_source, '$is_self_share = (int) $original->user_id === (int) $activity->user_id;' ),
    'self-share detection is missing'
);
activity_contract_assert( str_contains( $share_core_source, '%1$s shared their post in the group %2$s' ), 'group self-share wording is missing' );
activity_contract_assert( str_contains( $share_core_source, "%s shared their post" ), 'sitewide self-share wording is missing' );

echo "Activity write contract test passed.\n";
