<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__, 5 ) . '/plain-text.php';
require_once dirname( __DIR__, 5 ) . '/services/class-ics-writer.php';

/** event image delivery, URLs, and calendar export. */
trait IARF_Cal_Media_Export_Helpers_Trait {
    public static function normalize_image_position($position) {
        $position = strtolower(trim((string) $position));
        $legacy_positions = array(
            'left top' => '0% 0%',
            'center top' => '50% 0%',
            'right top' => '100% 0%',
            'left center' => '0% 50%',
            'center center' => '50% 50%',
            'right center' => '100% 50%',
            'left bottom' => '0% 100%',
            'center bottom' => '50% 100%',
            'right bottom' => '100% 100%',
        );

        if (isset($legacy_positions[$position])) {
            return $legacy_positions[$position];
        }

        if (preg_match('/^(\d{1,3}(?:\.\d+)?)%\s+(\d{1,3}(?:\.\d+)?)%$/', $position, $matches)) {
            $x = max(0, min(100, (float) $matches[1]));
            $y = max(0, min(100, (float) $matches[2]));
            return round($x) . '% ' . round($y) . '%';
        }

        return '50% 50%';
    }

    public static function get_image_position_y($position) {
        $position = self::normalize_image_position($position);
        if (preg_match('/\s(\d{1,3})%$/', $position, $matches)) {
            return (int) $matches[1];
        }

        return 50;
    }

    private static function get_image_variant_from_attachment($attachment_id, $size, $sizes = '') {
        $image_data = wp_get_attachment_image_src($attachment_id, $size);
        if (!$image_data) {
            return null;
        }

        $variant = array(
            'url'    => $image_data[0],
            'width'  => (int) $image_data[1],
            'height' => (int) $image_data[2],
        );

        $srcset = wp_get_attachment_image_srcset($attachment_id, $size);
        if ($srcset) {
            $variant['srcset'] = $srcset;
        }

        if ($sizes) {
            $variant['sizes'] = $sizes;
        }

        return $variant;
    }

    public static function resolve_event_image_attachment_id($url) {
        return self::resolve_attachment_id_from_image_url($url);
    }

    private static function resolve_attachment_id_from_image_url($url) {
        if (empty($url) || !function_exists('attachment_url_to_postid')) {
            return 0;
        }

        $attachment_id = (int) attachment_url_to_postid($url);
        if ($attachment_id > 0) {
            return $attachment_id;
        }

        $uploads = wp_get_upload_dir();
        if (empty($uploads['baseurl'])) {
            return 0;
        }

        $base_url = untrailingslashit($uploads['baseurl']);
        if (strpos($url, $base_url . '/') !== 0) {
            return 0;
        }

        $relative_path = ltrim(substr($url, strlen($base_url)), '/');
        $relative_path = rawurldecode(parse_url($relative_path, PHP_URL_PATH) ?: $relative_path);
        $original_candidate = preg_replace('/-\d+x\d+(?=\.[^.]+$)/', '', $relative_path);
        $candidates = array_unique(array_filter(array($relative_path, $original_candidate)));

        global $wpdb;
        foreach ($candidates as $candidate) {
            $attachment_id = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1",
                $candidate
            ));

