<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Email_Media_Service {
    const MAX_IMMEDIATE_IMAGES = 4;
    const MAX_DIGEST_IMAGES = 8;
    const MAX_TOTAL_BYTES = 1572864;

    private static $attachments = [];
    private static $hook_registered = false;

    public static function send( $to, $subject, $html, $headers, $recipient_user_id, $digest = false, $authorized_attachment_ids = [] ) {
        self::load_email_kernel_for_compatibility();
        if ( class_exists( 'IARF_Email_Delivery_Service' ) && class_exists( 'IARF_Outbound_Email' ) ) {
            return IARF_Email_Delivery_Service::dispatch( new IARF_Outbound_Email( [
                'stream' => $digest ? 'digest' : 'activity',
                'to' => $to,
                'subject' => $subject,
                'html' => $html,
                'headers' => $headers,
                'recipient_user_id' => $recipient_user_id,
                'media' => [
                    'digest' => (bool) $digest,
                    'authorized_attachment_ids' => (array) $authorized_attachment_ids,
                ],
            ] ) );
        }

        // If a test or a legacy integration loads only this class, the kernel
        // loader above still gives it the same transport path as production.
        return false;
    }

    /** Begin a single wp_mail call and scope CID hooks to that call. */
    public static function begin_transport() {
        self::$attachments = [];
        if ( ! self::$hook_registered && function_exists( 'add_action' ) ) {
            add_action( 'phpmailer_init', [ __CLASS__, 'embed_pending' ], 20, 1 );
            self::$hook_registered = true;
        }
        return true;
    }

    /** Prepare media for the transport while retaining recipient-aware policy. */
    public static function prepare_for_transport( IARF_Outbound_Email $email ) {
        $media = $email->media();
        $digest = ! empty( $media['digest'] );
        $authorized = isset( $media['authorized_attachment_ids'] ) ? $media['authorized_attachment_ids'] : [];
        return self::prepare_html_for_values(
            $email->html(),
            $email->recipient_user_id(),
            $digest ? self::MAX_DIGEST_IMAGES : self::MAX_IMMEDIATE_IMAGES,
            $authorized
        );
    }

    /** End the scoped transport call and remove all temporary media state. */
    public static function end_transport() {
        if ( self::$hook_registered && function_exists( 'remove_action' ) ) {
            remove_action( 'phpmailer_init', [ __CLASS__, 'embed_pending' ], 20 );
        }
        self::$hook_registered = false;
        foreach ( self::$attachments as $attachment ) {
            if ( ! empty( $attachment['cleanup'] ) ) @unlink( $attachment['path'] );
        }
        self::$attachments = [];
    }

    public static function embed_pending( $phpmailer ) {
        foreach ( self::$attachments as $attachment ) {
            $phpmailer->addEmbeddedImage(
                $attachment['path'],
                $attachment['cid'],
                $attachment['name'],
                'base64',
                $attachment['mime']
            );
        }
    }

    public static function prepare_html( $html, $recipient_user_id, $max_images = self::MAX_IMMEDIATE_IMAGES, $authorized_attachment_ids = [] ) {
        if ( ! preg_match_all( '/<img\b[^>]*data-iarf-attachment-id=(["\'])(\d+)\1[^>]*>/i', (string) $html, $matches ) ) {
            return (string) $html;
        }

        $authorized_attachment_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $authorized_attachment_ids ) ) ) );
        $embedded = 0;
        $total_bytes = 0;
        $url_replacements = [];
        foreach ( $matches[0] as $index => $tag ) {
            if ( false === strpos( $html, $tag ) ) continue;
            $attachment_id = (int) $matches[2][ $index ];
            if ( ! preg_match( '/\bsrc=(["\'])(.*?)\1/i', $tag, $src_match ) ) {
                $html = self::replace_with_placeholder( $html, $tag );
                continue;
            }
            $serialized_url = (string) $src_match[2];
            $legacy_url = html_entity_decode( $serialized_url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            if ( $embedded >= max( 0, (int) $max_images ) ) {
                $html = self::replace_with_placeholder( $html, $tag );
                self::queue_url_replacement( $url_replacements, $serialized_url, $legacy_url, '#' );
                continue;
            }
            $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
            if ( ! is_array( $object ) || ( $object['state'] ?? '' ) !== 'ready' ) {
                $html = self::replace_with_placeholder( $html, $tag );
                self::queue_url_replacement( $url_replacements, $serialized_url, $legacy_url, '#' );
                continue;
            }
            $references = IARF_Media_Registry::get_references( $object['id'] );
            $explicitly_authorized = in_array( $attachment_id, $authorized_attachment_ids, true );
            if ( ! $explicitly_authorized && ! IARF_Media_Access_Policy::can_view_object( $object, $references, $recipient_user_id ) ) {
                $html = self::replace_with_placeholder( $html, $tag );
                self::queue_url_replacement( $url_replacements, $serialized_url, $legacy_url, '#' );
                continue;
            }

            $variant = IARF_Media_Registry::get_variant( $object['id'], 'email' );
            if ( ! is_array( $variant ) || ( $variant['state'] ?? '' ) !== 'ready'
                || (int) $variant['source_generation'] !== (int) $object['source_generation'] ) {
                IARF_Media_Derivative_Service::queue_attachment( $attachment_id, 'email_variant_missing', false );
                $html = self::replace_with_placeholder( $html, $tag );
                self::queue_url_replacement( $url_replacements, $serialized_url, $legacy_url, '#' );
                continue;
            }

            if ( strtolower( trim( (string) ( $variant['mime_type'] ?? '' ) ) ) === 'image/svg+xml' ) {
                $html = str_replace( $tag, self::diagram_placeholder(), $html );
                self::queue_url_replacement( $url_replacements, $serialized_url, $legacy_url, '#' );
                continue;
            }

            if ( ! $explicitly_authorized && IARF_Media_Access_Policy::is_public( $object, $references ) ) {
                $url = IARF_Media_Delivery_Service::url_for( $object, 'email', 0 );
                if ( '' === $url ) {
                    $html = self::replace_with_placeholder( $html, $tag );
                    self::queue_url_replacement( $url_replacements, $serialized_url, $legacy_url, '#' );
                    continue;
                }
                $html = str_replace( $tag, self::strip_marker( self::replace_tag_url( $tag, $serialized_url, $url ) ), $html );
                self::queue_url_replacement( $url_replacements, $serialized_url, $legacy_url, $url );
                $embedded++;
                continue;
            }

            $bytes = (int) ( $variant['bytes'] ?? 0 );
            if ( $bytes <= 0 || $bytes > 250 * 1024 || $total_bytes + $bytes > self::MAX_TOTAL_BYTES ) {
                $html = self::replace_with_placeholder( $html, $tag );
                self::queue_url_replacement( $url_replacements, $serialized_url, $legacy_url, '#' );
                continue;
            }
            $driver = IARF_Media_Storage_Manager::driver( $variant['storage_driver'] ?? '' );
            if ( is_wp_error( $driver ) ) {
                $html = self::replace_with_placeholder( $html, $tag );
                self::queue_url_replacement( $url_replacements, $serialized_url, $legacy_url, '#' );
                continue;
            }
            $materialized = $driver->materialize( $variant['storage_key'] ?? '' );
            if ( is_wp_error( $materialized ) ) {
                $html = self::replace_with_placeholder( $html, $tag );
                self::queue_url_replacement( $url_replacements, $serialized_url, $legacy_url, '#' );
                continue;
            }

            $cid = 'iarf-media-' . str_replace( '-', '', $object['uuid'] ) . '-email@' . wp_parse_url( home_url(), PHP_URL_HOST );
            self::$attachments[] = [
                'path' => $materialized['path'],
                'cleanup' => ! empty( $materialized['cleanup'] ),
                'cid' => $cid,
                'name' => sanitize_file_name( pathinfo( $object['original_name'], PATHINFO_FILENAME ) . '-email.' . self::extension( $variant['mime_type'] ?? '' ) ),
                'mime' => sanitize_mime_type( (string) $variant['mime_type'] ),
            ];
            $cid_url = 'cid:' . $cid;
            $html = str_replace( $tag, self::strip_marker( self::replace_tag_url( $tag, $serialized_url, $cid_url ) ), $html );
            self::queue_url_replacement( $url_replacements, $serialized_url, $legacy_url, $cid_url );
            $total_bytes += $bytes;
            $embedded++;
        }
        foreach ( $url_replacements as $source => $replacement ) {
            $html = str_replace( $source, $replacement, $html );
        }
        return (string) $html;
    }

    private static function prepare_html_for_values( $html, $recipient_user_id, $max_images, $authorized_attachment_ids = [] ) {
        return self::prepare_html(
            (string) $html,
            (int) $recipient_user_id,
            (int) $max_images,
            $authorized_attachment_ids
        );
    }

    private static function load_email_kernel_for_compatibility() {
        if ( class_exists( 'IARF_Email_Delivery_Service' ) ) return;
        $directory = dirname( __DIR__ ) . '/notifications/email/';
        foreach ( [
            'class-email-stream-registry.php',
            'class-email-identity.php',
            'class-email-identity-resolver.php',
            'class-outbound-email.php',
            'class-email-transport-result.php',
            'interface-email-transport.php',
            'class-wp-mail-transport.php',
            'class-email-delivery-service.php',
        ] as $file ) {
            $path = $directory . $file;
            if ( file_exists( $path ) ) require_once $path;
        }
    }

    private static function strip_marker( $tag ) {
        return preg_replace( '/\sdata-iarf-attachment-id=(["\'])\d+\1/i', '', (string) $tag );
    }

    private static function placeholder() {
        return "<span style='display:block; padding:12px; margin:8px 0; background:#F3F4F6; color:#6B7280; font-size:12px; border-radius:6px;'>Image available in the app.</span>";
    }

    private static function diagram_placeholder() {
        return "<span style='display:block; padding:12px; margin:8px 0; background:#F3F4F6; color:#4B5563; font-size:12px; border-radius:6px;'>Interactive diagram available in the app.</span>";
    }

    private static function replace_with_placeholder( $html, $tag ) {
        return str_replace( $tag, self::placeholder(), (string) $html );
    }

    private static function replace_tag_url( $tag, $serialized_url, $replacement ) {
        return str_replace( (string) $serialized_url, self::encode_url( $replacement ), (string) $tag );
    }

    private static function queue_url_replacement( &$replacements, $serialized_url, $decoded_url, $replacement ) {
        $encoded_replacement = self::encode_url( $replacement );
        $candidates = array_values( array_unique( array_filter( [
            (string) $serialized_url,
            (string) $decoded_url,
            self::encode_url( $decoded_url ),
        ], static function( $value ) {
            return '' !== $value;
        } ) ) );
        foreach ( $candidates as $candidate ) {
            if ( isset( $replacements[ $candidate ] ) && $replacements[ $candidate ] !== $encoded_replacement ) {
                $replacements[ $candidate ] = '#';
            } else {
                $replacements[ $candidate ] = $encoded_replacement;
            }
        }
    }

    private static function encode_url( $url ) {
        return htmlspecialchars( (string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }

    private static function extension( $mime ) {
        return 'image/png' === $mime ? 'png' : 'jpg';
    }
}
