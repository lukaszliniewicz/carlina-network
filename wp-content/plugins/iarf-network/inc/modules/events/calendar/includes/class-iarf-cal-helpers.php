<?php
if (!function_exists('iarf_cal_public_cache_group')) {
    function iarf_cal_public_cache_group() {
        return 'iarf_cal_public';
    }
}

if (!function_exists('iarf_cal_public_cache_ttl')) {
    function iarf_cal_public_cache_ttl() {
        /**
         * Filters how many seconds public calendar data stays cached.
         * Return a number of seconds; the default is five minutes.
         */
        return (int) apply_filters('iarf_cal_public_cache_ttl', 5 * MINUTE_IN_SECONDS);
    }
}

if (!function_exists('iarf_cal_public_cache_enabled')) {
    function iarf_cal_public_cache_enabled() {
        if (defined('IARF_CAL_DISABLE_PUBLIC_CACHE') && IARF_CAL_DISABLE_PUBLIC_CACHE) {
            return false;
        }

        return !is_admin() && !is_user_logged_in();
    }
}

if (!function_exists('iarf_cal_get_public_cache_version')) {
    function iarf_cal_get_public_cache_version() {
        $version = get_option('iarf_cal_public_cache_version', '');
        if (is_string($version) && $version !== '') {
            return $version;
        }

        $version = (string) microtime(true);
        update_option('iarf_cal_public_cache_version', $version, false);
        return $version;
    }
}

if (!function_exists('iarf_cal_bump_public_cache_version')) {
    function iarf_cal_bump_public_cache_version() {
        static $version_sequence = 0;

        ++$version_sequence;
        $version = function_exists('wp_generate_uuid4')
            ? wp_generate_uuid4()
            : (string) microtime(true) . '-' . $version_sequence;
        $version = (string) $version;
        update_option('iarf_cal_public_cache_version', $version, false);
        return $version;
    }
}

if (!function_exists('iarf_cal_normalize_public_cache_part')) {
    function iarf_cal_normalize_public_cache_part($value) {
        if ($value instanceof WP_REST_Request) {
            $value = $value->get_params();
        }

        if (is_object($value)) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            ksort($value);
            foreach ($value as $key => $item) {
                $value[$key] = iarf_cal_normalize_public_cache_part($item);
            }
            return $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($value === null) {
            return '';
        }

        return (string) $value;
    }
}

if (!function_exists('iarf_cal_public_cache_key')) {
    function iarf_cal_public_cache_key($type, $parts = array()) {
        $payload = array(
            'blog_id' => get_current_blog_id(),
            'type'    => sanitize_key($type),
            // Cached answers hold translated text: key on the resolved
            // language, never on a request parameter (TR-69).
            'locale'  => function_exists('determine_locale') ? determine_locale() : get_locale(),
            'version' => iarf_cal_get_public_cache_version(),
            'parts'   => iarf_cal_normalize_public_cache_part($parts),
        );

        return 'iarf_cal_' . md5(wp_json_encode($payload));
    }
}

if (!function_exists('iarf_cal_public_cache_get')) {
    function iarf_cal_public_cache_get($key) {
        if (!iarf_cal_public_cache_enabled()) {
            return false;
        }

        $cached = wp_cache_get($key, iarf_cal_public_cache_group());
        if (!is_array($cached) || !array_key_exists('value', $cached)) {
            return false;
        }

        return $cached['value'];
    }
}

if (!function_exists('iarf_cal_public_cache_set')) {
    function iarf_cal_public_cache_set($key, $value) {
        if (!iarf_cal_public_cache_enabled()) {
            return false;
        }

        return wp_cache_set(
            $key,
            array('value' => $value),
            iarf_cal_public_cache_group(),
            iarf_cal_public_cache_ttl()
        );
    }
}

