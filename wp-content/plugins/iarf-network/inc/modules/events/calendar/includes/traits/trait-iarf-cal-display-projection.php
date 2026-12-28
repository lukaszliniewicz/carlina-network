<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__, 5 ) . '/profiles/class-profile-public-biography.php';
require_once dirname( __DIR__ ) . '/class-iarf-cal-meeting-links.php';

/** event and roster response projection. */
trait IARF_Cal_Display_Projection_Trait {
    /**
     * The title as an editor reads it: an archived or private event carries its status in front of the title.
     * The search matches on the same words, so both call this.
     *
     * @param object $event         Event row.
     * @param bool   $viewer_editor Whether the viewer may moderate events.
     * @return string
     */
    public static function display_title($event, $viewer_editor) {
        $title = (string) ($event->title ?? '');
        if (!$viewer_editor) {
            return $title;
        }
        $status = (string) ($event->status ?? '');
        if ('archived' === $status && strpos($title, '[ARCHIVED] ') !== 0) {
            return '[ARCHIVED] ' . $title;
        }
        if ('private' === $status && strpos($title, '[PRIVATE] ') !== 0) {
            return '[PRIVATE] ' . $title;
        }
        return $title;
    }

    /** A description as the event page shows it: paragraphs and line breaks, with markup WordPress does not allow removed. */
    public static function display_description($description) {
        return empty($description) ? $description : wpautop(wp_kses_post($description));
    }

