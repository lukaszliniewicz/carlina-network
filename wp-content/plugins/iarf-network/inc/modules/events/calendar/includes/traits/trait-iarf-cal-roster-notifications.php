<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** roster workflow notifications. */
trait IARF_Cal_Roster_Notifications_Trait {
    private static function roster_brand_name() {
        if ( class_exists( 'IARF_Email_Brand' ) && method_exists( 'IARF_Email_Brand', 'organisation_name' ) ) {
            $name = trim( (string) IARF_Email_Brand::organisation_name() );
            if ( '' !== $name ) return $name;
        }
        $name = function_exists( 'get_bloginfo' ) ? trim( (string) get_bloginfo( 'name' ) ) : '';
        return '' !== $name ? $name : 'Network';
    }

    private static function deliver_roster_email($to, $subject, $html, $plain_text = '', $recipient_user_id = 0, $reply_to = '') {
        if ( ! class_exists( 'IARF_Email_Delivery_Service' ) || ! class_exists( 'IARF_Outbound_Email' ) ) return false;
        // A contact address may belong to a member, whose suspension holds the mail back; the sender names that account here.
        if ( $recipient_user_id <= 0 ) $recipient_user_id = (int) email_exists( $to );
        $args = array(
            'stream' => 'operational_roster',
            'to' => $to,
            'subject' => $subject,
            'html' => $html,
            'plain_text' => '' !== trim( (string) $plain_text ) ? $plain_text : wp_strip_all_tags( $html ),
            'recipient_user_id' => (int) $recipient_user_id,
            'metadata' => array( 'calendar_roster_workflow' => true ),
        );
        if ( '' !== trim( (string) $reply_to ) ) $args['reply_to'] = $reply_to;
        return IARF_Email_Delivery_Service::dispatch( new IARF_Outbound_Email( $args ) );
    }

    private static function safe_external_reply_to($sender_name, $sender_email) {
        if ( ! class_exists( 'IARF_Email_Identity' ) || IARF_Email_Identity::has_line_break( $sender_name ) || IARF_Email_Identity::has_line_break( $sender_email ) ) return '';
        $sender_email = sanitize_email( $sender_email );
        if ( ! IARF_Email_Identity::is_valid_address( $sender_email ) ) return '';
        $sender_name = trim( preg_replace( '/[\r\n<>]+/', ' ', (string) $sender_name ) );
        return '' !== $sender_name ? $sender_name . ' <' . $sender_email . '>' : $sender_email;
    }

    public static function send_approval_notification($event) {
        if (!$event || !$event->created_by) {
            return;
        }

        $user = get_user_by('id', $event->created_by);
        if (!$user) {
            return;
        }

        $brand = self::roster_brand_name();
        $event_url = IARF_Cal_Helpers::get_event_url($event);

        // The creator's mail is written in the creator's language.
        IARF_Mail_Locale::in_locale((int) $user->ID, static function () use ($event, $user, $brand, $event_url) {
            $subject = sprintf( /* translators: 1: site name, 2: event title. */ __('Your %1$s event has been approved: %2$s', 'iarf-network'), $brand, $event->title );
            $message_html = self::get_roster_email_template(
                __('Event approved', 'iarf-network'),
                array(
                    sprintf( /* translators: %s: the member's display name. */ __('Dear %s,', 'iarf-network'), esc_html( $user->display_name ) ),
                    sprintf( /* translators: 1: event title, in bold, 2: site name. */ __('Your event %1$s has been approved and is now live on the %2$s calendar.', 'iarf-network'), '<strong>' . esc_html( $event->title ) . '</strong>', esc_html( $brand ) ),
                    sprintf( /* translators: %s: site name. */ __('Thank you for contributing to the %s community!', 'iarf-network'), esc_html( $brand ) ),
                ),
                '',
                array( 'label' => __('View Event', 'iarf-network'), 'url' => $event_url ),
                'Calendar'
            );
            self::deliver_roster_email( $user->user_email, $subject, $message_html, '', $user->ID );
        });
    }