if (!function_exists('iarf_cal_public_events_cache_params_are_safe')) {
    function iarf_cal_public_events_cache_params_are_safe($request_or_params) {
        if (!iarf_cal_public_cache_enabled()) {
            return false;
        }

        $params = $request_or_params instanceof WP_REST_Request
            ? $request_or_params->get_params()
            : (array) $request_or_params;

        $context = isset($params['context']) ? sanitize_key($params['context']) : 'view';
        if (!in_array($context, array('view', 'embed'), true)) {
            return false;
        }

        if (!empty($params['working_group'])) {
            return false;
        }

        foreach (array('share_token', 'collection_share_token', 'subscription_token', 'roster_token', 'nonce', '_wpnonce') as $unsafe_param) {
            if (!empty($params[$unsafe_param])) {
                return false;
            }
        }

        return true;
    }
}

foreach (array('iarf_cal_default_page', 'iarf_cal_event_url_base', 'iarf_cal_default_image_id') as $iarf_cal_public_option) {
    add_action('add_option_' . $iarf_cal_public_option, 'iarf_cal_bump_public_cache_version', 10, 0);
    add_action('update_option_' . $iarf_cal_public_option, 'iarf_cal_bump_public_cache_version', 10, 0);
    add_action('delete_option_' . $iarf_cal_public_option, 'iarf_cal_bump_public_cache_version', 10, 0);
}


require_once __DIR__ . '/traits/trait-iarf-cal-context-helpers.php';
require_once __DIR__ . '/traits/trait-iarf-cal-media-export-helpers.php';
require_once __DIR__ . '/traits/trait-iarf-cal-email-templates.php';
require_once __DIR__ . '/traits/trait-iarf-cal-display-projection.php';
require_once __DIR__ . '/traits/trait-iarf-cal-notification-reminders.php';
require_once __DIR__ . '/traits/trait-iarf-cal-rendering.php';
require_once __DIR__ . '/traits/trait-iarf-cal-roster-notifications.php';

/**
 * Source-compatible facade for the embedded and standalone Calendar runtimes.
 */
class IARF_Cal_Helpers {
    use IARF_Cal_Context_Helpers_Trait;
    use IARF_Cal_Media_Export_Helpers_Trait;
    use IARF_Cal_Email_Templates_Trait;
    use IARF_Cal_Display_Projection_Trait;
    use IARF_Cal_Notification_Reminders_Trait;
    use IARF_Cal_Rendering_Trait;
    use IARF_Cal_Roster_Notifications_Trait;
}

function iarf_cal_event_image_is_public($event) {
    if (empty($event) || empty($event->id)) {
        return false;
    }

    $is_public = isset($event->status)
        && (string) $event->status === 'approved'
        && empty($event->working_group_id)
        && empty($event->allowed_users);

    /**
     * Filters whether an event's picture may be public rather than kept in protected storage.
     * Return a boolean; by default only pictures of approved events with no working group and no allowed-users list are public.
     */
    return (bool) apply_filters('iarf_cal_event_image_is_public', $is_public, $event);
}

function iarf_cal_register_event_image_source($event, $reason = 'event_saved') {
    if (
        empty($event)
        || empty($event->image_id)
        || !iarf_cal_event_image_is_public($event)
        || !function_exists('iarf_platform_media_enqueue_source')
    ) {
        return false;
    }

    $attachment_id = (int) $event->image_id;
    if ($attachment_id <= 0 || get_post_type($attachment_id) !== 'attachment' || !wp_attachment_is_image($attachment_id)) {
        return false;
    }

    iarf_platform_media_enqueue_source(array(
        'product'       => 'calendar',
        'source_type'   => 'event_image',
        'source_id'     => (string) (int) $event->id,
        'attachment_id' => $attachment_id,
        'path'          => get_attached_file($attachment_id) ?: '',
        'url'           => wp_get_attachment_url($attachment_id) ?: '',
        'visibility'    => 'public',
        'public'        => true,
        'object_id'     => (int) $event->id,
        'profile'       => 'public-webp-card',
    ), $reason);

    return true;
}