            if ($attachment_id > 0) {
                return $attachment_id;
            }
        }

        return 0;
    }

    private static function get_local_upload_image_variant($url, $target_width, $sizes = '') {
        if (empty($url) || $target_width <= 0) {
            return null;
        }

        $uploads = wp_get_upload_dir();
        if (empty($uploads['baseurl']) || empty($uploads['basedir'])) {
            return null;
        }

        $base_url = untrailingslashit($uploads['baseurl']);
        if (strpos($url, $base_url . '/') !== 0) {
            return null;
        }

        $relative_path = ltrim(substr($url, strlen($base_url)), '/');
        $relative_path = rawurldecode(parse_url($relative_path, PHP_URL_PATH) ?: $relative_path);
        $relative_path = str_replace('\\', '/', $relative_path);
        $path_info = pathinfo($relative_path);
        if (empty($path_info['dirname']) || empty($path_info['filename']) || empty($path_info['extension'])) {
            return null;
        }

        $base_filename = preg_replace('/-\d+x\d+$/', '', $path_info['filename']);
        $extension = strtolower($path_info['extension']);
        $upload_dir = trailingslashit($uploads['basedir']) . trim($path_info['dirname'], '/');
        $matches = glob($upload_dir . '/' . $base_filename . '-' . (int) $target_width . 'x*.' . $extension);
        if (empty($matches)) {
            return null;
        }

        usort($matches, function($left, $right) {
            return filesize($left) <=> filesize($right);
        });

        $candidate_path = $matches[0];
        $dimensions = @getimagesize($candidate_path);
        if (!$dimensions) {
            return null;
        }

        $candidate_relative = ltrim(str_replace('\\', '/', substr($candidate_path, strlen(trailingslashit($uploads['basedir'])))), '/');
        $variant = array(
            'url' => $base_url . '/' . str_replace('%2F', '/', rawurlencode($candidate_relative)),
            'width' => (int) $dimensions[0],
            'height' => (int) $dimensions[1],
        );

        if ($sizes) {
            $variant['sizes'] = $sizes;
        }

        return $variant;
    }

    private static function get_event_image_variants_from_local_url($url) {
        return array_filter(array(
            'list' => self::get_local_upload_image_variant($url, 150, '96px'),
            'card' => self::get_local_upload_image_variant($url, 300, '(min-width: 900px) 360px, 100vw'),
        ));
    }

    private static function get_event_image_variants($attachment_id) {
        $attachment_id = (int) $attachment_id;
        if ($attachment_id <= 0) {
            return array();
        }

        return array_filter(array(
            'list' => self::get_image_variant_from_attachment($attachment_id, 'thumbnail', '96px'),
            'card' => self::get_image_variant_from_attachment($attachment_id, 'medium', '(min-width: 900px) 360px, 100vw'),
            'hero' => self::get_image_variant_from_attachment($attachment_id, 'large', '100vw'),
        ));
    }

    /**
     * Resolve the immutable public derivative produced by the shared media pipeline.
     *
     * Network uploads live below a web-denied source directory even when one of
     * their uses is public. Calendar registers a separately encoded public
     * derivative for approved site-wide events, so display and SEO must never
     * fall back to the protected source URL when that derivative is available.
     *
     * @param object $event Event being prepared.
     * @param int    $attachment_id Attachment ID.
     * @return array<string,mixed>|null
     */
    private static function get_platform_public_event_image_variant($event, $attachment_id) {
        $attachment_id = (int) $attachment_id;
        if (
            $attachment_id <= 0
            || !function_exists('iarf_cal_event_image_is_public')
            || !iarf_cal_event_image_is_public($event)
        ) {
            return null;
        }

        $derivatives = get_post_meta($attachment_id, '_iarf_platform_media_derivatives', true);
        $record = is_array($derivatives) && isset($derivatives['public-webp-card']) && is_array($derivatives['public-webp-card'])
            ? $derivatives['public-webp-card']
            : array();
        $url = esc_url_raw((string) ($record['url'] ?? ''));

        if (
            'completed' !== (string) ($record['status'] ?? '')
            || 'calendar' !== (string) ($record['product'] ?? '')
            || 'event_image' !== (string) ($record['source_type'] ?? '')
            || $attachment_id !== (int) ($record['attachment_id'] ?? 0)
            || !$url
            || !wp_http_validate_url($url)
        ) {
            return null;
        }

        return array(
            'url'    => $url,
            'width'  => max(0, (int) ($record['width'] ?? 0)),
            'height' => max(0, (int) ($record['height'] ?? 0)),
        );
    }

    private static function is_protected_network_upload_url($url) {
        $path = wp_parse_url((string) $url, PHP_URL_PATH);
        return is_string($path)
            && (bool) preg_match('#/wp-content/uploads/(?:iarf-app-media|iarf-activity)/#', rawurldecode($path));
    }

    private static function apply_public_event_image_delivery($event, $attachment_id) {
        if (
            empty($event)
            || !function_exists('iarf_cal_event_image_is_public')
            || !iarf_cal_event_image_is_public($event)
        ) {
            return $event;
        }

        $variant = self::get_platform_public_event_image_variant($event, $attachment_id);
        if ($variant) {
            $event->image_url = $variant['url'];
            $event->image_width = $variant['width'];
            $event->image_height = $variant['height'];
            $event->image_sizes = array(
                'list' => array_merge($variant, array('sizes' => '96px')),
                'card' => array_merge($variant, array('sizes' => '(min-width: 900px) 360px, 100vw')),
                'hero' => array_merge($variant, array('sizes' => '100vw')),
            );
            return $event;
        }

        // The source directories are denied by the web server by design. A
        // placeholder is preferable to a broken image or a privacy regression
        // while the asynchronous public derivative is pending.
        if (self::is_protected_network_upload_url($event->image_url ?? '')) {
            $event->image_url = '';
            $event->image_width = 0;
            $event->image_height = 0;
            $event->image_sizes = array();
        }

        return $event;
    }

    private static function get_prepared_event_image_variant($event, $variant = 'card') {
        if (!empty($event->image_sizes)) {
            $image_sizes = is_array($event->image_sizes) ? $event->image_sizes : (array) $event->image_sizes;
            if (!empty($image_sizes[$variant])) {
                return is_array($image_sizes[$variant]) ? $image_sizes[$variant] : (array) $image_sizes[$variant];
            }

            if (!empty($image_sizes['card'])) {
                return is_array($image_sizes['card']) ? $image_sizes['card'] : (array) $image_sizes['card'];
            }
        }

        if (!empty($event->image_url)) {
            return array(
                'url' => $event->image_url,
                'width' => !empty($event->image_width) ? (int) $event->image_width : 0,
                'height' => !empty($event->image_height) ? (int) $event->image_height : 0,
            );
        }

        return array();
    }

    private static function render_event_image_markup($event, $variant, $class = '', $loading = 'lazy') {
        $image = self::get_prepared_event_image_variant($event, $variant);
        if (empty($image['url'])) {
            return '';
        }

        $attrs = array(
            'src="' . esc_url($image['url']) . '"',
            'alt="' . esc_attr($event->title ?? '') . '"',
            'decoding="async"',
        );

        if ($class) {
            $attrs[] = 'class="' . esc_attr($class) . '"';
        }

        if ($loading) {
            $attrs[] = 'loading="' . esc_attr($loading) . '"';
        }

        if (!empty($image['width'])) {
            $attrs[] = 'width="' . esc_attr( (string) (int) $image['width'] ) . '"';
        }

        if (!empty($image['height'])) {
            $attrs[] = 'height="' . esc_attr( (string) (int) $image['height'] ) . '"';
        }

        if ($variant === 'hero' && !empty($image['srcset'])) {
            $attrs[] = 'srcset="' . esc_attr($image['srcset']) . '"';
            if (!empty($image['sizes'])) {
                $attrs[] = 'sizes="' . esc_attr($image['sizes']) . '"';
            }
        }

        return '<img ' . implode(' ', $attrs) . '>';
    }

    /** Cuts text after $length characters, at the last space before the cut. Counts characters, not bytes, so a letter is never split. */
    public static function truncate_text($text, $length = 200) {
        $text = (string) $text;
        if (mb_strlen($text, 'UTF-8') <= $length) {
            return $text;
        }

        $truncated = mb_substr($text, 0, $length, 'UTF-8');
        $last_space = mb_strrpos($truncated, ' ', 0, 'UTF-8');

        if ($last_space !== false) {
            $truncated = mb_substr($truncated, 0, $last_space, 'UTF-8');
        }

        return $truncated . '...';
    }

    public static function get_event_url($event) {
        $base = trim(get_option('iarf_cal_event_url_base', 'event'), '/');
        if ($base === '') {
            $base = 'event';
        }

        // Ensure we have a slug. The slug should always be generated on event creation/update.
        if (empty($event->slug)) {
            // Slugs are essential for permalinks. Fallback to a non-functional link if missing.
            return '#';
        }

        $default_page_id = get_option('iarf_cal_default_page', 0);

        if ($default_page_id) {
            $page_url = get_permalink($default_page_id);
            // get_permalink() returns a URL with a trailing slash (usually).
            return trailingslashit(rtrim($page_url, '/')) . trailingslashit($base) . $event->slug . '/';
        }

        return home_url(trailingslashit('/' . $base . '/' . $event->slug));
    }

    public static function get_ics_url($event) {
        if (empty($event->start_date)) {
            return '';
        }

        if (empty($event->slug)) {
            $event->slug = IARF_Cal_Database::generate_slug($event->title, $event->id);
        }
        return add_query_arg('iarf_cal_ics_export', $event->slug, home_url('/'));
    }

    /** The id of the video in a YouTube address, or an empty string. */
    public static function get_youtube_id($url) {
        $pattern = '/(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?)\/|.*[?&]v=)|youtu\.be\/)([^"&?\/\s]{11})/';

        if (preg_match($pattern, $url, $matches)) {
            return preg_match('/^[\w-]{11}$/', $matches[1]) ? $matches[1] : '';
        }

        return '';
    }

    public static function get_google_calendar_url($event) {
        if (empty($event->start_date)) {
            return '';
        }

        if (self::is_all_day_event($event)) {
            list($start_local, $end_exclusive) = self::get_all_day_export_range($event);
            if (!$start_local || !$end_exclusive) {
                return '';
            }
            $gcal_start = $start_local->format('Ymd');
            $gcal_end = $end_exclusive->format('Ymd');
        } else {
        // Dates are already in UTC from the database
        $start_date = new DateTime($event->start_date, new DateTimeZone('UTC'));
        // If end_date is not set or same as start, let's default to one hour duration for calendar event
        if (empty($event->end_date) || $event->end_date === $event->start_date) {
            $end_date = clone $start_date;
            $end_date->add(new DateInterval('PT1H')); // Default to 1 hour duration
        } else {
            $end_date = new DateTime($event->end_date, new DateTimeZone('UTC'));
        }

        $gcal_start = $start_date->format('Ymd\THis\Z');
        $gcal_end = $end_date->format('Ymd\THis\Z');
        }

        $details = self::export_details($event);
        $location = self::export_location($event);

        $url = 'https://www.google.com/calendar/render?action=TEMPLATE';
        $url .= '&text=' . urlencode($event->title);
        $url .= '&dates=' . $gcal_start . '/' . $gcal_end;
        $url .= '&details=' . urlencode($details);
        $url .= '&location=' . urlencode(trim($location));
        $url .= '&sf=true&output=xml';

        return $url;
    }

    /**
     * The .ics text for the person asking for it. The meeting link follows their access.
     *
     * @param object $event Event row.
     * @return string
     */
    public static function ics_for_current_user($event) {
        $event = IARF_Cal_Meeting_Links::project($event, IARF_Cal_Database::current_user_has_member_access());
        return self::build_ics($event);
    }

    /** Sends the event as an .ics download and stops. */
    public static function generate_ics_file($event) {
        $ics = self::ics_for_current_user($event);
        if ('' === $ics) {
            return '';
        }
        $slug = $event->slug ?: sanitize_title($event->title);
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $slug . '.ics"');
        echo $ics;
        exit;
    }

    /** The event as one VCALENDAR: CRLF lines, folded to 75 octets (RFC 5545). */
    public static function build_ics($event) {
        if (empty($event->start_date)) {
            return '';
        }

        $is_all_day = self::is_all_day_event($event);
        if ($is_all_day) {
            list($start_local, $end_exclusive) = self::get_all_day_export_range($event);
            if (!$start_local || !$end_exclusive) {
                return '';
            }
            $ics_start = $start_local->format('Ymd');
            $ics_end = $end_exclusive->format('Ymd');
        } else {
            // Dates are already in UTC from the database
            $start_date = new DateTime($event->start_date, new DateTimeZone('UTC'));
            // If end_date is not set or same as start, default to one hour duration
            if (empty($event->end_date) || $event->end_date === $event->start_date) {
                $end_date = clone $start_date;
                $end_date->add(new DateInterval('PT1H'));
            } else {
                $end_date = new DateTime($event->end_date, new DateTimeZone('UTC'));
            }
            $ics_start = $start_date->format('Ymd\THis\Z');
            $ics_end = $end_date->format('Ymd\THis\Z');
        }

        $owner = str_replace( '//', ' ', iarf_network_short_name() );
        return IARF_ICS_Writer::calendar(
            array(
                'PRODID:-//' . $owner . '//' . $owner . ' Calendar//EN',
                'CALSCALE:GREGORIAN',
            ),
            array(
                array(
                    'uid'         => $event->id . '@' . parse_url(home_url(), PHP_URL_HOST),
                    'stamp'       => gmdate('Ymd\THis\Z'),
                    'all_day'     => $is_all_day,
                    'start'       => $ics_start,
                    'end'         => $ics_end,
                    'summary'     => (string) $event->title,
                    'description' => self::export_details($event),
                    'location'    => self::export_location($event),
                    'url'         => (string) self::export_link($event),
                ),
            )
        );
    }

    /**
     * Where a saved copy of the event leads. An event projected from a course leads to its
     * session page: the projection never copies a meeting link into the calendar, and the
     * session page shows the joining details to those who may see them. Any other event leads to its page in this calendar.
     */
    private static function export_link($event) {
        if (self::is_course_session_event($event)) {
            return esc_url_raw((string) $event->course_link);
        }
        return self::get_event_url($event);
    }

    private static function is_course_session_event($event) {
        return isset($event->source_type, $event->course_link)
            && 'iarf_lms' === $event->source_type
            && '' !== esc_url_raw((string) $event->course_link);
    }

    /** The description both exports share: the link first, then the event's own text. */
    private static function export_details($event) {
        if (self::is_course_session_event($event)) {
            /* translators: %s: the address of the course session's page. */
            $lead = sprintf(__('Session page: %s', 'iarf-network'), self::export_link($event));
        } else {
            $lead = "For more details, visit: " . self::get_event_url($event);
        }
        $details = $lead . "\n\n" . iarf_plain_text_lines($event->description);
        if ($event->location_type === 'online' && !empty($event->online_link)) {
            $details .= "\n\nJoin online: " . $event->online_link;
        }
        return $details;
    }

    private static function export_location($event) {
        if ($event->location_type === 'online') {
            return 'Online';
        }
        $location = (string) $event->location_detail;
        if (!empty($event->country)) {
            $location .= ', ' . $event->country;
        }
        return trim($location);
    }

}