    public static function prepare_event_for_display($event, $parent_event = null, $tags_by_event = array()) {
        // If this is a session, it might need to inherit some properties from its parent.
        if ($parent_event && isset($event->event_type) && $event->event_type === 'session') {
            // Inherit fields that are typically shared across all sessions.
            $fields_to_inherit = [
                'description',
                'image_id', 'image_url', 'image_position', 'image_width', 'image_height',
                'video_id', 'video_url', 'video_type',
                'event_timezone',
                'all_day',
                'status',
                'organiser_type', 'organiser_detail', 'organisers',
                'working_group_id',
                'contact_user_id', 'contact_person',
                'source_type', 'source_id', 'source_sub_id', 'source_revision', 'contributors',
                'location_type', 'location_detail', 'online_link', 'online_link_pending', 'country',
                'login_not_required', 'requires_registration', 'registration_link', 'registration_deadline',
                'join_requires_sign_in'
            ];
            foreach ($fields_to_inherit as $field) {
                if (empty($event->$field) && isset($parent_event->$field) && !empty($parent_event->$field)) {
                    $event->$field = $parent_event->$field;
                }
            }
        }

        // Every output below, and the stored URLs, derive from this object, so
        // the viewer's meeting links are settled before anything reads them.
        $event = IARF_Cal_Meeting_Links::project($event, IARF_Cal_Database::current_user_has_member_access());

        // An archived or private event shows its status in front of the title, for editors.
        $has_editor_access = IARF_Cal_Database::current_user_has_member_access() && IARF_Cal_Database::current_user_can_moderate_events();
        $event->title = self::display_title($event, $has_editor_access);

        $organiser_names = IARF_Cal_Database::get_event_organisers($event);
        $event->organisers = $organiser_names;
        if (!empty($organiser_names)) {
            $event->organiser_detail = IARF_Cal_Database::organisers_to_display($organiser_names);
        }

        if (isset($event->contributors) && is_string($event->contributors)) {
            $decoded_contributors = json_decode($event->contributors, true);
            $event->contributors = is_array($decoded_contributors) ? $decoded_contributors : array();
        } elseif (empty($event->contributors) || !is_array($event->contributors)) {
            $event->contributors = array();
        }
        $event->contributors = IARF_Profile_Public_Biography::refresh(iarf_without_gravatar_addresses($event->contributors));
        $event->source_type = sanitize_key($event->source_type ?? '');
        $event->source_id = (int) ($event->source_id ?? 0);
        $event->source_sub_id = (int) ($event->source_sub_id ?? 0);

        if (empty($event->image_position)) {
            $event->image_position = '50% 50%';
        } else {
            $event->image_position = self::normalize_image_position($event->image_position);
        }

        // Fix: Apply formatting to description so it persists in JSON API responses
        if (!empty($event->description)) {
            $event->description = self::display_description($event->description);
        }

        // Default image ID
        $default_image_id = (int) get_option('iarf_cal_default_image_id', iarf_network_default_event_image_id());

        // Published LMS artwork belongs to the bound immutable snapshot. A
        // working cover or stale event-level URL must not override it.
        $published_image = null;
        if (class_exists('IARF_LMS_Published_Calendar_Image_Service')) {
            $image_binding = $event;
            if ($parent_event && ($event->event_type ?? '') === 'session'
                && (int) ($event->parent_id ?? 0) === (int) ($parent_event->id ?? 0)
                && ($event->source_type ?? '') === ($parent_event->source_type ?? '')
                && (int) ($event->source_id ?? 0) === (int) ($parent_event->source_id ?? 0)
                && (int) ($event->source_sub_id ?? 0) === (int) ($parent_event->source_sub_id ?? 0)) {
                $image_binding = $parent_event;
            }
            $published_image = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event($image_binding);
        }
        // An unresolved legacy source cannot authorize replacing the stored
        // image. Keep Calendar's existing delivery and protection checks.
        if (is_array($published_image) && !empty($published_image['review_required'])) {
            $published_image = null;
        }
        $managed_published_image = is_array($published_image)
            && strpos((string) ($published_image['image_identity'] ?? ''), 'network:') === 0;
        if (is_array($published_image)) {
            $event->image_id = (int) $published_image['image_id'];
            $event->image_url = (string) $published_image['image_url'];
            $event->image_width = (int) $published_image['width'];
            $event->image_height = (int) $published_image['height'];
            $event->image_sizes = array();
            $event->image_identity = (string) $published_image['image_identity'];
            if ($managed_published_image) {
                foreach ((array) $published_image['profiles'] as $profile => $variant) {
                    $event->image_sizes[$profile] = array_merge($variant, array(
                        'srcset' => '',
                        'sizes' => $profile === 'list' ? '96px' : ($profile === 'card' ? '(min-width: 900px) 360px, 100vw' : '100vw'),
                    ));
                }
            }
        }

        // Resolve Image URL & Dimensions
        $image_id_to_use = 0;
        if ($managed_published_image) {
            // Network has already authorized and projected these variants.
            // Never reinterpret a product URL as a public WP uploads source.
            $image_id_to_use = 0;
        } elseif (!empty($event->image_id)) {
            $image_id_to_use = $event->image_id;
        } elseif (!empty($event->image_url)) {
            $image_id_to_use = self::resolve_attachment_id_from_image_url($event->image_url);
        } elseif (empty($event->image_url)) { // Only use default if no image_id and no image_url is provided
            $image_id_to_use = $default_image_id;
        }

        if ($image_id_to_use) {
            $event->image_sizes = self::get_event_image_variants($image_id_to_use);
            if (empty($event->image_sizes) && !empty($event->image_url)) {
                $event->image_sizes = self::get_event_image_variants_from_local_url($event->image_url);
            }

            if (empty($event->image_url) || empty($event->image_width)) {
                $image_data = wp_get_attachment_image_src($image_id_to_use, 'large');
                if ($image_data) {
                    $event->image_url    = $image_data[0];
                    $event->image_width  = $image_data[1];
                    $event->image_height = $image_data[2];
                }
            }

            if (!empty($event->image_sizes['hero']) && (empty($event->image_width) || empty($event->image_height))) {
                $event->image_width = $event->image_sizes['hero']['width'];
                $event->image_height = $event->image_sizes['hero']['height'];
            }
        } elseif (!$managed_published_image && !empty($event->image_url)) {
            $event->image_sizes = self::get_event_image_variants_from_local_url($event->image_url);
        }

        $event = IARF_Cal_Protected_Media::apply_to_event($event);
        $event = self::apply_public_event_image_delivery($event, $image_id_to_use);

        // Resolve Video URL
        if (!empty($event->video_id) && empty($event->video_url)) {
            $event->video_url = wp_get_attachment_url($event->video_id);
        }

        // A collection supplies a fresh map, including explicit empty lists.
        // Single-event callers retain the existing lookup behavior.
        $event->tags = array_key_exists((int) $event->id, $tags_by_event)
            ? $tags_by_event[(int) $event->id]
            : IARF_Cal_Database::get_event_tags($event->id);

        // Source metadata replaces the old per-event LMS course/profile query.
        // Legacy events retain a URL fallback until they are resynchronized.
        $event->lms_course_id = 0;
        if (($event->source_type ?? '') === 'iarf_lms' && !empty($event->source_id)) {
            $event->lms_course_id = (int) $event->source_id;
        } elseif (!empty($event->course_link) && preg_match('/\/courses\/(\d+)/', $event->course_link, $matches)) {
            $event->lms_course_id = (int) $matches[1];
        }

        $event->is_enrolled = false;
        if ($event->lms_course_id && is_user_logged_in()) {
            $cache_key = get_current_user_id() . ':' . $event->lms_course_id;
            if (!array_key_exists($cache_key, self::$lms_enrollment_cache)) {
                self::$lms_enrollment_cache[$cache_key] = class_exists('IARF_LMS_Access_Policy')
                    && IARF_LMS_Access_Policy::is_enrolled($event->lms_course_id, get_current_user_id());
            }
            $event->is_enrolled = self::$lms_enrollment_cache[$cache_key];
        }

        // Check permissions for editing
        $event->can_edit = false;
        $event->source_edit_url = '';
        if (is_user_logged_in()) {
            $user_id = get_current_user_id();
            $is_lms_source = ($event->source_type ?? '') === 'iarf_lms' && !empty($event->source_id);
            if (!$is_lms_source && (IARF_Cal_Database::current_user_can_moderate_events() || $event->created_by == $user_id)) {
                $event->can_edit = true;
            } elseif ($is_lms_source) {
                if (class_exists('IARF_LMS_Access_Policy') && IARF_LMS_Access_Policy::can_manage_course_id((int) $event->source_id, $user_id)) {
                    $event->source_edit_url = home_url('/network/courses/' . (int) $event->source_id . '/manage/plan');
                }
            }
        }

        // Add contact person display information for editing
        if (empty($event->contact_display_name) && !empty($event->contact_user_id)) {
            $contact_user = get_user_by('id', $event->contact_user_id);
            if ($contact_user) {
                $event->contact_display_name = $contact_user->display_name;
                $event->contact_is_bp_user = true;
                if (function_exists('bp_members_get_user_url')) {
                    $event->contact_bp_url = bp_members_get_user_url($event->contact_user_id);
                }
                if (function_exists('bp_core_fetch_avatar')) {
                    $event->contact_avatar = bp_core_fetch_avatar(array(
                        'item_id' => $event->contact_user_id,
                        'type'    => 'full',
                        'html'    => true
                    ));
                }
                $event->contact_bio = IARF_Profile_Public_Biography::for_user((int) $event->contact_user_id);
            }
        } else {
            $event->contact_is_bp_user = false;
        }

        // Convert UTC dates to event timezone for form editing
        if (!empty($event->event_timezone)) {
            try {
                $event_tz = new DateTimeZone($event->event_timezone);

                // Convert start date
                if (!empty($event->start_date)) {
                    $start_utc = new DateTime($event->start_date, new DateTimeZone('UTC'));
                    $start_utc->setTimezone($event_tz);
                    $event->start_date_local = $start_utc->format('Y-m-d H:i:s');
                } else {
                    $event->start_date_local = null;
                }

                // Convert end date
                if ($event->end_date && $event->end_date !== $event->start_date) {
                    $end_utc = new DateTime($event->end_date, new DateTimeZone('UTC'));
                    $end_utc->setTimezone($event_tz);
                    $event->end_date_local = $end_utc->format('Y-m-d H:i:s');
                } else {
                    $event->end_date_local = !empty($event->start_date_local) ? $event->start_date_local : null;
                }

                // Convert registration deadline
                if (!empty($event->requires_registration) && !empty($event->registration_deadline)) {
                    $deadline_utc = new DateTime($event->registration_deadline, new DateTimeZone('UTC'));
                    $deadline_utc->setTimezone($event_tz);
                    $event->registration_deadline_local = $deadline_utc->format('Y-m-d H:i:s');
                } else {
                    $event->registration_deadline_local = null;
                }
            } catch (Exception $e) {
                // Fallback to UTC if timezone conversion fails
                $event->start_date_local = $event->start_date;
                $event->end_date_local = $event->end_date;
            }
        } else {
            // No timezone info, use UTC dates as-is
            $event->start_date_local = $event->start_date;
            $event->end_date_local = $event->end_date;
            $event->registration_deadline_local = property_exists($event, 'registration_deadline') ? $event->registration_deadline : null;
        }

        // Add event URL
        $event->event_url = self::get_event_url($event);

        // Add Google Calendar URL
        $event->google_calendar_url = self::get_google_calendar_url($event);

        // Add ICS export URL
        $event->ics_url = self::get_ics_url($event);

        // STOP RECURSION HERE
        // If we are currently processing a child session (has a parent), do NOT attempt to process sessions further.
        if ($parent_event !== null) {
            return $event;
        }

        // Only process sessions if this is a parent event and we haven't recursed already
        if (isset($event->event_type) && $event->event_type === 'parent' && !empty($event->sessions) && is_array($event->sessions)) {
            $prepared_sessions = array();
            foreach ($event->sessions as $session) {
                // Check to prevent self-reference
                if ($session->id === $event->id) continue;

                $prepared_sessions[] = self::prepare_event_for_display($session, $event, $tags_by_event);
            }
            $event->sessions = $prepared_sessions;
        }

        return $event;
    }

