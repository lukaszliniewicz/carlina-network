<?php

if (!defined('ABSPATH')) {
    exit;
}
require_once dirname(__DIR__, 4) . '/services/class-media-private-folder.php';

class IARF_Cal_Protected_Media {
    const META_KEY = '_iarf_cal_protected_media';
    const EVENT_UPLOAD_META_KEY = '_iarf_cal_event_upload';
    const PICTURE_ERROR_META = '_iarf_cal_picture_error';
    const PICTURE_UPLOAD_FIELD = 'picture';
    const PICTURE_EXTENSIONS = array(
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    );
    const QUEUE_OPTION = 'iarf_cal_protected_media_queue';
    const CRON_HOOK = 'iarf_cal_process_protected_media';
    const SCAN_HOOK = 'iarf_cal_scan_protected_media_event';
    const SCAN_FAILURES_PREFIX = 'iarf_cal_picture_scan_failures_';
    const SCAN_RETRY_SECONDS = 600;
    const SCAN_MAX_TRIES = 3;
    const QUALITY = 82;
    const AUDIT_MAX_PATHS = 100;
    const AUDIT_MAX_SNAPSHOTS = 1000;
    const AUDIT_PAGE_SIZE = 200;

    public static function register_hooks() {
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_action(self::CRON_HOOK, array(__CLASS__, 'process_queue'));
        add_action(self::SCAN_HOOK, static function ($event_id): void { self::scan_event($event_id); }, 10, 1);
        add_action('delete_attachment', array(__CLASS__, 'handle_attachment_deleted'), 10, 1);

        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('iarf-cal migrate-protected-media', array(__CLASS__, 'cli_migrate'));
            WP_CLI::add_command('iarf-cal process-protected-media', array(__CLASS__, 'cli_process'));
        }
    }

    public static function register_routes() {
        register_rest_route('iarf-calendar/v1', '/protected-media/(?P<event_id>\d+)/(?P<profile>[a-z0-9_-]+)', array(
            'methods'             => array('GET', 'HEAD'),
            'callback'            => array(__CLASS__, 'serve'),
            'permission_callback' => '__return_true',
        ));
        register_rest_route('iarf-cal/v1', '/event-picture', array(
            'methods'             => 'POST',
            'callback'            => array(__CLASS__, 'upload_event_picture'),
            'permission_callback' => array(__CLASS__, 'can_upload_event_picture'),
        ));
    }

    /** Every approved member can add an event picture, as with the other uploads of the app. */
    public static function can_upload_event_picture() {
        $user_id = get_current_user_id();
        if ($user_id <= 0 || !IARF_Cal_Database::user_has_member_access($user_id)) {
            return false;
        }
        // Most members have no upload right in WordPress itself; they upload through the app, under the app's own rule.
        return current_user_can('upload_files')
            || (function_exists('iarf_user_can_manage_own_app_media') && iarf_user_can_manage_own_app_media($user_id));
    }

    public static function upload_event_picture(WP_REST_Request $request) {
        /** @var array<string, mixed> $files */
        $files = $request->get_file_params();
        $file = isset($files[self::PICTURE_UPLOAD_FIELD]) && is_array($files[self::PICTURE_UPLOAD_FIELD])
            ? $files[self::PICTURE_UPLOAD_FIELD]
            : array();
        $source = isset($file['tmp_name']) && is_string($file['tmp_name']) ? $file['tmp_name'] : '';
        if ('' === $source || UPLOAD_ERR_OK !== (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) || !is_uploaded_file($source)) {
            return new WP_Error('iarf_cal_picture_missing', __('Choose a picture to upload.', 'iarf-network'), array('status' => 400));
        }
        if ((int) ($file['size'] ?? 0) > wp_max_upload_size()) {
            return new WP_Error('iarf_cal_picture_too_large', __('The picture is too large to upload.', 'iarf-network'), array('status' => 413));
        }
        $stored = self::store_event_picture($source, (string) ($file['name'] ?? ''), get_current_user_id());
        if (is_wp_error($stored)) {
            return $stored;
        }
        return new WP_REST_Response($stored, 201);
    }

    /**
     * Store an uploaded picture in protected storage only. Its public file is
     * written later, when an event that uses it is public (restore_public_attachment).
     * The protected copy is made before the attachment is kept, and undone if anything fails.
     */
    public static function store_event_picture($source, $original_name, $user_id) {
        $info = is_string($source) && is_file($source) ? @getimagesize($source) : false;
        if (!is_array($info)) {
            return new WP_Error('iarf_cal_picture_type', __('Upload a JPEG, PNG, GIF or WebP picture.', 'iarf-network'), array('status' => 415));
        }
        $mime = (string) $info['mime'];
        $extension = self::PICTURE_EXTENSIONS[$mime] ?? '';
        if ('' === $extension) {
            return new WP_Error('iarf_cal_picture_type', __('Upload a JPEG, PNG, GIF or WebP picture.', 'iarf-network'), array('status' => 415));
        }
        // What is stored is a copy without the place and the other details a camera writes into a picture. It may have been
        // turned upright, so the size is read from the copy. The copy goes when $picture goes out of scope.
        $picture = IARF_Media_Picture_Copy::prepare($source);
        $info = is_wp_error($picture) ? false : @getimagesize($picture->path());
        if (is_wp_error($picture) || !is_array($info)) {
            return new WP_Error('iarf_cal_picture_unreadable', __('The picture could not be read.', 'iarf-network'), array('status' => 422));
        }
        $source = $picture->path();
        $width = (int) $info[0];
        $height = (int) $info[1];

        $uploads = wp_get_upload_dir();
        if (!empty($uploads['error']) || '' === (string) $uploads['basedir']) {
            return new WP_Error('iarf_cal_media_storage_unavailable', __('The picture could not be stored.', 'iarf-network'), array('status' => 503));
        }
        $stem = sanitize_file_name(pathinfo((string) $original_name, PATHINFO_FILENAME));
        $name = wp_unique_filename((string) $uploads['path'], ('' !== $stem ? $stem : 'picture') . '.' . $extension);
        $folder = trim((string) $uploads['subdir'], '/');
        $relative = ('' === $folder ? '' : $folder . '/') . $name;

        // The public path is only recorded here; no file is written to it.
        $attachment_id = wp_insert_attachment(array(
            'post_title'     => sanitize_text_field(pathinfo($name, PATHINFO_FILENAME)),
            'post_mime_type' => $mime,
            'post_status'    => 'private',
            'post_author'    => (int) $user_id,
        ), trailingslashit((string) $uploads['basedir']) . $relative, 0, true);
        if (is_wp_error($attachment_id)) {
            return new WP_Error('iarf_cal_media_storage_unavailable', __('The picture could not be stored.', 'iarf-network'), array('status' => 503));
        }
        $attachment_id = (int) $attachment_id;

        $key = $attachment_id . '/original.' . $extension;
        $target = self::path_for_key($key, false);
        if (!self::copy_picture_file($source, $target)) {
            return self::discard_stored_picture($attachment_id, is_string($target) ? $target : '');
        }
        self::normalize_permissions($target);

        $metadata = array('file' => $relative, 'width' => $width, 'height' => $height, 'sizes' => array(), 'image_meta' => array());
        $registry = array(
            'original_key'   => $key,
            'attached_file'  => $relative,
            'original_name'  => $name,
            'mime_type'      => $mime,
            'width'          => $width,
            'height'         => $height,
            'generation'     => time(),
            'profiles'       => array(),
            'public_removed' => true,
            'source_attachment_id' => $attachment_id,
        );
        if (false === update_post_meta($attachment_id, '_wp_attachment_metadata', $metadata)
            || false === update_post_meta($attachment_id, self::META_KEY, $registry)
            || false === update_post_meta($attachment_id, self::EVENT_UPLOAD_META_KEY, '1')
        ) {
            return self::discard_stored_picture($attachment_id, $target);
        }
        self::queue($attachment_id);

        return array('attachment_id' => $attachment_id, 'width' => $width, 'height' => $height, 'mime_type' => $mime);
    }

    /**
     * The one place a picture file is copied, and the one place its copy is compared with the
     * original, by size. A copy that fails or comes out a different size is removed again.
     */
    private static function copy_picture_file($source, $target) {
        if (!is_string($source) || !is_file($source) || !is_string($target) || !IARF_Media_Private_Folder::make_dir(dirname($target))) {
            return false;
        }
        if (copy($source, $target) && filesize($target) === filesize($source)) {
            return true;
        }
        @unlink($target);
        return false;
    }

    /**
     * An attachment is 'inherit' while a public file exists, like any uploaded picture, and
     * 'private' when it has none, so anonymous listings and attachment pages do not show it.
     */
    private static function set_attachment_status($attachment_id, $status) {
        $attachment_id = (int) $attachment_id;
        if ($attachment_id > 0 && get_post_status($attachment_id) !== $status) {
            wp_update_post(array('ID' => $attachment_id, 'post_status' => $status));
        }
    }

    /**
     * Pictures uploaded from an event form that no event uses now: a form closed without saving, a
     * picture replaced before the save, or an event that was deleted. They stay private; this counts them.
     */
    public static function count_unused_event_uploads() {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_type = 'attachment' AND NOT EXISTS (SELECT 1 FROM %i e WHERE e.image_id = p.ID)",
            self::EVENT_UPLOAD_META_KEY,
            '1',
            $wpdb->prefix . 'iarf_cal_events'
        ));
    }

    /**
     * A deleted picture takes its protected copy and its queue entry along.
     */
    public static function handle_attachment_deleted($attachment_id) {
        self::remove_protected_copy((int) $attachment_id);
    }

    /**
     * A picture that no event uses any more takes its protected copy along, as a deleted event does. The attachment
     * stays in the media library. Callers run this after the rows have gone and, in a transaction, after its commit.
     *
     * @param array<int,int> $attachment_ids Pictures of the deleted events.
     */
    public static function release_unused_pictures($attachment_ids) {
        global $wpdb;
        $events_table = $wpdb->prefix . 'iarf_cal_events';
        foreach (array_unique(array_map('intval', (array) $attachment_ids)) as $attachment_id) {
            if ($attachment_id <= 0) {
                continue;
            }
            $used = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE image_id = %d", $events_table, $attachment_id));
            if (0 === $used) {
                self::remove_protected_copy($attachment_id);
            }
        }
    }

    /**
     * Removes the copy's folder only when it holds the picture's own files. Anything else in it, such as a folder or
     * a link, leaves the folder in place.
     */
    private static function remove_protected_copy($attachment_id) {
        $attachment_id = (int) $attachment_id;
        if ($attachment_id <= 0) {
            return;
        }
        $queue = get_option(self::QUEUE_OPTION, array());
        if (is_array($queue) && array_key_exists($attachment_id, $queue)) {
            unset($queue[$attachment_id]);
            update_option(self::QUEUE_OPTION, $queue, false);
        }
        $base = self::base_choice();
        if (is_wp_error($base)) {
            return;
        }
        $folder = wp_normalize_path($base . '/' . $attachment_id);
        if (strpos($folder, trailingslashit($base)) !== 0 || !is_dir($folder) || is_link($folder)) {
            return;
        }
        $names = array_values(array_diff(scandir($folder) ?: array(), array('.', '..')));
        foreach ($names as $name) {
            $path = $folder . '/' . $name;
            if (!is_file($path) || is_link($path)) {
                return;
            }
        }
        foreach ($names as $name) {
            @unlink($folder . '/' . $name);
        }
        @rmdir($folder);
    }

    private static function discard_stored_picture($attachment_id, $protected_path) {
        if ('' !== $protected_path) {
            @unlink($protected_path);
        }
        wp_delete_attachment((int) $attachment_id, true);
        return new WP_Error('iarf_cal_media_copy_failed', __('The picture could not be stored.', 'iarf-network'), array('status' => 503));
    }

    public static function sync_event($event) {
        if (empty($event) || empty($event->id) || empty($event->image_id)) {
            return false;
        }

        if (function_exists('iarf_cal_event_image_is_public') && iarf_cal_event_image_is_public($event)) {
            return self::restore_public_attachment((int) $event->image_id);
        }

        $result = self::protect_attachment((int) $event->image_id, (int) $event->id, (int) ($event->wp_post_id ?? 0));
        if (is_wp_error($result)) {
            update_post_meta((int) $event->image_id, self::PICTURE_ERROR_META, array('code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'time' => time()));
        } else {
            delete_post_meta((int) $event->image_id, self::PICTURE_ERROR_META);
        }
        return $result;
    }

    /**
     * The picture side of an event save. A public picture is restored at once, as before. A restricted picture is
     * checked by the background job, and only when the write changed what the check depends on.
     *
     * @param object|null $event           The event row as saved.
     * @param bool        $picture_changed Whether the write changed the picture, the status, the group or the people.
     * @return mixed The restore's result for a public event, true when a check was queued, false otherwise.
     */
    public static function apply_event_save($event, $picture_changed = true) {
        if (empty($event) || empty($event->id) || empty($event->image_id)) {
            return false;
        }
        if (function_exists('iarf_cal_event_image_is_public') && iarf_cal_event_image_is_public($event)) {
            return self::sync_event($event);
        }
        return $picture_changed ? self::defer_event_scan($event) : false;
    }

    /**
     * A restricted event's picture is checked by a background job rather than by the save. Until the job has run, an
     * uploaded picture is held private, so no attachment page or listing shows it. Its public copy goes only as the check
     * decides. Saves of the same event share one pending job.
     *
     * @param object $event The event row as saved.
     * @return bool True when a check is pending.
     */
    public static function defer_event_scan($event) {
        if (empty($event->id) || empty($event->image_id)) {
            return false;
        }
        if (self::is_event_upload((int) $event->image_id)) {
            self::set_attachment_status((int) $event->image_id, 'private');
        }
        self::schedule_scan((int) $event->id, 0);
        return true;
    }

    /**
     * The background job: checks one event's picture as the save used to, then acts on the answer. A failed check is tried
     * again after ten minutes, up to three tries in all, and a last failure is written to the log.
     *
     * @param int $event_id Event ID.
     * @return bool True when the check ran without a failure.
     */
    public static function scan_event($event_id) {
        $event_id = (int) $event_id;
        $failures_key = self::SCAN_FAILURES_PREFIX . $event_id;
        try {
            $event = IARF_Cal_Database::get_event($event_id);
            $result = $event && !empty($event->image_id) ? self::sync_event($event) : true;
        } catch (Throwable $error) {
            $result = new WP_Error('iarf_cal_picture_scan_failed', $error->getMessage());
        }
        if (!is_wp_error($result)) {
            delete_transient($failures_key);
            return true;
        }
        $tries = (int) get_transient($failures_key) + 1;
        if ($tries < self::SCAN_MAX_TRIES) {
            set_transient($failures_key, $tries, DAY_IN_SECONDS);
            self::schedule_scan($event_id, self::SCAN_RETRY_SECONDS);
        } else {
            delete_transient($failures_key);
            error_log(sprintf('Calendar: the picture of event %d could not be checked after %d tries: %s', $event_id, $tries, $result->get_error_message()));
        }
        return false;
    }

    private static function schedule_scan($event_id, $delay) {
        $args = array((int) $event_id);
        if (function_exists('iarf_notification_schedule_action')) {
            iarf_notification_schedule_action(self::SCAN_HOOK, $args, (int) $delay, 'iarf-calendar');
            return;
        }
        if (!wp_next_scheduled(self::SCAN_HOOK, $args)) {
            wp_schedule_single_event(time() + max(1, (int) $delay), self::SCAN_HOOK, $args);
        }
    }

    /**
     * A protected copy is current when it exists, was made from this attachment, and the attachment's file still has the
     * size and modification time noted with the copy. An upload has no public file, and the scan removes the public file
     * once it has decided, so the copy stands for the picture when there is no file to compare. A copy without notes is
     * noted by the caller.
     *
     * @param int   $attachment_id Attachment ID.
     * @param array $registry      The attachment's protected-media registry.
     * @return bool
     */
    private static function protected_copy_is_current($attachment_id, $registry) {
        if (isset($registry['source_attachment_id']) && (int) $registry['source_attachment_id'] !== (int) $attachment_id) {
            return false;
        }
        $source = get_attached_file((int) $attachment_id);
        if (!is_string($source) || '' === $source || !is_file($source) || !isset($registry['source_size'], $registry['source_mtime'])) {
            return true;
        }
        return (int) $registry['source_size'] === (int) filesize($source)
            && (int) $registry['source_mtime'] === (int) filemtime($source);
    }

    /**
     * Decide whether the public upload family for an event image can be removed.
     * The file goes only when this event's form uploaded it, no other calendar
     * event that is public uses it, and no post, page or course uses it. The
     * shadow posts of the events that are not public do not count as uses.
     * Missing integrations and incomplete audits fail closed.
     */
    public static function public_removal_audit($attachment_id, $event_id, $shadow_post_id = 0) {
        $attachment_id = (int) $attachment_id;
        $event_id = (int) $event_id;
        $shadow_post_id = (int) $shadow_post_id;
        $reasons = array();
        $complete = true;
        $retained = false;
        $shadow_ids = $shadow_post_id > 0 ? array($shadow_post_id => true) : array();

        if ($attachment_id <= 0 || $event_id <= 0) {
            return array('decision' => 'defer', 'reasons' => array('invalid_attachment_or_event'), 'complete' => false);
        }

        global $wpdb;
        if (!is_object($wpdb) || !method_exists($wpdb, 'prepare') || !method_exists($wpdb, 'get_var')) {
            return array('decision' => 'defer', 'reasons' => array('database_unavailable'), 'complete' => false);
        }

        $events_table = $wpdb->prefix . 'iarf_cal_events';
        if (!self::audit_table_exists($events_table, $table_exists)) {
            self::add_audit_reason($reasons, 'calendar_table_check_failed');
            $complete = false;
        } elseif (!$table_exists) {
            self::add_audit_reason($reasons, 'calendar_table_unavailable');
            $complete = false;
        } elseif (!self::audit_query_var(
            "SELECT COALESCE(NULLIF(parent_id, 0), id) FROM {$events_table} WHERE id = %d",
            array($event_id),
            $family_root
        ) || !is_numeric($family_root) || (int) $family_root < 1) {
            self::add_audit_reason($reasons, 'calendar_event_lookup_failed');
            $complete = false;
        } else {
            // A multi-session or worship series copies the picture onto its own rows; those are this event, not another one.
            self::audit_calendar_references($events_table, $attachment_id, (int) $family_root, $complete, $retained, $reasons, $shadow_ids);
        }

        $posts_table = $wpdb->posts ?? '';
        $postmeta_table = $wpdb->postmeta ?? '';
        $posts_ready = false;
        $postmeta_ready = false;
        if (!is_string($posts_table) || '' === $posts_table || !self::audit_table_exists($posts_table, $posts_ready) || !$posts_ready) {
            self::add_audit_reason($reasons, 'wordpress_posts_table_unavailable');
            $complete = false;
            $posts_ready = false;
        }
        if (!is_string($postmeta_table) || '' === $postmeta_table || !self::audit_table_exists($postmeta_table, $postmeta_ready) || !$postmeta_ready) {
            self::add_audit_reason($reasons, 'wordpress_postmeta_table_unavailable');
            $complete = false;
            $postmeta_ready = false;
        }

        $paths_complete = true;
        $paths = self::attachment_relative_paths($attachment_id, $paths_complete);
        if (!$paths_complete) {
            self::add_audit_reason($reasons, 'attachment_metadata_malformed');
            $complete = false;
        }

        if ($posts_ready && $postmeta_ready) {
            // The event's own shadow post and the shadow posts of non-public events are not uses of the picture.
            self::audit_post_references(
                "SELECT p.ID FROM {$postmeta_table} pm INNER JOIN {$posts_table} p ON p.ID = pm.post_id WHERE pm.meta_key = '_thumbnail_id' AND pm.meta_value = %s AND p.post_status NOT IN ('trash', 'auto-draft') AND p.ID > %d ORDER BY p.ID ASC LIMIT %d",
                array((string) $attachment_id),
                $shadow_ids,
                'wordpress_featured_check_failed',
                'wordpress_featured_reference',
                $complete,
                $retained,
                $reasons
            );

            // Every post is read here, so the plain word is looked for first, byte by byte: the pattern alone took 13 seconds on 22,000 posts.
            $body_clauses = array();
            $body_args = array();
            foreach (array('wp-image-' . $attachment_id, 'attachment_' . $attachment_id) as $mark) {
                $body_clauses[] = '(p.post_content LIKE BINARY %s AND p.post_content REGEXP %s)';
                $body_args[] = '%' . self::esc_like($mark) . '%';
                $body_args[] = '(^|[^0-9])' . $mark . '([^0-9]|$)';
            }
            foreach ($paths as $path) {
                $body_clauses[] = 'p.post_content LIKE BINARY %s';
                $body_args[] = '%' . self::esc_like($path) . '%';
            }
            self::audit_post_references(
                "SELECT p.ID FROM {$posts_table} p WHERE p.post_status NOT IN ('trash', 'auto-draft') AND (" . implode(' OR ', $body_clauses) . ') AND p.ID > %d ORDER BY p.ID ASC LIMIT %d',
                $body_args,
                $shadow_ids,
                'wordpress_body_check_failed',
                'wordpress_body_reference',
                $complete,
                $retained,
                $reasons
            );
        }

        self::audit_network_references($attachment_id, $complete, $retained, $reasons);
        self::audit_lms_references($attachment_id, $paths, $complete, $retained, $reasons);

        if ($retained) {
            return array('decision' => 'retain', 'reasons' => $reasons, 'complete' => $complete);
        }
        if (!$complete) {
            return array('decision' => 'defer', 'reasons' => $reasons, 'complete' => false);
        }

        if (!self::is_event_upload($attachment_id)) {
            self::add_audit_reason($reasons, 'not_uploaded_for_event');
            return array('decision' => 'retain', 'reasons' => $reasons, 'complete' => true);
        }
        return array('decision' => 'allow', 'reasons' => $reasons, 'complete' => true);
    }

    /**
     * The decision that needs no search through the site, or null. A series asks for each of its dates, so this matters:
     * a picture that was not uploaded for an event is never removed, and one without a public copy has nothing to remove.
     */
    private static function known_removal_decision($attachment_id, $registry) {
        if (!self::is_event_upload($attachment_id)) {
            return array('decision' => 'retain', 'reasons' => array('not_uploaded_for_event'));
        }
        if (!empty($registry['public_removed']) && !self::public_family_has_files($attachment_id)) {
            return array(
                'decision' => (string) ($registry['public_removal_status'] ?? 'allow'),
                'reasons' => (array) ($registry['public_removal_reasons'] ?? array()),
            );
        }
        return null;
    }

    /**
     * Whether the attachment was uploaded through an event form. A picture
     * chosen from the media library is not marked, so it stays public.
     */
    private static function is_event_upload($attachment_id) {
        return '1' === (string) get_post_meta((int) $attachment_id, self::EVENT_UPLOAD_META_KEY, true);
    }

    public static function apply_to_event($event) {
        if (empty($event) || empty($event->id) || empty($event->image_id)) {
            return $event;
        }
        if (function_exists('iarf_cal_event_image_is_public') && iarf_cal_event_image_is_public($event)) {
            return $event;
        }

        $registry = self::registry((int) $event->image_id);
        if (empty($registry['original_key']) || !self::path_for_key($registry['original_key'], true)) {
            if (self::is_event_upload((int) $event->image_id)) {
                // The protected copy is made by the background check. Until it exists, the picture of a restricted event is not shown.
                $event->image_url = '';
                $event->image_sizes = array();
                $event->image_width = 0;
                $event->image_height = 0;
            }
            return $event;
        }

        $viewer_id = get_current_user_id();
        if (!self::viewer_can_view($event, $viewer_id)) {
            $event->image_url = '';
            $event->image_sizes = array();
            return $event;
        }

        $fallback = self::signed_url((int) $event->id, 'original', $viewer_id, $registry);
        $sizes = array();
        foreach (self::profiles() as $profile => $definition) {
            $record = isset($registry['profiles'][$profile]) && is_array($registry['profiles'][$profile])
                ? $registry['profiles'][$profile]
                : array();
            $sizes[$profile] = array(
                'url'    => !empty($record['key']) ? self::signed_url((int) $event->id, $profile, $viewer_id, $registry) : $fallback,
                'width'  => !empty($record['width']) ? (int) $record['width'] : (int) ($registry['width'] ?? $definition['max_width']),
                'height' => !empty($record['height']) ? (int) $record['height'] : (int) ($registry['height'] ?? $definition['max_height']),
                'srcset' => '',
                'sizes'  => $definition['sizes'],
            );
        }

        $event->image_url = $sizes['hero']['url'] ?? $fallback;
        $event->image_sizes = $sizes;
        $event->image_width = $sizes['hero']['width'] ?? 0;
        $event->image_height = $sizes['hero']['height'] ?? 0;
        return $event;
    }

    public static function serve(WP_REST_Request $request) {
        $event_id = (int) $request['event_id'];
        $profile = sanitize_key((string) $request['profile']);
        $event = IARF_Cal_Database::get_event($event_id);
        if (!$event || empty($event->image_id)) {
            return new WP_Error('iarf_cal_media_event_missing', 'Protected event media was not found.', array('status' => 404));
        }

        $registry = self::registry((int) $event->image_id);
        $viewer_id = self::resolve_signed_viewer($request, $event_id, $profile, $registry);
        if ($viewer_id <= 0) {
            return new WP_Error('iarf_cal_media_signature_invalid', 'Protected event media was not found.', array('status' => 404));
        }
        if (!self::viewer_can_view($event, $viewer_id)) {
            return new WP_Error('iarf_cal_media_access_denied', 'Protected event media was not found.', array('status' => 404));
        }
        if (function_exists('iarf_cal_event_image_is_public') && iarf_cal_event_image_is_public($event)) {
            return new WP_Error('iarf_cal_media_not_protected', 'Protected event media was not found.', array('status' => 404));
        }

        $record = 'original' === $profile
            ? array('key' => $registry['original_key'] ?? '', 'mime_type' => $registry['mime_type'] ?? 'application/octet-stream')
            : ($registry['profiles'][$profile] ?? array());
        $path = !empty($record['key']) ? self::path_for_key($record['key'], true) : false;
        if (!$path) {
            $path = !empty($registry['original_key']) ? self::path_for_key($registry['original_key'], true) : false;
            $record['mime_type'] = $registry['mime_type'] ?? 'application/octet-stream';
        }
        if (!$path || !is_readable($path)) {
            return new WP_Error('iarf_cal_media_file_missing', 'Protected event media was not found.', array('status' => 404));
        }

        $size = (int) filesize($path);
        status_header(200);
        $mime_type = sanitize_mime_type((string) ($record['mime_type'] ?? '')) ?: 'application/octet-stream';
        header('Content-Type: ' . $mime_type);
        header('Content-Length: ' . $size);
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, noimageindex');
        $request_method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
            ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        if ($request_method !== 'HEAD') {
            readfile($path);
        }
        exit;
    }

    public static function process_queue($limit = 10) {
        $queue = get_option(self::QUEUE_OPTION, array());
        $queue = is_array($queue) ? $queue : array();
        $processed = 0;
        foreach (array_keys($queue) as $attachment_id) {
            if ($processed >= max(1, (int) $limit)) {
                break;
            }
            $result = self::generate_derivatives((int) $attachment_id);
            if (!is_wp_error($result)) {
                unset($queue[$attachment_id]);
            } else {
                $queue[$attachment_id]['attempts'] = (int) ($queue[$attachment_id]['attempts'] ?? 0) + 1;
                $queue[$attachment_id]['last_error'] = $result->get_error_message();
                if ($queue[$attachment_id]['attempts'] >= 3) {
                    unset($queue[$attachment_id]);
                }
            }
            $processed++;
        }
        update_option(self::QUEUE_OPTION, $queue, false);
        if (!empty($queue)) {
            self::schedule_queue();
        }
        return array('processed' => $processed, 'remaining' => count($queue));
    }

    /**
     * Count the pictures of events that are not public today. Without --apply nothing changes.
     * With --apply each picture gets its protected copy, and its public file goes only where the
     * removal rule allows it. Older pictures have no upload mark, so they keep their public file
     * until the owner decides how to treat them; the counts show how many that is. 'unused' counts the
     * pictures uploaded from a form that no event uses; they stay private.
     */
    public static function cli_migrate($args, $assoc_args) {
        unset($args);
        global $wpdb;
        $limit = max(1, min(500, (int) ($assoc_args['limit'] ?? 100)));
        $cursor = max(0, (int) ($assoc_args['cursor'] ?? 0));
        $apply = isset($assoc_args['apply']);
        $table = $wpdb->prefix . 'iarf_cal_events';
        $events = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE id > %d AND COALESCE(image_id, 0) > 0 AND (status <> 'approved' OR COALESCE(working_group_id, 0) > 0 OR COALESCE(allowed_users, '') <> '') ORDER BY id ASC LIMIT %d",
            $table,
            $cursor,
            $limit
        ));
        $stats = array(
            'dry_run'     => !$apply,
            'scanned'     => 0,
            'allow'       => 0,
            'retain'      => 0,
            'defer'       => 0,
            'protected'   => 0,
            'removed'     => 0,
            'failed'      => 0,
            'unused'      => self::count_unused_event_uploads(),
            'next_cursor' => $cursor,
            'done'        => count($events) < $limit,
        );
        foreach ($events as $event) {
            $stats['scanned']++;
            $stats['next_cursor'] = (int) $event->id;
            if (!$apply) {
                $audit = self::public_removal_audit((int) $event->image_id, (int) $event->id, (int) ($event->wp_post_id ?? 0));
                $decision = (string) ($audit['decision'] ?? 'defer');
                $stats[in_array($decision, array('allow', 'retain'), true) ? $decision : 'defer']++;
                continue;
            }
            $result = self::sync_event($event);
            if (!is_array($result)) {
                $stats['failed']++;
                WP_CLI::warning('Event ' . (int) $event->id . ': ' . (is_wp_error($result) ? $result->get_error_message() : 'the picture was not protected'));
                continue;
            }
            $stats['protected']++;
            $decision = (string) ($result['public_removal_status'] ?? 'defer');
            $stats[in_array($decision, array('allow', 'retain'), true) ? $decision : 'defer']++;
            if (!empty($result['public_removed'])) {
                $stats['removed']++;
            }
        }
        WP_CLI::line(wp_json_encode($stats, JSON_PRETTY_PRINT));
    }

    public static function cli_process($args, $assoc_args) {
        unset($args);
        WP_CLI::line(wp_json_encode(self::process_queue((int) ($assoc_args['limit'] ?? 50)), JSON_PRETTY_PRINT));
    }

    private static function protect_attachment($attachment_id, $event_id, $shadow_post_id = 0) {
        $shadow_post_id = (int) $shadow_post_id;
        $registry = self::registry($attachment_id);
        $existing = !empty($registry['original_key']) ? self::path_for_key($registry['original_key'], true) : false;
        $made = false;
        if (!$existing || !self::protected_copy_is_current($attachment_id, $registry)) {
            $source = get_attached_file($attachment_id);
            if (!$source || !is_readable($source)) {
                return new WP_Error('iarf_cal_media_source_missing', 'The event image source file is missing.');
            }
            $image = @getimagesize($source);
            $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION)) ?: 'bin';
            $key = $attachment_id . '/original.' . sanitize_key($extension);
            $target = self::path_for_key($key, false);
            if (is_wp_error($target)) {
                return $target;
            }
            if (!self::copy_picture_file($source, $target)) {
                return new WP_Error('iarf_cal_media_copy_failed', 'The event image could not be copied into protected storage.');
            }
            self::normalize_permissions($target);
            $registry = array(
                'original_key'  => $key,
                'attached_file' => (string) get_post_meta($attachment_id, '_wp_attached_file', true),
                'original_name' => wp_basename($source),
                'mime_type'     => (string) get_post_mime_type($attachment_id),
                'width'         => isset($image[0]) ? (int) $image[0] : 0,
                'height'        => isset($image[1]) ? (int) $image[1] : 0,
                'generation'    => time(),
                'profiles'      => array(),
                'public_removed'=> false,
                'source_attachment_id' => (int) $attachment_id,
                'source_size'   => (int) filesize($source),
                'source_mtime'  => (int) filemtime($source),
            );
            $made = true;
        } else {
            self::normalize_permissions($existing);
            foreach ((array) ($registry['profiles'] ?? array()) as $record) {
                if (!empty($record['key'])) {
                    $profile_path = self::path_for_key($record['key'], true);
                    if ($profile_path) {
                        self::normalize_permissions($profile_path);
                    }
                }
            }
            // A copy made before the notes existed is noted with the file it still matches.
            $source = get_attached_file($attachment_id);
            if (!isset($registry['source_size']) && is_string($source) && is_file($source)) {
                $registry['source_size'] = (int) filesize($source);
                $registry['source_mtime'] = (int) filemtime($source);
            }
        }

        $audit = self::known_removal_decision($attachment_id, $registry)
            ?? self::public_removal_audit($attachment_id, $event_id, $shadow_post_id);
        $removal_reasons = (array) ($audit['reasons'] ?? array());
        if ('allow' === ($audit['decision'] ?? 'defer')) {
            $removed_platform = false;
            $removed_family = false;
            try {
                $platform_ok = self::remove_platform_derivatives($attachment_id, $removed_platform, $removal_reasons);
            } catch (Throwable $error) {
                $platform_ok = false;
                self::add_audit_reason($removal_reasons, 'platform_derivative_removal_failed');
            }
            try {
                $family_ok = self::remove_public_family($attachment_id, $removed_family, $removal_reasons);
            } catch (Throwable $error) {
                $family_ok = false;
                self::add_audit_reason($removal_reasons, 'public_family_removal_failed');
            }
            if (!$platform_ok || !$family_ok) {
                self::add_audit_reason($removal_reasons, 'public_family_removal_not_confirmed');
            }
        }
        // The flag records what is on disk, so a picture with no public copy is removed and a failed removal stays public.
        $registry['public_removed'] = !self::public_family_has_files($attachment_id);
        $registry['public_removal_status'] = (string) ($audit['decision'] ?? 'defer');
        $registry['public_removal_reasons'] = array_values(array_unique($removal_reasons));
        update_post_meta($attachment_id, self::META_KEY, $registry);
        self::set_attachment_status($attachment_id, empty($registry['public_removed']) ? 'inherit' : 'private');
        // A rebuild gives the copy a new generation, which ends its signed links, so only a new copy or one without derivatives is rebuilt.
        if ($made || empty($registry['profiles'])) {
            self::queue($attachment_id);
        }
        return array(
            'protected' => true,
            'public_removed' => !empty($registry['public_removed']),
            'public_removal_status' => $registry['public_removal_status'],
            'public_removal_reasons' => $registry['public_removal_reasons'],
        );
    }

    private static function restore_public_attachment($attachment_id) {
        $registry = self::registry($attachment_id);
        if (empty($registry['original_key'])) {
            return false;
        }
        $source = self::path_for_key($registry['original_key'], true);
        $target = get_attached_file($attachment_id);
        if (!$source || !$target) {
            return new WP_Error('iarf_cal_media_restore_failed', 'The protected event image could not be restored for public delivery.');
        }
        if (is_file($target)) {
            if (!empty($registry['public_removed'])) {
                $registry['public_removed'] = false;
                update_post_meta($attachment_id, self::META_KEY, $registry);
            }
            self::set_attachment_status($attachment_id, 'inherit');
            return true;
        }
        if (!self::copy_picture_file($source, $target)) {
            return new WP_Error('iarf_cal_media_restore_failed', 'The protected event image could not be restored for public delivery.');
        }
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $metadata = wp_generate_attachment_metadata($attachment_id, $target);
        if (!empty($metadata)) {
            wp_update_attachment_metadata($attachment_id, $metadata);
        }
        $registry['public_removed'] = false;
        $registry['generation'] = time();
        update_post_meta($attachment_id, self::META_KEY, $registry);
        self::set_attachment_status($attachment_id, 'inherit');
        return true;
    }

    private static function generate_derivatives($attachment_id) {
        $registry = self::registry($attachment_id);
        $source = !empty($registry['original_key']) ? self::path_for_key($registry['original_key'], true) : false;
        if (!$source) {
            return new WP_Error('iarf_cal_media_source_missing', 'Protected image source is missing.');
        }
        $profiles = array();
        foreach (self::profiles() as $profile => $definition) {
            $key = $attachment_id . '/' . $profile . '.webp';
            $target = self::path_for_key($key, false);
            if (is_wp_error($target)) {
                return $target;
            }
            $result = self::convert_image($source, $target, $definition);
            if (is_wp_error($result)) {
                return $result;
            }
            $profiles[$profile] = array_merge($result, array('key' => $key, 'mime_type' => 'image/webp'));
        }
        $registry['profiles'] = $profiles;
        $registry['generation'] = time();
        update_post_meta($attachment_id, self::META_KEY, $registry);
        return true;
    }

    private static function convert_image($source, $target, $definition) {
        $image = @getimagesize($source);
        if (!$image) {
            return new WP_Error('iarf_cal_media_invalid_image', 'Protected media is not a supported image.');
        }
        $scale = min(1, $definition['max_width'] / $image[0], $definition['max_height'] / $image[1]);
        $width = max(1, (int) round($image[0] * $scale));
        $height = max(1, (int) round($image[1] * $scale));
        $binary = self::cwebp_binary();
        if ($binary) {
            $command = escapeshellarg($binary) . ' -quiet -mt -metadata none -q ' . self::QUALITY . ' -resize ' . $width . ' ' . $height . ' ' . escapeshellarg($source) . ' -o ' . escapeshellarg($target);
            $output = array();
            $exit = 1;
            if (function_exists('exec')) {
                @exec($command . ' 2>&1', $output, $exit);
            }
            if (0 === $exit && is_file($target)) {
                self::normalize_permissions($target);
                return array('width' => $width, 'height' => $height, 'converter' => 'cwebp');
            }
        }
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $editor = wp_get_image_editor($source);
        if (is_wp_error($editor)) {
            return $editor;
        }
        $editor->set_quality(self::QUALITY);
        $resized = $editor->resize($definition['max_width'], $definition['max_height'], false);
        if (is_wp_error($resized)) {
            return $resized;
        }
        $saved = $editor->save($target, 'image/webp');
        if (is_wp_error($saved)) {
            return $saved;
        }
        self::normalize_permissions($target);
        return array('width' => (int) $saved['width'], 'height' => (int) $saved['height'], 'converter' => 'wp_image_editor');
    }

    private static function profiles() {
        return array(
            'list' => array('max_width' => 320, 'max_height' => 320, 'sizes' => '96px'),
            'card' => array('max_width' => 960, 'max_height' => 540, 'sizes' => '(min-width: 900px) 360px, 100vw'),
            'hero' => array('max_width' => 1920, 'max_height' => 1080, 'sizes' => '100vw'),
        );
    }

    private static function queue($attachment_id) {
        $queue = get_option(self::QUEUE_OPTION, array());
        $queue = is_array($queue) ? $queue : array();
        $queue[$attachment_id] = array('queued_at' => time(), 'attempts' => 0);
        update_option(self::QUEUE_OPTION, $queue, false);
        self::schedule_queue();
    }

    private static function schedule_queue() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_single_event(time() + 15, self::CRON_HOOK);
        }
    }

    private static function registry($attachment_id) {
        $value = get_post_meta((int) $attachment_id, self::META_KEY, true);
        return is_array($value) ? $value : array();
    }

    /**
     * The folder for protected Calendar copies, or the reason none may be used. A folder named by the constant or the
     * filter is used or refused; the default folder beside WordPress is kept while it works.
     *
     * @return string|WP_Error
     */
    private static function base_choice() {
        $configured = defined('IARF_CAL_PROTECTED_MEDIA_DIR') ? (string) IARF_CAL_PROTECTED_MEDIA_DIR : '';
        $default = IARF_Media_Private_Folder::default_dir('calendar');
        /**
         * Filters the folder that holds protected copies of calendar event pictures.
         * Return an absolute path that the web cannot reach; a public folder is refused.
         */
        $base = wp_normalize_path((string) apply_filters('iarf_cal_protected_media_dir', '' !== $configured ? $configured : $default));
        $explicit = ('' !== $configured || $base !== wp_normalize_path($default)) ? $base : '';
        return IARF_Media_Private_Folder::choose($explicit, $default, 'calendar');
    }

    private static function path_for_key($key, $must_exist) {
        $key = ltrim(wp_normalize_path((string) $key), '/');
        if ($key === '' || strpos($key, '..') !== false) {
            return false;
        }
        $base = self::base_choice();
        if (is_wp_error($base)) {
            return $must_exist ? false : $base;
        }
        $path = wp_normalize_path($base . '/' . $key);
        if (strpos($path, trailingslashit($base)) !== 0) {
            return false;
        }
        return $must_exist && !is_file($path) ? false : $path;
    }

    /**
     * A picture file is kept at 0640, with the owner and group of the WordPress files. Folders are never changed here:
     * a folder the Network creates is private from the start, and an existing one keeps its mode.
     */
    private static function normalize_permissions($path) {
        if (!is_file($path)) {
            return;
        }
        $owner = @fileowner(ABSPATH);
        $group = @filegroup(ABSPATH);
        @chmod($path, 0640);
        if (false !== $owner) @chown($path, $owner);
        if (false !== $group) @chgrp($path, $group);
    }

    private static function audit_table_exists($table, &$exists) {
        global $wpdb;
        $exists = false;
        if (!is_object($wpdb) || !method_exists($wpdb, 'get_var')) {
            return false;
        }
        $like = self::esc_like((string) $table);
        if (!self::audit_query_var('SHOW TABLES LIKE %s', array($like), $value)) {
            return false;
        }
        $exists = is_string($value) && (string) $table === $value;
        return true;
    }

    private static function audit_query_var($sql, $args, &$value) {
        global $wpdb;
        $value = null;
        if (!is_object($wpdb) || !method_exists($wpdb, 'prepare') || !method_exists($wpdb, 'get_var')) {
            return false;
        }
        try {
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- All private callers supply fixed audit templates; every variable value is bound through this helper.
            $prepared = $wpdb->prepare($sql, $args);
            if (!is_string($prepared) || !self::database_ok()) {
                return false;
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement immediately above is prepared and checked before execution.
            $value = $wpdb->get_var($prepared);
            return self::database_ok();
        } catch (Throwable $error) {
            return false;
        }
    }

    private static function audit_query_results($sql, $args, &$rows) {
        global $wpdb;
        $rows = null;
        if (!is_object($wpdb) || !method_exists($wpdb, 'prepare') || !method_exists($wpdb, 'get_results')) {
            return false;
        }
        try {
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- All private callers supply fixed audit templates; every variable value is bound through this helper.
            $prepared = $wpdb->prepare($sql, $args);
            if (!is_string($prepared) || !self::database_ok()) {
                return false;
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement immediately above is prepared and checked before execution.
            $rows = $wpdb->get_results($prepared, ARRAY_A);
            return is_array($rows) && self::database_ok();
        } catch (Throwable $error) {
            return false;
        }
    }

    /**
     * Check query status dynamically so static analysis does not assume a prior clear stays clear.
     *
     * @phpstan-impure
     */
    private static function database_ok() {
        global $wpdb;
        if (!is_object($wpdb)) {
            return false;
        }
        $properties = get_object_vars($wpdb);
        $last_error = $properties['last_error'] ?? null;
        return is_string($last_error) && '' === $last_error;
    }

    /**
     * Read the other calendar events that use the picture, in bounded pages. The first public one keeps
     * the public file; the event's own family does not count. Each row is judged by the function that
     * sync_event() asks. The shadow posts of the family and of the rows that are not public are added to
     * $shadow_ids.
     * The first public row ends the search, so the WordPress checks that follow may name a shadow
     * post that a later row would have excluded; the file stays either way.
     */
    private static function audit_calendar_references($events_table, $attachment_id, $family_root, &$complete, &$retained, &$reasons, &$shadow_ids) {
        if (!function_exists('iarf_cal_event_image_is_public')) {
            self::add_audit_reason($reasons, 'calendar_reference_check_failed');
            $complete = false;
            return;
        }
        $cursor = 0;
        do {
            if (!self::audit_query_results(
                "SELECT * FROM {$events_table} WHERE image_id = %d AND id > %d ORDER BY id ASC LIMIT %d",
                array($attachment_id, $cursor, self::AUDIT_PAGE_SIZE),
                $rows
            )) {
                self::add_audit_reason($reasons, 'calendar_reference_check_failed');
                $complete = false;
                return;
            }
            foreach ($rows as $row) {
                $cursor = (int) $row['id'];
                $own = $family_root === (int) $row['id'] || $family_root === (int) ($row['parent_id'] ?? 0);
                if (!$own && iarf_cal_event_image_is_public((object) $row)) {
                    self::add_audit_reason($reasons, 'other_calendar_event_reference');
                    $retained = true;
                    return;
                }
                if ((int) ($row['wp_post_id'] ?? 0) > 0) {
                    $shadow_ids[(int) $row['wp_post_id']] = true;
                }
            }
        } while (count($rows) === self::AUDIT_PAGE_SIZE);
    }

    private static function esc_like($text) {
        global $wpdb;
        return method_exists($wpdb, 'esc_like') ? $wpdb->esc_like($text) : addcslashes($text, "_%\\");
    }

    /**
     * Read the posts that use the picture, in bounded pages. A post whose ID is a key of $excluded does not
     * count. The SQL ends with "p.ID > %d ... LIMIT %d", so the cursor and the page size are bound last.
     */
    private static function audit_post_references($sql, $args, $excluded, $error_reason, $reference_reason, &$complete, &$retained, &$reasons) {
        $cursor = 0;
        do {
            if (!self::audit_query_results($sql, array_merge($args, array($cursor, self::AUDIT_PAGE_SIZE)), $rows)) {
                self::add_audit_reason($reasons, $error_reason);
                $complete = false;
                return;
            }
            foreach ($rows as $row) {
                $cursor = (int) $row['ID'];
                if (!isset($excluded[$cursor])) {
                    self::add_audit_reason($reasons, $reference_reason);
                    $retained = true;
                    return;
                }
            }
        } while (count($rows) === self::AUDIT_PAGE_SIZE);
    }

    private static function audit_exists_query($sql, $args, $error_reason, $reference_reason, &$complete, &$retained, &$reasons) {
        if (!self::audit_query_var($sql, $args, $value) || !in_array((string) $value, array('0', '1'), true)) {
            self::add_audit_reason($reasons, $error_reason);
            $complete = false;
            return;
        }
        if ('1' === (string) $value) {
            self::add_audit_reason($reasons, $reference_reason);
            $retained = true;
        }
    }

    private static function audit_network_references($attachment_id, &$complete, &$retained, &$reasons) {
        global $wpdb;
        if (!class_exists('IARF_Media_Registry')
            || !self::has_method('IARF_Media_Registry', 'get_object_by_attachment_id')
            || !self::has_method('IARF_Media_Registry', 'get_references')
        ) {
            self::add_audit_reason($reasons, 'network_registry_unavailable');
            $complete = false;
            return;
        }

        foreach (array($wpdb->prefix . 'iarf_media_objects', $wpdb->prefix . 'iarf_media_references') as $table) {
            if (!self::audit_table_exists($table, $table_exists) || !$table_exists) {
                self::add_audit_reason($reasons, 'network_registry_tables_unavailable');
                $complete = false;
                return;
            }
        }

        try {
            $wpdb->last_error = '';
            $object = IARF_Media_Registry::get_object_by_attachment_id($attachment_id);
            if (!self::database_ok()) {
                self::add_audit_reason($reasons, 'network_object_lookup_failed');
                $complete = false;
                return;
            }
            if (null === $object) {
                return;
            }
            if (!is_array($object)
                || empty($object['id'])
                || (int) ($object['legacy_attachment_id'] ?? 0) !== $attachment_id
            ) {
                self::add_audit_reason($reasons, 'network_object_ownership_unproven');
                $complete = false;
                return;
            }

            $wpdb->last_error = '';
            $references = IARF_Media_Registry::get_references((int) $object['id']);
            if (!self::database_ok() || !is_array($references)) {
                self::add_audit_reason($reasons, 'network_reference_lookup_failed');
                $complete = false;
                return;
            }
            if (!empty($references)) {
                self::add_audit_reason($reasons, 'network_registered_reference');
                $retained = true;
            }
        } catch (Throwable $error) {
            self::add_audit_reason($reasons, 'network_reference_lookup_failed');
            $complete = false;
        }
    }

    private static function audit_lms_references($attachment_id, $paths, &$complete, &$retained, &$reasons) {
        global $wpdb;
        $courses = $wpdb->prefix . 'iarf_lms_courses';
        $syllabus = $wpdb->prefix . 'iarf_lms_syllabus';
        $revisions = $wpdb->prefix . 'iarf_lms_course_revisions';
        $tables = array($courses => false, $syllabus => false, $revisions => false);
        foreach ($tables as $table => &$exists) {
            if (!self::audit_table_exists($table, $exists) || !$exists) {
                self::add_audit_reason($reasons, 'lms_tables_unavailable');
                $complete = false;
            }
        }
        unset($exists);

        if ($tables[$courses]) {
            self::audit_exists_query(
                "SELECT EXISTS (SELECT 1 FROM {$courses} WHERE image_attachment_id = %d OR catalogue_image_attachment_id = %d LIMIT 1)",
                array($attachment_id, $attachment_id),
                'lms_course_image_check_failed',
                'lms_working_course_image_reference',
                $complete,
                $retained,
                $reasons
            );
            self::audit_url_reference_query(
                $courses,
                array('image_url', 'catalogue_image_url'),
                $paths,
                'lms_course_image_url_check_failed',
                'lms_working_course_image_url_reference',
                $complete,
                $retained,
                $reasons
            );
        }
        if ($tables[$syllabus]) {
            self::audit_exists_query(
                "SELECT EXISTS (SELECT 1 FROM {$syllabus} WHERE image_attachment_id = %d LIMIT 1)",
                array($attachment_id),
                'lms_session_image_check_failed',
                'lms_working_session_image_reference',
                $complete,
                $retained,
                $reasons
            );

            if (!self::audit_query_var("SHOW COLUMNS FROM {$syllabus} LIKE %s", array('image_url'), $syllabus_url_column)) {
                self::add_audit_reason($reasons, 'lms_syllabus_image_url_schema_check_failed');
                $complete = false;
            } elseif ('image_url' === $syllabus_url_column) {
                self::audit_url_reference_query(
                    $syllabus,
                    array('image_url'),
                    $paths,
                    'lms_syllabus_image_url_check_failed',
                    'lms_working_session_image_url_reference',
                    $complete,
                    $retained,
                    $reasons
                );
            }
        }
        if (!$tables[$courses] || !$tables[$revisions]) {
            return;
        }

        $snapshot_sql = "SELECT c.id AS course_id, c.status, c.published_revision_id, r.id AS revision_id, r.revision_state, r.payload
            FROM {$courses} c
            LEFT JOIN {$revisions} r ON r.id = c.published_revision_id AND r.course_id = c.id
            WHERE c.status IN ('published', 'archived')
            ORDER BY c.id ASC
            LIMIT %d";
        if (!self::audit_query_results($snapshot_sql, array(self::AUDIT_MAX_SNAPSHOTS + 1), $rows)) {
            self::add_audit_reason($reasons, 'lms_published_snapshot_query_failed');
            $complete = false;
            return;
        }
        if (count($rows) > self::AUDIT_MAX_SNAPSHOTS) {
            self::add_audit_reason($reasons, 'lms_published_snapshot_limit_exceeded');
            $complete = false;
        }

        foreach (array_slice($rows, 0, self::AUDIT_MAX_SNAPSHOTS) as $row) {
            if (!is_array($row)
                || !in_array((string) ($row['status'] ?? ''), array('published', 'archived'), true)
                || false === filter_var($row['published_revision_id'] ?? null, FILTER_VALIDATE_INT)
                || (int) ($row['published_revision_id'] ?? 0) < 1
                || false === filter_var($row['revision_id'] ?? null, FILTER_VALIDATE_INT)
                || (int) ($row['revision_id'] ?? 0) !== (int) $row['published_revision_id']
                || 'published' !== (string) ($row['revision_state'] ?? '')
                || !is_string($row['payload'] ?? null)
            ) {
                self::add_audit_reason($reasons, 'lms_published_snapshot_malformed');
                $complete = false;
                continue;
            }
            $payload = json_decode($row['payload'], true);
            if (JSON_ERROR_NONE !== json_last_error()
                || !is_array($payload)
                || !is_array($payload['course'] ?? null)
                || !is_array($payload['syllabus'] ?? null)
            ) {
                self::add_audit_reason($reasons, 'lms_published_snapshot_malformed');
                $complete = false;
                continue;
            }
            $payload_valid = true;
            if (self::payload_references_attachment($payload, $attachment_id, $paths, $payload_valid)) {
                self::add_audit_reason($reasons, 'lms_published_snapshot_image_reference');
                $retained = true;
            }
            if (!$payload_valid) {
                self::add_audit_reason($reasons, 'lms_published_snapshot_malformed');
                $complete = false;
            }
        }
    }

    private static function payload_references_attachment($value, $attachment_id, $paths, &$valid) {
        if (!is_array($value)) {
            return false;
        }
        $found = false;
        foreach ($value as $key => $child) {
            if (in_array((string) $key, array('image_attachment_id', 'catalogue_image_attachment_id'), true)) {
                if (!is_int($child) || $child < 0) {
                    $valid = false;
                } elseif ($child === (int) $attachment_id) {
                    $found = true;
                }
            }
            if (in_array((string) $key, array('image_url', 'catalogue_image_url'), true)) {
                if (self::url_references_attachment_family($child, $paths, $url_valid)) {
                    $found = true;
                }
                if (!$url_valid) {
                    $valid = false;
                }
            }
            if (is_array($child) && self::payload_references_attachment($child, $attachment_id, $paths, $valid)) {
                $found = true;
            }
        }
        return $found;
    }

    private static function url_references_attachment_family($url, $paths, &$valid) {
        $valid = true;
        if (null === $url || '' === $url) {
            return false;
        }
        if (!is_string($url) || preg_match('/[\x00-\x20]/', $url)) {
            $valid = false;
            return false;
        }

        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        $url_path = is_array($parts) ? (string) ($parts['path'] ?? '') : '';
        if (!is_array($parts)
            || !in_array($scheme, array('http', 'https'), true)
            || '' === $host
            || preg_match('/%(?![0-9a-f]{2})/i', $url_path)
        ) {
            $valid = false;
            return false;
        }
        if ('' === $url_path) {
            return false;
        }

        $decoded_url_path = rawurldecode($url_path);
        foreach ((array) $paths as $path) {
            if (!is_string($path) || '' === $path) {
                continue;
            }
            $decoded_path = rawurldecode($path);
            $expected_suffix = '/' . ltrim($decoded_path, '/');
            if ($decoded_url_path === $decoded_path || substr($decoded_url_path, -strlen($expected_suffix)) === $expected_suffix) {
                return true;
            }
        }
        return false;
    }

    private static function audit_url_reference_query($table, $fields, $paths, $error_reason, $reference_reason, &$complete, &$retained, &$reasons) {
        if (empty($paths)) {
            return;
        }
        $args = array();
        $field_clauses = array();
        foreach ($fields as $field) {
            $path_clauses = array();
            foreach ($paths as $path) {
                $escaped = method_exists($GLOBALS['wpdb'], 'esc_like')
                    ? $GLOBALS['wpdb']->esc_like($path)
                    : addcslashes($path, "_%\\");
                $path_clauses[] = "{$field} LIKE %s";
                $args[] = '%/' . $escaped . '%';
            }
            if (!empty($path_clauses)) {
                $field_clauses[] = '(' . implode(' OR ', $path_clauses) . ')';
            }
        }
        if (empty($field_clauses)) {
            return;
        }
        self::audit_exists_query(
            "SELECT EXISTS (SELECT 1 FROM {$table} WHERE " . implode(' OR ', $field_clauses) . ' LIMIT 1)',
            $args,
            $error_reason,
            $reference_reason,
            $complete,
            $retained,
            $reasons
        );
    }

    /**
     * Check optional integration methods without letting PHPStan narrow their availability.
     *
     * @phpstan-impure
     */
    private static function has_method($class, $method) {
        return is_callable(array($class, $method));
    }

    private static function attachment_relative_paths($attachment_id, &$complete) {
        $complete = true;
        if (!function_exists('get_post_meta')) {
            $complete = false;
            return array();
        }
        try {
            $attached = get_post_meta($attachment_id, '_wp_attached_file', true);
            $metadata = get_post_meta($attachment_id, '_wp_attachment_metadata', true);
        } catch (Throwable $error) {
            $complete = false;
            return array();
        }
        if (!is_string($attached) || !self::is_safe_relative_path($attached)
            || !is_array($metadata)
            || !isset($metadata['file']) || !is_string($metadata['file']) || !self::is_safe_relative_path($metadata['file'])
            || !isset($metadata['sizes']) || !is_array($metadata['sizes'])
        ) {
            $complete = false;
            return array();
        }

        $relative_paths = array($attached, $metadata['file']);
        $directories = array_unique(array(dirname($attached), dirname($metadata['file'])));
        if (isset($metadata['original_image'])) {
            if (!is_string($metadata['original_image']) || !self::is_safe_basename($metadata['original_image'])) {
                $complete = false;
                return array();
            }
            foreach ($directories as $directory) {
                $relative_paths[] = ('.' === $directory ? '' : $directory . '/') . $metadata['original_image'];
            }
        }
        foreach ($metadata['sizes'] as $size) {
            if (!is_array($size) || !isset($size['file']) || !is_string($size['file']) || !self::is_safe_basename($size['file'])) {
                $complete = false;
                return array();
            }
            foreach ($directories as $directory) {
                $relative_paths[] = ('.' === $directory ? '' : $directory . '/') . $size['file'];
            }
        }

        $paths = array();
        foreach ($relative_paths as $path) {
            if (!self::is_safe_relative_path($path)) {
                $complete = false;
                return array();
            }
            $paths[$path] = true;
            $segments = explode('/', $path);
            $paths[implode('/', array_map('rawurlencode', $segments))] = true;
        }
        if (count($paths) > self::AUDIT_MAX_PATHS) {
            $complete = false;
            return array_slice(array_keys($paths), 0, self::AUDIT_MAX_PATHS);
        }
        return array_keys($paths);
    }

    private static function is_safe_relative_path($path) {
        if (!is_string($path) || '' === $path || strlen($path) > 4096 || false !== strpos($path, "\0") || false !== strpos($path, '\\') || '/' === $path[0]) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ('' === $segment || '.' === $segment || '..' === $segment) {
                return false;
            }
        }
        return true;
    }

    private static function is_safe_basename($name) {
        return is_string($name)
            && '' !== $name
            && strlen($name) <= 255
            && false === strpos($name, "\0")
            && false === strpos($name, '/')
            && false === strpos($name, '\\')
            && '.' !== $name
            && '..' !== $name;
    }

    private static function add_audit_reason(&$reasons, $reason) {
        if (!in_array($reason, $reasons, true)) {
            $reasons[] = $reason;
        }
    }

    private static function remove_public_family($attachment_id, &$removed, &$reasons) {
        $removed = false;
        $original = function_exists('get_attached_file') ? get_attached_file($attachment_id) : false;
        $metadata = function_exists('get_post_meta') ? get_post_meta($attachment_id, '_wp_attachment_metadata', true) : false;
        if (!is_string($original) || '' === $original || !is_array($metadata) || !isset($metadata['sizes']) || !is_array($metadata['sizes'])) {
            self::add_audit_reason($reasons, 'public_family_metadata_unavailable');
            return false;
        }

        $paths = array($original);
        $directory = dirname($original);
        if (isset($metadata['original_image'])) {
            if (!is_string($metadata['original_image']) || !self::is_safe_basename($metadata['original_image'])) {
                self::add_audit_reason($reasons, 'public_family_metadata_malformed');
                return false;
            }
            $paths[] = $directory . '/' . $metadata['original_image'];
        }
        foreach ($metadata['sizes'] as $size) {
            if (!is_array($size) || !isset($size['file']) || !is_string($size['file']) || !self::is_safe_basename($size['file'])) {
                self::add_audit_reason($reasons, 'public_family_metadata_malformed');
                return false;
            }
            $paths[] = $directory . '/' . $size['file'];
        }
        if (count($paths) > self::AUDIT_MAX_PATHS) {
            self::add_audit_reason($reasons, 'public_family_path_limit_exceeded');
            return false;
        }

        $safe_paths = array();
        foreach (array_unique($paths) as $path) {
            $safe_path = self::safe_upload_file_path($path);
            if (false === $safe_path) {
                self::add_audit_reason($reasons, 'public_family_path_rejected');
                return false;
            }
            if ((file_exists($safe_path) || is_link($safe_path)) && !is_file($safe_path)) {
                self::add_audit_reason($reasons, 'public_family_path_not_file');
                return false;
            }
            $safe_paths[] = $safe_path;
        }

        $ok = true;
        foreach ($safe_paths as $path) {
            if (!is_file($path)) {
                continue;
            }
            if (!@unlink($path)) {
                self::add_audit_reason($reasons, 'public_family_unlink_failed');
                $ok = false;
            } else {
                $removed = true;
            }
        }
        return $ok;
    }

    private static function remove_platform_derivatives($attachment_id, &$removed, &$reasons) {
        $removed = false;
        $derivatives = get_post_meta($attachment_id, '_iarf_platform_media_derivatives', true);
        if (empty($derivatives)) {
            return true;
        }
        if (!is_array($derivatives)) {
            self::add_audit_reason($reasons, 'platform_derivative_metadata_malformed');
            return false;
        }

        $uploads = wp_get_upload_dir();
        $base = empty($uploads['error']) ? $uploads['basedir'] : '';
        if ('' === $base) {
            self::add_audit_reason($reasons, 'platform_derivative_upload_root_unavailable');
            return false;
        }
        $managed_prefix = trailingslashit(wp_normalize_path($base)) . 'iarf-platform-derivatives/';
        $ok = true;
        foreach ($derivatives as $profile => $record) {
            if (!is_array($record) || 'calendar' !== (string) ($record['product'] ?? '')) {
                continue;
            }
            $record_path = $record['path'] ?? '';
            $normalized_record_path = is_string($record_path) ? wp_normalize_path($record_path) : '';
            $safe_path = '' !== $normalized_record_path ? self::safe_upload_file_path($normalized_record_path) : false;
            if (false === $safe_path
                || 0 !== strpos($normalized_record_path, $managed_prefix)
                || 'webp' !== strtolower(pathinfo($normalized_record_path, PATHINFO_EXTENSION))
            ) {
                self::add_audit_reason($reasons, 'platform_derivative_path_rejected');
                $ok = false;
                continue;
            }
            if ((file_exists($safe_path) || is_link($safe_path)) && !is_file($safe_path)) {
                self::add_audit_reason($reasons, 'platform_derivative_path_not_file');
                $ok = false;
                continue;
            }
            if (is_file($safe_path)) {
                if (!@unlink($safe_path)) {
                    self::add_audit_reason($reasons, 'platform_derivative_unlink_failed');
                    $ok = false;
                    continue;
                }
                $removed = true;
            }
            unset($derivatives[$profile]);
        }
        if (empty($derivatives)) {
            delete_post_meta($attachment_id, '_iarf_platform_media_derivatives');
        } else {
            update_post_meta($attachment_id, '_iarf_platform_media_derivatives', $derivatives);
        }
        return $ok;
    }

    private static function safe_upload_file_path($path) {
        if (!is_string($path) || '' === $path || false !== strpos($path, "\0") || false !== strpos($path, '\\')) {
            return false;
        }
        $uploads = wp_get_upload_dir();
        $base = empty($uploads['error']) ? $uploads['basedir'] : '';
        if ('' === $base) {
            return false;
        }
        $base_normalized = rtrim(wp_normalize_path($base), '/');
        $path_normalized = wp_normalize_path($path);
        if (0 !== strpos($path_normalized, $base_normalized . '/')) {
            return false;
        }
        $relative = substr($path_normalized, strlen($base_normalized) + 1);
        if (!self::is_safe_relative_path($relative) || self::path_has_symlink_component($base_normalized)) {
            return false;
        }
        $real_base = realpath($base_normalized);
        if (false === $real_base) {
            return false;
        }
        $candidate = wp_normalize_path(rtrim($real_base, '/\\') . '/' . $relative);
        $cursor = rtrim(wp_normalize_path($real_base), '/');
        foreach (explode('/', $relative) as $segment) {
            $cursor .= '/' . $segment;
            if (is_link($cursor)) {
                return false;
            }
        }
        if (file_exists($candidate)) {
            $real_path = realpath($candidate);
            $real_root = trailingslashit(wp_normalize_path($real_base));
            if (false === $real_path || 0 !== strpos(wp_normalize_path($real_path), $real_root)) {
                return false;
            }
            return wp_normalize_path($real_path);
        }
        return $candidate;
    }

    private static function path_has_symlink_component($path) {
        $path = wp_normalize_path($path);
        if ('' === $path || '/' !== $path[0]) {
            return true;
        }
        $cursor = '';
        foreach (explode('/', trim($path, '/')) as $segment) {
            if ('' === $segment) {
                continue;
            }
            $cursor .= '/' . $segment;
            if (is_link($cursor)) {
                return true;
            }
        }
        return false;
    }

    private static function public_family_has_files($attachment_id) {
        try {
            $original = function_exists('get_attached_file') ? get_attached_file($attachment_id) : false;
            if (is_string($original) && is_file($original)) {
                return true;
            }
            $metadata = function_exists('get_post_meta') ? get_post_meta($attachment_id, '_wp_attachment_metadata', true) : false;
            if (is_string($original) && is_array($metadata)) {
                $directory = dirname($original);
                $names = array();
                if (isset($metadata['original_image']) && is_string($metadata['original_image'])) {
                    $names[] = $metadata['original_image'];
                }
                foreach ((array) ($metadata['sizes'] ?? array()) as $size) {
                    if (is_array($size) && isset($size['file']) && is_string($size['file'])) {
                        $names[] = $size['file'];
                    }
                }
                foreach ($names as $name) {
                    if (self::is_safe_basename($name) && is_file($directory . '/' . $name)) {
                        return true;
                    }
                }
            }
            $derivatives = get_post_meta($attachment_id, '_iarf_platform_media_derivatives', true);
            foreach ((array) $derivatives as $record) {
                if (is_array($record) && 'calendar' === (string) ($record['product'] ?? '') && !empty($record['path']) && is_file($record['path'])) {
                    return true;
                }
            }
        } catch (Throwable $error) {
            return true;
        }
        return false;
    }

    /**
     * The problem with the protected copy of an event's picture, as the last save recorded it. The copy is kept on the
     * attachment until a later copy succeeds, so the person who saved the event can see it.
     *
     * @return string The message, or an empty string when the last copy succeeded or none was made.
     */
    public static function picture_error_for_event($event) {
        $attachment_id = is_object($event) ? (int) ($event->image_id ?? 0) : 0;
        if ($attachment_id < 1) {
            return '';
        }
        $recorded = get_post_meta($attachment_id, self::PICTURE_ERROR_META, true);
        return is_array($recorded) && !empty($recorded['message']) ? (string) $recorded['message'] : '';
    }

    private static function signed_url($event_id, $profile, $viewer_id, $registry) {
        $expires = time() + 900;
        $generation = (int) ($registry['generation'] ?? 1);
        $payload = implode('|', array($event_id, $profile, $viewer_id, $expires, $generation));
        return add_query_arg(array(
            'viewer'    => $viewer_id,
            'expires'   => $expires,
            'generation'=> $generation,
            'signature' => hash_hmac('sha256', $payload, wp_salt('auth')),
        ), rest_url(sprintf('iarf-calendar/v1/protected-media/%d/%s', $event_id, $profile)));
    }

    private static function resolve_signed_viewer($request, $event_id, $profile, $registry) {
        $viewer = (int) $request->get_param('viewer');
        $expires = (int) $request->get_param('expires');
        $generation = (int) $request->get_param('generation');
        $signature = (string) $request->get_param('signature');
        if ($viewer <= 0 || $expires < time() || $generation !== (int) ($registry['generation'] ?? 1) || $signature === '') {
            return 0;
        }
        $expected = hash_hmac('sha256', implode('|', array($event_id, $profile, $viewer, $expires, $generation)), wp_salt('auth'));
        return hash_equals($expected, $signature) ? $viewer : 0;
    }

    private static function viewer_can_view($event, $viewer_id) {
        // An account that is not approved is treated as an anonymous visitor, who gets no protected image.
        if ($viewer_id <= 0 || !$event || !IARF_Cal_Database::user_has_member_access($viewer_id)) {
            return false;
        }
        return IARF_Cal_Database::user_can_view_event($event, $viewer_id);
    }

    private static function cwebp_binary() {
        static $binary = null;
        if (null !== $binary) {
            return $binary;
        }
        $configured = defined('IARF_CAL_CWEBP_BIN') ? IARF_CAL_CWEBP_BIN : '';
        foreach (array_filter(array_unique(array($configured, '/usr/bin/cwebp', '/usr/local/bin/cwebp', 'cwebp'))) as $candidate) {
            if (!function_exists('exec')) {
                break;
            }
            $output = array();
            $exit = 1;
            @exec(escapeshellarg($candidate) . ' -version 2>&1', $output, $exit);
            if (0 === $exit) {
                $binary = $candidate;
                return $binary;
            }
        }
        $binary = false;
        return false;
    }
}