    public static function send_rejection_notification($event, $reason = '') {
        if (!$event || !$event->created_by) {
            return;
        }

        $user = get_user_by('id', $event->created_by);
        if (!$user) {
            return;
        }

        $brand = self::roster_brand_name();

        // The creator's mail is written in the creator's language.
        IARF_Mail_Locale::in_locale((int) $user->ID, static function () use ($event, $user, $brand, $reason) {
            $subject = sprintf( /* translators: 1: site name, 2: event title. */ __('Your %1$s event submission: %2$s', 'iarf-network'), $brand, $event->title );

            $content_lines = array(
                sprintf( /* translators: %s: the member's display name. */ __('Dear %s,', 'iarf-network'), esc_html( $user->display_name ) ),
                sprintf( /* translators: 1: event title, in bold, 2: site name. */ __('Your event %1$s could not be approved for the %2$s calendar.', 'iarf-network'), '<strong>' . esc_html( $event->title ) . '</strong>', esc_html( $brand ) ),
            );
            if ( ! empty( $reason ) ) {
                $content_lines[] = '<strong>' . esc_html( __('Reason:', 'iarf-network') ) . '</strong> ' . nl2br( esc_html( $reason ) );
            }
            $content_lines[] = __('If you have questions or would like to resubmit the event with modifications, please contact us.', 'iarf-network');
            $message_html = self::get_roster_email_template( __('Event submission update', 'iarf-network'), $content_lines, '', null, 'Calendar' );
            self::deliver_roster_email( $user->user_email, $subject, $message_html, '', $user->ID );
        });
    }

    public static function send_roster_contact_message($roster, $sender_name, $sender_email, $message) {
        if (empty($roster->contact_email)) return false;
        // Mail to a suspended member is held back, and the guest must not be told that somebody has the message.
        if (IARF_Account_Suspension::is_suspended((int) email_exists($roster->contact_email))) return false;

        // A roster's contact address has no account, so its mail is written in the site's language.
        return IARF_Mail_Locale::in_locale(0, static function () use ($roster, $sender_name, $sender_email, $message) {
            $subject = sprintf( /* translators: %s: roster name. */ __('New Contact Message from Roster: %s', 'iarf-network'), $roster->name );

            $content_lines = array(
                sprintf( /* translators: %s: roster name, in bold. */ __("You have received a new message from the guest roster page for '%s'.", 'iarf-network'), '<strong>' . esc_html( $roster->name ) . '</strong>' ),
                '<strong>' . esc_html( __('From:', 'iarf-network') ) . '</strong> ' . esc_html( $sender_name ) . " (<a href='mailto:" . esc_attr( $sender_email ) . "'>" . esc_html( $sender_email ) . "</a>)",
                '<strong>' . esc_html( __('Message:', 'iarf-network') ) . '</strong><br/>' . nl2br( esc_html( $message ) ),
            );

            $message_html = self::get_roster_email_template( __('New Message', 'iarf-network'), $content_lines );

            $reply_to = self::safe_external_reply_to( $sender_name, $sender_email );
            if ( '' === $reply_to ) return false;
            return self::deliver_roster_email( $roster->contact_email, $subject, $message_html, '', 0, $reply_to );
        });
    }

    public static function send_roster_submission_notification($roster, $item) {
        if (empty($roster->contact_email) || !$roster->notify_on_submission) return;

        // A roster's contact address has no account, so its mail is written in the site's language.
        IARF_Mail_Locale::in_locale(0, static function () use ($roster, $item) {
            $subject = sprintf( /* translators: 1: item name, 2: roster name. */ __('New Submission: %1$s (%2$s)', 'iarf-network'), $item->name, $roster->name );

            $items_html = '';
            $date_str = '';

            if ($item->item_type === 'course') {
                $date_str = __('Multi-session Course', 'iarf-network');
                $course_items = IARF_Cal_Database::get_course_items($item->id);
                foreach ($course_items as $ci) {
                    if ($ci->item_type === 'parent' && !empty($ci->sessions)) {
                        foreach ($ci->sessions as $s) {
                            $s_date = self::format_roster_item_date($s);
                            $items_html .= "<li style='margin-bottom:10px;padding-bottom:10px;border-bottom:1px solid #eee;'>
                            <strong>" . esc_html($ci->name . ' - ' . $s->name) . "</strong><br>
                            <span style='font-size:14px;'>" . esc_html($s_date) . "</span>
                        </li>";
                        }
                    } else {
                        $ci_date = self::format_roster_item_date($ci);
                        $items_html .= "<li style='margin-bottom:10px;padding-bottom:10px;border-bottom:1px solid #eee;'>
                        <strong>" . esc_html($ci->name) . "</strong><br>
                        <span style='font-size:14px;'>" . esc_html($ci_date) . "</span>
                    </li>";
                    }
                }
            } else {
                $date_str = self::format_roster_item_date($item);
                $items_html = "<li style='margin-bottom:10px;padding-bottom:10px;border-bottom:1px solid #eee;'>
                <strong>" . esc_html($item->name) . "</strong><br>
                <span style='font-size:14px;'>" . esc_html($date_str) . "</span>
            </li>";
            }

            $participants_html = '';
            if (!empty($item->participants)) {
                $participants = json_decode($item->participants, true);
                if (is_array($participants)) {
                    foreach ($participants as $role => $p) {
                        $p_name = is_array($p) ? $p['name'] : $p;
                        $participants_html .= "<br><strong>" . esc_html($role) . ":</strong> " . esc_html($p_name);
                    }
                }
            }

            $content_lines = array(
                sprintf( /* translators: %s: roster name, in bold. */ __("A new item has been submitted to the roster '%s'.", 'iarf-network'), '<strong>' . esc_html($roster->name) . '</strong>' ),
                '<strong>' . esc_html( __('Title:', 'iarf-network') ) . '</strong> ' . esc_html($item->name),
                '<strong>' . esc_html( __('Date:', 'iarf-network') ) . '</strong> ' . esc_html($date_str) . $participants_html,
            );

            $message_html = self::get_roster_email_template( __('New Submission', 'iarf-network'), $content_lines, $items_html );

            self::deliver_roster_email( $roster->contact_email, $subject, $message_html );
        });
    }

