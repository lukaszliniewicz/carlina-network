<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../activity-share-core.php';
require_once __DIR__ . '/class-mail-locale.php';
require_once __DIR__ . '/account-delivery.php';
require_once dirname( __DIR__ ) . '/plain-text.php';

/**
 * Generate a random, expiring and single-use Reply-To capability.
 */
function iarf_generate_reply_to( $user_id, $context, $item_id ) {
    // IARF_Email_Reply_Address delegates issuance to iarf_email_reply_capability_store->issue.
    $class_file = __DIR__ . '/email/class-email-reply-address.php';
    if ( ! class_exists( 'IARF_Email_Reply_Address' ) && is_readable( $class_file ) ) {
        require_once $class_file;
    }
    return class_exists( 'IARF_Email_Reply_Address' )
        ? IARF_Email_Reply_Address::issue( $user_id, $context, $item_id )
        : false;
}

/**
 * Return the effective display brand without coupling templates to settings
 * storage.  The accessor is optional so notification rendering remains safe
 * during early bootstrap and in lightweight test harnesses.
 */
function iarf_email_effective_brand() {
    $site_name = function_exists( 'get_bloginfo' )
        ? trim( (string) get_bloginfo( 'name' ) )
        : '';
    if ( '' === $site_name ) $site_name = 'Network';

    $admin_email = function_exists( 'get_option' )
        ? trim( (string) get_option( 'admin_email', '' ) )
        : '';
    if ( ! function_exists( 'is_email' ) || ! is_email( $admin_email ) ) $admin_email = '';

    $brand = [
        'organisation_name' => $site_name,
        'legal_name' => $site_name,
        'postal_address' => '',
        'logo_url' => '',
        'support_email' => $admin_email,
        'preference_center_url' => function_exists( 'home_url' )
            ? rtrim( (string) home_url(), '/' ) . '/network/members/me/settings/notifications'
            : '',
    ];

    if ( class_exists( 'IARF_Email_Brand' ) && method_exists( 'IARF_Email_Brand', 'effective' ) ) {
        $configured = IARF_Email_Brand::effective();
        if ( is_array( $configured ) ) $brand = array_merge( $brand, $configured );
    }

    foreach ( $brand as $key => $value ) {
        $brand[ $key ] = trim( (string) $value );
    }
    if ( '' === $brand['organisation_name'] ) $brand['organisation_name'] = $site_name;
    if ( '' === $brand['legal_name'] ) $brand['legal_name'] = $brand['organisation_name'];
    return $brand;
}

function iarf_notification_card_shortcodes() {
    return [
        'free-library-activity-card',
        'free-library-comment-activity-card',
        'iarf-cal-activity-card',
    ];
}

function iarf_notification_content_has_card_shortcode( $content ) {
    $content = (string) $content;
    foreach ( iarf_notification_card_shortcodes() as $shortcode ) {
        if ( strpos( $content, '[' . $shortcode ) !== false ) {
            return true;
        }
    }

    return false;
}

function iarf_strip_notification_card_shortcodes( $content ) {
    $content = (string) $content;
    foreach ( iarf_notification_card_shortcodes() as $shortcode ) {
        $content = preg_replace( '/\[' . preg_quote( $shortcode, '/' ) . '\b[^\]]*\]/i', '', $content );
    }

    return $content;
}

function iarf_notification_card_shortcode_fallback_label( $content ) {
    $content = (string) $content;

    if ( strpos( $content, '[free-library-activity-card' ) !== false ) {
        return __( 'a book recommendation', 'iarf-network' );
    }

    if ( strpos( $content, '[free-library-comment-activity-card' ) !== false ) {
        return __( 'a library comment', 'iarf-network' );
    }

    if ( strpos( $content, '[iarf-cal-activity-card' ) !== false ) {
        return __( 'an event', 'iarf-network' );
    }

    return '';
}

function iarf_notification_get_calendar_event_id( $content ) {
    if ( ! is_string( $content ) || strpos( $content, '[iarf-cal-activity-card' ) === false ) {
        return 0;
    }

    if ( preg_match( '/event_id\s*=\s*(?:"|\')?(\d+)/i', $content, $matches ) ) {
        return (int) $matches[1];
    }

    if ( preg_match( '/event_id=.*?(\d+)/is', $content, $matches ) ) {
        return (int) $matches[1];
    }

    return 0;
}

function iarf_notification_get_calendar_event( $content ) {
    static $cache = [];

    $event_id = iarf_notification_get_calendar_event_id( $content );
    if ( $event_id <= 0 ) {
        return null;
    }

    if ( array_key_exists( $event_id, $cache ) ) {
        return $cache[ $event_id ];
    }

    if ( ! class_exists( 'IARF_Cal_Database' ) || ! method_exists( 'IARF_Cal_Database', 'get_viewable_event' ) ) {
        $cache[ $event_id ] = null;
        return null;
    }

    $event = IARF_Cal_Database::get_viewable_event( $event_id );
    if ( $event && class_exists( 'IARF_Cal_Helpers' ) && method_exists( 'IARF_Cal_Helpers', 'prepare_event_for_display' ) ) {
        $event = IARF_Cal_Helpers::prepare_event_for_display( $event );
    }

    $cache[ $event_id ] = $event ?: null;
    return $cache[ $event_id ];
}

function iarf_notification_get_calendar_event_title( $content ) {
    $event = iarf_notification_get_calendar_event( $content );
    return ( $event && ! empty( $event->title ) ) ? sanitize_text_field( $event->title ) : '';
}

function iarf_notification_format_calendar_event_date( $event, $user_id = 0 ) {
    if ( empty( $event->start_date ) ) {
        return '';
    }

    try {
        $event_zone = (string) ( $event->event_timezone ?? '' );
        $start = new DateTimeImmutable( (string) $event->start_date, new DateTimeZone( 'UTC' ) );
        if ( ! empty( $event->all_day ) ) {
            // An all-day item is the date it has in its own zone.
            $day = $start->setTimezone( new DateTimeZone( iarf_canonical_iana_timezone( $event_zone ) ?: 'UTC' ) )->format( 'Y-m-d' );
            return iarf_calendar_time_wording( $day, true, $event_zone, (int) $user_id );
        }

        return iarf_calendar_time_wording( $start->format( 'Y-m-d H:i:s' ), false, $event_zone, (int) $user_id );
    } catch ( Exception $e ) {
        return sanitize_text_field( (string) $event->start_date );
    }
}

function iarf_notification_format_calendar_event_location( $event ) {
    $raw = ! empty( $event->location_type ) ? sanitize_key( (string) $event->location_type ) : '';
    if ( 'online' === $raw ) {
        return __( 'Online Event', 'iarf-network' );
    }

    $labels = [
        'physical' => __( 'Physical', 'iarf-network' ),
        'hybrid'   => __( 'Hybrid', 'iarf-network' ),
    ];
    $type = $labels[ $raw ] ?? ucfirst( sanitize_text_field( $raw ) );

    if ( ! empty( $event->country ) ) {
        return trim( $type . ' (' . sanitize_text_field( $event->country ) . ')' );
    }

    if ( ! empty( $event->location_detail ) ) {
        return trim( $type . ' - ' . sanitize_text_field( $event->location_detail ) );
    }

    return $type;
}

function iarf_notification_get_calendar_event_url( $event, $activity = null ) {
    if ( class_exists( 'IARF_Cal_Helpers' ) && method_exists( 'IARF_Cal_Helpers', 'get_event_url' ) ) {
        $event_url = IARF_Cal_Helpers::get_event_url( $event );
        if ( $event_url ) {
            return $event_url;
        }
    }

    if ( $activity && ! empty( $activity->primary_link ) ) {
        return $activity->primary_link;
    }

    return home_url( '/network/' );
}

function iarf_notification_get_calendar_event_image_url( $event ) {
    if ( ! empty( $event->image_url ) ) {
        return $event->image_url;
    }

    if ( ! empty( $event->image_id ) ) {
        $image = wp_get_attachment_image_src( (int) $event->image_id, 'large' );
        if ( $image && ! empty( $image[0] ) ) {
            return $image[0];
        }
    }

    return '';
}

function iarf_render_notification_calendar_event_card( $content, $activity = null, $recipient_id = 0 ) {
    $recipient_id = (int) $recipient_id;
    if ( $recipient_id <= 0 ) {
        return iarf_render_notification_calendar_event_card_text( $content, $activity, 0 );
    }

    return IARF_Mail_Locale::in_locale( $recipient_id, static function() use ( $content, $activity, $recipient_id ) {
        return iarf_render_notification_calendar_event_card_text( $content, $activity, $recipient_id );
    } );
}

/** The card's markup for one recipient (0 when unknown), in the mail locale that is active. */
function iarf_render_notification_calendar_event_card_text( $content, $activity, $recipient_id ) {
    $event = iarf_notification_get_calendar_event( $content );
    if ( ! $event ) {
        return '';
    }

    $title = ! empty( $event->title ) ? sanitize_text_field( $event->title ) : __( 'Event', 'iarf-network' );
    $url = esc_url( iarf_notification_get_calendar_event_url( $event, $activity ) );
    $date = iarf_notification_format_calendar_event_date( $event, $recipient_id );
    $date_label = esc_html( __( 'Date:', 'iarf-network' ) );
    $format_label = esc_html( __( 'Format:', 'iarf-network' ) );
    $event_badge = esc_html( __( 'Event', 'iarf-network' ) );
    $location = iarf_notification_format_calendar_event_location( $event );
    $image_url = iarf_notification_get_calendar_event_image_url( $event );
    $description = ! empty( $event->description )
        ? wp_trim_words( wp_strip_all_tags( $event->description ), 34, '...' )
        : '';

    $image_html = '';
    if ( $image_url ) {
        $image_html = "
            <a href='{$url}' style='display:block; text-decoration:none; line-height:0;'>
                <img src='" . esc_url( $image_url ) . "' alt='" . esc_attr( $title ) . "' style='width:100%; max-width:100%; height:auto; max-height:220px; object-fit:cover; display:block; border:0;' />
            </a>";
    }

    $date_html = $date ? "<div style='margin-top:7px; color:#374151; font-size:13px; line-height:1.45;'><strong>{$date_label}</strong> " . esc_html( $date ) . "</div>" : '';
    $location_html = $location ? "<div style='margin-top:3px; color:#374151; font-size:13px; line-height:1.45;'><strong>{$format_label}</strong> " . esc_html( $location ) . "</div>" : '';
    $description_html = $description ? "<div style='margin-top:10px; color:#4B5563; font-size:13px; line-height:1.5;'>" . esc_html( $description ) . "</div>" : '';

    return "
        <div class='iarf-email-event-card' style='margin:12px 0 16px; border:1px solid #E5E7EB; border-radius:10px; overflow:hidden; background:#ffffff;'>
            {$image_html}
            <div style='padding:14px 16px 16px;'>
                <div style='margin-bottom:7px;'>
                    <span style='display:inline-block; background:#DBEAFE; color:#1E40AF; padding:3px 8px; border-radius:999px; font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:0.4px;'>{$event_badge}</span>
                </div>
                <div style='font-size:16px; font-weight:700; line-height:1.35; margin:0;'>
                    <a href='{$url}' style='color:#111827; text-decoration:none;'>" . esc_html( $title ) . "</a>
                </div>
                {$date_html}
                {$location_html}
                {$description_html}
            </div>
        </div>";
}

