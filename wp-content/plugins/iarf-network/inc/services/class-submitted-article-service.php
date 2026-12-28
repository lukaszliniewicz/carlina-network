<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * An article that a member sends in for the site's news. It waits as "pending", apart from the editors' own drafts, and
 * those who look after the site hear of it once.
 */
final class IARF_Submitted_Article_Service {
    public const NOTICE_HOOK = 'iarf_send_submitted_article_notice';
    private const NOTICE_KIND = 'article_submitted';

    public static function register_hooks(): void {
        add_action( self::NOTICE_HOOK, [ __CLASS__, 'send_notice' ], 10, 2 );
    }

    /**
     * @param array<string, mixed> $params title, content and, as an address, featured_image.
     * @return array{success: true, id: int}|WP_Error
     */
    public static function submit( array $params, int $author_id ) {
        $title   = sanitize_text_field( (string) ( $params['title'] ?? '' ) );
        $content = wp_kses_post( (string) ( $params['content'] ?? '' ) );
        if ( '' === $title || '' === $content ) {
            return new WP_Error( 'missing_fields', 'Title and content are required', [ 'status' => 400 ] );
        }

        $picture_id = iarf_resolve_activity_attachment_id( esc_url_raw( (string) ( $params['featured_image'] ?? '' ) ) );
        $post_id    = wp_insert_post( wp_slash( [
            'post_title'   => $title,
            'post_content' => $content,
            'post_status'  => 'pending',
            'post_author'  => $author_id,
            'post_type'    => 'post',
            'meta_input'   => wp_attachment_is_image( $picture_id ) ? [ '_thumbnail_id' => $picture_id ] : [],
        ] ), true );
        if ( is_wp_error( $post_id ) ) return $post_id;

        if ( ! iarf_notification_schedule_action( self::NOTICE_HOOK, [ $post_id ] ) ) {
            error_log( sprintf( 'iarf-network: the notice of the submitted article %d could not be queued', $post_id ) );
        }
        return [ 'success' => true, 'id' => $post_id ];
    }

    /** Sent later by the queue, and not at all when somebody has dealt with the article already. */
    public static function send_notice( int $post_id, int $attempt = 0 ): void {
        $article = get_post( $post_id );
        $to      = iarf_network_article_review_address();
        if ( ! $article || 'pending' !== $article->post_status || ! is_email( $to ) ) return;

        $reader = get_user_by( 'email', $to );
        // Staff mail stays English, whatever language the office's own account has.
        $send = static fn(): bool => IARF_Mail_Locale::in_locale( 0, static fn(): bool =>
            true === iarf_send_notification_email( self::notice( $article, $to, $reader ?: null ) )
        );
        if ( ! iarf_notification_deliver_once( self::NOTICE_KIND, $post_id, $reader ? (int) $reader->ID : 0, 'email', $send ) ) {
            iarf_notification_schedule_retry( self::NOTICE_HOOK, [ $post_id, $attempt + 1 ], $attempt );
        }
    }

    /** @return array<string, mixed> */
    private static function notice( WP_Post $article, string $to, ?WP_User $reader ): array {
        $brand   = iarf_email_effective_brand();
        $author  = get_userdata( (int) $article->post_author );
        $subject = __( 'An article is waiting for review', 'iarf-network' );
        $about   = sprintf(
            /* translators: %s: the name of the member who wrote the article. */
            __( '%s has sent in an article for the news:', 'iarf-network' ),
            $author ? $author->display_name : __( 'A member', 'iarf-network' )
        );

        return [
            'stream'             => 'account',
            'to'                 => $to,
            'subject'            => $subject,
            'display_title'      => $subject,
            'header_label'       => __( 'News', 'iarf-network' ),
            'preheader'          => $article->post_title,
            'author_name'        => $brand['organisation_name'],
            'content'            => '<p>' . esc_html( $about ) . '</p><p><strong>' . esc_html( $article->post_title ) . '</strong></p><p>'
                . esc_html( __( 'It is not published yet. You can read it, change it and publish it in the editor.', 'iarf-network' ) ) . '</p>',
            'link'               => admin_url( 'post.php?post=' . (int) $article->ID . '&action=edit' ),
            'button_text'        => __( 'Open the article', 'iarf-network' ),
            'context'            => __( 'News', 'iarf-network' ),
            'target_user'        => $reader,
            'show_author_header' => false,
            'footer_link'        => '',
            'footer_text'        => $brand['organisation_name'],
            'footer_note'        => __( 'You receive this because you look after this site.', 'iarf-network' ),
        ];
    }
}