    public static function send_roster_guest_confirmation($email, $item, $edit_token = null) {
        global $wpdb;
        $rosters_table = $wpdb->prefix . 'iarf_cal_rosters';
        $roster = $wpdb->get_row($wpdb->prepare("SELECT * FROM $rosters_table WHERE id = %d", $item->roster_id));

        // A guest has no account here, so the confirmation is written in the site's language.
        IARF_Mail_Locale::in_locale(0, static function () use ($email, $item, $edit_token, $roster) {
            $roster_name = $roster ? $roster->name : __('Roster', 'iarf-network');
            $subject = sprintf( /* translators: %s: item name. */ __('Submission Received: %s', 'iarf-network'), $item->name );

            $items_html = '';
            $date_str = '';

            if ($item->item_type === 'course') {
                $date_str = __('Multi-session Course', 'iarf-network');
                $course_items = IARF_Cal_Database::get_course_items($item->id);
                foreach ($course_items as $ci) {
                    if ($ci->item_type === 'parent' && !empty($ci->sessions)) {
                        foreach ($ci->sessions as $s) {
                            $s_date = self::format_roster_item_date($s);
                            $items_html .= "<li style='margin-bottom:10px;padding-bottom:10px;border-bottom:1px solid #eee;'>
                            <strong>" . esc_html($ci->name . ' - ' . $s->name) . "</strong><br>
                            <span style='font-size:14px;'>" . esc_html($s_date) . "</span>
                        </li>";
                        }
                    } else {
                        $ci_date = self::format_roster_item_date($ci);
                        $items_html .= "<li style='margin-bottom:10px;padding-bottom:10px;border-bottom:1px solid #eee;'>
                        <strong>" . esc_html($ci->name) . "</strong><br>
                        <span style='font-size:14px;'>" . esc_html($ci_date) . "</span>
                    </li>";
                    }
                }
            } else {
                $date_str = self::format_roster_item_date($item);
            }

            $content_lines = array(
                __('Dear Guest,', 'iarf-network'),
                sprintf( /* translators: %s: roster name, in bold. */ __('Thank you for your submission to the %s.', 'iarf-network'), '<strong>' . esc_html($roster_name) . '</strong>' ),
                '<strong>' . esc_html( __('Title:', 'iarf-network') ) . '</strong> ' . esc_html($item->name),
                '<strong>' . esc_html( __('Date:', 'iarf-network') ) . '</strong> ' . esc_html($date_str),
            );

            if (!empty($item->zoom_link)) {
                $content_lines[] = '<strong>' . esc_html( __('Link:', 'iarf-network') ) . '</strong> ' . esc_html($item->zoom_link);
            }

            if (!empty($item->notes)) {
                $content_lines[] = '<strong>' . esc_html( __('Notes:', 'iarf-network') ) . '</strong> ' . nl2br(esc_html($item->notes));
            }

            $action_button = null;
            if ($edit_token && $roster && $roster->share_token) {
                $edit_url = home_url( iarf_cal_roster_share_path( (string) $roster->share_token, array( 'edit_item' => (int) $item->id, 'token' => (string) $edit_token ) ) );
                $action_button = array('label' => __('Edit Submission', 'iarf-network'), 'url' => $edit_url);
                $content_lines[] = __('You can edit your submission using the button below.', 'iarf-network');
            }

            $content_lines[] = __('If you have any other questions, please contact the group administrator.', 'iarf-network');

            $message_html = self::get_roster_email_template( __('Submission Received', 'iarf-network'), $content_lines, $items_html, $action_button );

            self::deliver_roster_email( $email, $subject, $message_html );
        });
    }
}
