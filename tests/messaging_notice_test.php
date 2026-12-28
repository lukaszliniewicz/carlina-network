<?php
declare(strict_types=1);

// The reader's translation: a tag in front of each sentence the reader's language builds, so a check can see the language.
function __( $text, $domain = 'default' ) {
    return ( 'pl' === ( $GLOBALS['notice_reader_language'] ?? 'en' ) ? '[pl]' : '' ) . (string) $text;
}

function wp_trim_words( $text, $num_words = 55, $more = null ) {
    $words = preg_split( '/\s+/', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];
    if ( count( $words ) <= $num_words ) {
        return implode( ' ', $words );
    }
    return implode( ' ', array_slice( $words, 0, $num_words ) ) . ( null === $more ? '...' : $more );
}

function wp_strip_all_tags( $text ) {
    return trim( (string) preg_replace( '/<[^>]*>/', '', (string) $text ) );
}

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ );
}

// The service loads the notice class, which this check uses through the service's own previews.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';

$failures = [];
$checks   = 0;
$expect   = static function ( bool $holds, string $what ) use ( &$failures, &$checks ): void {
    $checks++;
    if ( ! $holds ) {
        $failures[] = $what;
    }
};

// 1. A notice is stored as its kind and its values, as typed, and reads back the same way.
$departure = IARF_Messaging_Notice::encode( 'departure', [ 'actor' => 'Ann & <Bo>' ] );
$expect( [ 'kind' => 'departure', 'values' => [ 'actor' => 'Ann & <Bo>' ] ] === IARF_Messaging_Notice::decode( $departure ), 'a departure is stored with its kind and its name as typed' );

// 2. The list and the thread show the sentence escaped, in the reader's language.
$expect( 'Ann &amp; &lt;Bo&gt; left the conversation' === IARF_Messaging_Notice::html( $departure ), 'the departure is shown escaped' );
$GLOBALS['notice_reader_language'] = 'pl';
$expect( '[pl]Ann &amp; &lt;Bo&gt; left the conversation' === IARF_Messaging_Notice::html( $departure ), 'the departure is written in the reader\'s language when it is shown' );
$expect( '[pl]Ann & <Bo> left the conversation' === IARF_Messaging_Notice::snippet( 'system', $departure ), 'a push carries the notice in the language of the reader it is built for' );
$GLOBALS['notice_reader_language'] = 'en';

// 3. A rename keeps the new name as typed, quotes and all.
$renamed = IARF_Messaging_Notice::encode( 'subject_set', [ 'actor' => 'Ann', 'subject' => 'Team & <x>' ] );
$expect( 'Ann named the conversation "Team &amp; &lt;x&gt;"' === IARF_Messaging_Notice::html( $renamed ), 'a rename is shown with its name escaped and its quotes kept' );
$expect( 'Ann named the conversation "Team & <x>"' === IARF_Messaging_Notice::snippet( 'system', $renamed ), 'a rename is a plain sentence for a push' );

// 4. A notice without a name says "A member", and that is translated when shown.
$expect( 'A member left the conversation' === IARF_Messaging_Notice::html( IARF_Messaging_Notice::encode( 'departure', [ 'actor' => '' ] ) ), 'a notice without a name is shown as A member' );

// 5. Sentences stored before this change are not notices: they are shown as they were stored.
$expect( null === IARF_Messaging_Notice::decode( 'Ann left the conversation' ), 'a stored English sentence is not read as a notice' );
$expect( null === IARF_Messaging_Notice::html( 'Ann left the conversation' ), 'a stored English sentence has no rebuilt markup' );

// 6. A member's own text is never a notice, even when it looks like one.
$typed = IARF_Messaging_Notice::encode( 'no_messages' );
$expect( null === IARF_Messaging_Notice::row_html( 'text', $typed ), 'a member\'s message that looks like a notice is shown as typed' );
$expect( $typed === IARF_Messaging_Notice::snippet( 'text', $typed ), 'a member\'s message that looks like a notice is a push as typed' );
$expect( 'No messages' === IARF_Messaging_Notice::row_html( 'system', $typed ), 'a system row with the notice form is shown as the notice' );

// 7. The previews of the list: an attachment-only message, a thread with no messages, and an ordinary text.
$attachment_preview = IARF_Messaging_Service::message_preview_html( '' );
$expect( 'attachment' === ( IARF_Messaging_Notice::decode( $attachment_preview )['kind'] ?? null ), 'an attachment-only message is stored as its kind' );
$expect( 'Sent an attachment' === IARF_Messaging_Notice::html( $attachment_preview ), 'an attachment-only message is listed as Sent an attachment' );
$expect( 'Hi &amp; bye' === IARF_Messaging_Service::message_preview_html( '<p>Hi &amp; bye</p>' ), 'an ordinary message is listed escaped, as before' );
$GLOBALS['notice_reader_language'] = 'pl';
$expect( '[pl]Sent an attachment' === IARF_Messaging_Service::message_preview_text( '' ), 'the push text for an attachment-only message is in the reader\'s language' );
$expect( '[pl]No messages' === IARF_Messaging_Notice::html( IARF_Messaging_Notice::encode( 'no_messages' ) ), 'an empty thread is listed in the reader\'s language' );
$GLOBALS['notice_reader_language'] = 'en';

// A member's export shows a notice as its sentence, and anything else as it is stored.
$expect( IARF_Messaging_Notice::export_text( [ 'type' => 'system', 'content' => IARF_Messaging_Notice::encode( 'departure', [ 'actor' => 'Ann' ] ) ], 7 ) === 'Ann left the conversation', 'a departure is exported as its sentence' );
$expect( IARF_Messaging_Notice::export_text( [ 'type' => 'text', 'content' => 'Lunch &amp; tea?' ], 7 ) === 'Lunch &amp; tea?', 'a message is exported as it is stored' );

if ( $failures ) {
    fwrite( STDERR, "Messaging notice checks failed:\n - " . implode( "\n - ", $failures ) . "\n" );
    exit( 1 );
}
echo "Messaging notice checks passed ({$checks} assertions).\n";
