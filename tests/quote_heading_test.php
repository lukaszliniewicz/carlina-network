<?php

declare(strict_types=1);

// A quotation is stored with its author and no heading. Mails and digests add the heading in the
// reader's language; previews and pushes leave the quoted text out. Quotations stored with a heading
// by earlier versions stay as they are.

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';

// Polish has its own sentence for a heading; any other text is returned as it is.
function __( $text, $domain = 'default' ) {
    $polish = [ '%s wrote:' => '%s napisał(a):', 'Member' => 'Członek' ];
    return 'pl_PL' === IARF_Mail_Locale::active_locale() && isset( $polish[ $text ] ) ? $polish[ $text ] : (string) $text;
}

function wp_trim_words( $text, $num_words = 55, $more = null ) {
    $more = $more ?? '…';
    $words = preg_split( '/\s+/', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];
    return count( $words ) <= $num_words ? implode( ' ', $words ) : implode( ' ', array_slice( $words, 0, $num_words ) ) . $more;
}

function wp_strip_all_tags( $text, $remove_breaks = false ) {
    $text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
    $text = strip_tags( $text );
    return trim( $remove_breaks ? preg_replace( '/[\r\n\t ]+/', ' ', $text ) : $text );
}

function quote_heading_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Quote heading test failed: {$message}\n" );
        exit( 1 );
    }
}

$in_polish = static fn( callable $work ) => IARF_Mail_Locale::in_locale_for_locale( 'pl_PL', $work );

// What a member stored for a reply to Ann: the quotation with her name, then the reply.
$chat_new = '<div style="border-left: 3px solid #cbd5e1; padding-left: 10px;" class="iarf-chat-quote" data-author="Ann">Are we meeting on Monday?</div><p>Yes, at ten.</p>';
// The same reply as earlier versions stored it: the English heading is part of the markup.
$chat_old = '<div style="border-left: 3px solid #cbd5e1; padding-left: 10px;"><strong>Ann wrote:</strong><br>Are we meeting on Monday?</div><p>Yes, at ten.</p>';
$post_new = '<blockquote data-activity-id="41" data-author="Ann"><p>Who has the agenda?</p></blockquote><p>I have it.</p>';
$post_old = '<blockquote data-activity-id="41" data-author="Ann"><div class="iarf-quote-header" contenteditable="false"><span></span><strong>Ann</strong><span> wrote:</span></div><p>Who has the agenda?</p></blockquote><p>I have it.</p>';

// Mails, in a Polish reader's mail.
$mail_chat_new = $in_polish( static fn() => IARF_Quote_Heading::for_mail( $chat_new ) );
quote_heading_assert( str_contains( $mail_chat_new, '<div class="iarf-quote-header">' ), 'a new chat quote gets a heading in the mail' );
quote_heading_assert( str_contains( $mail_chat_new, '<strong>Ann</strong> napisał(a):' ), 'the heading is written in the reader\'s language' );
quote_heading_assert( str_contains( $mail_chat_new, 'Yes, at ten.' ), 'the reply stays in the mail' );
quote_heading_assert( $in_polish( static fn() => IARF_Quote_Heading::for_mail( $mail_chat_new ) ) === $mail_chat_new, 'a second pass adds no second heading' );

$mail_post_new = $in_polish( static fn() => IARF_Quote_Heading::for_mail( $post_new ) );
quote_heading_assert( 1 === substr_count( $mail_post_new, 'iarf-quote-header' ), 'a new post quote gets one heading in the mail' );
quote_heading_assert( str_contains( $mail_post_new, '<strong>Ann</strong> napisał(a):' ), 'the post quote heading is in Polish too' );

quote_heading_assert( $in_polish( static fn() => IARF_Quote_Heading::for_mail( $chat_old ) ) === $chat_old, 'an old chat quote with its stored heading is left as it is' );
quote_heading_assert( $in_polish( static fn() => IARF_Quote_Heading::for_mail( $post_old ) ) === $post_old, 'an old post quote with its stored heading is not given a second one' );

// The plain text a feed or a digest carries: the heading, then the quoted text, then the reply.
$plain = $in_polish( static fn() => iarf_plain_text_excerpt( IARF_Quote_Heading::for_mail( $chat_new ), 60 ) );
quote_heading_assert( str_starts_with( $plain, 'Ann napisał(a): Are we meeting on Monday?' ), 'the plain text begins with the author\'s heading' );
quote_heading_assert( 1 === substr_count( $plain, 'napisał(a):' ), 'the plain text has one heading' );

// Previews and pushes begin with the sender's own words.
quote_heading_assert( 'Yes, at ten.' === IARF_Messaging_Service::message_preview_text( $chat_new ), 'a reply\'s preview leaves the quoted text out' );
quote_heading_assert( 'Yes, at ten.' === IARF_Messaging_Service::message_preview_text( $chat_old ), 'an old reply\'s preview leaves the quoted text out too' );
quote_heading_assert( 'Yes, at ten.' === IARF_Messaging_Notice::snippet( 'text', $chat_new, 20 ), 'a reply\'s push text leaves the quoted text out' );
quote_heading_assert( 'I have it.' === iarf_plain_text_excerpt( IARF_Quote_Heading::without_quotes( $post_new ), 20 ), 'a post reply\'s preview begins with its own words' );
$quote_only = '<div style="border-left: 3px solid #cbd5e1;" class="iarf-chat-quote" data-author="Ann">Are we meeting on Monday?</div>';
quote_heading_assert( $quote_only === IARF_Quote_Heading::without_quotes( $quote_only ), 'a quotation with nothing else stays, so the preview is not empty' );
quote_heading_assert( 'Are we meeting on Monday?' === IARF_Messaging_Service::message_preview_text( $quote_only ), 'the preview of a quotation alone shows its text' );

// A message without a quotation is unchanged everywhere.
quote_heading_assert( 'Lunch &amp; tea?' === IARF_Quote_Heading::without_quotes( 'Lunch &amp; tea?' ), 'a plain message is not changed' );
quote_heading_assert( '<p>Lunch</p>' === IARF_Quote_Heading::for_mail( '<p>Lunch</p>' ), 'a mail without a quotation is not changed' );

echo "Quote heading checks passed.\n";