function iarf_cal_audit_event_images($args = array()) {
    global $wpdb;

    $args = is_array($args) ? $args : array();
    $limit = isset($args['limit']) ? max(1, min(500, (int) $args['limit'])) : 50;
    $cursor = isset($args['cursor']) ? max(0, (int) $args['cursor']) : 0;
    $write = !empty($args['write']);
    $table = $wpdb->prefix . 'iarf_cal_events';

    $events = $wpdb->get_results($wpdb->prepare(
        "SELECT id, title, image_id, image_url, status, working_group_id
         FROM {$table}
         WHERE id > %d
           AND (COALESCE(image_id, 0) > 0 OR COALESCE(image_url, '') <> '')
         ORDER BY id ASC
         LIMIT %d",
        $cursor,
        $limit
    ));

    $stats = array(
        'success'            => true,
        'dry_run'            => !$write,
        'cursor'             => $cursor,
        'next_cursor'        => !empty($events) ? max(array_map(function($event) { return (int) $event->id; }, $events)) : $cursor,
        'done'               => count($events) < $limit,
        'events_scanned'     => count($events),
        'already_has_id'     => 0,
        'resolved_from_url'  => 0,
        'unresolved_url'     => 0,
        'public_candidates'  => 0,
        'rows_updated'       => 0,
        'sources_registered' => 0,
        'sample'             => array(),
    );

    foreach ($events as $event) {
        $attachment_id = (int) $event->image_id;
        $resolved = 0;
        $action = 'none';

        if ($attachment_id > 0 && get_post_type($attachment_id) === 'attachment') {
            $stats['already_has_id']++;
            $resolved = $attachment_id;
            $action = 'has_image_id';
        } elseif (!empty($event->image_url)) {
            $resolved = IARF_Cal_Helpers::resolve_event_image_attachment_id($event->image_url);
            if ($resolved > 0) {
                $stats['resolved_from_url']++;
                $action = 'backfill_image_id';
            } else {
                $stats['unresolved_url']++;
                $action = 'unresolved_url';
            }
        }

        $event->image_id = $resolved;
        if (iarf_cal_event_image_is_public($event)) {
            $stats['public_candidates']++;
        }

        if ($write && $resolved > 0 && $attachment_id !== $resolved) {
            $updated = $wpdb->update(
                $table,
                array('image_id' => $resolved, 'updated_at' => gmdate('Y-m-d H:i:s')),
                array('id' => (int) $event->id),
                array('%d', '%s'),
                array('%d')
            );
            if ($updated !== false) {
                $stats['rows_updated']++;
                if (method_exists('IARF_Cal_Database', 'sync_shadow_post')) {
                    IARF_Cal_Database::sync_shadow_post((int) $event->id);
                }
            }
        }

        if ($write && $resolved > 0 && iarf_cal_register_event_image_source($event, 'calendar_media_audit')) {
            $stats['sources_registered']++;
        }

        if (count($stats['sample']) < 10) {
            $stats['sample'][] = array(
                'event_id'      => (int) $event->id,
                'action'        => $action,
                'image_id'      => $resolved,
                'has_image_url' => !empty($event->image_url),
                'public'        => iarf_cal_event_image_is_public($event),
            );
        }
    }

    return $stats;
}

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('iarf-cal audit-event-images', function($args, $assoc_args) {
        unset($args);
        $stats = iarf_cal_audit_event_images(array(
            'limit'  => isset($assoc_args['limit']) ? (int) $assoc_args['limit'] : 50,
            'cursor' => isset($assoc_args['cursor']) ? (int) $assoc_args['cursor'] : 0,
            'write'  => !empty($assoc_args['write']),
        ));

        WP_CLI::line(wp_json_encode($stats, JSON_PRETTY_PRINT));
    });
}