    public static function prepare_roster_item_for_display($item) {
        // Manager name
        $manager = get_user_by('id', $item->manager_id);
        $item->manager_name = $manager ? $manager->display_name : 'Unknown';

        // Participants
        $item->participants = json_decode((string) $item->participants, true);

        // Dates for editing form and sanitizing for display
        if (!empty($item->date) && $item->date !== '0000-00-00 00:00:00') {
            try {
                // This will throw an exception for other invalid date formats
                $date_utc = new DateTime($item->date, new DateTimeZone('UTC'));

                if (!empty($item->timezone)) {
                    try {
                        $item_tz = new DateTimeZone($item->timezone);
                        $date_local = clone $date_utc;
                        $date_local->setTimezone($item_tz);
                        $item->date_local = $date_local->format('Y-m-d H:i:s');
                        $item->event_local_date = $date_local->format('Y-m-d');
                    } catch (Exception $e) {
                        // Invalid timezone, fallback to UTC for local date
                        $item->date_local = $item->date;
                        $item->event_local_date = substr($item->date, 0, 10);
                    }
                } else {
                    $item->date_local = $item->date; // No timezone, use as is
                    $item->event_local_date = substr($item->date, 0, 10);
                }
            } catch (Exception $e) {
                // Invalid date format from DB
                $item->date = null;
                $item->date_local = null;
                $item->event_local_date = null;
            }
        } else {
            // Date is empty, NULL, or 0000-00-00...
            $item->date = null;
            $item->date_local = null;
            $item->event_local_date = null;
        }

        // The end, in the item's own zone and the same text as date_local.
        $item->end_date_local = null;
        if (!empty($item->end_date) && $item->end_date !== '0000-00-00 00:00:00') {
            $item->end_date_local = $item->end_date;
            if (!empty($item->timezone)) {
                try {
                    $end_local = new DateTime($item->end_date, new DateTimeZone('UTC'));
                    $item->end_date_local = $end_local->setTimezone(new DateTimeZone($item->timezone))->format('Y-m-d H:i:s');
                } catch (Exception $e) {
                    // An unreadable zone leaves the stored UTC text, as date_local does.
                }
            }
        }

        return $item;
    }

}