/** Replace inert Mermaid blocks before HTML stripping can expose their source. */
function iarf_replace_notification_mermaid( $content, $replacement ) {
    $content = (string) $content;
    if ( false === stripos( $content, 'mermaid' ) ) return $content;

    $replace = static function() use ( $replacement ) {
        return "\n" . $replacement . "\n";
    };
    $has_class = static function( $markup, $wanted ) {
        if ( ! preg_match( '/^<[^>]+>/s', $markup, $opening ) ) return false;
        if ( ! preg_match( '/\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $opening[0], $attributes ) ) return false;
        $classes = preg_split( '/\s+/', strtolower( trim( $attributes[1] ?: ( $attributes[2] ?? '' ) ?: ( $attributes[3] ?? '' ) ) ) );
        return (bool) array_intersect( $wanted, $classes );
    };

    // Legacy shortcode and raw Markdown forms, before any shortcode expansion.
    $content = preg_replace_callback( '/\[iarf_mermaid\b[^\]]*\].*?\[\/iarf_mermaid\s*\]/is', $replace, $content ) ?? $content;
    $content = preg_replace_callback( '/^[ \t]*(`{3,}|~{3,})[ \t]*mermaid[ \t]*\R.*?^[ \t]*\1[ \t]*(?:\R|$)/ims', $replace, $content ) ?? $content;

    // The editor saves an inert figure; imported Markdown may only have a
    // language-mermaid code block. Replace outer containers first so each
    // diagram yields one placeholder. Ordinary figures/code stay untouched.
    foreach ( [ 'figure', 'pre', 'code' ] as $tag ) {
        $content = preg_replace_callback(
            '/<' . $tag . '\b[^>]*>.*?<\/' . $tag . '\s*>/is',
            static function( $match ) use ( $tag, $replace, $has_class ) {
                $is_diagram = $has_class( $match[0], [ 'iarf-mermaid', 'iarf-mermaid-source', 'language-mermaid', 'mermaid' ] );
                if ( ! $is_diagram && 'pre' === $tag && preg_match( '/<code\b[^>]*>/i', $match[0], $code ) ) {
                    $is_diagram = $has_class( $code[0], [ 'language-mermaid', 'mermaid' ] );
                }
                return $is_diagram ? $replace() : $match[0];
            },
            $content
        ) ?? $content;
    }
    return $content;
}

/** Email-only fallback. No client-side scripts or external rendering service. */
function iarf_prepare_notification_diagrams( $content, $activity_id = 0, $link = '' ) {
    $content = (string) $content;
    if ( false === stripos( $content, 'mermaid' ) ) return $content;

    if ( '' === $link ) {
        $root_id = (int) $activity_id;
        if ( $root_id > 0 && class_exists( 'BP_Activity_Activity' ) ) {
            $activity = new BP_Activity_Activity( $root_id );
            if ( 'activity_comment' === ( $activity->type ?? '' ) && ! empty( $activity->item_id ) ) {
                $root_id = (int) $activity->item_id;
            }
        }
        $link = home_url( $root_id > 0 ? '/network/activity/' . $root_id . '/' : '/network/' );
    }
    $placeholder = '<div class="iarf-email-diagram" style="margin:16px 0;padding:16px;border:1px solid #DBEAFE;border-radius:6px;background:#EFF6FF;">'
        . '<strong>' . esc_html( __( 'Diagram', 'iarf-network' ) ) . '</strong><br />'
        . '<a href="' . esc_url( $link ) . '" style="color:' . IARF_Email_Brand::accent_colour() . ';text-decoration:underline;">'
        . esc_html( __( 'View diagram online', 'iarf-network' ) ) . '</a></div>';
    return iarf_replace_notification_mermaid( $content, $placeholder );
}

function iarf_render_notification_activity_content( $content, $activity_id = 0, $activity = null, $recipient_id = 0 ) {
    if ( empty( $content ) ) {
        return '';
    }

    $content = iarf_prepare_notification_diagrams( stripslashes( (string) $content ), $activity_id );
    if ( ! iarf_notification_content_has_card_shortcode( $content ) ) {
        return $content;
    }

    $activity_obj = $activity;
    if ( ! $activity_obj && $activity_id && class_exists( 'BP_Activity_Activity' ) ) {
        $activity_obj = new BP_Activity_Activity( (int) $activity_id );
        if ( empty( $activity_obj->id ) ) {
            $activity_obj = null;
        }
    }

    if ( strpos( $content, '[iarf-cal-activity-card' ) !== false ) {
        $event_card = iarf_render_notification_calendar_event_card( $content, $activity_obj, $recipient_id );
        if ( $event_card !== '' ) {
            return $event_card;
        }
    }

    $rendered = apply_filters( 'bp_get_activity_content_body', $content, $activity_obj );
    if ( is_string( $rendered ) && trim( $rendered ) !== '' && $rendered !== $content ) {
        return iarf_prepare_notification_diagrams( $rendered, $activity_id );
    }

    if ( function_exists( 'do_shortcode' ) ) {
        $shortcode_rendered = do_shortcode( $content );
        if ( is_string( $shortcode_rendered ) && trim( $shortcode_rendered ) !== '' && $shortcode_rendered !== $content ) {
            return iarf_prepare_notification_diagrams( $shortcode_rendered, $activity_id );
        }
    }

    return $content;
}

/**
 * Shared Helper: Clean text content for subject lines and notification snippets.
 * Strips HTML, collapsed spaces, and removes raw card shortcodes.
 */
function iarf_clean_notification_snippet( $content ) {
    if ( empty( $content ) ) {
        return '';
    }

    if ( false !== stripos( (string) $content, 'mermaid' ) ) {
        $content = iarf_replace_notification_mermaid( $content, __( 'Diagram (view online)', 'iarf-network' ) );
    }
    $fallback_label = '';

    // Strip shortcodes first. Card-only content gets a friendly fallback instead
    // of leaking raw shortcode text into push/email snippets.
    $text_no_shortcodes = iarf_strip_notification_card_shortcodes( strip_shortcodes( $content ) );
    if ( empty( trim( wp_strip_all_tags( $text_no_shortcodes ) ) ) ) {
        $fallback_label = iarf_notification_card_shortcode_fallback_label( $content );

        if ( $fallback_label === __( 'a book recommendation', 'iarf-network' ) ) {
            return $fallback_label;
        }

        if ( $fallback_label ) {
            $rendered = iarf_render_notification_activity_content( $content );
            $rendered_text = trim( wp_strip_all_tags( iarf_strip_notification_card_shortcodes( strip_shortcodes( $rendered ) ) ) );
            if ( $rendered_text !== '' ) {
                $text_no_shortcodes = $rendered;
            } else {
                return $fallback_label;
            }
        }
    }

    return iarf_plain_text( $text_no_shortcodes );
}

/**
 * A paragraph linking the site's guide to the Network, or '' when the site has none.
 *
 * Callers pass the sentence already wrapped, written inside the
 * recipient's mail switch (TR-52b1); the sentence names the guide
 * through its `%s`, which becomes the linked "<organisation> Network guide".
 * With no switch active the link text stays English, as the frame's
 * other defaults do outside a switch.
 *
 * @param string $sentence Translated sentence with one `%s` for the linked guide name.
 * @return string
 */
function iarf_email_guide_paragraph( string $sentence ): string {
    $guide_url = function_exists( 'iarf_network_guide_page_url' ) ? iarf_network_guide_page_url() : '';
    if ( '' === $guide_url ) {
        return '';
    }
    $brand = iarf_email_effective_brand();
    $guide_name = IARF_Mail_Locale::in_mail_switch()
        ? sprintf( __( '%s Network guide', 'iarf-network' ), $brand['organisation_name'] )
        : sprintf( '%s Network guide', $brand['organisation_name'] );
    $link  = "<a href='" . esc_url( $guide_url ) . "' style='color:" . IARF_Email_Brand::accent_colour() . "; font-weight:bold;'>"
        . esc_html( $guide_name ) . '</a>';
    return '<p>' . sprintf( esc_html( $sentence ), $link ) . '</p>';
}

/**
 * Email 1: Sent immediately after registration (Pending Review)
 */
function iarf_send_pending_email( $user_id ) {
    $user = get_userdata( $user_id );
    if ( ! $user ) return false;

    // Written inside the send, under the new account's stored locale:
    // registration stores the sign-up language before this mail is
    // written (TR-52b1), and a retry reads the same stored locale.
    return iarf_account_email_delivery( 'account_registration', (int) $user_id, (int) $user_id, static function() use ( $user ) {
        return IARF_Mail_Locale::in_locale( (int) $user->ID, static function() use ( $user ) {
            $brand = iarf_email_effective_brand();
            $legal_name = esc_html( $brand['legal_name'] );
            $content = "
        <p style='font-size: 16px; margin-bottom: 20px;'>" . sprintf( __( 'Dear %s,', 'iarf-network' ), esc_html( $user->display_name ) ) . "</p>
        <p>" . sprintf( __( 'Thank you for registering with <strong>%s</strong>.', 'iarf-network' ), $legal_name ) . "</p>

        <div style='background-color:#F9FAFB; border-left: 4px solid #F59E0B; padding:15px; margin: 25px 0; color: #374151;'>
            <strong>" . esc_html( __( 'Status: Pending Review', 'iarf-network' ) ) . "</strong><br>
            <span style='font-size: 13px; color: #6B7280;'>" . esc_html( __( 'For security, every new account is reviewed before it is opened.', 'iarf-network' ) ) . "</span>
        </div>

        <p>" . esc_html( __( 'You may log in to check your registration status.', 'iarf-network' ) ) . ' ' . esc_html( __( 'Member profiles, activity, messages, notifications, groups, and private learning features will remain restricted until approval.', 'iarf-network' ) ) . "</p>
        <p>" . esc_html( __( 'We will notify you via email as soon as your account is active.', 'iarf-network' ) ) . "</p>
    " . iarf_email_guide_paragraph( __( 'While you wait, the %s shows how the Network works, one short video at a time.', 'iarf-network' ) ) . "
    ";

            return iarf_send_notification_email( [
                'to' => $user->user_email,
                'subject' => __( 'Registration Received', 'iarf-network' ),
                'display_title' => __( 'Registration received', 'iarf-network' ),
                'header_label' => __( 'Account', 'iarf-network' ),
                'preheader' => sprintf( __( 'Your %s registration is pending review.', 'iarf-network' ), $brand['organisation_name'] ),
                'content' => $content,
                'link' => home_url( '/network/' ),
                'button_text' => __( 'Check Registration Status', 'iarf-network' ),
                'context' => __( 'Registration Status', 'iarf-network' ),
                'target_user' => $user,
                'show_author_header' => false,
                'footer_link' => '',
                'footer_text' => $brand['organisation_name'],
                'footer_note' => sprintf( __( 'This is a transactional account email from %s.', 'iarf-network' ), $brand['organisation_name'] ),
                'stream' => 'account',
            ] );
        } );
    } );
}

/** Notify the site administrator only after a pending registration is complete. */
function iarf_send_registration_admin_email( $user_id ) {
    $user = get_userdata( $user_id );
    $email = get_option( 'admin_email' );
    if ( ! $user || ! is_string( $email ) || ! is_email( $email ) ) return false;
    $administrator = get_user_by( 'email', $email );
    $recipient_id = $administrator ? (int) $administrator->ID : 0;
    // Staff stay English (TR-52b1): the office is reached as staff, so
    // the notice is written under English even when the office account
    // has another locale of its own.
    return iarf_account_email_delivery( 'account_registration_admin', (int) $user_id, $recipient_id, static function() use ( $user, $email, $administrator ) {
        return IARF_Mail_Locale::in_locale( 0, static function() use ( $user, $email, $administrator ) {
            $brand = iarf_email_effective_brand();
            $content = '<p>' . esc_html( __( 'A new Network account has been created and is awaiting approval.', 'iarf-network' ) ) . '</p><p><strong>' . esc_html( __( 'Name:', 'iarf-network' ) ) . '</strong> ' . esc_html( $user->display_name ) . '<br><strong>' . esc_html( __( 'Username:', 'iarf-network' ) ) . '</strong> ' . esc_html( $user->user_login ) . '<br><strong>' . esc_html( __( 'Email:', 'iarf-network' ) ) . '</strong> ' . esc_html( $user->user_email ) . '</p><p>' . esc_html( __( 'Review the saved profile before approving or rejecting the account.', 'iarf-network' ) ) . '</p>';
            return iarf_send_notification_email( [
                'to' => $email,
                'subject' => __( 'New Network registration awaiting approval', 'iarf-network' ),
                'display_title' => __( 'Registration awaiting approval', 'iarf-network' ),
                'header_label' => __( 'Account review', 'iarf-network' ),
                'preheader' => __( 'A new account is ready for your review.', 'iarf-network' ),
                'author_name' => $brand['organisation_name'],
                'content' => $content,
                'link' => home_url( '/network/admin/users' ),
                'button_text' => __( 'Review pending accounts', 'iarf-network' ),
                'context' => __( 'Account Review', 'iarf-network' ),
                'target_user' => $administrator ?: null,
                'show_author_header' => false,
                'footer_link' => '',
                'footer_text' => $brand['organisation_name'],
                'footer_note' => __( 'This is a transactional account email for the site administrator.', 'iarf-network' ),
                'stream' => 'account',
            ] );
        } );
    } );
}

/**
 * Queues the administrator's notice of a new sign-up for each member who reviews sign-ups, so that the person signing up does
 * not wait for up to twenty mails. The site's own notice address has the notice already, so a reviewer who uses that address is
 * left out here.
 */
function iarf_send_sign_up_reviewer_emails( $user_id ): void {
    $site_email = strtolower( trim( (string) get_option( 'admin_email' ) ) );
    foreach ( IARF_Sign_Up_Reviewers::all() as $reviewer_id ) {
        $reviewer = get_userdata( $reviewer_id );
        if ( ! $reviewer ) continue;
        if ( '' !== $site_email && strtolower( trim( (string) $reviewer->user_email ) ) === $site_email ) continue;
        try {
            $queued = iarf_notification_schedule_action( 'iarf_send_sign_up_reviewer_email', [ (int) $user_id, (int) $reviewer_id ] );
        } catch ( Throwable $error ) {
            $queued = false;
        }
        if ( ! $queued ) {
            error_log( sprintf( 'iarf-network: sign-up reviewer mail could not be queued for user=%d reviewer=%d', (int) $user_id, (int) $reviewer_id ) );
        }
    }
}

/** One reviewer's copy of the administrator's notice: the applicant's name and address, in the reviewer's own language. */
function iarf_send_sign_up_reviewer_email( $user_id, $reviewer_id ): bool {
    $user = get_userdata( $user_id );
    $reviewer = get_userdata( $reviewer_id );
    if ( ! $user || ! $reviewer ) return false;

    return iarf_account_email_delivery( 'account_registration_reviewer', (int) $user_id, (int) $reviewer_id, static function() use ( $user, $reviewer ) {
        return IARF_Mail_Locale::in_locale( (int) $reviewer->ID, static function() use ( $user, $reviewer ) {
            $brand = iarf_email_effective_brand();
            $content = '<p>' . esc_html( __( 'A new Network account has been created and is awaiting approval.', 'iarf-network' ) ) . '</p><p><strong>' . esc_html( __( 'Name:', 'iarf-network' ) ) . '</strong> ' . esc_html( $user->display_name ) . '<br><strong>' . esc_html( __( 'Email:', 'iarf-network' ) ) . '</strong> ' . esc_html( $user->user_email ) . '</p><p>' . esc_html( __( 'Review the saved profile before approving or rejecting the account.', 'iarf-network' ) ) . '</p>';
            return iarf_send_notification_email( [
                'to' => $reviewer->user_email,
                'subject' => __( 'New Network registration awaiting approval', 'iarf-network' ),
                'display_title' => __( 'Registration awaiting approval', 'iarf-network' ),
                'header_label' => __( 'Account review', 'iarf-network' ),
                'preheader' => __( 'A new account is ready for your review.', 'iarf-network' ),
                'author_name' => $brand['organisation_name'],
                'content' => $content,
                'link' => home_url( '/network/sign-ups' ),
                'button_text' => __( 'Review pending accounts', 'iarf-network' ),
                'context' => __( 'Account Review', 'iarf-network' ),
                'target_user' => $reviewer,
                'show_author_header' => false,
                'footer_link' => '',
                'footer_text' => $brand['organisation_name'],
                'footer_note' => __( 'You receive this because you review sign-ups on this site.', 'iarf-network' ),
                'stream' => 'account',
            ] );
        } );
    } );
}

/** One paragraph naming the groups the member was joined to at approval, each with its link; nothing when there are none. */
function iarf_approval_groups_paragraph( int $user_id ): string {
    if ( ! class_exists( 'IARF_New_Member_Groups' ) ) return '';
    $links = [];
    foreach ( IARF_New_Member_Groups::joined_at_approval( $user_id ) as $group ) {
        $links[] = '<a href="' . esc_url( home_url( $group['link'] ) ) . '">' . esc_html( $group['name'] ) . '</a>';
    }
    if ( [] === $links ) return '';
    /* translators: %s: names of one or more groups. */
    return '<p>' . sprintf( __( 'You are already a member of %s.', 'iarf-network' ), wp_sprintf( '%l', $links ) ) . '</p>';
}

/** Email sent when an administrator approves an account. */
function iarf_send_approval_welcome_email( $user_id ) {
    $user = get_userdata( $user_id );
    if ( ! $user ) return false;

    // Written inside the send, under the member's stored locale.
    return iarf_account_email_delivery( 'account_approved', (int) $user_id, (int) $user_id, static function() use ( $user ) {
        return IARF_Mail_Locale::in_locale( (int) $user->ID, static function() use ( $user ) {
            $brand = iarf_email_effective_brand();
            $network_url = home_url( '/network/' );
            $subject = sprintf( __( 'Welcome to %s', 'iarf-network' ), $brand['organisation_name'] );

            $content = "
        <p style='font-size: 16px; margin-bottom: 20px;'>" . sprintf( __( 'Dear %s,', 'iarf-network' ), esc_html( $user->display_name ) ) . "</p>
        <p>" . __( 'We are pleased to inform you that your account has been <strong>approved</strong>.', 'iarf-network' ) . ' ' . __( 'You now have full access to the network.', 'iarf-network' ) . "</p>

        " . ( '' === iarf_network_approval_intro() ? '' : '<p>' . esc_html( iarf_network_approval_intro() ) . '</p>' ) . "
    " . iarf_email_guide_paragraph( iarf_network_approval_guide_sentence() ) . "
        " . iarf_approval_groups_paragraph( (int) $user->ID ) . "
        <p>" . esc_html( __( 'When you sign in, add a photo and a few words about yourself to your profile, so that other members know who they are meeting.', 'iarf-network' ) ) . "</p>
        <p style='font-size: 14px; color: #4B5563;'>" . esc_html( __( 'We are glad to have you with us.', 'iarf-network' ) ) . "</p>
    ";

            return iarf_send_notification_email( [
                'to' => $user->user_email,
                'subject' => $subject,
                'display_title' => $subject,
                'header_label' => __( 'Account', 'iarf-network' ),
                'preheader' => sprintf( __( 'Your %s account is active.', 'iarf-network' ), $brand['organisation_name'] ),
                'content' => $content,
                'link' => $network_url,
                'button_text' => __( 'Enter Network', 'iarf-network' ),
                'context' => __( 'Account Active', 'iarf-network' ),
                'target_user' => $user,
                'show_author_header' => false,
                'footer_link' => '',
                'footer_text' => $brand['organisation_name'],
                'footer_note' => sprintf( __( 'This is a transactional account email from %s.', 'iarf-network' ), $brand['organisation_name'] ),
                'stream' => 'account',
            ] );
        } );
    } );
}

/**
 * Tells a member that the account has been suspended, with the reason as plain text and whom to write to. It is sent once the
 * suspension is saved, and it is the one mail a suspended member still gets. Returns whether the transport accepted it.
 */
function iarf_send_account_suspension_email( int $user_id, string $reason ): bool {
    $user = get_userdata( $user_id );
    if ( ! $user ) return false;

    return IARF_Mail_Locale::in_locale( (int) $user->ID, static function() use ( $user, $reason ) {
        $brand = iarf_email_effective_brand();
        $contact = iarf_account_support_contact()['email'] ?? (string) $brand['support_email'];
        $subject = __( 'Your account has been suspended', 'iarf-network' );

        $content = "
        <p>" . sprintf( __( 'Dear %s,', 'iarf-network' ), esc_html( $user->display_name ) ) . "</p>
        <p>" . esc_html( __( 'Your account has been suspended. You have been signed out on every device, and you cannot sign in until the suspension is lifted.', 'iarf-network' ) ) . "</p>
        <p><strong>" . esc_html( __( 'Reason:', 'iarf-network' ) ) . "</strong><br>" . nl2br( esc_html( $reason ) ) . "</p>
        <p>" . sprintf(
            /* translators: %s: an e-mail address. */
            esc_html( __( 'If you have questions, please write to %s.', 'iarf-network' ) ),
            esc_html( $contact )
        ) . "</p>
    ";

        return iarf_send_notification_email( [
            'to' => $user->user_email,
            'subject' => $subject,
            'display_title' => $subject,
            'header_label' => __( 'Account', 'iarf-network' ),
            'preheader' => __( 'Your account has been suspended.', 'iarf-network' ),
            'content' => $content,
            'link' => '',
            'button_text' => '',
            'context' => __( 'Account Suspended', 'iarf-network' ),
            'target_user' => $user,
            'show_author_header' => false,
            'footer_link' => '',
            'footer_text' => $brand['organisation_name'],
            'footer_note' => sprintf( __( 'This is a transactional account email from %s.', 'iarf-network' ), $brand['organisation_name'] ),
            'stream' => 'account',
            // Lets this one mail past the gate that holds back mail to a suspended member.
            'metadata' => [ IARF_Account_Suspension::NOTICE_MARKER => true ],
        ] );
    } );
}

function iarf_enrich_email_content( $activity_id, $content ) {
    // 1. Get Topic
    $topic = bp_activity_get_meta( $activity_id, 'iarf_topic_title', true );
    $prefix = '';
    if ( ! empty( $topic ) ) {
        /* translators: %s: the topic title, as written by members. */
        $prefix = "<div style='margin-bottom: 16px;'><span style='background:#DBEAFE; color:#1E40AF; padding: 4px 8px; font-weight: 600; font-size: 11px; text-transform: uppercase; border-radius: 4px; letter-spacing: 0.5px;'>" . esc_html( sprintf( IARF_Mail_Locale::in_mail_switch() ? __( 'Topic: %s', 'iarf-network' ) : 'Topic: %s', $topic ) ) . "</span></div>";
    }

    $content = iarf_render_notification_activity_content( $content, $activity_id );

    // Process inline images inside content into galleries
    $content = iarf_process_inline_images_into_galleries( $content );
    $content = iarf_mark_email_attachment_images( $content );

    // 2. Get Attachments
    $attachments = iarf_get_activity_attachments( $activity_id );
    $media_html = '';
    $files_html = '';
    
    if ( ! empty( $attachments ) && is_array( $attachments ) ) {
        $image_attachments = [];
        foreach ( $attachments as $att ) {
            $url = esc_url( $att['url'] );
            $name = esc_html( $att['name'] );
            $type = isset($att['type']) ? $att['type'] : '';

            if ( strpos($type, 'image') !== false ) {
                $image_attachments[] = [
                    'url' => $url,
                    'name' => $name,
                    'attachment_id' => (int) ( $att['attachment_id'] ?? 0 ),
                ];
            } elseif ( strpos($type, 'video') !== false ) {
                // Sleek Video Placeholder (Replaces emoji)
                $media_html .= "
                <div style='margin-top: 16px;'>
                    <a href='{$url}' target='_blank' style='text-decoration:none; display:block;'>
                        <div style='background: #F3F4F6; border: 1px solid #E5E7EB; color: #374151; padding: 20px; border-radius: 8px; text-align: center;'>
                            <span style='display:inline-block; background:#DBEAFE; color:#1E40AF; border-radius:999px; padding:4px 10px; font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:0.4px;'>" . esc_html( IARF_Mail_Locale::in_mail_switch() ? __( 'Video', 'iarf-network' ) : 'Video' ) . "</span>
                            <div style='font-weight:bold; margin-top: 12px; font-size: 14px;'>" . esc_html( IARF_Mail_Locale::in_mail_switch() ? __( 'Video attached', 'iarf-network' ) : 'Video attached' ) . "</div>
                            <div style='font-size: 12px; color: #6B7280; margin-top: 4px;'>{$name}</div>
                        </div>
                    </a>
                </div>";
            } else {
                // Standard File
                $file_label = IARF_Mail_Locale::in_mail_switch() ? __( 'File', 'iarf-network' ) : 'File';
                if (strpos($type, 'pdf') !== false) $file_label = 'PDF';
                $files_html .= "<li style='margin-bottom: 8px;'>
                    <a href='{$url}' style='text-decoration: none; color: #4B5563; font-size: 13px; display: block; background: #F3F4F6; padding: 8px 12px; border-radius: 6px;'>
                        <span style='display:inline-block; margin-right: 8px; font-size: 11px; font-weight: 700; text-transform: uppercase; color: #6B7280; vertical-align:middle;'>{$file_label}</span>
                        <span style='font-weight: 500; vertical-align:middle;'>{$name}</span>
                    </a>
                </li>";
            }
        }
        
        if ( ! empty( $image_attachments ) ) {
            $media_html = iarf_build_email_image_gallery( $image_attachments ) . $media_html;
        }
        
        if ( ! empty( $files_html ) ) {
            $files_html = "<ul style='margin: 20px 0 0 0; padding-left: 0; list-style: none;'>{$files_html}</ul>";
        }
    }

    // Wrap main content to ensure images inside posts are also responsive
    $wrapper = "<div class='iarf-email-content' style='font-size: 15px; color: #374151; line-height: 1.6;'>
        {$prefix}
        {$content}
        {$media_html}
        {$files_html}
    </div>";

    return $wrapper;
}

/**
 * Helper to build a clean HTML block for conversation history
 * Used by Chat and Activity notifications.
 */
function iarf_build_conversation_history_html( $items, $recipient_id = null ) {
    if ( empty( $items ) ) return '';

    $html = "<div style='margin-top: 40px; border-top: 1px solid #E5E7EB; padding-top: 20px;'>";
    $html .= "<h4 style='font-size: 12px; color: #6B7280; text-transform: uppercase; margin: 0 0 20px 0; letter-spacing: 1px; font-weight:bold;'>" . esc_html( IARF_Mail_Locale::in_mail_switch() ? __( 'Full conversation history', 'iarf-network' ) : 'Full conversation history' ) . "</h4>";
    
    foreach ( $items as $item ) {
        // Different styling for Root Post vs Comments
        $is_root = isset($item['is_root']) && $item['is_root'];
        $is_new  = isset($item['is_new']) && $item['is_new'];
        
        $bg_color = $is_new ? '#EFF6FF' : ($is_root ? '#FFFFFF' : '#F9FAFB');
        $border_style = $is_root ? 'border-bottom: 2px solid #E5E7EB; padding-bottom: 15px; margin-bottom: 15px;' : 'border-left: 3px solid #D1D5DB; padding-left: 15px; margin-bottom: 15px;';
        
        if ( $is_new ) {
            $border_style = 'border-left: 4px solid ' . IARF_Email_Brand::accent_colour() . '; padding-left: 15px; margin-bottom: 15px; background-color: #F9FAFB; padding-top:10px; padding-bottom:10px;';
        }

        $name_color = '#111827';

        // Fix for text merging: Allow paragraph, list, image, and layout/gallery tags
        $allowed_tags = '<p><br><strong><em><a><ul><ol><li><img><table><tr><td><div><span>';
        $activity_id = isset($item['id']) ? (int) $item['id'] : 0;
        $is_card_content = iarf_notification_content_has_card_shortcode( $item['content'] );
        // Chat history IDs are not activity IDs. Use an activity deep link
        // only when the caller explicitly marks this as an activity item.
        $history_content = iarf_prepare_notification_diagrams( $item['content'], ! empty( $item['activity_type'] ) ? $activity_id : 0 );
        $content = iarf_render_notification_activity_content( $history_content, $activity_id );
        $content = strip_tags( $content, $allowed_tags );
        
        // Ensure standard text formatting logic
        if ( ! $is_card_content ) {
            $content = wpautop( $content );
        }

        // Group inline images inside the history item content
        if ( ! $is_card_content ) {
            $content = iarf_process_inline_images_into_galleries( $content );
            $content = preg_replace( '/<img\b[^>]*>/i', "<span style='display:block; font-size:12px; color:#6B7280; margin:8px 0;'>" . esc_html( IARF_Mail_Locale::in_mail_switch() ? __( 'Image available in the app.', 'iarf-network' ) : 'Image available in the app.' ) . "</span>", $content );
        }

        // Style remaining Single Images in History: Keep them scaled down to fit nicely in email layout
        if ( ! $is_card_content ) {
            $content = preg_replace('/<img\s+([^>]*?)style=["\'][^"\']*?["\']/i', '<img $1', $content);
            $content = preg_replace('/<img\s+/i', '<img style="max-width: 300px; max-height: 300px; border-radius: 6px; margin: 10px 0; display: block; height: auto;" ', $content);
        }

        // Fetch and process attachments for history items
        $attachments_html = '';
        if ( $activity_id > 0 ) {
            $attachments = iarf_get_activity_attachments( $activity_id );
            if ( ! empty( $attachments ) && is_array( $attachments ) ) {
                $image_attachments = [];
                $other_attachments_html = '';
                foreach ( $attachments as $att ) {
                    $url = esc_url( $att['url'] );
                    $name = esc_html( $att['name'] );
                    $type = isset($att['type']) ? $att['type'] : '';

                    if ( strpos($type, 'image') !== false ) {
                        $image_attachments[] = [
                            'url' => $url,
                            'name' => $name,
                            'attachment_id' => (int) ( $att['attachment_id'] ?? 0 ),
                        ];
                    } elseif ( strpos($type, 'video') !== false ) {
                        $other_attachments_html .= "
                        <div style='margin-top: 8px;'>
                            <a href='{$url}' target='_blank' style='text-decoration:none; display:inline-block;'>
                                <div style='background: #F3F4F6; border: 1px solid #E5E7EB; color: #374151; padding: 6px 12px; border-radius: 4px; font-size: 11px;'>
                                    <span style='display:inline-block; background:#DBEAFE; color:#1E40AF; border-radius:999px; padding:1px 5px; font-size:9px; font-weight:700; text-transform:uppercase; margin-right:6px;'>" . esc_html( IARF_Mail_Locale::in_mail_switch() ? __( 'Video', 'iarf-network' ) : 'Video' ) . "</span>
                                    <span style='font-weight: 500;'>{$name}</span>
                                </div>
                            </a>
                        </div>";
                    } else {
                        $file_label = IARF_Mail_Locale::in_mail_switch() ? __( 'File', 'iarf-network' ) : 'File';
                        if (strpos($type, 'pdf') !== false) $file_label = 'PDF';
                        $other_attachments_html .= "
                        <div style='margin-top: 8px;'>
                            <a href='{$url}' style='text-decoration: none; color: #4B5563; font-size: 11px; display: inline-block; background: #F3F4F6; padding: 6px 10px; border-radius: 4px;'>
                                <span style='display:inline-block; margin-right: 6px; font-size: 9px; font-weight: 700; text-transform: uppercase; color: #6B7280; vertical-align:middle;'>{$file_label}</span>
                                <span style='font-weight: 500; vertical-align:middle;'>{$name}</span>
                            </a>
                        </div>";
                    }
                }
                
                if ( ! empty( $image_attachments ) ) {
                    $attachments_html .= "<div style='font-size:12px; color:#6B7280; margin-top:8px;'>" . esc_html( IARF_Mail_Locale::in_mail_switch() ? __( 'Images from earlier messages are available in the app.', 'iarf-network' ) : 'Images from earlier messages are available in the app.' ) . "</div>";
                }
                if ( ! empty( $other_attachments_html ) ) {
                    $attachments_html .= $other_attachments_html;
                }
            }
        }
        
        // Only activity callers supply this marker. Chat message IDs are not activity IDs.
        if ( null !== $recipient_id && 'activity_share' === ( $item['activity_type'] ?? '' ) ) {
            $shared_payload = iarf_shared_post_notification_payload( new BP_Activity_Activity( $activity_id ), (int) $recipient_id );
            $content = $shared_payload['html'];
            $attachments_html = ''; // The shared-post renderer includes authorized attachments.
        }

        $html .= "
        <div style='{$border_style}'>
            <div style='font-size: 12px; font-weight: bold; color: {$name_color}; margin-bottom: 4px;'>
                {$item['name']} <span style='font-weight: normal; color: #4B5563; font-size: 12px;'>&bull; {$item['date']}</span>
            </div>
            <div class='history-content' style='font-size: 14px; color: #374151; line-height: 1.5;'>
                {$content}
                {$attachments_html}
            </div>
        </div>";
    }

    $html .= "</div>";
    
    // Inline CSS injection to ensure paragraphs in history don't collapse
    $html = str_replace('<p>', '<p style="margin: 0 0 10px 0;">', $html);

    return $html;
}

// Simple HTML Template Wrapper
function iarf_get_email_template( $args ) {
    $args = wp_parse_args( $args, [
        'title'        => '',
        'preheader'    => '',
        'header_label' => IARF_Mail_Locale::in_mail_switch() ? __( 'Network Update', 'iarf-network' ) : 'Network Update',
        'content'      => '',
        'after_title'  => '',
        'footer_link'  => '',
        'footer_text'  => IARF_Mail_Locale::in_mail_switch() ? __( 'Manage Notification Settings', 'iarf-network' ) : 'Manage Notification Settings',
        'footer_note'  => IARF_Mail_Locale::in_mail_switch() ? __( 'You received this email based on your notification settings.', 'iarf-network' ) : 'You received this email based on your notification settings.',
    ] );
    $bg_color = '#F3F4F6'; // Lighter gray
    $container_bg = '#ffffff';
    $text_color = '#1F2937'; // Dark gray/black
    $primary_color = IARF_Email_Brand::accent_colour();
    $link_color = IARF_Email_Brand::accent_colour();
    $title = esc_html( wp_strip_all_tags( (string) $args['title'] ) );
    $preheader = esc_html( wp_strip_all_tags( (string) $args['preheader'] ) );
    $header_label = esc_html( wp_strip_all_tags( (string) $args['header_label'] ) );
    // Content is intentionally an HTML slot. Each notification renderer must
    // escape dynamic values before passing its already-composed markup here.
    $content = iarf_prepare_notification_diagrams( (string) $args['content'], 0, (string) ( $args['link'] ?? '' ) );
    $footer_link = esc_url( (string) $args['footer_link'] );
    $footer_text = esc_html( wp_strip_all_tags( (string) $args['footer_text'] ) );
    $footer_note = esc_html( wp_strip_all_tags( (string) $args['footer_note'] ) );
    $language = esc_attr( get_bloginfo( 'language' ) ?: 'en' );
    // Mail is written under the recipient's mail locale, so the
    // document language follows the mail stack, not the site's or the
    // signed-in user's. WordPress may refuse the matching switch
    // (to en_US, when the request already determines en_US), which the
    // stack still covers. The special case is de_DE_formal, whose tag
    // is de-DE (the appearance runtime's rule), never de-DE-formal.
    $mail_locale = IARF_Mail_Locale::active_locale();
    if ( null !== $mail_locale ) {
        if ( 'de_DE_formal' === $mail_locale ) {
            $language = 'de-DE';
        } elseif ( function_exists( 'iarf_locale_html_lang_v1' ) && '' !== $mail_locale ) {
            $language = esc_attr( iarf_locale_html_lang_v1( $mail_locale ) );
        } elseif ( '' !== $mail_locale ) {
            $language = esc_attr( str_replace( '_', '-', $mail_locale ) );
        }
    } elseif ( function_exists( 'is_locale_switched' ) && is_locale_switched() && function_exists( 'get_locale' ) ) {
        $switched_locale = (string) get_locale();
        if ( 'de_DE_formal' === $switched_locale ) {
            $language = 'de-DE';
        } elseif ( function_exists( 'iarf_locale_html_lang_v1' ) && '' !== $switched_locale ) {
            $language = esc_attr( iarf_locale_html_lang_v1( $switched_locale ) );
        } elseif ( '' !== $switched_locale ) {
            $language = esc_attr( str_replace( '_', '-', $switched_locale ) );
        }
    }
    if ( 'de-DE-formal' === $language ) $language = 'de-DE';
    $brand = iarf_email_effective_brand();
    $brand_name = esc_html( $brand['organisation_name'] );
    $postal_address = trim( (string) $brand['postal_address'] );
    $year = function_exists( 'wp_date' ) ? wp_date( 'Y' ) : gmdate( 'Y' );
    $preheader_html = $preheader
        ? "<div style='display:none; max-height:0; overflow:hidden; opacity:0; color:transparent; mso-hide:all;'>{$preheader}</div>"
        : '';
    $footer_action = $footer_link
        ? "<a href='{$footer_link}' style='color: #6B7280; text-decoration: underline;'>{$footer_text}</a>"
        : $footer_text;
    $footer_note_html = $footer_note ? $footer_note . '<br/>' : '';
    if ( '' !== $postal_address ) {
        $footer_note_html .= nl2br( esc_html( $postal_address ) ) . '<br/>';
    }
    
    $logo_url = trim( (string) $brand['logo_url'] );
    if ( '' === $logo_url ) {
        $logo_id = get_theme_mod( 'custom_logo' );
        if ( $logo_id ) {
            $image = wp_get_attachment_image_src( $logo_id, 'full' );
            if ( $image ) $logo_url = (string) $image[0];
        }
    }
    $logo_html = '';
    if ( '' !== $logo_url ) {
        $logo_url = esc_url( $logo_url );
        if ( '' !== $logo_url ) $logo_html = "<img src='{$logo_url}' alt='{$brand_name}' style='max-height: 32px; width: auto; display: block; border: 0;'>";
    }
    if ( '' === $logo_html ) {
        $logo_html = "<span style='font-size: 18px; font-weight: bold; color: {$primary_color};'>{$brand_name}</span>";
    }
    
    return "
    <!DOCTYPE html>
    <html lang='{$language}'>
    <head>
        <meta charset='UTF-8'>
        <meta name='viewport' content='width=device-width, initial-scale=1.0'>
        <meta name='format-detection' content='telephone=no,date=no,address=no,email=no'>
        <title>{$title}</title>
        <style>
            body { margin: 0; padding: 0; width: 100% !important; -webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%; }
            img { border: 0; outline: none; text-decoration: none; display: block; max-width: 100%; height: auto; }
            a { color: {$link_color}; text-decoration: none; font-weight: 600; }
            a:hover { text-decoration: underline; }
            @media only screen and (max-width: 640px) {
                .iarf-email-outer { padding: 16px 8px !important; }
                .iarf-email-header { padding: 20px !important; }
                .iarf-email-body { padding: 24px 18px !important; }
            }
        </style>
    </head>
    <body style='margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, \"Segoe UI\", Roboto, Helvetica, Arial, sans-serif; background-color: {$bg_color}; color: {$text_color}; line-height: 1.6;'>
        {$preheader_html}
        
        <!-- Wrapper -->
        <table role='presentation' width='100%' cellpadding='0' cellspacing='0' border='0' style='width:100%; background-color: {$bg_color};'>
            <tr>
                <td class='iarf-email-outer' align='center' style='padding: 40px 15px;'>
                    
                    <!-- Container -->
                    <table role='presentation' width='600' cellpadding='0' cellspacing='0' border='0' style='max-width: 600px; width: 100%; background-color: {$container_bg}; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03);'>
                        
                        <!-- Header -->
                        <tr>
                            <td class='iarf-email-header' style='padding: 24px 32px; border-bottom: 1px solid #E5E7EB; background-color: #ffffff;'>
                                <table role='presentation' width='100%' cellpadding='0' cellspacing='0' border='0'>
                                    <tr>
                                        <td align='left'>
                                            {$logo_html}
                                        </td>
                                        <td align='right' style='font-size: 12px; color: #4B5563; font-weight: 500;'>
                                            {$header_label}
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>

                        <!-- Body -->
                        <tr>
                            <td class='iarf-email-body' style='padding: 32px; color: {$text_color}; font-size: 15px;'>
                                <h2 style='margin-top: 0; margin-bottom: 16px; color: #111827; font-size: 20px; font-weight: 700; line-height: 1.3;'>{$title}</h2>
                                {$args['after_title']}
                                {$content}
                            </td>
                        </tr>

                        <!-- Footer -->
                        <tr>
                            <td style='background-color: #F9FAFB; padding: 24px; text-align: center; border-top: 1px solid #E5E7EB;'>
                                <p style='margin: 0; font-size: 12px; color: #6B7280;'>
                                    {$footer_note_html}
                                    {$footer_action}
                                </p>
                            </td>
                        </tr>
                    </table>
                    <!-- End Container -->

                    <div style='padding-top: 20px; text-align: center; font-size: 12px; color: #4B5563;'>
                        &copy; {$year} {$brand_name}
                    </div>

                </td>
            </tr>
        </table>
    </body>
    </html>
    ";
}

function iarf_build_html_email_reply_tip() {
    return "
        <div class='iarf-email-reply-tip' style='margin-top:24px; padding:12px 16px; background-color:#F0F9FF; border-left:4px solid #3B82F6; color:#1E3A8A; font-size:13px; border-radius:4px; line-height:1.5;'>
            <strong>" . esc_html( IARF_Mail_Locale::in_mail_switch() ? __( 'Tip:', 'iarf-network' ) : 'Tip:' ) . "</strong> " . esc_html( IARF_Mail_Locale::in_mail_switch() ? __( 'You can reply directly to this email to post your response in the app.', 'iarf-network' ) : 'You can reply directly to this email to post your response in the app.' ) . "
        </div>";
}

/**
 * Who reads a reply sent by email to an activity notification.
 *
 * A reply to an activity email is posted in the thread, not sent to the
 * person whose words the email shows. A member may read the email as a
 * personal one from that person, so the notice above the post and the name
 * on the Reply-To address say where a reply goes.
 *
 * The result holds data only; the words are written when the email is,
 * inside the recipient's mail switch.
 *
 * @param object|int $activity    The activity the reply address is issued for.
 * @param int        $author_id   Whose words the email shows (0 when nobody's).
 * @param string     $author_name Their display name.
 * @return array{group_name:string,member_count:int,author_id:int,author_name:string}
 */
function iarf_email_reply_audience( $activity, int $author_id, string $author_name ): array {
    $group_name = '';
    $member_count = 0;
    $scope = function_exists( 'iarf_notification_activity_scope' ) ? iarf_notification_activity_scope( $activity ) : [];
    $group_id = (int) ( $scope['group_id'] ?? 0 );
    $group = $group_id > 0 && function_exists( 'groups_get_group' ) ? groups_get_group( [ 'group_id' => $group_id ] ) : null;
    if ( is_object( $group ) && ! empty( $group->name ) ) {
        // BuddyPress keeps group names through kses, so "Art & Peace" is
        // stored as "Art &amp; Peace": decode once here, and each output
        // escapes for its own context (the notice) or needs plain text
        // (the Reply-To name).
        $group_name = html_entity_decode( (string) $group->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $member_count = (int) ( $group->total_member_count ?? 0 );
        if ( $member_count <= 0 && function_exists( 'groups_get_total_member_count' ) ) {
            $member_count = (int) groups_get_total_member_count( $group_id );
        }
    }
    return iarf_email_reply_audience_for_group( $group_name, $member_count, $author_id, $author_name );
}

/**
 * The reply audience from known values. An empty group name means a post
 * outside any group, read by the Network's members.
 *
 * @return array{group_name:string,member_count:int,author_id:int,author_name:string}
 */
function iarf_email_reply_audience_for_group( string $group_name, int $member_count, int $author_id, string $author_name ): array {
    $group_name = trim( $group_name );
    return [
        'group_name'   => $group_name,
        'member_count' => '' === $group_name ? 0 : max( 0, $member_count ),
        'author_id'    => max( 0, $author_id ),
        'author_name'  => trim( $author_name ),
    ];
}

/** True when the audience names a group and how many people are in it. */
function iarf_email_reply_audience_is_group( array $audience ): bool {
    return '' !== (string) ( $audience['group_name'] ?? '' ) && (int) ( $audience['member_count'] ?? 0 ) > 0;
}

/**
 * The notice at the top of an activity email that has a reply address: where
 * a reply goes and how to write to the author alone. Written in the active
 * mail locale; English outside a mail switch, as the frame's other words.
 */
function iarf_build_html_email_reply_notice( array $audience ): string {
    $translate = IARF_Mail_Locale::in_mail_switch();
    $count = (int) ( $audience['member_count'] ?? 0 );
    if ( iarf_email_reply_audience_is_group( $audience ) ) {
        $single = 'If you reply to this email, your reply is posted in “%2$s”, where %1$d member can read it.';
        $plural = 'If you reply to this email, your reply is posted in “%2$s”, where all %1$d members can read it.';
        /* translators: 1: number of group members, 2: group name. */
        $pattern = $translate ? _n( 'If you reply to this email, your reply is posted in “%2$s”, where %1$d member can read it.', 'If you reply to this email, your reply is posted in “%2$s”, where all %1$d members can read it.', $count, 'iarf-network' ) : ( 1 === $count ? $single : $plural );
        $where = sprintf(
            esc_html( $pattern ),
            $count,
            '<strong>' . esc_html( (string) $audience['group_name'] ) . '</strong>'
        );
    } else {
        $where = esc_html( $translate
            ? __( 'If you reply to this email, your reply is posted on the Network, where other members can read it.', 'iarf-network' )
            : 'If you reply to this email, your reply is posted on the Network, where other members can read it.' );
    }

    $private = '';
    $author_id = (int) ( $audience['author_id'] ?? 0 );
    $author_name = (string) ( $audience['author_name'] ?? '' );
    if ( $author_id > 0 && '' !== $author_name ) {
        $sentence = 'To write only to %s, <link>send a private message</link>.';
        if ( $translate ) {
            /* translators: %s: the name of the person whose post or reply this email shows. Keep <link> and </link> around the words that open a private message to them. */
            $sentence = __( 'To write only to %s, <link>send a private message</link>.', 'iarf-network' );
        }
        $url = home_url( '/network/messages?new_to=' . $author_id );
        $private = ' ' . iarf_email_link_tags(
            sprintf( esc_html( $sentence ), esc_html( $author_name ) ),
            $url,
            'color:#78350F; text-decoration:underline; font-weight:600;'
        );
    }

    return "<p class='iarf-email-reply-notice' style='margin:0 0 20px; padding:10px 14px; border-left:3px solid #B45309; background-color:#FFFBEB; color:#78350F; font-size:13px; line-height:1.5;'>"
        . $where . $private
        . '</p>';
}

/**
 * Turns `<link>…</link>` in an already escaped sentence into a link. A
 * translation that lost the tags keeps its words without one.
 */
function iarf_email_link_tags( string $escaped, string $url, string $style = '' ): string {
    $open = "<a href='" . esc_url( $url ) . "'" . ( '' !== $style ? " style='" . esc_attr( $style ) . "'" : '' ) . '>';
    if ( 1 !== substr_count( $escaped, '&lt;link&gt;' ) || 1 !== substr_count( $escaped, '&lt;/link&gt;' ) ) {
        return str_replace( [ '&lt;link&gt;', '&lt;/link&gt;' ], '', $escaped );
    }
    return str_replace( [ '&lt;link&gt;', '&lt;/link&gt;' ], [ $open, '</a>' ], $escaped );
}

/**
 * The reply address with the group as its name, which mail clients show in
 * the To field of the member's reply: "Garden Committee
 * (all 12 members)". Outside a group, or when the address already has a
 * name, it is returned as it was.
 *
 * The name keeps to what the delivery kernel accepts (no angle brackets, at
 * most 160 bytes) and to how WordPress mail parses it: it splits Reply-To on
 * commas, so a comma in a group name would break the address.
 */
function iarf_email_reply_to_for_audience( string $reply_to, array $audience ): string {
    $reply_to = trim( $reply_to );
    if ( '' === $reply_to || false !== strpos( $reply_to, '<' ) || ! iarf_email_reply_audience_is_group( $audience ) ) {
        return $reply_to;
    }
    $clean = static function( string $value ): string {
        $value = preg_replace( '/[\x00-\x1f\x7f<>,;"\\\\]+/u', ' ', $value ) ?? '';
        return trim( preg_replace( '/\s+/u', ' ', $value ) ?? '' );
    };
    $count = (int) $audience['member_count'];
    $single = '%2$s (%1$d member)';
    $plural = '%2$s (all %1$d members)';
    /* translators: The name a member's mail program shows for the address their email reply goes to. 1: number of group members, 2: group name. */
    $pattern = IARF_Mail_Locale::in_mail_switch() ? _n( '%2$s (%1$d member)', '%2$s (all %1$d members)', $count, 'iarf-network' ) : ( 1 === $count ? $single : $plural );
    $group_name = $clean( (string) $audience['group_name'] );
    $budget = 150 - strlen( $clean( sprintf( $pattern, $count, '' ) ) );
    if ( $budget < 12 || '' === $group_name ) return $reply_to;
    if ( strlen( $group_name ) > $budget ) {
        $group_name = rtrim( function_exists( 'mb_strcut' ) ? mb_strcut( $group_name, 0, $budget - 3, 'UTF-8' ) : substr( $group_name, 0, $budget - 3 ) ) . '…';
    }
    $name = $clean( sprintf( $pattern, $count, $group_name ) );
    if ( '' === $name || strlen( $name ) > 160 ) return $reply_to;
    return $name . ' <' . $reply_to . '>';
}

function iarf_build_html_email_cta_row( $link, $button_text, $secondary_button = [] ) {
    $has_primary = ! empty( $link ) && ! empty( $button_text );
    $has_secondary = ! empty( $secondary_button['link'] ) && ! empty( $secondary_button['text'] );
    if ( ! $has_primary && ! $has_secondary ) return '';

    $primary_btn_html = '';
    if ( $has_primary ) {
        $primary_btn_html = "
            <a href='" . esc_url( $link ) . "' style='background-color: " . IARF_Email_Brand::accent_colour() . "; color: #ffffff; padding: 12px 32px; text-decoration: none; border-radius: 4px; font-weight: 600; font-size: 14px; display: inline-block; margin: 4px; mso-padding-alt: 0;'>
                <!--[if mso]><i style='letter-spacing: 25px; mso-font-width: -100%; mso-text-raise: 30pt;'>&nbsp;</i><![endif]-->
                <span style='mso-text-raise: 15pt;'>" . esc_html( $button_text ) . "</span>
                <!--[if mso]><i style='letter-spacing: 25px; mso-font-width: -100%;'>&nbsp;</i><![endif]-->
            </a>
        ";
    }

    $secondary_btn_html = '';
    if ( $has_secondary ) {
        $sec_bg = $secondary_button['bg_color'] ?? '#475569';
        $secondary_btn_html = "
            <a href='" . esc_url( $secondary_button['link'] ) . "' style='background-color: {$sec_bg}; color: #ffffff; padding: 12px 32px; text-decoration: none; border-radius: 4px; font-weight: 600; font-size: 14px; display: inline-block; margin: 4px; mso-padding-alt: 0;'>
                <!--[if mso]><i style='letter-spacing: 25px; mso-font-width: -100%; mso-text-raise: 30pt;'>&nbsp;</i><![endif]-->
                <span style='mso-text-raise: 15pt;'>" . esc_html( $secondary_button['text'] ) . "</span>
                <!--[if mso]><i style='letter-spacing: 25px; mso-font-width: -100%;'>&nbsp;</i><![endif]-->
            </a>
        ";
    }

    return "
        <div class='iarf-email-cta-row' style='margin-top: 28px; text-align: center;'>
            {$primary_btn_html}
            {$secondary_btn_html}
        </div>
    ";
}

/**
 * The three answers to a group meeting, each a link to the meeting's page with the answer ready to confirm. The page
 * changes nothing until the person presses the answer there, so a mail client that opens links does not answer.
 *
 * @return array<string, array{label: string, url: string}>
 */
function iarf_email_meeting_reply_links( string $meeting_url ): array {
    $labels = [
        'yes'   => _x( 'Coming', 'reply to a meeting or event', 'iarf-network' ),
        'maybe' => _x( 'Maybe', 'reply to a meeting or event', 'iarf-network' ),
        'no'    => _x( "Can't come", 'reply to a meeting or event', 'iarf-network' ),
    ];
    $links = [];
    foreach ( $labels as $answer => $label ) {
        $links[ $answer ] = [ 'label' => $label, 'url' => add_query_arg( 'reply', $answer, $meeting_url ) ];
    }
    return $links;
}

/**
 * The question and the three answers under a group meeting's button. The answers are the cells of one table row, with
 * inline styles, so Outlook draws the same quiet buttons as other mail clients.
 */
function iarf_build_html_email_reply_row( string $meeting_url ): string {
    $cells = '';
    foreach ( iarf_email_meeting_reply_links( $meeting_url ) as $link ) {
        $cells .= "
                <td style='border: 1px solid #E5E7EB; border-radius: 8px;'><a href='" . esc_url( $link['url'] ) . "' style='display: block; padding: 10px 14px; color: #374151; text-decoration: none; font-size: 14px; font-weight: 600;'>" . esc_html( $link['label'] ) . "</a></td>";
    }
    return "
        <div class='iarf-email-reply' style='margin-top: 24px; text-align: center;'>
            <p style='margin: 0 0 10px; color: #374151; font-size: 14px;'>" . esc_html( __( 'Are you coming?', 'iarf-network' ) ) . "</p>
            <table role='presentation' align='center' cellpadding='0' cellspacing='8' border='0' style='margin: 0 auto; border-collapse: separate;'>
                <tr>{$cells}
                </tr>
            </table>
        </div>
    ";
}

/**
 * The reply row for a group meeting mail, or '' when this person may not answer the meeting: such a mail has no trace
 * of the links. Call it inside the mail's locale, so the words are written in the reader's language.
 */
function iarf_email_meeting_reply_row( int $meeting_id, int $user_id, string $meeting_url ): string {
    if ( $meeting_id <= 0 || '' === $meeting_url || ! class_exists( 'IARF_Attendance_Replies' ) ) return '';
    if ( ! IARF_Attendance_Replies::can_answer( 'meeting', $meeting_id, $user_id ) ) return '';
    return iarf_build_html_email_reply_row( $meeting_url );
}

/** The plain text part of the reply row: the question, then each answer with its address. */
function iarf_build_plain_email_reply_text( string $meeting_url ): string {
    $answers = [];
    foreach ( iarf_email_meeting_reply_links( $meeting_url ) as $link ) {
        $answers[] = $link['label'] . ' (' . $link['url'] . ')';
    }
    return __( 'Are you coming?', 'iarf-network' ) . "\n" . implode( ' ', $answers );
}

/**
 * Named-argument facade for notification emails.
 *
 * New code should prefer this helper over the positional compatibility API
 * below so presentation metadata can evolve without adding more positional
 * parameters.
 */
function iarf_send_notification_email( $args ) {
    $args = wp_parse_args( $args, [
        'stream'             => 'activity',
        'to'                 => '',
        'subject'            => '',
        'display_title'      => '',
        'author_name'        => '',
        'author_verb'        => IARF_Mail_Locale::in_mail_switch() ? __( 'posted:', 'iarf-network' ) : 'posted:',
        'content'            => '',
        'link'               => '',
        'button_text'        => '',
        'context'            => '',
        'target_user'        => null,
        'show_author_header' => true,
        'reply_to'           => null,
        'reply_audience'     => null,
        'show_reply_tip'     => true,
        'secondary_button'   => [],
        'cta_placement'      => 'bottom',
        'header_label'       => IARF_Mail_Locale::in_mail_switch() ? __( 'Network Update', 'iarf-network' ) : 'Network Update',
        'preheader'          => '',
        'footer_link'        => null,
        'footer_text'        => IARF_Mail_Locale::in_mail_switch() ? __( 'Manage Email Preferences', 'iarf-network' ) : 'Manage Email Preferences',
        'footer_note'        => null,
        'reply_html'         => '',
        'metadata'           => [],
    ] );

    return iarf_send_html_email(
        $args['to'],
        $args['subject'],
        $args['author_name'],
        $args['content'],
        $args['link'],
        $args['button_text'],
        $args['context'],
        $args['target_user'],
        (bool) $args['show_author_header'],
        $args['reply_to'],
        (array) $args['secondary_button'],
        $args['cta_placement'],
        [
            'display_title'  => $args['display_title'],
            'header_label'   => $args['header_label'],
            'preheader'      => $args['preheader'],
            'author_verb'    => $args['author_verb'],
            'show_reply_tip' => (bool) $args['show_reply_tip'],
            'reply_audience' => is_array( $args['reply_audience'] ) ? $args['reply_audience'] : null,
            'footer_link'    => $args['footer_link'],
            'footer_text'    => $args['footer_text'],
            'footer_note'    => $args['footer_note'],
            'reply_html'     => (string) $args['reply_html'],
        ],
        $args['stream'],
        $args['metadata']
    );
}

/**
 * Backward-compatible positional API. Prefer iarf_send_notification_email()
 * for new and updated notification code.
 */
function iarf_send_html_email( $to, $subject, $author_name, $content, $link, $button_text, $context = '', $target_user = null, $show_author_header = true, $reply_to = null, $secondary_button = [], $cta_placement = 'bottom', $presentation = [], $stream = 'activity', $metadata = [] ) {
    $presentation = wp_parse_args( is_array( $presentation ) ? $presentation : [], [
        'display_title'  => '',
        'header_label'   => IARF_Mail_Locale::in_mail_switch() ? __( 'Network Update', 'iarf-network' ) : 'Network Update',
        'preheader'      => '',
        'author_verb'    => IARF_Mail_Locale::in_mail_switch() ? __( 'posted:', 'iarf-network' ) : 'posted:',
        'show_reply_tip' => true,
        'reply_audience' => null,
        'footer_link'    => null,
        'footer_text'    => IARF_Mail_Locale::in_mail_switch() ? __( 'Manage Email Preferences', 'iarf-network' ) : 'Manage Email Preferences',
        'footer_note'    => null,
        'reply_html'     => '',
    ] );

    $home_url = rtrim( home_url(), '/' );
    $content = iarf_prepare_notification_diagrams( stripslashes( $content ), 0, (string) $link );
    $content = preg_replace( '/href=(["\'])\/([^"\']*)\1/', 'href=$1' . $home_url . '/$2$1', $content );
    $content = preg_replace( '/src=(["\'])\/([^"\']*)\1/', 'src=$1' . $home_url . '/$2$1', $content );
    $content = preg_replace( '/<img(.*?)\/?>/i', '<img$1 style="max-width: 100%; height: auto; border-radius: 6px;" />', $content );

    $context_html = $context
        ? "<div style='color:#6B7280; font-size:12px; font-weight:600; letter-spacing:0.5px; margin-bottom:12px;'>" . wp_kses_post( $context ) . "</div>"
        : '';

    $header_html = '';
    if ( $show_author_header && '' !== trim( (string) $author_name ) ) {
        $author_verb = trim( wp_strip_all_tags( (string) $presentation['author_verb'] ) );
        if ( '' !== $author_verb && ':' !== substr( $author_verb, -1 ) ) $author_verb .= ':';
        $header_html = "
        <div style='display:flex; align-items:center; margin-bottom:16px;'>
            <span style='font-weight:600; color:#111827; font-size:15px;'>" . esc_html( $author_name ) . "</span>
            " . ( $author_verb ? "<span style='color:#6B7280; margin-left:4px; font-size:14px;'>" . esc_html( $author_verb ) . "</span>" : '' ) . "
        </div>";
    }

    // An activity email that says who reads a reply carries that notice
    // above the post, in place of the tip at the bottom, and names the
    // group on its Reply-To address.
    $reply_notice_html = '';
    if ( $reply_to && is_array( $presentation['reply_audience'] ) ) {
        $reply_notice_html = iarf_build_html_email_reply_notice( $presentation['reply_audience'] );
        $reply_to = iarf_email_reply_to_for_audience( (string) $reply_to, $presentation['reply_audience'] );
    }
    $reply_tip_html = ( $reply_to && '' === $reply_notice_html && ! empty( $presentation['show_reply_tip'] ) )
        ? iarf_build_html_email_reply_tip()
        : '';

    $cta_placement = 'after_title' === $cta_placement ? 'after_title' : 'bottom';
    $cta_html = iarf_build_html_email_cta_row( $link, $button_text, $secondary_button );
    // The reply row goes under the button in either placement, and only when the caller has one for this reader.
    $reply_html = (string) $presentation['reply_html'];

    $body = "
        {$reply_notice_html}
        {$context_html}
        {$header_html}
        {$content}
        {$reply_tip_html}
        " . ( 'bottom' === $cta_placement ? $cta_html . $reply_html : '' ) . "
    ";

    $brand = iarf_email_effective_brand();
    $settings_link = ! empty( $brand['preference_center_url'] )
        ? $brand['preference_center_url']
        : '';
    if ( '' === $settings_link && $target_user && isset( $target_user->user_nicename ) ) {
        $settings_link = home_url( '/network/members/' . $target_user->user_nicename . '/settings/notifications' );
    }
    if ( '' === $settings_link ) $settings_link = home_url( '/network/members/me/settings/notifications' );
    $footer_link = null === $presentation['footer_link'] ? $settings_link : (string) $presentation['footer_link'];
    $display_title = trim( (string) $presentation['display_title'] );
    if ( '' === $display_title ) $display_title = $subject;

    $template = iarf_get_email_template( [
        'title'        => $display_title,
        'preheader'    => $presentation['preheader'],
        'header_label' => $presentation['header_label'],
        'content'      => $body,
        'after_title'  => 'after_title' === $cta_placement ? $cta_html . $reply_html : '',
        'footer_link'  => $footer_link,
        'footer_text'  => $presentation['footer_text'],
        'footer_note'  => null === $presentation['footer_note']
            ? ( IARF_Mail_Locale::in_mail_switch() ? __( 'You received this email based on your notification settings.', 'iarf-network' ) : 'You received this email based on your notification settings.' )
            : $presentation['footer_note'],
    ] );

    $headers = [ 'Content-Type: text/html; charset=UTF-8' ];

    $recipient_user_id = $target_user && isset( $target_user->ID ) ? (int) $target_user->ID : 0;
    if ( class_exists( 'IARF_Email_Delivery_Service' ) && class_exists( 'IARF_Outbound_Email' ) ) {
        return IARF_Email_Delivery_Service::dispatch( new IARF_Outbound_Email( [
            'stream' => $stream,
            'to' => $to,
            'subject' => $subject,
            'html' => $template,
            'headers' => $headers,
            'recipient_user_id' => $recipient_user_id,
            'reply_to' => $reply_to,
            'media' => [ 'digest' => false ],
            'metadata' => is_array( $metadata ) ? $metadata : [],
        ] ) );
    }
    error_log( 'Email delivery kernel unavailable; notification was not submitted.' );
    return false;
}


/**
 * Construct a robust, email-compatible grid gallery layout for a list of images.
 */
function iarf_build_email_image_gallery( $images ) {
    if ( empty( $images ) ) {
        return '';
    }
    $count = count( $images );
    
    $html = "<div class='iarf-email-gallery' style='margin-top: 16px; margin-bottom: 16px; clear: both;'>";
    
    if ( $count === 1 ) {
        $url = esc_url( $images[0]['url'] );
        $name = esc_attr( $images[0]['name'] ?? '' );
        $html .= "<a href='{$url}' target='_blank' style='display: block; border-radius: 8px; overflow: hidden; border: 1px solid #E5E7EB; max-width: 100%;'>
            <img src='{$url}' alt='{$name}' style='width: 100%; max-width: 100%; height: auto; display: block; border: 0;'>
        </a>";
    } elseif ( $count === 2 ) {
        $url1 = esc_url( $images[0]['url'] ); $name1 = esc_attr( $images[0]['name'] ?? '' );
        $url2 = esc_url( $images[1]['url'] ); $name2 = esc_attr( $images[1]['name'] ?? '' );
        
        $html .= "<table cellpadding='0' cellspacing='0' border='0' width='100%' style='width: 100%; max-width: 550px; table-layout: fixed;'>
            <tr>
                <td width='49%' valign='top'>
                    <a href='{$url1}' target='_blank' style='display: block; border-radius: 8px; overflow: hidden; border: 1px solid #E5E7EB;'>
                        <img src='{$url1}' alt='{$name1}' style='width: 100%; height: 180px; object-fit: cover; display: block; border: 0;' height='180'>
                    </a>
                </td>
                <td width='2%'>&nbsp;</td>
                <td width='49%' valign='top'>
                    <a href='{$url2}' target='_blank' style='display: block; border-radius: 8px; overflow: hidden; border: 1px solid #E5E7EB;'>
                        <img src='{$url2}' alt='{$name2}' style='width: 100%; height: 180px; object-fit: cover; display: block; border: 0;' height='180'>
                    </a>
                </td>
            </tr>
        </table>";
    } elseif ( $count === 3 ) {
        $url1 = esc_url( $images[0]['url'] ); $name1 = esc_attr( $images[0]['name'] ?? '' );
        $url2 = esc_url( $images[1]['url'] ); $name2 = esc_attr( $images[1]['name'] ?? '' );
        $url3 = esc_url( $images[2]['url'] ); $name3 = esc_attr( $images[2]['name'] ?? '' );
        
        $html .= "<table cellpadding='0' cellspacing='0' border='0' width='100%' style='width: 100%; max-width: 550px; table-layout: fixed;'>
            <tr>
                <td width='58%' valign='top' rowspan='2' style='padding-right: 8px;'>
                    <a href='{$url1}' target='_blank' style='display: block; border-radius: 8px; overflow: hidden; border: 1px solid #E5E7EB;'>
                        <img src='{$url1}' alt='{$name1}' style='width: 100%; height: 248px; object-fit: cover; display: block; border: 0;' height='248'>
                    </a>
                </td>
                <td width='42%' valign='top' style='padding-bottom: 8px;'>
                    <a href='{$url2}' target='_blank' style='display: block; border-radius: 8px; overflow: hidden; border: 1px solid #E5E7EB;'>
                        <img src='{$url2}' alt='{$name2}' style='width: 100%; height: 120px; object-fit: cover; display: block; border: 0;' height='120'>
                    </a>
                </td>
            </tr>
            <tr>
                <td valign='top'>
                    <a href='{$url3}' target='_blank' style='display: block; border-radius: 8px; overflow: hidden; border: 1px solid #E5E7EB;'>
                        <img src='{$url3}' alt='{$name3}' style='width: 100%; height: 120px; object-fit: cover; display: block; border: 0;' height='120'>
                    </a>
                </td>
            </tr>
        </table>";
    } else {
        $url1 = esc_url( $images[0]['url'] ); $name1 = esc_attr( $images[0]['name'] ?? '' );
        $url2 = esc_url( $images[1]['url'] ); $name2 = esc_attr( $images[1]['name'] ?? '' );
        $url3 = esc_url( $images[2]['url'] ); $name3 = esc_attr( $images[2]['name'] ?? '' );
        $url4 = esc_url( $images[3]['url'] ); $name4 = esc_attr( $images[3]['name'] ?? '' );
        
        $overlay_html = '';
        if ( $count > 4 ) {
            $extra = $count - 4;
            $overlay_html = "
            <div style='position: absolute; left: 0; top: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.5); display: block; text-align: center;'>
                <table width='100%' height='100%' cellpadding='0' cellspacing='0' border='0' style='height: 100%;'>
                    <tr>
                        <td align='center' valign='middle' style='color: #ffffff; font-family: sans-serif; font-size: 24px; font-weight: bold;'>
                            +{$extra}
                        </td>
                    </tr>
                </table>
            </div>";
        }
        
        $html .= "<table cellpadding='0' cellspacing='0' border='0' width='100%' style='width: 100%; max-width: 550px; table-layout: fixed;'>
            <tr>
                <td width='49%' valign='top' style='padding-bottom: 8px;'>
                    <a href='{$url1}' target='_blank' style='display: block; border-radius: 8px; overflow: hidden; border: 1px solid #E5E7EB;'>
                        <img src='{$url1}' alt='{$name1}' style='width: 100%; height: 140px; object-fit: cover; display: block; border: 0;' height='140'>
                    </a>
                </td>
                <td width='2%'>&nbsp;</td>
                <td width='49%' valign='top' style='padding-bottom: 8px;'>
                    <a href='{$url2}' target='_blank' style='display: block; border-radius: 8px; overflow: hidden; border: 1px solid #E5E7EB;'>
                        <img src='{$url2}' alt='{$name2}' style='width: 100%; height: 140px; object-fit: cover; display: block; border: 0;' height='140'>
                    </a>
                </td>
            </tr>
            <tr>
                <td valign='top'>
                    <a href='{$url3}' target='_blank' style='display: block; border-radius: 8px; overflow: hidden; border: 1px solid #E5E7EB;'>
                        <img src='{$url3}' alt='{$name3}' style='width: 100%; height: 140px; object-fit: cover; display: block; border: 0;' height='140'>
                    </a>
                </td>
                <td>&nbsp;</td>
                <td valign='top'>
                    <a href='{$url4}' target='_blank' style='display: block; border-radius: 8px; overflow: hidden; border: 1px solid #E5E7EB; position: relative;'>
                        <img src='{$url4}' alt='{$name4}' style='width: 100%; height: 140px; object-fit: cover; display: block; border: 0;' height='140'>
                        {$overlay_html}
                    </a>
                </td>
            </tr>
        </table>";
    }
    
    $html .= "</div>";
    foreach ( array_slice( $images, 0, 4 ) as $image ) {
        $attachment_id = (int) ( $image['attachment_id'] ?? 0 );
        $url = esc_url( $image['url'] ?? '' );
        if ( $attachment_id <= 0 || '' === $url ) continue;
        $pattern = "/<img\\s+src=(['\"])" . preg_quote( $url, '/' ) . "\\1/i";
        $replacement = '<img data-iarf-attachment-id="' . $attachment_id . '" src="' . $url . '"';
        $html = preg_replace( $pattern, $replacement, $html, 1 );
    }
    return $html;
}

function iarf_resolve_email_attachment_id( $url ) {
    $url = html_entity_decode( (string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    if ( function_exists( 'iarf_resolve_activity_attachment_id' ) ) {
        return (int) iarf_resolve_activity_attachment_id( $url );
    }
    if ( ! function_exists( 'attachment_url_to_postid' ) ) return 0;
    $clean = preg_replace( '/[#?].*$/', '', $url );
    return $clean ? (int) attachment_url_to_postid( $clean ) : 0;
}

function iarf_mark_email_attachment_images( $html ) {
    return preg_replace_callback( '/<img\b[^>]*\bsrc=(["\'])(.*?)\1[^>]*>/i', static function( $matches ) {
        if ( stripos( $matches[0], 'data-iarf-attachment-id=' ) !== false ) return $matches[0];
        $attachment_id = iarf_resolve_email_attachment_id( $matches[2] );
        if ( $attachment_id <= 0 ) return $matches[0];
        return preg_replace( '/<img\b/i', '<img data-iarf-attachment-id="' . $attachment_id . '"', $matches[0], 1 );
    }, (string) $html );
}

function iarf_prepare_chat_email_content( $html, $sender_user_id, &$authorized_attachment_ids ) {
    $html = iarf_mark_email_attachment_images( $html );
    if ( ! preg_match_all( '/data-iarf-attachment-id=(["\'])(\d+)\1/i', $html, $matches ) ) return $html;
    foreach ( $matches[2] as $attachment_id ) {
        $object = class_exists( 'IARF_Media_Registry' )
            ? IARF_Media_Registry::get_object_by_attachment_id( (int) $attachment_id )
            : null;
        if ( is_array( $object ) && (int) ( $object['owner_user_id'] ?? 0 ) === (int) $sender_user_id ) {
            $authorized_attachment_ids[] = (int) $attachment_id;
        }
    }
    $authorized_attachment_ids = array_values( array_unique( array_map( 'intval', $authorized_attachment_ids ) ) );
    return $html;
}

/**
 * Group adjacent inline images inside HTML content into a gallery.
 */
function iarf_process_inline_images_into_galleries( $content ) {
    if ( empty( $content ) ) {
        return $content;
    }
    
    // Pattern to match 2 or more contiguous/adjacent images (with optional wrapping elements like p, figure, br, nbsp, whitespace)
    $pattern = '#((?:(?:<p>|<figure>|<br\s*/?>|&nbsp;|\s)*<img\s+[^>]+>(?:</p>|</figure>|<br\s*/?>|&nbsp;|\s)*){2,})#i';
    
    return preg_replace_callback( $pattern, function( $matches ) {
        $block_html = $matches[0];
        
        // Find all images in this block
        preg_match_all( '#<img\s+([^>]*?)src=(["\'])(.*?)\2([^>]*?)>#i', $block_html, $img_matches, PREG_SET_ORDER );
        
        if ( count( $img_matches ) < 2 ) {
            return $block_html;
        }
        
        $images = [];
        foreach ( $img_matches as $match ) {
            $url = $match[3];
            
            // Extract alt attribute if present
            $alt = '';
            $attributes = $match[1] . ' ' . $match[4];
            if ( preg_match( '#alt=(["\'])(.*?)\1#i', $attributes, $alt_match ) ) {
                $alt = $alt_match[2];
            }
            
            $images[] = [
                'url' => $url,
                'name' => $alt,
                'attachment_id' => iarf_resolve_email_attachment_id( $url ),
            ];
        }
        
        return iarf_build_email_image_gallery( $images );
    }, $content );
}
