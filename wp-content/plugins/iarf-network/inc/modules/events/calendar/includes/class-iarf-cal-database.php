<?php
require_once __DIR__ . '/class-iarf-cal-event-language.php';
require_once __DIR__ . '/class-iarf-cal-worship-relation.php';
require_once __DIR__ . '/class-iarf-cal-worship-catalogue.php';
require_once __DIR__ . '/class-iarf-cal-worship-query.php';

class IARF_Cal_Database {
    /** The course publication settings: the category of course sessions and webinars, and the organiser types of organisers. */
    const COURSE_CATEGORIES_OPTION = 'iarf_cal_course_categories';
    const COURSE_ORGANISER_TYPES_OPTION = 'iarf_cal_course_organiser_types';
    /** Autoloaded marker of the course publication seed: 0 when nothing is pending, else the next time to try it. */
    const COURSE_SEED_PENDING_OPTION = 'iarf_cal_course_seed_pending';


    /**
     * The capability that moderates calendar events. A moderator sees private, archived and pending events
     * by direct link, skips the allowed-users and group checks, may change other people's events, and sees
     * the admin notices about pending events. A site can change it with the iarf_cal_moderation_capability
     * filter; editors keep it by default and contributors and authors do not.
     *
     * @return string
     */
    public static function moderation_capability() {
        /**
         * Filters the capability a person needs to moderate calendar events.
         * Return a capability name; the default is edit_others_posts.
         */
        return (string) apply_filters('iarf_cal_moderation_capability', 'edit_others_posts');
    }

    /** Whether the current user moderates calendar events. */
    public static function current_user_can_moderate_events() {
        return current_user_can(self::moderation_capability());
    }

    /** Whether the given user moderates calendar events. */
    public static function user_can_moderate_events($user_id) {
        return user_can((int) $user_id, self::moderation_capability());
    }
    /** How many reminders one automatic rule may bring a person in a day, so that a category full of dates cannot flood anyone. */
    private const RULE_REMINDERS_PER_DAY = 5;

    /**
     * Event effects queued while one caller owns a database transaction.
     *
     * The relation rows and event rows can roll back together, but a shadow
     * post, a cache bump or a hook cannot. A bounded caller (the linked-series
     * create path) defers those effects until after commit so a rollback never
     * leaves an orphaned projection behind. Generic callers never enable this.
     *
     * @var bool
     */
    private static $defer_event_effects = false;

    /** @var array<int,array{event_id:int,operation:string}> */
    private static $deferred_event_effects = array();

    /**
     * Creates or updates the necessary database tables for the plugin.
     *
     * This function defines the schema for all custom tables. It uses the WordPress
     * dbDelta() function, which is safe to run on upgrades. dbDelta() compares the
     * schema defined here with the existing table structure in the database and
     * applies any necessary changes (like adding new columns or changing column types)
     * without destroying existing data. This is key to the automatic update process.
     */
    public static function create_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        // Events table
        $events_table = $wpdb->prefix . 'iarf_cal_events';
        $sql_events = "CREATE TABLE $events_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            title varchar(255) NOT NULL,
            description text,
            image_id bigint(20) DEFAULT 0,
            image_url varchar(500),
            image_position varchar(50) DEFAULT 'center center',
            video_id bigint(20) DEFAULT 0,
            video_url varchar(500),
            video_type varchar(20),
            working_group_id bigint(20),
            organiser_type varchar(50),
            organiser_detail text,
            organisers text,
            start_date datetime DEFAULT NULL,
            end_date datetime,
            location_type varchar(20) NOT NULL,
            location_detail varchar(500),
            online_link varchar(500),
            online_link_pending tinyint(1) NOT NULL DEFAULT 0,
            country varchar(100),
            read_more_link varchar(500),
            course_link varchar(500) DEFAULT NULL,
            contact_person varchar(255),
            contact_user_id bigint(20),
            source_type varchar(50) DEFAULT NULL,
            source_id bigint(20) NOT NULL DEFAULT 0,
            source_sub_id bigint(20) NOT NULL DEFAULT 0,
            source_revision varchar(64) DEFAULT NULL,
            content_language varchar(35) DEFAULT NULL,
            contributors longtext DEFAULT NULL,
            category_id bigint(20),
            created_by bigint(20) NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            status varchar(20) DEFAULT 'pending',
            slug varchar(255) NOT NULL DEFAULT '',
            wp_post_id bigint(20) DEFAULT 0,
            event_timezone varchar(100) DEFAULT NULL,
            all_day tinyint(1) NOT NULL DEFAULT 0,
            highlighted tinyint(1) NOT NULL DEFAULT 0,
            login_not_required tinyint(1) NOT NULL DEFAULT 0,
            requires_registration tinyint(1) NOT NULL DEFAULT 0,
            ask_attendance tinyint(1) NOT NULL DEFAULT 0,
            registration_link varchar(500) DEFAULT NULL,
            registration_deadline datetime DEFAULT NULL,
            use_override_link tinyint(1) NOT NULL DEFAULT 0,
            override_link varchar(500) DEFAULT NULL,
            parent_id bigint(20) NOT NULL DEFAULT 0,
            event_type varchar(20) NOT NULL DEFAULT 'single',
            recurrence_id varchar(36) DEFAULT NULL,
            recurrence_type varchar(20) DEFAULT NULL,
            recurrence_end_type varchar(20) DEFAULT NULL,
            recurrence_end_date date DEFAULT NULL,
            recurrence_occurrences int(11) DEFAULT NULL,
            group_reminder_choice varchar(20) DEFAULT NULL,
            group_reminder_by_admin tinyint(1) NOT NULL DEFAULT 0,
            allowed_users text DEFAULT NULL,
            PRIMARY KEY (id),
            KEY start_date (start_date),
            KEY status (status),
            KEY created_by (created_by),
            KEY slug (slug),
            KEY highlighted (highlighted),
            KEY parent_id (parent_id),
            KEY recurrence_id (recurrence_id),
            KEY parent_session_sort (parent_id, event_type, start_date),
            KEY status_event_start (status, event_type, start_date),
            KEY category_status_start (category_id, status, start_date),
            KEY group_status_start (working_group_id, status, start_date),
            KEY source_reference (source_type, source_id, source_sub_id)
        ) $charset_collate;";

        // Notifications table
        $notifications_table = $wpdb->prefix . 'iarf_cal_notifications';
        $sql_notifications = "CREATE TABLE $notifications_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            event_id bigint(20) NOT NULL,
            email varchar(255) NOT NULL,
            user_id bigint(20) DEFAULT 0,
            notify_at datetime NOT NULL,
            remind_before int(11) NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'pending',
            claimed_at datetime DEFAULT NULL,
            attempts int(11) NOT NULL DEFAULT 0,
            token varchar(64) NOT NULL,
            type varchar(20) NOT NULL DEFAULT 'individual',
            by_rule tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY event_id (event_id),
            KEY notify_at_status (notify_at, status),
            KEY event_recipient_lead (event_id, email(100), remind_before, status)
        ) $charset_collate;";

        // Tags table
        $tags_table = $wpdb->prefix . 'iarf_cal_tags';
        $sql_tags = "CREATE TABLE $tags_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            tag_name varchar(100) NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY tag_name (tag_name)
        ) $charset_collate;";

        // Event tags relationship table
        $event_tags_table = $wpdb->prefix . 'iarf_cal_event_tags';
        $sql_event_tags = "CREATE TABLE $event_tags_table (
            event_id bigint(20) NOT NULL,
            tag_id bigint(20) NOT NULL,
            PRIMARY KEY (event_id, tag_id)
        ) $charset_collate;";

        // Categories table
        $categories_table = $wpdb->prefix . 'iarf_cal_categories';
        $sql_categories = "CREATE TABLE $categories_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            category_name varchar(100) NOT NULL,
            category_order int(11) DEFAULT 0,
            kind varchar(20) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            UNIQUE KEY category_name (category_name)
        ) $charset_collate;";

        // Organisers table
        $organisers_table = $wpdb->prefix . 'iarf_cal_organisers';
        $sql_organisers = "CREATE TABLE $organisers_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            organiser_type varchar(50) NOT NULL,
            organiser_name varchar(255) NOT NULL,
            organiser_order int(11) DEFAULT 0,
            PRIMARY KEY (id),
            KEY organiser_type (organiser_type)
        ) $charset_collate;";

        // Organiser Types table
        $organiser_types_table = $wpdb->prefix . 'iarf_cal_organiser_types';
        $sql_organiser_types = "CREATE TABLE $organiser_types_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            slug varchar(50) NOT NULL,
            name varchar(100) NOT NULL,
            type_order int(11) DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY slug (slug)
        ) $charset_collate;";

        // Widgets table
        $widgets_table = $wpdb->prefix . 'iarf_cal_widgets';
        $sql_widgets = "CREATE TABLE $widgets_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            config text,
            shortcode varchar(500),
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) $charset_collate;";

        // Subscriptions table
        $subscriptions_table = $wpdb->prefix . 'iarf_cal_subscriptions';
        $sql_subscriptions = "CREATE TABLE $subscriptions_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            email varchar(255) NOT NULL,
            categories text,
            organisers text,
            user_id bigint(20) DEFAULT NULL,
            token varchar(64) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'active',
            timezone varchar(100) NOT NULL DEFAULT 'UTC',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY email (email),
            KEY user_id (user_id)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql_events);
        dbDelta($sql_tags);
        dbDelta($sql_event_tags);
        dbDelta($sql_categories);
        dbDelta($sql_organisers);
        dbDelta($sql_organiser_types);
        dbDelta($sql_widgets);
        dbDelta($sql_subscriptions);
        dbDelta($sql_notifications);

        // Reminder Subscriptions table
        $reminder_subscriptions_table = $wpdb->prefix . 'iarf_cal_reminder_subscriptions';
        $sql_reminder_subscriptions = "CREATE TABLE $reminder_subscriptions_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            email varchar(255) NOT NULL,
            user_id bigint(20) DEFAULT 0,
            categories text,
            organisers text,
            remind_before int(11) NOT NULL DEFAULT 1440,
            timezone varchar(100) NOT NULL DEFAULT 'UTC',
            token varchar(64) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'active',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY email (email)
        ) $charset_collate;";
        dbDelta($sql_reminder_subscriptions);

        // Hash-only, expiring, single-use capabilities for Calendar-owned
        // publication and reminder criteria. Raw tokens exist only in the
        // generated link and are never persisted.
        $unsubscribe_tokens_table = $wpdb->prefix . 'iarf_cal_unsubscribe_tokens';
        $sql_unsubscribe_tokens = "CREATE TABLE $unsubscribe_tokens_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            token_hash char(64) NOT NULL,
            action varchar(32) NOT NULL,
            subscription_id bigint(20) NOT NULL,
            expires_at datetime NOT NULL,
            consumed_at datetime DEFAULT NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY token_action (token_hash, action),
            KEY action_subscription (action, subscription_id),
            KEY expires_at (expires_at)
        ) $charset_collate;";
        dbDelta($sql_unsubscribe_tokens);
        self::migrate_legacy_unsubscribe_tokens();

        // Rosters table
        $rosters_table = $wpdb->prefix . 'iarf_cal_rosters';
        $sql_rosters = "CREATE TABLE $rosters_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            group_id bigint(20) NOT NULL,
            container_type varchar(20) NOT NULL DEFAULT 'schedule',
            period_type varchar(20) DEFAULT NULL,
            name varchar(255) NOT NULL,
            item_name_singular varchar(100) NOT NULL DEFAULT 'Item',
            item_name_plural varchar(100) NOT NULL DEFAULT 'Items',
            name_field_label varchar(100) NOT NULL DEFAULT 'Title',
            role_fields text,
            share_token varchar(64) DEFAULT NULL,
            guest_role_map varchar(100) DEFAULT NULL,
            one_per_weekend tinyint(1) NOT NULL DEFAULT 0,
            enable_courses tinyint(1) NOT NULL DEFAULT 0,
            guest_start_date date DEFAULT NULL,
            guest_end_date date DEFAULT NULL,
            contact_email varchar(255) DEFAULT NULL,
            notify_on_submission tinyint(1) NOT NULL DEFAULT 0,
            reminder_hours_before int(11) NOT NULL DEFAULT 24,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY group_id (group_id),
            KEY share_token (share_token)
        ) $charset_collate;";
        dbDelta($sql_rosters);

        // Roster Items table
        $roster_items_table = $wpdb->prefix . 'iarf_cal_roster_items';
        $sql_roster_items = "CREATE TABLE $roster_items_table (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            roster_id bigint(20) NOT NULL,
            name varchar(255) DEFAULT '',
            date datetime NOT NULL,
            end_date datetime DEFAULT NULL,
            timezone varchar(100) NOT NULL,
            zoom_link varchar(500),
            manager_id bigint(20) NOT NULL DEFAULT 0,
            participants text,
            status varchar(50) NOT NULL DEFAULT 'Planned',
            notes text,
            created_by bigint(20) NOT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            recurrence_id varchar(36) DEFAULT NULL,
            parent_id bigint(20) NOT NULL DEFAULT 0,
            item_type varchar(20) NOT NULL DEFAULT 'single',
            course_id bigint(20) DEFAULT 0,
            edit_token varchar(64) DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY roster_id (roster_id),
            KEY date (date),
            KEY recurrence_id (recurrence_id),
            KEY parent_id (parent_id),
            KEY course_id (course_id),
            KEY edit_token (edit_token),
            KEY roster_date (roster_id, date)
        ) $charset_collate;";
        dbDelta($sql_roster_items);
        self::ensure_nullable_event_start_date($events_table);
        if (IARF_Cal_Worship_Catalogue::available()) {
            IARF_Cal_Worship_Relation::install_schema();
        }
    }

    /**
     * One-time compatibility migration for links issued by older Calendar
     * versions. Existing raw capabilities receive a seven-day grace period,
     * are stored only as SHA-256 hashes, and are then erased from subscriber
     * rows. A failed hash migration never destroys the corresponding raw
     * value, allowing a later upgrade request to retry safely.
     */
    private static function migrate_legacy_unsubscribe_tokens() {
        global $wpdb;
        if (!is_object($wpdb) || !method_exists($wpdb, 'query')) {
            return;
        }

        $token_table = $wpdb->prefix . 'iarf_cal_unsubscribe_tokens';
        $sources = array(
            'publication' => $wpdb->prefix . 'iarf_cal_subscriptions',
            'reminder' => $wpdb->prefix . 'iarf_cal_reminder_subscriptions',
        );
        foreach ($sources as $action => $source_table) {
            if (false === $wpdb->query('START TRANSACTION')) {
                continue;
            }
            $inserted = $wpdb->query(
                "INSERT IGNORE INTO $token_table
                    (token_hash, action, subscription_id, expires_at, consumed_at, created_at)
                 SELECT SHA2(token, 256), '" . $action . "', id,
                        DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY), NULL, UTC_TIMESTAMP()
                 FROM $source_table
                 WHERE token REGEXP '^[A-Za-z0-9_-]{32,64}$'
                   AND token IN (
                       SELECT legacy.token
                       FROM $source_table legacy
                       WHERE legacy.token REGEXP '^[A-Za-z0-9_-]{32,64}$'
                       GROUP BY legacy.token
                       HAVING COUNT(*) = 1
                   )"
            );
            if (false === $inserted) {
                $wpdb->query('ROLLBACK');
                continue;
            }

            // Erase only a source value whose exact action, subscription row,
            // and token hash now exist in the capability table. Malformed or
            // duplicate legacy values remain available for explicit operator
            // reconciliation instead of being silently invalidated.
            $cleared = $wpdb->query(
                "UPDATE $source_table AS legacy_row
                 INNER JOIN $token_table AS capability
                    ON capability.action = '" . $action . "'
                   AND capability.subscription_id = legacy_row.id
                   AND capability.token_hash = SHA2(legacy_row.token, 256)
                 SET legacy_row.token = '', legacy_row.updated_at = UTC_TIMESTAMP()
                 WHERE legacy_row.token <> ''"
            );
            if (false === $cleared || false === $wpdb->query('COMMIT')) {
                $wpdb->query('ROLLBACK');
            }
        }
    }

    private static function ensure_nullable_event_start_date($events_table) {
        global $wpdb;

        $column = $wpdb->get_row("SHOW COLUMNS FROM $events_table LIKE 'start_date'");
        if ($column && isset($column->Null) && strtoupper($column->Null) === 'NO') {
            $wpdb->query("ALTER TABLE $events_table MODIFY start_date datetime DEFAULT NULL");
        }
    }

    public static function normalize_organiser_names($value) {
        if (is_object($value)) {
            if (isset($value->organisers) && !empty($value->organisers)) {
                $value = $value->organisers;
            } elseif (isset($value->organiser_detail)) {
                $value = $value->organiser_detail;
            } else {
                $value = array();
            }
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $value = $decoded;
            } else {
                $value = explode(',', $value);
            }
        }

        if (!is_array($value)) {
            $value = array($value);
        }

        $names = array();
        foreach ($value as $item) {
            if (is_array($item) && isset($item['name'])) {
                $item = $item['name'];
            } elseif (is_object($item) && isset($item->name)) {
                $item = $item->name;
            }

            $parts = explode(',', (string) $item);
            foreach ($parts as $part) {
                $name = sanitize_text_field(wp_unslash($part));
                $name = trim($name);
                if ($name !== '' && !in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    public static function organisers_to_storage($organisers) {
        return implode(',', self::normalize_organiser_names($organisers));
    }

    public static function organisers_to_display($organisers) {
        return implode(', ', self::normalize_organiser_names($organisers));
    }

    public static function get_event_organisers($event) {
        return self::normalize_organiser_names($event);
    }

    /**
     * Seeds the category names. A fresh calendar, one that has never recorded its schema version and has
     * no category yet, also gets the names a meeting or talk is filed under. This runs on upgrades too, and
     * a calendar that has been set up keeps its categories, so the other names are added to a fresh one only.
     */
    public static function insert_default_data() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_categories';
        $fresh = '0.0.0' === (string) get_option('iarf_cal_version', '0.0.0')
            && 0 === (int) $wpdb->get_var("SELECT COUNT(*) FROM $table");
        self::ensure_seeded_category('Deadline', 'deadline');
        if ($fresh) {
            foreach (array('Meeting', 'Talk', 'Workshop', 'Social') as $name) {
                self::ensure_seeded_category($name);
            }
            $order = 0;
            foreach (array('member_group' => 'Member Group', 'chapter' => 'Chapter', 'region' => 'Region', 'other' => 'Other') as $slug => $name) {
                self::ensure_seeded_organiser_type($slug, $name, $order++);
            }
        }
    }

    /** Adds one generic organiser type unless the calendar already has that slug. */
    private static function ensure_seeded_organiser_type($slug, $name, $order) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_organiser_types';

        $existing_id = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE slug = %s LIMIT 1", $slug));
        if ($existing_id) {
            return;
        }

        $wpdb->insert($table, array('slug' => $slug, 'name' => $name, 'type_order' => $order));
    }

    private static function ensure_seeded_category($name, $kind = '') {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_categories';
        $name = sanitize_text_field($name);

        if ($name === '') {
            return;
        }

        $existing_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $table WHERE LOWER(category_name) = LOWER(%s) LIMIT 1",
            $name
        ));

        if ($existing_id) {
            return;
        }

        $max_order = $wpdb->get_var("SELECT MAX(category_order) FROM $table");
        $wpdb->insert(
            $table,
            array(
                'category_name' => $name,
                'category_order' => is_null($max_order) ? 0 : ((int) $max_order + 1),
                'kind' => $kind,
            )
        );
    }

    public static function migrate_organiser_types() {
        global $wpdb;
        $types_table = $wpdb->prefix . 'iarf_cal_organiser_types';
        $organisers_table = $wpdb->prefix . 'iarf_cal_organisers';
        $events_table = $wpdb->prefix . 'iarf_cal_events';

        $existing_types = array();
        $source_types = array_merge(
            (array) $wpdb->get_col("SELECT DISTINCT organiser_type FROM $organisers_table WHERE organiser_type IS NOT NULL AND organiser_type != ''"),
            (array) $wpdb->get_col("SELECT DISTINCT organiser_type FROM $events_table WHERE organiser_type IS NOT NULL AND organiser_type != ''")
        );

        foreach ($source_types as $slug) {
            $slug = trim($slug);
            if ($slug !== '' && !in_array($slug, $existing_types, true)) {
                $existing_types[] = $slug;
            }
        }

        if (empty($existing_types)) {
            return;
        }

        $known_types = (array) $wpdb->get_col("SELECT slug FROM $types_table");
        $order = (int) $wpdb->get_var("SELECT COALESCE(MAX(type_order), -1) FROM $types_table") + 1;

        foreach ($existing_types as $slug) {
            if (in_array($slug, $known_types, true)) {
                continue;
            }

            $name = ucwords(str_replace(array('_', '-'), ' ', $slug));
            $wpdb->insert($types_table, array('slug' => $slug, 'name' => $name, 'type_order' => $order++));
        }
    }

    /**
     * The SQL that reads a category's kind. The kind column is added by the calendar's upgrade, which records the release
     * only after the table has been created with it. Until then no query selects the column, so a query that runs
     * before the upgrade (or while its retry waits) reads no kind instead of failing.
     *
     * @return string
     */
    public static function category_kind_sql() {
        return version_compare((string) get_option('iarf_cal_version', '0.0.0'), '1.3.34', '>=') ? "COALESCE(c.kind, '')" : "''";
    }

    /**
     * Gives each category its kind from the name it had before kinds existed: exactly "deadline" is a deadline, and a
     * name containing "course" is a course. It runs once, in the upgrade to the release that adds kinds, and only
     * for categories without a kind. Afterwards the kind alone decides what a category does. A new calendar has no
     * categories of its own yet, so it is skipped.
     */
    public static function migrate_category_kinds($current_version) {
        global $wpdb;
        if ('0.0.0' === (string) $current_version) {
            return;
        }

        $table = $wpdb->prefix . 'iarf_cal_categories';
        foreach ((array) $wpdb->get_results("SELECT id, category_name FROM $table WHERE kind = ''") as $row) {
            $name = (string) $row->category_name;
            if (strtolower(trim($name)) === 'deadline') {
                $kind = 'deadline';
            } elseif (stripos($name, 'course') !== false) {
                $kind = 'course';
            } else {
                continue;
            }
            $wpdb->update($table, array('kind' => $kind), array('id' => (int) $row->id));
        }
    }

    /**
     * The course publication settings the seed could store now. Only a setting that has never been stored is planned.
     * Nothing is written here, and a site that supplies no seed gets an empty plan without any query.
     *
     * @return array{supplied:bool,categories:?array<string,int>,organisers:?array<string,string>}
     */
    public static function course_publication_seed_plan() {
        global $wpdb;
        $plan = array('supplied' => false, 'categories' => null, 'organisers' => null);
        // Supplies the categories and organisers that the calendar uses when courses are published.
        $seed = apply_filters('iarf_cal_course_publication_seed', array());
        if (!is_array($seed) || array() === $seed) {
            return $plan;
        }
        $plan['supplied'] = true;

        $category_ids = array_map('intval', (array) $wpdb->get_col("SELECT id FROM {$wpdb->prefix}iarf_cal_categories"));
        $categories_seed = is_array($seed['categories'] ?? null) ? $seed['categories'] : array();
        $categories = array();
        foreach (array('session', 'webinar') as $key) {
            $id = (int) ($categories_seed[$key] ?? 0);
            $categories[$key] = ($id > 0 && in_array($id, $category_ids, true)) ? $id : 0;
        }
        if (false === get_option(self::COURSE_CATEGORIES_OPTION, false) && (0 !== $categories['session'] || 0 !== $categories['webinar'])) {
            $plan['categories'] = $categories;
        }

        $type_slugs = array_map('strval', (array) $wpdb->get_col("SELECT slug FROM {$wpdb->prefix}iarf_cal_organiser_types"));
        $organisers_seed = is_array($seed['organisers'] ?? null) ? $seed['organisers'] : array();
        $mapping = array();
        foreach ($organisers_seed as $name => $slug) {
            if (is_string($name) && '' !== $name && is_string($slug) && in_array($slug, $type_slugs, true)) {
                $mapping[$name] = $slug;
            }
        }
        if (false === get_option(self::COURSE_ORGANISER_TYPES_OPTION, false) && array() !== $mapping) {
            $plan['organisers'] = $mapping;
        }
        return $plan;
    }

    /**
     * Fills the course publication settings once from the seed the site supplies through the iarf_cal_course_publication_seed
     * filter: the categories and organiser types that courses were published under before the settings existed. A seed
     * entry is used only where the category or organiser type it names exists, and a setting that is stored is never
     * changed. A new calendar is skipped, and so is a site that supplies no seed. The option names are those the course
     * publication service reads.
     *
     * @param array{categories:?array<string,int>,organisers:?array<string,string>} $plan
     * @return void
     */
    public static function store_course_publication_seed(array $plan) {
        if (null !== $plan['categories'] && false === get_option(self::COURSE_CATEGORIES_OPTION, false)) {
            update_option(self::COURSE_CATEGORIES_OPTION, $plan['categories']);
        }
        if (null !== $plan['organisers'] && false === get_option(self::COURSE_ORGANISER_TYPES_OPTION, false)) {
            update_option(self::COURSE_ORGANISER_TYPES_OPTION, $plan['organisers']);
        }
    }

    /**
     * Whether either course publication setting has still never been stored.
     *
     * @return bool
     */
    public static function course_publication_settings_missing() {
        return false === get_option(self::COURSE_CATEGORIES_OPTION, false) || false === get_option(self::COURSE_ORGANISER_TYPES_OPTION, false);
    }

    /**
     * Upgrade step, once, for calendars that existed before the course settings: store what the seed can fill, and keep
     * the seed pending while a setting is still missing. A new calendar takes no seed, so nothing is pending for it.
     *
     * @param string $current_version Version recorded before the run.
     * @return void
     */
    public static function migrate_course_publication_settings($current_version) {
        if ('0.0.0' === (string) $current_version) {
            // A new calendar takes no seed and needs no marker: an absent marker reads as nothing pending.
            return;
        }
        self::store_course_publication_seed(self::course_publication_seed_plan());
        update_option(self::COURSE_SEED_PENDING_OPTION, self::course_publication_settings_missing() ? time() : 0, true);
    }

    /**
     * Run on every request at init. It reads an autoloaded marker, so it costs no query unless a seed is pending and its
     * next attempt is due. A pending seed is tried at most hourly, until both settings are stored; it is never overwritten.
     *
     * @return void
     */
    public static function complete_course_publication_seed() {
        $next = (int) get_option(self::COURSE_SEED_PENDING_OPTION, 0);
        if ($next <= 0 || time() < $next) {
            return;
        }
        self::store_course_publication_seed(self::course_publication_seed_plan());
        update_option(self::COURSE_SEED_PENDING_OPTION, self::course_publication_settings_missing() ? time() + HOUR_IN_SECONDS : 0, true);
    }

    public static function get_pending_events($search = '') {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';
        $query = "SELECT * FROM $table WHERE status = 'pending'";
        if (!empty($search)) {
            $search_like = '%' . $wpdb->esc_like($search) . '%';
            $query .= $wpdb->prepare(" AND (title LIKE %s OR description LIKE %s)", $search_like, $search_like);
        }
        $query .= " ORDER BY created_at DESC";
        return $wpdb->get_results($query);
    }

    public static function count_pending_events($search = '') {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';
        $query = "SELECT COUNT(*) FROM $table WHERE status = 'pending'";
        if (!empty($search)) {
            $search_like = '%' . $wpdb->esc_like($search) . '%';
            $query .= $wpdb->prepare(" AND (title LIKE %s OR description LIKE %s)", $search_like, $search_like);
        }

        return (int) $wpdb->get_var($query);
    }

    public static function count_events_by_status($status) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE status = %s AND event_type != 'session'", $status));
    }

    public static function generate_slug($title, $event_id = 0) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';

        // WordPress percent-encodes non-ASCII punctuation in slugs. That is
        // appropriate for letters, but encoded Unicode dash characters can be
        // double-decoded by the custom event rewrite and become unreachable.
        // Normalize dash punctuation while preserving non-Latin words.
        $title = str_replace(
            array('‐', '‑', '‒', '–', '—', '―', '−'),
            '-',
            (string) $title
        );
        $slug = sanitize_title($title);
        $original_slug = $slug;
        $counter = 1;

        // Check if slug exists (excluding current event if editing)
        while (true) {
            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $table WHERE slug = %s AND id != %d",
                $slug, $event_id
            ));

            if (!$existing) break;

            $slug = $original_slug . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    public static function get_event_by_slug($slug) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';
        $slug = sanitize_title(rawurldecode((string) $slug));

        $allowed_statuses = array('approved');
        if (self::current_user_can_moderate_events()) {
            $allowed_statuses[] = 'private';
            $allowed_statuses[] = 'archived';
            $allowed_statuses[] = 'pending';
        }
        $status_in = "('" . implode("','", array_map('esc_sql', $allowed_statuses)) . "')";

        $event = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE slug = %s AND status IN $status_in", $slug));
        if ($event && self::current_user_can_view_event($event)) {
            return $event;
        }

        return null;
    }

    public static function get_event_by_slug_with_category($slug) {
        global $wpdb;
        $events_table = $wpdb->prefix . 'iarf_cal_events';
        $categories_table = $wpdb->prefix . 'iarf_cal_categories';
        $slug = sanitize_title(rawurldecode((string) $slug));

        $allowed_statuses = array('approved');
        // Allow admins/editors to view non-approved events via direct link.
        if (self::current_user_can_moderate_events()) {
            $allowed_statuses[] = 'private';
            $allowed_statuses[] = 'archived';
            $allowed_statuses[] = 'pending';
        }
        $status_in = "('" . implode("','", array_map('esc_sql', $allowed_statuses)) . "')";

        $where_clauses = array("e.slug = %s", "e.status IN $status_in");

        // Allowed users visibility filter
        $user_id = get_current_user_id();
        $can_see_all = self::current_user_can_moderate_events();

        if (!$can_see_all) {
            if (is_user_logged_in()) {
                $where_clauses[] = $wpdb->prepare("(e.allowed_users IS NULL OR e.allowed_users = '' OR FIND_IN_SET(%d, e.allowed_users) OR e.created_by = %d)", $user_id, $user_id);
            } else {
                $where_clauses[] = "(e.allowed_users IS NULL OR e.allowed_users = '')";
            }
        }

        // BuddyPress group visibility check
        if (function_exists('groups_is_user_member') && !$can_see_all) {
            if (is_user_logged_in()) {
                $user_groups = groups_get_user_groups($user_id);
                if (!empty($user_groups['groups'])) {
                    $group_placeholders = implode(',', array_fill(0, count($user_groups['groups']), '%d'));
                    $group_condition = $wpdb->prepare("e.working_group_id IN ($group_placeholders)", $user_groups['groups']);
                    $where_clauses[] = "(e.working_group_id = 0 OR e.working_group_id IS NULL OR $group_condition)";
                } else {
                    $where_clauses[] = "(e.working_group_id = 0 OR e.working_group_id IS NULL)";
                }
            } else {
                $where_clauses[] = "(e.working_group_id = 0 OR e.working_group_id IS NULL)";
            }
        }

        $where_sql = implode(' AND ', $where_clauses);

        $kind_sql = self::category_kind_sql();
        $query = "SELECT e.*, COALESCE(c.category_name, 'Uncategorized') as category_name, {$kind_sql} as category_kind
                  FROM $events_table e
                  LEFT JOIN $categories_table c ON e.category_id = c.id
                  WHERE $where_sql";

        $event = $wpdb->get_row($wpdb->prepare($query, $slug));

        // The query above only sees a signed-in account. Approval, allowed users and group membership are
        // decided by user_can_view_event(), the same rule the ICS file and the REST API use.
        if ($event && !self::current_user_can_view_event($event)) {
            return null;
        }

        if ($event) {
            if ($event->event_type === 'parent') {
                $sessions_query = $wpdb->prepare(
                    "SELECT * FROM $events_table WHERE parent_id = %d AND event_type = 'session' ORDER BY start_date ASC",
                    $event->id
                );
                $event->sessions = $wpdb->get_results($sessions_query);
            } elseif ($event->parent_id > 0) {
                $sessions_query = $wpdb->prepare(
                    "SELECT * FROM $events_table WHERE parent_id = %d AND event_type = 'session' ORDER BY start_date ASC",
                    $event->parent_id
                );
                $event->sessions = $wpdb->get_results($sessions_query);
            }
        }

        return $event;
    }

    /**
     * Read the recurrence identity for a lock decision, distinguishing a
     * database failure from an event that is not part of a series.
     *
     * A failed read must never be mistaken for "not recurring": that would let
     * a write take an event lock where the series lock was required.
     *
     * @param int $event_id Event ID.
     * @return string|WP_Error Recurrence identity or an unavailable-state error.
     */
    public static function get_event_recurrence_id_checked($event_id) {
        global $wpdb;
        $event_id = (int) $event_id;
        if ($event_id < 1) {
            return '';
        }
        if (!is_object($wpdb) || !isset($wpdb->prefix) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) {
            return new WP_Error(
                'iarf_cal_event_lock_state_unavailable',
                __('The event could not be checked safely before it was changed.', 'iarf-network'),
                array('status' => 503, 'retryable' => true)
            );
        }

        $table = $wpdb->prefix . 'iarf_cal_events';
        $wpdb->last_error = '';
        try {
            $value = $wpdb->get_var($wpdb->prepare("SELECT recurrence_id FROM $table WHERE id = %d", $event_id));
        } catch (Throwable $error) {
            $value = false;
        }
        if (!self::database_diagnostic_clean() || false === $value) {
            return new WP_Error(
                'iarf_cal_event_lock_state_unavailable',
                __('The event could not be checked safely before it was changed.', 'iarf-network'),
                array('status' => 503, 'retryable' => true)
            );
        }
        return is_string($value) ? $value : '';
    }

    /**
     * Read one event for a guarded write, distinguishing absent from failed.
     *
     * @param int $event_id Event ID.
     * @return object|null|WP_Error Event row, null when absent, or an error.
     */
    public static function get_event_checked($event_id) {
        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->prefix) || !method_exists($wpdb, 'get_row') || !method_exists($wpdb, 'prepare')) {
            return new WP_Error(
                'iarf_cal_event_lock_state_unavailable',
                __('The event could not be checked safely before it was changed.', 'iarf-network'),
                array('status' => 503, 'retryable' => true)
            );
        }
        $wpdb->last_error = '';
        $threw = false;
        try {
            $event = self::get_event($event_id);
        } catch (Throwable $error) {
            $threw = true;
            $event = false;
        }
        // A thrown driver exception is not evidence of a missing row, even
        // when the shared diagnostic string stayed empty.
        if ($threw || !self::database_diagnostic_clean()) {
            return new WP_Error(
                'iarf_cal_event_lock_state_unavailable',
                __('The event could not be checked safely before it was changed.', 'iarf-network'),
                array('status' => 503, 'retryable' => true)
            );
        }
        return $event ? $event : null;
    }

    /**
     * Whether the shared connection has no current diagnostic.
     *
     * @return bool
     */
    private static function database_diagnostic_clean() {
        global $wpdb;
        if (!is_object($wpdb)) {
            return false;
        }
        $properties = get_object_vars($wpdb);
        return is_string($properties['last_error'] ?? null) && '' === $properties['last_error'];
    }

    public static function get_event($event_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';
        $event = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $event_id));

        if ($event) {
            if ($event->event_type === 'parent') {
                $sessions_query = $wpdb->prepare(
                    "SELECT * FROM $table WHERE parent_id = %d AND event_type = 'session' ORDER BY start_date ASC",
                    $event->id
                );
                $event->sessions = $wpdb->get_results($sessions_query);
            } elseif ($event->parent_id > 0) {
                $sessions_query = $wpdb->prepare(
                    "SELECT * FROM $table WHERE parent_id = %d AND event_type = 'session' ORDER BY start_date ASC",
                    $event->parent_id
                );
                $event->sessions = $wpdb->get_results($sessions_query);
            }
        }

        return $event;
    }

    public static function current_user_can_view_event($event, $context = 'view') {
        return self::user_can_view_event($event, get_current_user_id(), $context);
    }

    /**
     * Evaluate Calendar visibility for an explicit actor.
     *
     * Personal subscription feeds are fetched without the member's WordPress
     * cookie, so relying on the process-global current user would silently
     * remove their private group events. The bearer feed is validated before
     * this method is called; all object-level visibility rules still apply.
     */
    public static function user_can_view_event($event, $user_id, $context = 'view') {
        if (!$event) {
            return false;
        }

        $status = isset($event->status) ? $event->status : '';
        $user_id = absint($user_id);
        $is_logged_in = self::user_has_member_access($user_id);
        $is_editor = $is_logged_in && self::user_can_moderate_events($user_id);
        $is_creator = $is_logged_in && isset($event->created_by) && (int) $event->created_by === (int) $user_id;
        $group_id = isset($event->working_group_id) ? absint($event->working_group_id) : 0;
        $is_group_manager = false;

        if ($group_id && $is_logged_in) {
            if (function_exists('groups_is_user_admin') && groups_is_user_admin($user_id, $group_id)) {
                $is_group_manager = true;
            } elseif (function_exists('groups_is_user_mod') && groups_is_user_mod($user_id, $group_id)) {
                $is_group_manager = true;
            }
        }

        if ($is_editor) {
            return $status !== 'trash';
        }

        if ($context === 'edit') {
            return $is_creator || $is_group_manager;
        }

        if ($status !== 'approved') {
            return false;
        }

        if (!empty($event->allowed_users)) {
            if (!$is_logged_in) {
                return false;
            }

            $allowed_users = array_filter(array_map('absint', explode(',', $event->allowed_users)));
            if (!$is_creator && !in_array((int) $user_id, $allowed_users, true)) {
                return false;
            }
        }

        if ($group_id && function_exists('groups_is_user_member')) {
            if (!$is_logged_in) {
                return false;
            }

            if (!$is_group_manager && !groups_is_user_member($user_id, $group_id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Removes shadow event posts the current viewer may not open from a query result. Feeds, archives,
     * search, singular lookups and embeds all pass through here, so a listing shows a visitor only what
     * the event's own page would show them.
     *
     * The shadow post stays published, because a private one would also hide the page from members who
     * may open it. Nothing is stored: each request decides for its own viewer. An event with no row is
     * hidden from everyone.
     *
     * @param array $posts Posts returned by a query.
     * @return array
     */
    public static function hide_unviewable_shadow_posts($posts) {
        if (!is_array($posts) || self::skips_shadow_post_filter()) {
            return $posts;
        }

        $has_event = false;
        foreach ($posts as $post) {
            if (is_object($post) && 'iarf_event' === ($post->post_type ?? '')) {
                $has_event = true;
                break;
            }
        }
        if (!$has_event) {
            return $posts;
        }

        $kept = array();
        foreach ($posts as $post) {
            if (!is_object($post) || 'iarf_event' !== ($post->post_type ?? '') || self::shadow_post_is_viewable((int) $post->ID)) {
                $kept[] = $post;
            }
        }
        return $kept;
    }

    /**
     * An oEmbed request for an event the viewer may not open resolves to no post.
     *
     * @param int $post_id Post the oEmbed request resolved to.
     * @return int 0 when the viewer may not open that event.
     */
    public static function hide_unviewable_shadow_post_oembed($post_id) {
        $post_id = (int) $post_id;
        if ($post_id < 1 || 'iarf_event' !== get_post_type($post_id)) {
            return $post_id;
        }
        return self::shadow_post_is_viewable($post_id) ? $post_id : 0;
    }

    /**
     * WordPress answers a missing page with a guess at the intended address. For an event the viewer
     * may not open, that address would spell out the event's title.
     *
     * @param string|false $redirect_url Address WordPress is about to redirect to.
     * @return string|false
     */
    public static function keep_unviewable_event_address($redirect_url) {
        if (!is_string($redirect_url) || !is_404()) {
            return $redirect_url;
        }
        $slug = basename(untrailingslashit((string) wp_parse_url($redirect_url, PHP_URL_PATH)));
        $post = '' === $slug ? null : get_page_by_path($slug, OBJECT, 'iarf_event');
        return $post && !self::shadow_post_is_viewable((int) $post->ID) ? false : $redirect_url;
    }

    /** Admin screens keep their own lists, but front-end AJAX does not. Cron and WP-CLI have no viewer to protect. */
    private static function skips_shadow_post_filter() {
        if (defined('DOING_CRON') && DOING_CRON) {
            return true;
        }
        if (defined('WP_CLI') && WP_CLI) {
            return true;
        }
        return is_admin() && !wp_doing_ajax();
    }

    /** Whether the current viewer may open the event that this shadow post belongs to. */
    private static function shadow_post_is_viewable($post_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';
        $event = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE wp_post_id = %d LIMIT 1", $post_id));
        return $event ? self::user_can_view_event($event, get_current_user_id()) : false;
    }

    /**
     * Pending, suspended, and rejected Network accounts retain public-event
     * semantics even though WordPress has authenticated their session.
     */
    public static function current_user_has_member_access() {
        if ( ! is_user_logged_in() ) return false;
        return self::user_has_member_access(get_current_user_id());
    }

    public static function user_has_member_access($user_id) {
        $user_id = absint($user_id);
        if ( $user_id <= 0 ) return false;
        if ( function_exists( 'iarf_user_is_approved' ) ) {
            return (bool) iarf_user_is_approved( $user_id );
        }
        // Calendar remains usable as a standalone WordPress plugin. Network
        // approval becomes authoritative only when that policy is available.
        return true;
    }

    public static function get_viewable_event($event_id, $context = 'view') {
        $event = self::get_event($event_id);
        if (!$event || !self::current_user_can_view_event($event, $context)) {
            return null;
        }

        return $event;
    }

    public static function get_events_with_categories($args = array()) {
        global $wpdb;
        $events_table = $wpdb->prefix . 'iarf_cal_events';
        $categories_table = $wpdb->prefix . 'iarf_cal_categories';

        $defaults = array(
            'status'            => 'approved',
            'upcoming'          => true,
            'limit'             => -1,
            'offset'            => 0,
            'orderby'           => 'start_date',
            'order'             => 'ASC',
            'categories'        => array(),
            'organisers'        => array(),
            'working_group'     => '',
            'search'            => '',
            'search_terms'      => array(),
            'search_exact'      => array(),
            'search_exclude'    => array(),
            'search_rank_term'  => '',
            'tags'              => array(),
            'country'           => '',
            'start_date_after'  => '',
            'start_date_before' => '',
            'end_date_after'    => '',
            'highlighted'       => null,
            'prioritize_highlighted' => true,
            'recurrence_id'     => '',
            'categories_exclude' => array(),
            'worship_link_sql'  => '',
            'public_only'       => false,
            'requires_start_date' => false,
            'single_events_only' => false,
        );

        $args = wp_parse_args($args, $defaults);
        $order = isset($args['order']) ? strtoupper((string) $args['order']) : 'ASC';
        $args['order'] = $order === 'DESC' ? 'DESC' : 'ASC';

        $where = array();
        $joins = array();

        if (!empty($args['status'])) {
            if (is_array($args['status'])) {
                $statuses = array_map('esc_sql', $args['status']);
                $status_in_clause = "('" . implode("','", $statuses) . "')";
                $where[] = "e.status IN " . $status_in_clause;
            } else {
                $where[] = $wpdb->prepare("e.status = %s", $args['status']);
            }
        }

        // Handle upcoming filter. Undated events remain visible in upcoming views.
        // Date-only events remain current through the end of their date.
        // Timed events with no end date use the existing one-hour fallback.
        // All dates are compared in UTC.
        if ($args['upcoming'] === true) {
            $where[] = "((e.start_date IS NULL) OR (COALESCE(e.all_day, 0) = 1 AND DATE_ADD(COALESCE(e.end_date, e.start_date), INTERVAL 1 DAY) >= UTC_TIMESTAMP()) OR (COALESCE(e.all_day, 0) = 0 AND ((e.end_date IS NOT NULL AND e.end_date >= UTC_TIMESTAMP()) OR (e.end_date IS NULL AND DATE_ADD(e.start_date, INTERVAL 1 HOUR) >= UTC_TIMESTAMP()))))";
        } elseif ($args['upcoming'] === false) {
            $where[] = "((COALESCE(e.all_day, 0) = 1 AND DATE_ADD(COALESCE(e.end_date, e.start_date), INTERVAL 1 DAY) < UTC_TIMESTAMP()) OR (COALESCE(e.all_day, 0) = 0 AND ((e.end_date IS NOT NULL AND e.end_date < UTC_TIMESTAMP()) OR (e.end_date IS NULL AND DATE_ADD(e.start_date, INTERVAL 1 HOUR) < UTC_TIMESTAMP()))))";
        }

        // BuddyPress group visibility filter
        if (!empty($args['organiser_type'])) {
            $where[] = $wpdb->prepare("e.organiser_type = %s", $args['organiser_type']);
        }

        // Allowed users visibility filter
        $user_id = get_current_user_id();
        $has_member_access = self::current_user_has_member_access();
        $can_see_all = $has_member_access && self::current_user_can_moderate_events();
        if (!empty($args['public_only'])) {
            // Public presets are not staff previews. Apply the strictest
            // audience boundary before pagination, independently of the actor.
            $where[] = "(e.allowed_users IS NULL OR e.allowed_users = '')";
            $where[] = "(e.working_group_id = 0 OR e.working_group_id IS NULL)";
        } elseif (!$can_see_all) {
            if ($has_member_access) {
                // User can see if allowed_users is empty OR user is in allowed_users OR user is creator
                $where[] = $wpdb->prepare("(e.allowed_users IS NULL OR e.allowed_users = '' OR FIND_IN_SET(%d, e.allowed_users) OR e.created_by = %d)", $user_id, $user_id);
            } else {
                // Guests can only see events with no allowed_users set
                $where[] = "(e.allowed_users IS NULL OR e.allowed_users = '')";
            }
        }

        // BuddyPress group visibility filter
        if (empty($args['public_only']) && function_exists('groups_is_user_member')) {
            if (!$can_see_all && $has_member_access) {
                // User can see public events AND events from groups they're members of
                $user_groups = groups_get_user_groups($user_id);
                if (!empty($user_groups['groups'])) {
                    $group_placeholders = implode(',', array_fill(0, count($user_groups['groups']), '%d'));
                    $group_condition = $wpdb->prepare("e.working_group_id IN ($group_placeholders)", $user_groups['groups']);
                    $where[] = "(e.working_group_id = 0 OR e.working_group_id IS NULL OR $group_condition)";
                } else {
                    $where[] = "(e.working_group_id = 0 OR e.working_group_id IS NULL)";
                }
            } elseif (!$can_see_all && !$has_member_access) {
                // Non-logged-in users can only see public events
                $where[] = "(e.working_group_id = 0 OR e.working_group_id IS NULL)";
            }
            // Admins/editors don't get any additional restrictions
        }

        if (!empty($args['categories']) && is_array($args['categories'])) {
            $category_placeholders = implode(',', array_fill(0, count($args['categories']), '%d'));
            $where[] = $wpdb->prepare("e.category_id IN ($category_placeholders)", $args['categories']);
        }

        if (!empty($args['categories_exclude']) && is_array($args['categories_exclude'])) {
            $excluded = array_values(array_filter(array_map('intval', $args['categories_exclude']), static function ($id) {
                return $id > 0;
            }));
            if ($excluded) {
                $placeholder = implode(',', array_fill(0, count($excluded), '%d'));
                $where[] = $wpdb->prepare("(e.category_id IS NULL OR e.category_id NOT IN ($placeholder))", $excluded);
            }
        }

        if (!empty($args['requires_start_date'])) {
            $where[] = "(e.start_date IS NOT NULL)";
        }

        if (!empty($args['single_events_only'])) {
            // Materialised recurring occurrences are ordinary dated single
            // rows and belong to a concrete dated view. Multi-session parents,
            // sessions and other containers are excluded; requires_start_date
            // removes undated rows.
            $where[] = "(e.event_type IS NULL OR e.event_type = '' OR e.event_type = 'single')";
        }

        if (!empty($args['worship_link_sql'])) {
            $where[] = '(' . $args['worship_link_sql'] . ')';
        }

        if (!empty($args['organisers']) && is_array($args['organisers'])) {
            $organiser_conditions = array();
            foreach ($args['organisers'] as $organiser_name) {
                $organiser_conditions[] = $wpdb->prepare(
                    "FIND_IN_SET(%s, REPLACE(COALESCE(NULLIF(e.organisers, ''), e.organiser_detail), ', ', ','))",
                    sanitize_text_field($organiser_name)
                );
            }
            if (!empty($organiser_conditions)) {
                $where[] = '(' . implode(' OR ', $organiser_conditions) . ')';
            }
        }

        if (!empty($args['working_group'])) {
            $where[] = $wpdb->prepare("e.working_group_id = %d", $args['working_group']);
        }

        $normalize_search_terms = static function( $values, $limit ) {
            $values = is_array( $values ) ? $values : [ $values ];
            return array_slice( array_values( array_unique( array_filter( array_map(
                static function( $value ) {
                    return mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, 64 );
                },
                $values
            ) ) ) ), 0, (int) $limit );
        };
        $positive_search_terms = $normalize_search_terms(
            array_merge(
                (array) $args['search_exact'],
                (array) $args['search_terms']
            ),
            10
        );
        $excluded_search_terms = $normalize_search_terms( $args['search_exclude'], 5 );
        $search_forms = [];
        foreach ( (array) ( $args['search_forms'] ?? [] ) as $folded_term => $forms ) {
            $search_forms[ mb_substr( trim( sanitize_text_field( (string) $folded_term ) ), 0, 64 ) ] = $normalize_search_terms( $forms, 4 );
        }
        $tags_table_for_search = $wpdb->prefix . 'iarf_cal_tags';
        $event_tags_table_for_search = $wpdb->prefix . 'iarf_cal_event_tags';
        $search_expression = static function( $term, $excluded = false ) use (
            $wpdb,
            $tags_table_for_search,
            $event_tags_table_for_search,
            $search_forms
        ) {
            // Stored text keeps its letters, so the typed and the folded form of a term are both tried.
            // A positive term matches when any form does; an excluded term keeps an event only when no form matches.
            $forms = array_values( array_unique( array_merge( [ $term ], $search_forms[ $term ] ?? [] ) ) );
            $expressions = [];
            foreach ( $forms as $form ) {
                $like = '%' . $wpdb->esc_like( $form ) . '%';
                if ( $excluded ) {
                    $expressions[] = $wpdb->prepare(
                        "(e.title NOT LIKE %s
                        AND COALESCE(e.description, '') NOT LIKE %s
                        AND COALESCE(e.organiser_detail, '') NOT LIKE %s
                        AND COALESCE(e.organisers, '') NOT LIKE %s
                        AND COALESCE(e.location_detail, '') NOT LIKE %s
                        AND COALESCE(e.country, '') NOT LIKE %s
                        AND COALESCE(c.category_name, '') NOT LIKE %s
                        AND NOT EXISTS (
                            SELECT 1
                            FROM {$event_tags_table_for_search} et_search
                            INNER JOIN {$tags_table_for_search} t_search ON t_search.id = et_search.tag_id
                            WHERE et_search.event_id = e.id AND t_search.tag_name LIKE %s
                        )
                    )",
                        $like,
                        $like,
                        $like,
                        $like,
                        $like,
                        $like,
                        $like,
                        $like
                    );
                    continue;
                }
                $expressions[] = $wpdb->prepare(
                    "(e.title LIKE %s
                    OR COALESCE(e.description, '') LIKE %s
                    OR COALESCE(e.organiser_detail, '') LIKE %s
                    OR COALESCE(e.organisers, '') LIKE %s
                    OR COALESCE(e.location_detail, '') LIKE %s
                    OR COALESCE(e.country, '') LIKE %s
                    OR COALESCE(c.category_name, '') LIKE %s
                    OR EXISTS (
                        SELECT 1
                        FROM {$event_tags_table_for_search} et_search
                        INNER JOIN {$tags_table_for_search} t_search ON t_search.id = et_search.tag_id
                        WHERE et_search.event_id = e.id AND t_search.tag_name LIKE %s
                    )
                )",
                    $like,
                    $like,
                    $like,
                    $like,
                    $like,
                    $like,
                    $like,
                    $like
                );
            }
            return '(' . implode( $excluded ? ' AND ' : ' OR ', $expressions ) . ')';
        };

        if ( ! empty( $positive_search_terms ) ) {
            foreach ( $positive_search_terms as $search_term ) {
                $where[] = $search_expression( $search_term );
            }
            foreach ( $excluded_search_terms as $search_term ) {
                $where[] = $search_expression( $search_term, true );
            }
        } elseif ( ! empty( $args['search'] ) ) {
            // Preserve the canonical Calendar API's existing single-term
            // behavior for callers that do not use the structured contract.
            $where[] = $search_expression(
                mb_substr( trim( sanitize_text_field( (string) $args['search'] ) ), 0, 64 )
            );
        }

        if (!empty($args['country'])) {
            $where[] = $wpdb->prepare("e.country = %s", $args['country']);
        }

        if (!empty($args['start_date_after'])) {
            $where[] = $wpdb->prepare("e.start_date >= %s", $args['start_date_after'] . ' 00:00:00');
        }

        if (!empty($args['start_date_before'])) {
            $where[] = $wpdb->prepare("e.start_date <= %s", $args['start_date_before'] . ' 23:59:59');
        }

        if (!empty($args['end_date_after'])) {
            // An event that began before the day and runs into it still belongs to that day's view.
            $where[] = $wpdb->prepare("COALESCE(e.end_date, e.start_date) >= %s", $args['end_date_after'] . ' 00:00:00');
        }

        if ($args['highlighted'] !== null) {
            $where[] = $wpdb->prepare("e.highlighted = %d", $args['highlighted'] ? 1 : 0);
        }

        if (!empty($args['recurrence_id'])) {
            $where[] = $wpdb->prepare("e.recurrence_id = %s", $args['recurrence_id']);
        }

        // Exclude child sessions from the main query; they will be fetched with their parent.
        $where[] = "(e.event_type IS NULL OR e.event_type != 'session')";

        if (!empty($args['tags'])) {
            $tags_table = $wpdb->prefix . 'iarf_cal_tags';
            $event_tags_table = $wpdb->prefix . 'iarf_cal_event_tags';

            $joins[] = "JOIN $event_tags_table et ON e.id = et.event_id";
            $joins[] = "JOIN $tags_table t ON et.tag_id = t.id";

            $tag_placeholders = implode(',', array_fill(0, count($args['tags']), '%s'));
            $where[] = $wpdb->prepare("t.tag_name IN ($tag_placeholders)", $args['tags']);
        }

        $where_clause = implode(' AND ', $where);
        $join_clause = implode(' ', $joins);

        // Only the tag joins can repeat an event row; the category join is one
        // to one. Without them DISTINCT would only make the database copy and
        // compare every candidate row in full before it can sort.
        $distinct = '' === trim($join_clause) ? '' : 'DISTINCT ';
        $kind_sql = self::category_kind_sql();
        $query = "SELECT {$distinct}e.*, COALESCE(c.category_name, 'Uncategorized') as category_name, {$kind_sql} as category_kind
                  FROM $events_table e
                  LEFT JOIN $categories_table c ON e.category_id = c.id
                  $join_clause
                  WHERE $where_clause";

        // The number of rows these arguments list, for paging the admin lists.
        if (!empty($args['count_only'])) {
            return (int) $wpdb->get_var("SELECT COUNT(DISTINCT e.id) FROM $events_table e LEFT JOIN $categories_table c ON e.category_id = c.id $join_clause WHERE $where_clause");
        }

        $allowed_orderby = array('start_date', 'title', 'created_at', 'id', 'search_relevance', 'organiser_detail', 'status', 'upcoming_first');
        $orderby = in_array($args['orderby'], $allowed_orderby, true) ? $args['orderby'] : 'start_date';

        // The id breaks ties, so that the rows of one page never repeat or skip on the next.
        $order_clause = "e.{$orderby} {$args['order']}, e.id {$args['order']}";
        if ($orderby === 'search_relevance' && !empty($args['search_rank_term'])) {
            $rank_term = mb_substr(trim(sanitize_text_field((string) $args['search_rank_term'])), 0, 64);
            $contains = '%' . $wpdb->esc_like($rank_term) . '%';
            $prefix = $wpdb->esc_like($rank_term) . '%';
            $order_clause = $wpdb->prepare(
                "CASE
                    WHEN LOWER(e.title) = LOWER(%s) THEN 0
                    WHEN e.title LIKE %s THEN 1
                    WHEN e.title LIKE %s THEN 2
                    WHEN COALESCE(c.category_name, '') LIKE %s THEN 3
                    ELSE 4
                END ASC,
                (e.start_date IS NULL) ASC,
                ABS(TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), e.start_date)) ASC,
                e.id DESC",
                $rank_term,
                $prefix,
                $contains,
                $contains
            );
        } elseif ($orderby === 'search_relevance') {
            $order_clause = "(e.start_date IS NULL) ASC, e.start_date ASC, e.id DESC";
        } elseif ($orderby === 'start_date') {
            // Equal-time services must retain the same order across page sizes
            // and offsets, otherwise dense Sundays can skip or repeat events.
            // When every row has a start date the undated-last term is
            // constant, and leaving it out lets the start_date index supply
            // the order, so a page stops reading once it is full instead of
            // sorting every candidate (a year of worship series is 12,000).
            $order_clause = !empty($args['requires_start_date'])
                ? "e.start_date {$args['order']}, e.id {$args['order']}"
                : "(e.start_date IS NULL) ASC, e.start_date {$args['order']}, e.id {$args['order']}";
        } elseif ($orderby === 'upcoming_first') {
            // What is coming comes first, nearest first; then what has begun, most recent first. Undated rows come last.
            $order_clause = "(e.start_date IS NULL) ASC, (e.start_date < UTC_TIMESTAMP()) ASC, "
                . "CASE WHEN e.start_date < UTC_TIMESTAMP() THEN e.start_date END DESC, "
                . "CASE WHEN e.start_date >= UTC_TIMESTAMP() THEN e.start_date END ASC, e.id DESC";
        }
        if ($args['prioritize_highlighted']) {
            $order_clause = "e.highlighted DESC, " . $order_clause;
        }

        $query .= " ORDER BY " . $order_clause;

        if ($args['limit'] > 0) {
            $query .= $wpdb->prepare(" LIMIT %d OFFSET %d", $args['limit'], $args['offset']);
        }

        $events = $wpdb->get_results($query);

        // Bulk fetch all child sessions for parent events to avoid N+1 query pattern
        $parent_ids = array();
        foreach ($events as $event) {
            if ($event->event_type === 'parent') {
                $parent_ids[] = (int) $event->id;
            }
        }
        if (!empty($parent_ids)) {
            $placeholders = implode(',', $parent_ids);
            $sessions = $wpdb->get_results("SELECT * FROM $events_table WHERE parent_id IN ($placeholders) AND event_type = 'session' ORDER BY start_date ASC");

            $sessions_by_parent = array();
            foreach ($sessions as $session) {
                $sessions_by_parent[$session->parent_id][] = $session;
            }

            foreach ($events as $key => $event) {
                $events[$key]->sessions = isset($sessions_by_parent[$event->id]) ? $sessions_by_parent[$event->id] : array();
            }
        } else {
            foreach ($events as $key => $event) {
                $events[$key]->sessions = array();
            }
        }

        return $events;
    }

    /**
     * The fields a shadow post carries for an event. The synchronization writes them, and a check of an existing shadow
     * post compares against them, so both read them from here.
     *
     * @param object $event Event row.
     * @return array
     */
    private static function shadow_post_fields($event) {
        // Map custom status to WP post status
        $status_map = array(
            'approved' => 'publish',
            'private'  => 'private',
            'trash'    => 'trash',
            'pending'  => 'draft',
            'draft'    => 'draft',
            'archived' => 'draft',
        );
        $post_status = isset($status_map[$event->status]) ? $status_map[$event->status] : 'draft';

        return array(
            'post_type'    => 'iarf_event',
            'post_title'   => $event->title,
            'post_name'    => $event->slug,
            'post_content' => '[iarf-calendar]', // The shortcode renders the UI
            'post_excerpt' => wp_trim_words(strip_tags($event->description), 55),
            'post_status'  => $post_status,
            'post_author'  => (int) $event->created_by,
            'post_date'    => self::shadow_post_date((string) $event->created_at),
        );
    }

    /**
     * The creation time of an event as the site-time date of its post, never later than now. Rows from before these times
     * were kept in UTC can be up to two hours ahead, and WordPress schedules a post with a later date instead of
     * publishing it.
     */
    private static function shadow_post_date($created_at) {
        return '' === $created_at ? '' : get_date_from_gmt(min($created_at, gmdate('Y-m-d H:i:s')));
    }

    /**
     * Synchronize the shadow posts of the next events in id order: up to $limit events with an id above $after. A shadow
     * post that already matches its event is left alone. Sessions and drafts are never part of the run.
     *
     * @param int $after Last event id of the previous batch, or 0.
     * @param int $limit Events per batch.
     * @return array{checked:int,updated:int,last_id:int,more:bool,done:int,total:int}
     */
    public static function synchronize_shadow_posts_batch($after, $limit) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';
        $where = "event_type <> 'session' AND status IN ('approved', 'private', 'archived', 'pending', 'trash')";
        $after = max(0, (int) $after);
        $limit = max(1, (int) $limit);
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM $table WHERE id > %d AND $where ORDER BY id ASC LIMIT %d",
            $after,
            $limit + 1
        )));
        $more = count($ids) > $limit;
        $ids = array_slice($ids, 0, $limit);
        $last_id = $ids ? end($ids) : $after;
        $checked = 0;
        $updated = 0;
        foreach ($ids as $id) {
            $checked++;
            $event = self::get_event($id);
            if (!$event || self::shadow_post_matches($event)) {
                continue;
            }
            if (self::sync_shadow_post($id)) {
                $updated++;
            }
        }
        return array(
            'checked' => $checked,
            'updated' => $updated,
            'last_id' => $last_id,
            'more'    => $more,
            'done'    => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE id <= %d AND $where", $last_id)),
            'total'   => (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE $where"),
        );
    }

    /** Whether the shadow post of an event already holds what the synchronization would write for it. */
    private static function shadow_post_matches($event) {
        $post_id = (int) ($event->wp_post_id ?? 0);
        $post = $post_id > 0 ? get_post($post_id) : null;
        if (!$post) {
            return false;
        }
        $fields = self::shadow_post_fields($event);
        foreach (array('post_title', 'post_name', 'post_status', 'post_excerpt', 'post_content') as $field) {
            if ((string) ($post->$field ?? '') !== (string) $fields[$field]) {
                return false;
            }
        }
        if ((int) ($post->post_author ?? 0) !== (int) $fields['post_author']) {
            return false;
        }
        $thumbnail = (int) ($event->image_id ?? 0) > 0 && iarf_cal_event_image_is_public($event) ? (int) $event->image_id : 0;
        return (int) get_post_thumbnail_id($post_id) === $thumbnail;
    }

    public static function sync_shadow_post($event_id, $checked = false) {
        global $wpdb;
        $checked_error = static function ($code) {
            return new WP_Error(
                $code,
                'The event was saved, but related updates could not be completed. Reload it before making further changes.',
                array('status' => 503, 'committed' => true, 'retryable' => false)
            );
        };
        if ($checked) {
            $wpdb->last_error = '';
        }
        $event = self::get_event($event_id);
        if ($checked && (!is_string($wpdb->last_error ?? null) || '' !== $wpdb->last_error)) {
            return $checked_error('iarf_cal_shadow_read_failed');
        }
        if (!$event || $event->event_type === 'session') return false; // Don't sync child sessions

        $post_data = self::shadow_post_fields($event);

        // Update or Insert
        if ($event->wp_post_id && get_post($event->wp_post_id)) {
            $post_data['ID'] = $event->wp_post_id;
            // The creation date of an event does not change, so an existing shadow post keeps its date.
            unset( $post_data['post_date'] );
            if ($checked) {
                $updated_post_id = wp_update_post($post_data, true);
                if (is_wp_error($updated_post_id) || !is_numeric($updated_post_id) || (int) $updated_post_id < 1) {
                    return $checked_error('iarf_cal_shadow_update_failed');
                }
                $post_id = (int) $updated_post_id;
            } else {
                wp_update_post($post_data);
                $post_id = $event->wp_post_id;
            }
        } else {
            if ($checked) {
                $inserted_post_id = wp_insert_post($post_data, true);
                if (is_wp_error($inserted_post_id) || !is_numeric($inserted_post_id) || (int) $inserted_post_id < 1) {
                    return $checked_error('iarf_cal_shadow_insert_failed');
                }
                $post_id = (int) $inserted_post_id;
            } else {
                $post_id = wp_insert_post($post_data);
            }
            if ($post_id) {
                if ($checked) {
                    $wpdb->last_error = '';
                }
                $post_id_update = $wpdb->update($wpdb->prefix . 'iarf_cal_events', array('wp_post_id' => $post_id) + ((int) ($event->wp_post_id ?? 0) !== (int) $post_id ? array('updated_at' => gmdate('Y-m-d H:i:s')) : array()), array('id' => $event_id));
                if ($checked && (!is_int($post_id_update) || $post_id_update < 0 || !is_string($wpdb->last_error ?? null) || '' !== $wpdb->last_error)) {
                    return $checked_error('iarf_cal_shadow_post_id_write_failed');
                }
            }
        }

        // Sync Thumbnail and ensure Slugs match exactly
        if ($post_id) {
            // A picture of an event that is not public must not be the shadow post's featured image.
            if ($event->image_id && iarf_cal_event_image_is_public($event)) {
                set_post_thumbnail($post_id, $event->image_id);
            } else {
                delete_post_thumbnail($post_id);
            }

            // WP might have altered the slug (e.g. added "-2" for duplicates). Sync it back to custom table.
            $post = get_post($post_id);
            if ($post && $post->post_name !== $event->slug) {
                if ($checked) {
                    $wpdb->last_error = '';
                }
                $slug_update = $wpdb->update($wpdb->prefix . 'iarf_cal_events', array('slug' => $post->post_name, 'updated_at' => gmdate('Y-m-d H:i:s')), array('id' => $event_id));
                if ($checked && (!is_int($slug_update) || $slug_update < 0 || !is_string($wpdb->last_error ?? null) || '' !== $wpdb->last_error)) {
                    return $checked_error('iarf_cal_shadow_slug_write_failed');
                }
            }
        }
        return $post_id;
    }

    /**
     * Settle the highlight of an event just written with one. An approved event
     * takes it and the other events lose theirs; any other event does not keep it.
     * Called after the write, so a request refused before it changes nothing.
     *
     * @param int   $event_id Event ID.
     * @param array $data     Column values that were written.
     */
    private static function settle_highlight($event_id, $data) {
        global $wpdb;
        if (!is_array($data) || empty($data['highlighted']) || $event_id <= 0) {
            return;
        }
        $table = $wpdb->prefix . 'iarf_cal_events';
        $status = $wpdb->get_var($wpdb->prepare("SELECT status FROM $table WHERE id = %d", $event_id));
        if ('approved' !== $status) {
            $wpdb->update($table, array('highlighted' => 0, 'updated_at' => gmdate('Y-m-d H:i:s')), array('id' => $event_id));
            return;
        }
        $wpdb->query($wpdb->prepare("UPDATE $table SET highlighted = 0, updated_at = UTC_TIMESTAMP() WHERE highlighted = 1 AND id != %d", $event_id));
    }

    public static function insert_event($data) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';

        $utc_now = gmdate( 'Y-m-d H:i:s' );
        $data += array( 'created_at' => $utc_now, 'updated_at' => $utc_now );

        $result = $wpdb->insert($table, $data);

        if ($result === false) {
            return false;
        }

        $insert_id = $wpdb->insert_id;
        self::settle_highlight((int) $insert_id, $data);
        if (self::$defer_event_effects) {
            self::queue_event_effect($insert_id, 'created');
        } else {
            self::apply_event_effects($insert_id, 'created');
        }
        return $insert_id;
    }

    /**
     * Update one event row and run (or queue) its side effects.
     *
     * @param int    $event_id  Event ID.
     * @param array  $data      Column values.
     * @param string $operation Change reported to iarf_calendar_event_changed:
     *                          updated (default), or trashed/restored for a
     *                          status change that callers make through this
     *                          path, so personal reminders are suspended and
     *                          later rescheduled rather than cancelled.
     * @return int|false
     */
    public static function update_event($event_id, $data, $operation = 'updated') {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';
        $operation = in_array($operation, array('updated', 'trashed', 'restored'), true) ? $operation : 'updated';
        $start_before = array_key_exists('start_date', $data)
            ? $wpdb->get_var($wpdb->prepare("SELECT start_date FROM $table WHERE id = %d", $event_id))
            : null;
        $start_moves = array_key_exists('start_date', $data) && self::utc_start_key($start_before) !== self::utc_start_key($data['start_date']);
        $picture_changed = self::picture_scan_inputs_changed((int) $event_id, $data);

        // The reminders move first, so a failed move leaves the event row as it was.
        if ($start_moves && !self::reschedule_event_reminders((int) $event_id, $data['start_date'])) {
            error_log('Calendar: the queued reminders of event ' . (int) $event_id . ' could not be moved to the new start.');
            return false;
        }

        $updated = $wpdb->update($table, $data + array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array('id' => $event_id));
        if ($start_moves && false === $updated) {
            // The event row was not written, so its reminders go back to the start it still has.
            self::reschedule_event_reminders((int) $event_id, $start_before);
        }

        if (isset($data['status'])) {
            $event = $wpdb->get_row($wpdb->prepare("SELECT event_type FROM $table WHERE id = %d", $event_id));
            if ($event && $event->event_type === 'parent') {
                $wpdb->update(
                    $table,
                    array('status' => $data['status'], 'updated_at' => gmdate('Y-m-d H:i:s')),
                    array('parent_id' => $event_id)
                );
            }
        }

        if ($updated !== false) {
            self::settle_highlight((int) $event_id, $data);
            if (self::$defer_event_effects) {
                self::queue_event_effect((int) $event_id, $operation);
            } else {
                self::apply_event_effects((int) $event_id, $operation, $picture_changed);
            }
        } elseif (!self::$defer_event_effects) {
            self::sync_shadow_post($event_id);
        }
        return $updated;
    }

    /**
     * Run the current side effects of one inserted or updated event row.
     *
     * @param int    $event_id Event ID.
     * @param string $operation created|updated.
     * @return void
     */
    private static function apply_event_effects($event_id, $operation, $picture_changed = true) {
        self::sync_shadow_post($event_id);
        $event = self::get_event($event_id);
        IARF_Cal_Protected_Media::apply_event_save($event, $picture_changed);
        if (function_exists('iarf_cal_register_event_image_source')) {
            iarf_cal_register_event_image_source($event, 'event_saved');
        }
        iarf_cal_bump_public_cache_version();
        /**
         * Announces that a calendar event was created, updated, trashed, restored or deleted.
         * It fires after the change is stored, so a listener can refresh anything built from the event.
         */
        do_action('iarf_calendar_event_changed', (int) $event_id, $operation);
    }

    /**
     * Whether a write changes what the picture check depends on: the picture, the status, the group or the people a
     * restricted event is open to. The stored values are read only when the write names one of them.
     *
     * @param int   $event_id Event ID.
     * @param array $data     Column values being written.
     * @return bool
     */
    private static function picture_scan_inputs_changed($event_id, $data) {
        global $wpdb;
        $names = array('image_id', 'status', 'working_group_id', 'allowed_users');
        $data = (array) $data;
        if (!array_intersect($names, array_keys($data))) {
            return false;
        }
        $table = $wpdb->prefix . 'iarf_cal_events';
        $before = $wpdb->get_row($wpdb->prepare("SELECT image_id, status, working_group_id, allowed_users FROM $table WHERE id = %d", (int) $event_id));
        if (!is_object($before)) {
            return true;
        }
        $normal = static function ($name, $value) {
            return in_array($name, array('image_id', 'working_group_id'), true) ? (int) $value : (string) ($value ?? '');
        };
        foreach ($names as $name) {
            if (array_key_exists($name, $data) && $normal($name, $before->$name) !== $normal($name, $data[$name])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Begin deferring event projection effects until the caller commits.
     *
     * Only the bounded linked-series create path calls this. It is not a
     * general unit of work: the caller owns the transaction and must discard
     * the queue on rollback or flush it after commit.
     *
     * @return void
     */
    public static function begin_deferred_event_effects() {
        self::$defer_event_effects = true;
        self::$deferred_event_effects = array();
    }

    /**
     * Drop every queued projection effect. No database row is changed.
     *
     * @return void
     */
    public static function discard_deferred_event_effects() {
        self::$defer_event_effects = false;
        self::$deferred_event_effects = array();
    }

    /**
     * Run queued projection effects after a confirmed commit.
     *
     * Each event is synced once even though insert_event() and the slug
     * update_event() both enqueue it. A failure is reported, never retried
     * automatically: the event rows are already committed.
     *
     * @return array<int,array{event_id:int,effect:string}> Failed effects.
     */
    public static function flush_deferred_event_effects() {
        self::$defer_event_effects = false;
        $queue = self::$deferred_event_effects;
        self::$deferred_event_effects = array();
        $failures = array();
        $synced = array();

        foreach ($queue as $effect) {
            $event_id = (int) $effect['event_id'];
            $operation = (string) $effect['operation'];
            if ($event_id < 1) {
                continue;
            }
            try {
                if (!isset($synced[$event_id])) {
                    $synced[$event_id] = true;
                    $post_id = self::sync_shadow_post($event_id);
                    if (false === $post_id || 0 === (int) $post_id) {
                        $failures[] = array('event_id' => $event_id, 'effect' => 'shadow');
                    }
                    $event = self::get_event($event_id);
                    $media = IARF_Cal_Protected_Media::apply_event_save($event, true);
                    if (is_wp_error($media)) {
                        $failures[] = array('event_id' => $event_id, 'effect' => 'media');
                    }
                    if (function_exists('iarf_cal_register_event_image_source')) {
                        iarf_cal_register_event_image_source($event, 'event_saved');
                    }
                }
                iarf_cal_bump_public_cache_version();
                do_action('iarf_calendar_event_changed', $event_id, $operation);
            } catch (Throwable $error) {
                $failures[] = array('event_id' => $event_id, 'effect' => 'exception');
            }
        }
        return $failures;
    }

    /**
     * Queue one event projection effect, coalescing repeated writes.
     *
     * @param int    $event_id Event ID.
     * @param string $operation created|updated.
     * @return void
     */
    private static function queue_event_effect($event_id, $operation) {
        $event_id = (int) $event_id;
        if ($event_id < 1) {
            return;
        }
        if (!isset(self::$deferred_event_effects[$event_id])) {
            self::$deferred_event_effects[$event_id] = array('event_id' => $event_id, 'operation' => $operation);
            return;
        }
        if ('created' === $operation) {
            self::$deferred_event_effects[$event_id]['operation'] = 'created';
        }
    }

    public static function trash_event($event_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';

        $event = self::get_event($event_id);
        if (!$event) return false;

        $ids_to_trash = array($event_id);

        if ($event->event_type === 'parent') {
            $child_ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM $table WHERE parent_id = %d", $event_id));
            if (!empty($child_ids)) {
                $ids_to_trash = array_merge($ids_to_trash, $child_ids);
            }
        }

        $ids_in = implode(',', array_map('intval', $ids_to_trash));
        $result = $wpdb->query("UPDATE $table SET updated_at = CASE WHEN status = 'trash' THEN updated_at ELSE UTC_TIMESTAMP() END, status = 'trash' WHERE id IN ($ids_in)");
        self::sync_shadow_post($event_id);
        if ($result !== false) {
            iarf_cal_bump_public_cache_version();
            foreach ($ids_to_trash as $changed_id) {
                do_action('iarf_calendar_event_changed', (int) $changed_id, 'trashed');
            }
        }
        return $result;
    }

    public static function delete_event($event_id) {
        global $wpdb;
        $events_table = $wpdb->prefix . 'iarf_cal_events';
        $tags_table = $wpdb->prefix . 'iarf_cal_event_tags';
        $notifications_table = $wpdb->prefix . 'iarf_cal_notifications';

        $event = self::get_event($event_id);
        if (!$event) {
            return false;
        }

        // Translation rows follow their event; a series key only when its last
        // occurrence goes.
        if (class_exists('IARF_Event_Translation_Service')) {
            (new IARF_Event_Translation_Service())->delete_for_event((int) $event->id);
        }

        $event_ids_to_delete = array($event_id);

        // If it's a parent event, also collect child session IDs to delete
        if ($event->event_type === 'parent') {
            $child_ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM $events_table WHERE parent_id = %d", $event_id));
            if (!empty($child_ids)) {
                $event_ids_to_delete = array_merge($event_ids_to_delete, $child_ids);
            }
        }

        if (empty($event_ids_to_delete)) {
            return false;
        }
        $ids_list = implode(',', array_map('intval', $event_ids_to_delete));

        // Delete associated tags for all events
        $wpdb->query("DELETE FROM $tags_table WHERE event_id IN ($ids_list)");

        // Delete associated notifications for all events
        $wpdb->query("DELETE FROM $notifications_table WHERE event_id IN ($ids_list)");

        // Remove Network-owned worship relations with the event record.
        IARF_Cal_Worship_Relation::delete_for_events($event_ids_to_delete);

        // Delete the shadow post
        if ($event->wp_post_id) {
            wp_delete_post($event->wp_post_id, true);
        }

        // Delete events (parent and children)
        $result = $wpdb->query("DELETE FROM $events_table WHERE id IN ($ids_list)");
        if ($result !== false) {
            iarf_cal_bump_public_cache_version();
            foreach ($event_ids_to_delete as $changed_id) {
                do_action('iarf_calendar_event_changed', (int) $changed_id, 'deleted');
                if (class_exists('IARF_Cal_Helpers')) {
                    IARF_Cal_Helpers::forget_event_announcements((int) $changed_id);
                }
            }
        }

        return $result;
    }

    public static function get_categories() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_categories';
        return $wpdb->get_results("SELECT * FROM $table ORDER BY category_order, category_name");
    }

    /** The course settings as stored: the category of course sessions and of webinars, 0 where none is set. */
    public static function course_categories() {
        $stored = get_option(self::COURSE_CATEGORIES_OPTION, array());
        $stored = is_array($stored) ? $stored : array();
        return array(
            'session' => (int) ($stored['session'] ?? 0),
            'webinar' => (int) ($stored['webinar'] ?? 0),
        );
    }

    /** Keeps only the categories the calendar has: a chosen id that no category carries is stored as none. */
    public static function course_category_settings($session, $webinar) {
        $ids = array_map('intval', array_column((array) self::get_categories(), 'id'));
        $pick = static function ($id) use ($ids) {
            $id = (int) $id;
            return in_array($id, $ids, true) ? $id : 0;
        };
        return array('session' => $pick($session), 'webinar' => $pick($webinar));
    }

    public static function get_organisers() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_organisers';
        $types_table = $wpdb->prefix . 'iarf_cal_organiser_types';
        return $wpdb->get_results(
            "SELECT o.*, t.name AS organiser_type_name, t.type_order AS organiser_type_order
             FROM $table o
             LEFT JOIN $types_table t ON o.organiser_type = t.slug
             ORDER BY COALESCE(t.type_order, 999999), COALESCE(t.name, o.organiser_type), o.organiser_order, o.organiser_name"
        );
    }

    public static function get_organiser_types() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_organiser_types';
        return $wpdb->get_results("SELECT * FROM $table ORDER BY type_order, name");
    }

    public static function get_widgets() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_widgets';
        return $wpdb->get_results("SELECT * FROM $table ORDER BY created_at DESC");
    }

    public static function save_widget($data) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_widgets';
        if (isset($data['id']) && $data['id'] > 0) {
            $id = $data['id'];
            unset($data['id']);
            return $wpdb->update($table, $data, array('id' => $id));
        } else {
            $data += array( 'created_at' => gmdate( 'Y-m-d H:i:s' ) );
            $wpdb->insert($table, $data);
            return $wpdb->insert_id;
        }
    }

    public static function delete_widget($id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_widgets';
        return $wpdb->delete($table, array('id' => $id));
    }

    public static function handle_tags($event_id, $tags) {
        global $wpdb;
        $tags_table = $wpdb->prefix . 'iarf_cal_tags';
        $event_tags_table = $wpdb->prefix . 'iarf_cal_event_tags';

        // Remove existing tags
        $wpdb->delete($event_tags_table, array('event_id' => $event_id));

        // Add new tags
        foreach ($tags as $tag) {
            $tag = trim($tag);
            if (empty($tag)) continue;

            // Insert or get tag ID
            $tag_id = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $tags_table WHERE tag_name = %s",
                $tag
            ));

            if (!$tag_id) {
                $wpdb->insert($tags_table, array('tag_name' => $tag));
                $tag_id = $wpdb->insert_id;
            }

            // Associate tag with event
            $wpdb->insert($event_tags_table, array(
                'event_id' => $event_id,
                'tag_id' => $tag_id
            ));
        }

        if (!self::$defer_event_effects) {
            iarf_cal_bump_public_cache_version();
        }
    }

    /**
     * Fetch the tags for a collection without a query per event or session.
     *
     * This explicit map is passed with the response being prepared. It is not
     * cached between reads, so edits within one REST batch remain visible.
     *
     * @param array<int,int> $event_ids Event and child-session IDs.
     * @return array<int,array<int,string>>
     */
    public static function get_event_tags_for_events($event_ids) {
        global $wpdb;

        $event_ids = array_values(array_unique(array_filter(array_map('intval', (array) $event_ids), static function ($id) {
            return $id > 0;
        })));
        $tags = array_fill_keys($event_ids, array());
        foreach (array_chunk($event_ids, 500) as $batch) {
            $placeholders = implode(',', array_fill(0, count($batch), '%d'));
            $query = "SELECT et.event_id, t.tag_name
                      FROM {$wpdb->prefix}iarf_cal_event_tags et
                      JOIN {$wpdb->prefix}iarf_cal_tags t ON t.id = et.tag_id
                      WHERE et.event_id IN ($placeholders)";
            $rows = $wpdb->get_results($wpdb->prepare($query, $batch));
            foreach ((array) $rows as $row) {
                $event_id = (int) $row->event_id;
                if (array_key_exists($event_id, $tags)) {
                    $tags[$event_id][] = (string) $row->tag_name;
                }
            }
        }

        return $tags;
    }

    public static function get_event_tags($event_id) {
        global $wpdb;
        $query = "SELECT t.tag_name
                  FROM {$wpdb->prefix}iarf_cal_tags t
                  JOIN {$wpdb->prefix}iarf_cal_event_tags et ON t.id = et.tag_id
                  WHERE et.event_id = %d";

        return $wpdb->get_col($wpdb->prepare($query, $event_id));
    }

    /**
     * The row a subscription write updates. The account's own row comes first; otherwise a row
     * with the same address that no account holds yet. A row held by another account is never
     * returned, so it cannot be read or changed through this address.
     *
     * @return int Row ID, or 0 when no row applies.
     */
    private static function existing_subscription_id($table, $email, $user_id) {
        global $wpdb;
        $user_id = absint($user_id);
        if ($user_id > 0) {
            $own_id = $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE user_id = %d ORDER BY id LIMIT 1", $user_id));
            if ($own_id) {
                return (int) $own_id;
            }
        }
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $table WHERE email = %s AND (user_id IS NULL OR user_id = 0) LIMIT 1",
            $email
        ));
    }

    /**
     * Free an address for the row that is about to hold it. The unique key on email allows one row per address, so a
     * row that still holds it moves first. An account's row takes its account's current address, or goes when the
     * account has been deleted. An address-only row goes when the saving account has a row of its own; otherwise the
     * saving account takes it over when it looks the address up. An address that is another account's current address
     * is refused. An anonymous save moves only other accounts' rows.
     *
     * @param string $table   Subscription table.
     * @param string $email   Address the row is about to hold.
     * @param int    $user_id Saving account ID, or 0 for an anonymous save.
     * @param int    $depth   Nesting of moves, which is bounded.
     * @return bool False when the address cannot be freed.
     */
    private static function release_subscription_email($table, $email, $user_id, $depth = 0) {
        global $wpdb;
        if ($depth > 3) {
            return false;
        }
        $holders = $wpdb->get_results($wpdb->prepare(
            "SELECT id, user_id FROM $table WHERE email = %s AND COALESCE(user_id, 0) <> %d",
            $email,
            $user_id
        ));
        if (!is_array($holders)) {
            return false;
        }
        foreach ($holders as $holder) {
            $holder_id = (int) $holder->id;
            $holder_user = (int) $holder->user_id;

            if ($holder_user <= 0) {
                if (self::account_has_subscription($table, $user_id) && false === $wpdb->delete($table, array('id' => $holder_id))) {
                    return false;
                }
                continue;
            }

            $owner = get_userdata($holder_user);
            $current = $owner ? sanitize_email((string) ($owner->user_email ?? '')) : '';
            if ('' === $current || !is_email($current)) {
                if (false === $wpdb->delete($table, array('id' => $holder_id))) {
                    return false;
                }
                continue;
            }
            if (0 === strcasecmp($current, $email)) {
                return false;
            }
            if (!self::release_subscription_email($table, $current, $holder_user, $depth + 1)) {
                return false;
            }
            if (false === $wpdb->update($table, array('email' => $current, 'updated_at' => gmdate('Y-m-d H:i:s')), array('id' => $holder_id))) {
                return false;
            }
        }
        return true;
    }

    private static function account_has_subscription($table, $user_id) {
        global $wpdb;
        return $user_id > 0 && null !== $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE user_id = %d LIMIT 1", $user_id));
    }

    public static function add_or_update_subscription($email, $category_ids, $organiser_names, $timezone = 'UTC', $user_id = 0) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_subscriptions';
        $user_id = absint($user_id);

        $email = sanitize_email($email);
        if (!is_email($email)) {
            return false;
        }

        $canonical_timezone = iarf_canonical_iana_timezone((string) $timezone);
        if ('event_local' === $timezone) {
            $canonical_timezone = 'event_local';
        }
        if ('' === $canonical_timezone) {
            $canonical_timezone = 'UTC';
        }
        $timezone = $canonical_timezone;

        $categories_str = implode(',', array_map('intval', $category_ids));
        $organisers_str = implode(',', $organiser_names);
        if (!self::release_subscription_email($table, $email, $user_id)) {
            return false;
        }
        $existing_id = self::existing_subscription_id($table, $email, $user_id);

        if ($existing_id) {
            // The row follows the account's current address, so mail and the member's own view agree.
            $changes = array(
                'email'      => $email,
                'categories' => $categories_str,
                'organisers' => $organisers_str,
                'timezone'   => $timezone,
                'status'     => 'active', // Resubscribe if they were unsubscribed
            );
            if ($user_id > 0) {
                $changes['user_id'] = $user_id;
            }
            $updated = $wpdb->update($table, $changes + array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array('id' => $existing_id));
            if (false !== $updated) {
                self::revoke_unsubscribe_tokens('publication', (int) $existing_id);
            }
            return $updated;
        } else {
            $row = array(
                'email'      => $email,
                'categories' => $categories_str,
                'organisers' => $organisers_str,
                'token'      => '',
                'timezone'   => $timezone,
                'status'     => 'active',
            );
            if ($user_id > 0) {
                $row['user_id'] = $user_id;
            }
            $utc_now = gmdate( 'Y-m-d H:i:s' );
            return $wpdb->insert($table, $row + array( 'created_at' => $utc_now, 'updated_at' => $utc_now ));
        }
    }

    public static function get_subscribers_for_event($event, $after_id = 0, $limit = 0) {
        global $wpdb;
        $subscriptions_table = $wpdb->prefix . 'iarf_cal_subscriptions';
        $category_id = intval($event->category_id);
        $organiser_names = self::get_event_organisers($event);

        // Subscribers are notified if they subscribed to the event's category OR the event's organiser.
        // FIND_IN_SET works for comma-separated strings.
        $where = array('FIND_IN_SET(%d, categories)');
        $query_args = array($category_id);
        foreach ($organiser_names as $organiser_name) {
            $where[] = 'FIND_IN_SET(%s, organisers)';
            $query_args[] = $organiser_name;
        }

        // One page of subscriptions after the cursor, in ID order. A read that fails returns false.
        $sql = "SELECT * FROM $subscriptions_table WHERE status = 'active' AND (" . implode(' OR ', $where) . ") AND id > %d ORDER BY id";
        $query_args[] = absint($after_id);
        if ($limit > 0) {
            $sql .= ' LIMIT %d';
            $query_args[] = absint($limit);
        }
        $wpdb->last_error = '';
        $rows = $wpdb->get_results($wpdb->prepare($sql, $query_args));
        return ('' !== (string) $wpdb->last_error || !is_array($rows)) ? false : $rows;
    }

    /**
     * One page of a working group's confirmed, unbanned members after a user ID, in ID order. A limit of zero
     * returns every member after the cursor. Returns false when the read fails.
     *
     * @param int $group_id      Working group ID.
     * @param int $after_user_id Cursor: the last user ID already handled.
     * @param int $limit         Page size, or 0 for all.
     * @return int[]|false
     */
    public static function get_group_member_ids_after($group_id, $after_user_id, $limit = 0) {
        global $wpdb;
        $members_table = $wpdb->prefix . 'bp_groups_members';
        $sql = "SELECT user_id FROM $members_table WHERE group_id = %d AND is_confirmed = 1 AND is_banned = 0 AND user_id > %d ORDER BY user_id";
        $args = array(absint($group_id), absint($after_user_id));
        if ($limit > 0) {
            $sql .= ' LIMIT %d';
            $args[] = absint($limit);
        }
        $wpdb->last_error = '';
        $ids = $wpdb->get_col($wpdb->prepare($sql, $args));
        return ('' !== (string) $wpdb->last_error || !is_array($ids)) ? false : array_map('intval', $ids);
    }

    /**
     * The account and address a Calendar mail goes to. A row with an account follows the account's
     * current address, and no mail is sent once the account has gone. A row without an account keeps
     * its stored address, and is treated as the account that holds that address when one exists.
     *
     * @param int    $user_id      Account ID stored on the row (0 when there is none).
     * @param string $stored_email Address stored on the row.
     * @return array{user_id:int,email:string}|null Null when nothing may be sent.
     */
    public static function calendar_mail_recipient($user_id, $stored_email) {
        $user_id = absint($user_id);
        if ($user_id > 0) {
            $user = get_userdata($user_id);
            $email = $user && !empty($user->user_email) ? sanitize_email((string) $user->user_email) : '';
            return is_email($email) ? array('user_id' => $user_id, 'email' => $email) : null;
        }

        $email = sanitize_email((string) $stored_email);
        if (!is_email($email)) {
            return null;
        }
        $account = get_user_by('email', $email);
        return array('user_id' => $account ? absint($account->ID) : 0, 'email' => $email);
    }

    /**
     * Link announcement subscriptions written before accounts were recorded on them. A row is linked
     * only when exactly one account holds its address and that account has no row of its own. Without
     * $apply the rows are counted and nothing is written.
     *
     * @param bool $apply Whether to write the links.
     * @return array{matched:int,ambiguous:int,already_linked:int,updated:int}|false
     */
    public static function link_legacy_subscriptions($apply = false) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_subscriptions';
        $rows = $wpdb->get_results(
            "SELECT s.id AS subscription_id, MIN(u.ID) AS account_id, COUNT(u.ID) AS accounts
             FROM $table s
             INNER JOIN {$wpdb->users} u ON BINARY LOWER(u.user_email) = BINARY LOWER(s.email)
             WHERE s.user_id IS NULL
             GROUP BY s.id"
        );
        if (false === $rows) {
            return false;
        }

        $summary = array('matched' => 0, 'ambiguous' => 0, 'already_linked' => 0, 'updated' => 0);
        foreach ((array) $rows as $row) {
            if ((int) $row->accounts > 1) {
                ++$summary['ambiguous'];
                continue;
            }
            $account_id = absint($row->account_id);
            $owned = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE user_id = %d", $account_id));
            if ($owned > 0) {
                ++$summary['already_linked'];
                continue;
            }
            ++$summary['matched'];
            if ($apply) {
                $updated = $wpdb->query($wpdb->prepare(
                    "UPDATE $table SET user_id = %d, updated_at = UTC_TIMESTAMP() WHERE id = %d AND user_id IS NULL",
                    $account_id,
                    absint($row->subscription_id)
                ));
                if (false === $updated) {
                    return false;
                }
                $summary['updated'] += (int) $updated;
            }
        }
        return $summary;
    }

    /** WP-CLI: `wp iarf-cal link-subscriptions [--apply]`. Only counts unless --apply is given. */
    public static function cli_link_legacy_subscriptions($args, $assoc_args) {
        $apply = !empty($assoc_args['apply']);
        $summary = self::link_legacy_subscriptions($apply);
        if (false === $summary) {
            WP_CLI::error('The subscriptions could not be linked. Nothing more was changed.');
            return;
        }
        WP_CLI::line(wp_json_encode($summary, JSON_PRETTY_PRINT));
        if (!$apply) {
            WP_CLI::line('Nothing was written. Run again with --apply to link the matched rows.');
        }
    }

    /**
     * Give each roster child that has no roster (roster_id 0) the roster of its parent session or course.
     * Only the rows that still have roster_id 0 are written, so a second run changes nothing.
     *
     * @param bool $apply Whether to write the rows; without it the counts are only reported.
     * @return array|false
     */
    public static function repair_roster_children($apply) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_roster_items';
        $orphans = $wpdb->get_results("SELECT id, parent_id, course_id FROM $table WHERE roster_id = 0");
        if (!is_array($orphans)) return false;

        $summary = array('without_roster' => count($orphans), 'would_repair' => 0, 'by_roster' => array(), 'repaired' => 0);
        foreach ($orphans as $row) {
            $owner_id = (int) $row->parent_id > 0 ? (int) $row->parent_id : (int) $row->course_id;
            if ($owner_id <= 0) continue;
            $owner = $wpdb->get_row($wpdb->prepare("SELECT id, roster_id FROM $table WHERE id = %d", $owner_id));
            if (!$owner || (int) $owner->roster_id <= 0) continue;

            $roster_id = (int) $owner->roster_id;
            $summary['would_repair']++;
            $summary['by_roster'][ $roster_id ] = ($summary['by_roster'][ $roster_id ] ?? 0) + 1;
            if ($apply) {
                $written = $wpdb->update($table, array('roster_id' => $roster_id, 'updated_at' => gmdate('Y-m-d H:i:s')), array('id' => (int) $row->id, 'roster_id' => 0));
                if (false === $written) return false;
                $summary['repaired'] += (int) $written;
            }
        }
        ksort($summary['by_roster']);
        return $summary;
    }

    /** wp iarf-cal roster repair-items [--apply]: counts the children without a roster, and gives them one with --apply. */
    public static function cli_repair_roster_items($args, $assoc_args) {
        $apply = !empty($assoc_args['apply']);
        $summary = self::repair_roster_children($apply);
        if (false === $summary) {
            WP_CLI::error('The roster items could not be read. Nothing was changed.');
            return;
        }
        WP_CLI::line(wp_json_encode($summary, JSON_PRETTY_PRINT));
        if (!$apply) {
            WP_CLI::line('Nothing was written. Run again with --apply to give these items their parent\'s roster.');
        }
    }

    /**
     * Return the current member-facing projection of a Calendar publication
     * subscription.  Calendar criteria are deliberately projected separately
     * from the central email delivery suppression state.  In particular, the
     * unsubscribe token and recipient email never cross this boundary.
     *
     * @param string $email Normalized member email address.
     * @return array
     */
    public static function get_subscription_projection_by_email($email, $user_id = 0) {
        global $wpdb;

        $email = self::normalize_subscription_email($email);
        $user_id = absint($user_id);
        if (('' === $email && $user_id <= 0) || !is_object($wpdb) || !method_exists($wpdb, 'prepare') || !method_exists($wpdb, 'get_row')) {
            return self::empty_subscription_projection();
        }

        $table = $wpdb->prefix . 'iarf_cal_subscriptions';
        $row = null;
        if ($user_id > 0) {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT status, categories, organisers, timezone FROM $table WHERE user_id = %d ORDER BY id LIMIT 1",
                $user_id
            ));
        }
        if (!$row && '' !== $email) {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT status, categories, organisers, timezone FROM $table WHERE email = %s AND (user_id IS NULL OR user_id = 0) LIMIT 1",
                $email
            ));
        }

        if (!$row) {
            return self::empty_subscription_projection();
        }

        $category_ids = self::bounded_subscription_category_ids($row->categories ?? '');
        $organiser_names = self::bounded_subscription_organiser_names($row->organisers ?? '');
        $status = sanitize_key((string) ($row->status ?? ''));
        $timezone = self::subscription_timezone($row->timezone ?? 'UTC');
        $category_count = count($category_ids);
        $organiser_count = count($organiser_names);

        return array(
            'present' => true,
            'status' => '' !== $status ? $status : 'unknown',
            'criteria_active' => 'active' === $status && ($category_count > 0 || $organiser_count > 0),
            'category_ids' => $category_ids,
            'organiser_names' => $organiser_names,
            'timezone' => $timezone,
            'category_count' => $category_count,
            'organiser_count' => $organiser_count,
            'selection_summary' => array(
                'category_count' => $category_count,
                'organiser_count' => $organiser_count,
                'selected_count' => $category_count + $organiser_count,
                'categories_selected' => $category_count > 0,
                'organisers_selected' => $organiser_count > 0,
            ),
        );
    }

    private static function empty_subscription_projection() {
        return array(
            'present' => false,
            'status' => null,
            'criteria_active' => false,
            'category_ids' => array(),
            'organiser_names' => array(),
            'timezone' => 'UTC',
            'category_count' => 0,
            'organiser_count' => 0,
            'selection_summary' => array(
                'category_count' => 0,
                'organiser_count' => 0,
                'selected_count' => 0,
                'categories_selected' => false,
                'organisers_selected' => false,
            ),
        );
    }

    private static function normalize_subscription_email($email) {
        $email = sanitize_email($email);
        return is_email($email) ? strtolower($email) : '';
    }

    private static function bounded_subscription_category_ids($categories) {
        $ids = array();
        foreach (preg_split('/\s*,\s*/', (string) $categories, -1, PREG_SPLIT_NO_EMPTY) as $value) {
            if (!ctype_digit((string) $value)) {
                continue;
            }
            $id = absint($value);
            if ($id <= 0 || in_array($id, $ids, true)) {
                continue;
            }
            $ids[] = $id;
            if (count($ids) >= 100) {
                break;
            }
        }
        return $ids;
    }

    private static function bounded_subscription_organiser_names($organisers) {
        $names = array();
        foreach (preg_split('/\s*,\s*/', (string) $organisers, -1, PREG_SPLIT_NO_EMPTY) as $value) {
            $name = trim(sanitize_text_field($value));
            if ('' === $name) {
                continue;
            }
            $name = function_exists('mb_substr') ? mb_substr($name, 0, 255) : substr($name, 0, 255);
            if (in_array($name, $names, true)) {
                continue;
            }
            $names[] = $name;
            if (count($names) >= 100) {
                break;
            }
        }
        return $names;
    }

    private static function subscription_timezone($timezone) {
        $timezone = sanitize_text_field($timezone);
        $identifiers = function_exists('timezone_identifiers_list') ? timezone_identifiers_list() : DateTimeZone::listIdentifiers();
        return (in_array($timezone, $identifiers, true) || 'event_local' === $timezone) ? $timezone : 'UTC';
    }

    public static function add_or_update_reminder_subscription($email, $user_id, $data) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_reminder_subscriptions';

        $email = sanitize_email($email);
        if (!is_email($email)) {
            return false;
        }

        $categories_str = implode(',', array_map('intval', $data['categories']));
        $organisers_str = implode(',', array_map('sanitize_text_field', $data['organisers']));
        $remind_before = intval($data['remind_before']);
        $timezone = sanitize_text_field($data['timezone'] ?? 'UTC');
        if (!in_array($timezone, timezone_identifiers_list(), true) && $timezone !== 'UTC' && $timezone !== 'event_local') {
            $timezone = 'UTC';
        }
        $user_id = absint($user_id);
        if (!self::release_subscription_email($table, $email, $user_id)) {
            return false;
        }
        $existing_id = self::existing_subscription_id($table, $email, $user_id);

        if ($existing_id) {
            $changes = array(
                'email' => $email,
                'categories' => $categories_str,
                'organisers' => $organisers_str,
                'remind_before' => $remind_before,
                'timezone' => $timezone,
                'status'     => 'active',
            );
            if ($user_id > 0) {
                $changes['user_id'] = $user_id;
            }
            $updated = $wpdb->update(
                $table,
                $changes + array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ),
                array('id' => $existing_id)
            );
            if (false !== $updated) {
                self::revoke_unsubscribe_tokens('reminder', (int) $existing_id);
                self::move_rule_reminders($email, $user_id, $remind_before);
                self::queue_reminder_window_refresh();
            }
            return $updated;
        } else {
            $utc_now = gmdate( 'Y-m-d H:i:s' );
            $inserted = $wpdb->insert(
                $table,
                array(
                    'email' => $email,
                    'user_id' => $user_id,
                    'categories' => $categories_str,
                    'organisers' => $organisers_str,
                    'remind_before' => $remind_before,
                    'timezone' => $timezone,
                    'token'      => '',
                    'status'     => 'active',
                    'created_at' => $utc_now,
                    'updated_at' => $utc_now,
                )
            );
            if (false !== $inserted) {
                self::queue_reminder_window_refresh();
            }
            return $inserted;
        }
    }

    public static function get_reminder_subscriptions_for_event($event) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_reminder_subscriptions';
        $category_id = intval($event->category_id);
        $organiser_names = self::get_event_organisers($event);

        $where = array('FIND_IN_SET(%d, categories)');
        $query_args = array($category_id);
        foreach ($organiser_names as $organiser_name) {
            $where[] = 'FIND_IN_SET(%s, organisers)';
            $query_args[] = $organiser_name;
        }

        $query = $wpdb->prepare(
            "SELECT * FROM $table WHERE status = 'active' AND (" . implode(' OR ', $where) . ")",
            $query_args
        );
        return $wpdb->get_results($query);
    }

    public static function get_reminder_subscription_by_email($email) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_reminder_subscriptions';
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE email = %s", $email));
    }

    /**
     * The automatic reminder rule of a recipient. An account's rule is found by the account, because the rule keeps the
     * address it was saved with; the address finds the rule of a subscriber without an account.
     *
     * @param int    $user_id Account ID, or 0.
     * @param string $email   Address the reminder goes to.
     * @return object|null
     */
    public static function get_reminder_rule($user_id, $email) {
        global $wpdb;
        $user_id = absint($user_id);
        if ($user_id > 0) {
            $table = $wpdb->prefix . 'iarf_cal_reminder_subscriptions';
            $rule = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE user_id = %d ORDER BY status = 'active' DESC, id DESC LIMIT 1", $user_id));
            if ($rule) {
                return $rule;
            }
        }
        return self::get_reminder_subscription_by_email($email);
    }

    /** Whether a member's automatic rule asks for reminders of this event. */
    private static function rule_covers_event($rule, $event) {
        if (!is_object($rule) || 'active' !== (string) ($rule->status ?? '') || !empty($event->working_group_id)) {
            return false;
        }
        $categories = array_map('intval', explode(',', (string) ($rule->categories ?? '')));
        if (in_array((int) ($event->category_id ?? 0), $categories, true)) {
            return true;
        }
        $organisers = array_filter(explode(',', (string) ($rule->organisers ?? '')), 'strlen');
        return array() !== array_intersect($organisers, self::get_event_organisers($event));
    }

    /**
     * Whether the rule that queued a reminder still asks for it. A member may have changed or stopped the automatic
     * reminders, and a group admin the group's, in the days between queueing and sending. A reminder a member set for
     * one event has no rule and is always wanted.
     *
     * @param object $notification Queued reminder.
     * @param object $event        Its event.
     * @return bool
     */
    public static function reminder_still_wanted($notification, $event) {
        if (empty($notification->by_rule)) {
            return true;
        }
        $lead = (int) ($notification->remind_before ?? 0);
        if ('group' === (string) ($notification->type ?? '')) {
            return !empty($event->group_reminder_by_admin)
                && in_array($lead, self::group_reminder_leads((string) ($event->group_reminder_choice ?? '')), true)
                && self::is_working_group_member((int) ($notification->user_id ?? 0), (int) ($event->working_group_id ?? 0));
        }
        $rule = self::get_reminder_rule($notification->user_id ?? 0, $notification->email ?? '');
        return $rule && $lead === (int) $rule->remind_before && self::rule_covers_event($rule, $event);
    }

    /** Whether a person is a member of the event's group. A group's reminders go to its members, also when the event has become public. */
    private static function is_working_group_member($user_id, $group_id) {
        return $user_id > 0 && $group_id > 0 && function_exists('groups_is_user_member') && (bool) groups_is_user_member($user_id, $group_id);
    }

    /**
     * Move the queued reminders of a member's rule to the lead time the member has just chosen. One whose new time has
     * passed stays behind with the old lead and is not sent, as with an event published too late for the rule.
     *
     * @param string $email   Address of the rule.
     * @param int    $user_id Account ID, or 0.
     * @param int    $lead    New lead in minutes.
     */
    private static function move_rule_reminders($email, $user_id, $lead) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_notifications';
        $events = $wpdb->prefix . 'iarf_cal_events';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT n.id, n.event_id, n.email, e.start_date FROM $table n INNER JOIN $events e ON e.id = n.event_id
             WHERE n.by_rule = 1 AND n.type = 'individual' AND n.status = 'pending' AND n.remind_before <> %d
               AND (n.email = %s OR (n.user_id = %d AND n.user_id > 0))",
            $lead,
            $email,
            $user_id
        ));
        foreach (is_array($rows) ? $rows : array() as $row) {
            $notify_at = self::reminder_notify_at($row->start_date, $lead);
            if ('' === $notify_at || strtotime($notify_at . ' UTC') <= time()) {
                continue;
            }
            $there = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM $table WHERE event_id = %d AND email = %s AND type = 'individual' AND remind_before = %d LIMIT 1",
                (int) $row->event_id,
                $row->email,
                $lead
            ));
            if (!$there) {
                $wpdb->update($table, array('remind_before' => $lead, 'notify_at' => $notify_at), array('id' => (int) $row->id));
            }
        }
    }

    /** Accepted raw capability shape, including the temporary legacy grace format. */
    public static function is_valid_unsubscribe_token($token) {
        $token = (string) $token;
        return 1 === preg_match('/\A[A-Za-z0-9_-]{32,64}\z/D', $token);
    }

    /**
     * Issue a fresh 30-day Calendar-owned capability. Only its SHA-256 hash
     * is stored; the raw value is returned once for the outbound email.
     */
    public static function issue_unsubscribe_token($action, $subscription_id, $ttl = 2592000) {
        global $wpdb;

        $target_table = self::unsubscribe_target_table($action);
        $action = strtolower(trim((string) $action));
        $subscription_id = absint($subscription_id);
        if (!$target_table || $subscription_id <= 0 || !is_object($wpdb)) {
            return '';
        }

        $active_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $target_table WHERE id = %d AND status = 'active' LIMIT 1",
            $subscription_id
        ));
        if ((int) $active_id !== $subscription_id) {
            return '';
        }

        $ttl = max(3600, min(90 * 86400, (int) $ttl));
        $token_table = $wpdb->prefix . 'iarf_cal_unsubscribe_tokens';
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $raw = bin2hex(random_bytes(32));
            } catch (Throwable $error) {
                return '';
            }
            $inserted = $wpdb->insert($token_table, array(
                'token_hash' => hash('sha256', $raw),
                'action' => $action,
                'subscription_id' => $subscription_id,
                'expires_at' => gmdate('Y-m-d H:i:s', time() + $ttl),
                'consumed_at' => null,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ));
            if (false !== $inserted) {
                return $raw;
            }
        }
        return '';
    }

    /** Token-only event subscription mutation. */
    public static function unsubscribe_user_by_token($token) {
        return self::unsubscribe_by_token('iarf_cal_subscriptions', $token);
    }

    /** Token-only reminder subscription mutation. */
    public static function unsubscribe_reminder_user_by_token($token) {
        return self::unsubscribe_by_token('iarf_cal_reminder_subscriptions', $token);
    }

    /** Consume a hash-only, expiring, single-use capability atomically. */
    private static function unsubscribe_by_token($table_suffix, $token, $email = '') {
        global $wpdb;

        $token = (string) $token;
        if (!self::is_valid_unsubscribe_token($token)) {
            return false;
        }

        $action = 'iarf_cal_subscriptions' === $table_suffix ? 'publication' : (
            'iarf_cal_reminder_subscriptions' === $table_suffix ? 'reminder' : ''
        );
        $target_table = self::unsubscribe_target_table($action);
        if (!$target_table || !is_object($wpdb)) {
            return false;
        }

        $token_table = $wpdb->prefix . 'iarf_cal_unsubscribe_tokens';
        $token_hash = hash('sha256', $token);
        $transaction = method_exists($wpdb, 'query');
        if ($transaction) {
            $wpdb->query('START TRANSACTION');
        }
        try {
            $capability = $wpdb->get_row($wpdb->prepare(
                "SELECT id, subscription_id, expires_at, consumed_at
                 FROM $token_table
                 WHERE token_hash = %s AND action = %s
                 LIMIT 1 FOR UPDATE",
                $token_hash,
                $action
            ));
            if (!$capability || !empty($capability->consumed_at) || strtotime((string) $capability->expires_at . ' UTC') <= time()) {
                if ($transaction) $wpdb->query('ROLLBACK');
                return false;
            }

            $subscription = $wpdb->get_row($wpdb->prepare(
                "SELECT id, email, status FROM $target_table WHERE id = %d LIMIT 1 FOR UPDATE",
                (int) $capability->subscription_id
            ));
            if (!$subscription || ('' !== $email && 0 !== strcasecmp((string) $subscription->email, (string) $email))) {
                if ($transaction) $wpdb->query('ROLLBACK');
                return false;
            }

            if ('unsubscribed' !== (string) $subscription->status) {
                $updated = $wpdb->update(
                    $target_table,
                    array('status' => 'unsubscribed', 'updated_at' => gmdate( 'Y-m-d H:i:s' )),
                    array('id' => (int) $subscription->id),
                    array('%s', '%s'),
                    array('%d')
                );
                if (false === $updated) {
                    if ($transaction) $wpdb->query('ROLLBACK');
                    return false;
                }
            }

            $consumed = $wpdb->query($wpdb->prepare(
                "UPDATE $token_table
                 SET consumed_at = UTC_TIMESTAMP()
                 WHERE id = %d AND consumed_at IS NULL",
                (int) $capability->id
            ));
            if (1 !== (int) $consumed) {
                if ($transaction) $wpdb->query('ROLLBACK');
                return false;
            }
            if ($transaction) $wpdb->query('COMMIT');
            return true;
        } catch (Throwable $error) {
            if ($transaction) $wpdb->query('ROLLBACK');
            return false;
        }
    }

    private static function unsubscribe_target_table($action) {
        global $wpdb;
        $action = strtolower(trim((string) $action));
        if ('publication' === $action) return $wpdb->prefix . 'iarf_cal_subscriptions';
        if ('reminder' === $action) return $wpdb->prefix . 'iarf_cal_reminder_subscriptions';
        return '';
    }

    private static function revoke_unsubscribe_tokens($action, $subscription_id) {
        global $wpdb;
        $action = strtolower(trim((string) $action));
        $subscription_id = absint($subscription_id);
        if (!self::unsubscribe_target_table($action) || $subscription_id <= 0 || !method_exists($wpdb, 'query')) {
            return false;
        }
        $token_table = $wpdb->prefix . 'iarf_cal_unsubscribe_tokens';
        return false !== $wpdb->query($wpdb->prepare(
            "UPDATE $token_table
             SET consumed_at = UTC_TIMESTAMP()
             WHERE action = %s AND subscription_id = %d AND consumed_at IS NULL",
            $action,
            $subscription_id
        ));
    }

    /** Keep expired/consumed Calendar capabilities bounded without PII. */
    public static function cleanup_unsubscribe_tokens($limit = 5000) {
        global $wpdb;
        if (!is_object($wpdb) || !method_exists($wpdb, 'query') || !method_exists($wpdb, 'prepare')) {
            return false;
        }
        $limit = max(1, min(5000, (int) $limit));
        $token_table = $wpdb->prefix . 'iarf_cal_unsubscribe_tokens';
        return $wpdb->query($wpdb->prepare(
            "DELETE FROM $token_table
             WHERE expires_at < UTC_TIMESTAMP()
                OR (consumed_at IS NOT NULL AND consumed_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY))
             LIMIT %d",
            $limit
        ));
    }

    public static function get_all_subscribers() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_subscriptions';
        return $wpdb->get_results("SELECT * FROM $table ORDER BY created_at DESC");
    }

    public static function delete_subscriber($id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_subscriptions';
        return $wpdb->delete($table, array('id' => $id), array('%d'));
    }

    /**
     * The rule a save stores for group reminders. Only a group admin's choice is kept, so a member cannot make the
     * window job send group mail. An empty choice clears a rule set before. Returns no keys when the save does not
     * touch the rule.
     *
     * @param string $choice   The submitted group_reminder_choice.
     * @param int    $group_id Working group ID.
     * @return array<string,mixed>
     */
    public static function group_reminder_rule($choice, $group_id) {
        $group_id = absint($group_id);
        $user_id = get_current_user_id();
        if ($group_id < 1 || !function_exists('groups_is_user_admin') || !groups_is_user_admin($user_id, $group_id)) {
            return array();
        }
        $choice = (string) $choice;
        $keep = !empty(self::group_reminder_leads($choice));
        return array(
            'group_reminder_choice' => $keep ? $choice : null,
            'group_reminder_by_admin' => $keep ? 1 : 0,
        );
    }

    /**
     * The group reminder columns one save writes. The rule reaches the row only through group_reminder_rule(), so the
     * value copied from the request is dropped first. A group change clears the previous group's rule, unless an
     * admin of the new group sets one in the same save.
     *
     * @param array<string,mixed> $prepared_item Columns the save writes, as prepared from the request.
     * @param object|null         $existing_item Stored event row, or null when the event is being created.
     * @param bool                $choice_sent   Whether the request carried group_reminder_choice.
     * @param string|null         $choice        The submitted group_reminder_choice.
     * @return array<string,mixed>
     */
    public static function group_reminder_columns_for_save($prepared_item, $existing_item, $choice_sent, $choice) {
        unset($prepared_item['group_reminder_choice'], $prepared_item['group_reminder_by_admin']);

        $existing_group = is_object($existing_item) ? absint($existing_item->working_group_id ?? 0) : 0;
        $group_id = array_key_exists('working_group_id', $prepared_item) ? absint($prepared_item['working_group_id']) : $existing_group;
        if (is_object($existing_item) && $group_id !== $existing_group) {
            $prepared_item['group_reminder_choice'] = null;
            $prepared_item['group_reminder_by_admin'] = 0;
        }

        if ($choice_sent) {
            $prepared_item = array_merge($prepared_item, self::group_reminder_rule((string) $choice, $group_id));
        }
        return $prepared_item;
    }

    /** Lead times, in minutes, that a stored group reminder choice asks for. */
    private static function group_reminder_leads($choice) {
        if ('all' === $choice) {
            return array(60, 1440, 10080);
        }
        return in_array($choice, array('60', '1440', '10080'), true) ? array((int) $choice) : array();
    }

    /** Run the reminder window job soon, so a new group rule reaches its coming reminders without waiting a day. */
    public static function queue_reminder_window_refresh() {
        if (function_exists('iarf_notification_schedule_action')) {
            iarf_notification_schedule_action('iarf_cal_refresh_reminder_window', array(), 0, 'iarf-calendar');
            return;
        }
        if (!wp_next_scheduled('iarf_cal_refresh_reminder_window')) {
            wp_schedule_single_event(time(), 'iarf_cal_refresh_reminder_window');
        }
    }

    /**
     * Queue the reminders the coming days need: category reminders for each series occurrence, and group reminders
     * for each event whose group admin set a rule. The window runs to the longest lead plus two days, so each
     * reminder is queued at least a day before it is due. Rows are only added: a reminder that already exists in any
     * status is left alone, so the job can run as often as it likes.
     *
     * @param int|null $now Unix time; defaults to now.
     * @return int|false|string Rows queued, false when a read or write failed, 'busy' while another run holds the lock.
     */
    public static function refresh_reminder_window($now = null) {
        global $wpdb;
        if ('1' !== (string) $wpdb->get_var("SELECT GET_LOCK('iarf_cal_reminder_window', 0)")) {
            return 'busy';
        }
        try {
            return self::queue_reminder_window(null === $now ? time() : (int) $now);
        } finally {
            $wpdb->get_var("SELECT RELEASE_LOCK('iarf_cal_reminder_window')");
        }
    }

    private static function queue_reminder_window($now) {
        global $wpdb;
        if (get_option('iarf_cal_notifications_disabled', 0)) {
            return 0;
        }
        $events = $wpdb->prefix . 'iarf_cal_events';
        $subscriptions = $wpdb->prefix . 'iarf_cal_reminder_subscriptions';
        $from = gmdate('Y-m-d H:i:s', $now);

        $wpdb->last_error = '';
        $max_lead = (int) $wpdb->get_var("SELECT MAX(remind_before) FROM $subscriptions WHERE status = 'active'");
        $leads = $wpdb->get_col("SELECT DISTINCT remind_before FROM $subscriptions WHERE status = 'active' AND remind_before > 0");
        if (!is_array($leads) || '' !== (string) $wpdb->last_error) {
            return false;
        }
        $to = gmdate('Y-m-d H:i:s', $now + max(10080, $max_lead) * 60 + 2 * DAY_IN_SECONDS);

        // Worship services are a timetable, hundreds of weekly dates in one category, and nobody is reminded of each.
        $worship = IARF_Cal_Worship_Query::category_id();
        $wpdb->last_error = '';
        $occurrences = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM $events
             WHERE status = 'approved' AND event_type = 'single' AND recurrence_id IS NOT NULL
               AND COALESCE(category_id, 0) <> %d
               AND (working_group_id IS NULL OR working_group_id = 0)
               AND start_date > %s AND start_date <= %s
             ORDER BY start_date, id",
            $worship > 0 ? $worship : -1,
            $from,
            $to
        ));
        if (!is_array($occurrences) || '' !== (string) $wpdb->last_error) {
            return false;
        }

        $wpdb->last_error = '';
        $group_events = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM $events
             WHERE status = 'approved' AND event_type IN ('single', 'session') AND working_group_id > 0
               AND group_reminder_by_admin = 1 AND group_reminder_choice IN ('60', '1440', '10080', 'all')
               AND start_date > %s AND start_date <= %s
             ORDER BY start_date, id",
            $from,
            $to
        ));
        if (!is_array($group_events) || '' !== (string) $wpdb->last_error) {
            return false;
        }

        $queued = 0;
        foreach ($occurrences as $event_id) {
            $event = self::get_event((int) $event_id);
            if (!$event || !self::window_reminders_allowed($event)) {
                continue;
            }
            foreach ($leads as $lead) {
                $written = self::insert_window_rows($event, 'individual', (int) $lead, $now);
                if (false === $written) {
                    return false;
                }
                $queued += $written;
            }
        }
        foreach ($group_events as $event_id) {
            $event = self::get_event((int) $event_id);
            if (!$event || !self::window_reminders_allowed($event)) {
                continue;
            }
            foreach (self::group_reminder_leads((string) $event->group_reminder_choice) as $lead) {
                $written = self::insert_window_rows($event, 'group', $lead, $now);
                if (false === $written) {
                    return false;
                }
                $queued += $written;
            }
        }
        return $queued;
    }

    /** Whether the event's publication policy lets it send reminders. */
    private static function window_reminders_allowed($event) {
        return !class_exists('IARF_LMS_Publication_Notification_Policy')
            || 'suppress' !== IARF_LMS_Publication_Notification_Policy::for_event($event)['reminders'];
    }

    /**
     * Write the reminder rows of one event, for one kind and lead, in one statement. Nothing is written for a time that
     * has passed, nor for a person whose rule has filled the day already. Addresses are compared as BINARY, because the tables may have different collations, which the
     * database refuses to compare. Returns the rows written, or false when the statement failed.
     *
     * @param object $event Event row.
     * @param string $kind  individual (category subscribers) or group (working group members).
     * @param int    $lead  Minutes before the start.
     * @param int    $now   Unix time.
     * @return int|false
     */
    private static function insert_window_rows($event, $kind, $lead, $now) {
        global $wpdb;
        $notify_at = self::reminder_notify_at($event->start_date, $lead);
        if ('' === $notify_at || strtotime($notify_at . ' UTC') <= $now) {
            return 0;
        }
        $notifications = $wpdb->prefix . 'iarf_cal_notifications';
        $event_id = (int) $event->id;

        if ('group' === $kind) {
            $members = $wpdb->prefix . 'bp_groups_members';
            $sql = "INSERT INTO $notifications (event_id, email, user_id, notify_at, remind_before, token, type, by_rule, status, created_at)
                SELECT %d, u.user_email, u.ID, %s, %d, REPLACE(UUID(), '-', ''), 'group', 1, 'pending', UTC_TIMESTAMP()
                FROM $members gm INNER JOIN {$wpdb->users} u ON u.ID = gm.user_id
                WHERE gm.group_id = %d AND gm.is_confirmed = 1 AND gm.is_banned = 0 AND u.user_email <> ''
                  AND NOT EXISTS (SELECT 1 FROM $notifications n
                                  WHERE n.event_id = %d AND (n.user_id = u.ID OR BINARY LOWER(n.email) = BINARY LOWER(u.user_email))
                                    AND n.type = 'group' AND n.remind_before = %d)";
            $args = array($event_id, $notify_at, $lead, (int) $event->working_group_id, $event_id, $lead);
        } else {
            $subscriptions = $wpdb->prefix . 'iarf_cal_reminder_subscriptions';
            $where = array('FIND_IN_SET(%d, s.categories)');
            $args = array(intval($event->category_id));
            foreach (self::get_event_organisers($event) as $organiser_name) {
                $where[] = 'FIND_IN_SET(%s, s.organisers)';
                $args[] = $organiser_name;
            }
            $sql = "INSERT INTO $notifications (event_id, email, user_id, notify_at, remind_before, token, type, by_rule, status, created_at)
                SELECT %d, s.email, s.user_id, %s, %d, REPLACE(UUID(), '-', ''), 'individual', 1, 'pending', UTC_TIMESTAMP()
                FROM $subscriptions s
                WHERE s.status = 'active' AND s.remind_before = %d AND (" . implode(' OR ', $where) . ")
                  AND NOT EXISTS (SELECT 1 FROM $notifications n
                                  WHERE n.event_id = %d AND BINARY LOWER(n.email) = BINARY LOWER(s.email)
                                    AND n.type = 'individual' AND n.remind_before = %d)
                  AND (SELECT COUNT(*) FROM $notifications d
                       WHERE d.by_rule = 1 AND d.type = 'individual' AND BINARY LOWER(d.email) = BINARY LOWER(s.email)
                         AND d.notify_at >= %s AND d.notify_at < %s) < %d";
            $day = strtotime(substr($notify_at, 0, 10) . ' UTC');
            $args = array_merge(
                array($event_id, $notify_at, $lead, $lead),
                $args,
                array($event_id, $lead, gmdate('Y-m-d H:i:s', $day), gmdate('Y-m-d H:i:s', $day + DAY_IN_SECONDS), self::RULE_REMINDERS_PER_DAY)
            );
        }

        $wpdb->last_error = '';
        $written = $wpdb->query($wpdb->prepare($sql, $args));
        return (false === $written || '' !== (string) $wpdb->last_error) ? false : (int) $written;
    }

    /**
     * When a reminder for an event is due: its start in UTC less the lead time. Every writer of reminder rows
     * uses this, so a reminder made at creation, by a series rule or after a moved start is timed the same way.
     *
     * @param string $start_utc    Event start in UTC, Y-m-d H:i:s.
     * @param int    $lead_minutes Minutes before the start.
     * @return string UTC, Y-m-d H:i:s; '' when the start is not a date.
     */
    public static function reminder_notify_at($start_utc, $lead_minutes) {
        $start = self::utc_start_key($start_utc);
        if ('' === $start) {
            return '';
        }
        return gmdate('Y-m-d H:i:s', strtotime($start . ' UTC') - absint($lead_minutes) * 60);
    }

    /** An event start in the form the event table stores it (UTC, Y-m-d H:i:s); '' when it is not a date. */
    private static function utc_start_key($value) {
        $text = is_string($value) ? trim($value) : '';
        $timestamp = '' === $text ? false : strtotime($text . ' UTC');
        return false === $timestamp ? '' : gmdate('Y-m-d H:i:s', $timestamp);
    }

    /**
     * Move the queued reminders of an event to its new start, inside the caller's transaction.
     *
     * A reminder still to come follows the new start, or waits as reschedule_expired when its new time has
     * passed. A reminder already sent stays as it is, so a move never sends a person a second reminder. A
     * reminder that moves, including one waiting for a retry, starts its tries again.
     * Returns false when a row cannot be written.
     *
     * @param int    $event_id  Event ID.
     * @param string $start_utc New start in UTC, Y-m-d H:i:s.
     * @return bool
     */
    public static function reschedule_event_reminders($event_id, $start_utc) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_notifications';
        $event_id = absint($event_id);
        $start = self::utc_start_key($start_utc);
        if ('' === $start) {
            return false;
        }
        $now = time();
        // A moved reminder starts its tries again, when the queue has the column that counts them.
        $reset_tries = self::notifications_count_tries() ? ', attempts = 0' : '';

        $wpdb->last_error = '';
        $leads = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT remind_before FROM $table
             WHERE event_id = %d AND status IN ('pending', 'reschedule_expired')",
            $event_id
        ));
        if (!is_array($leads) || '' !== (string) $wpdb->last_error) {
            return false;
        }
        foreach ($leads as $lead) {
            $notify_at = self::reminder_notify_at($start, (int) $lead);
            $status = strtotime($notify_at . ' UTC') > $now ? 'pending' : 'reschedule_expired';
            $wpdb->last_error = '';
            $moved = $wpdb->query($wpdb->prepare(
                "UPDATE $table SET notify_at = %s, status = %s$reset_tries
                 WHERE event_id = %d AND remind_before = %d AND status IN ('pending', 'reschedule_expired')",
                $notify_at,
                $status,
                $event_id,
                absint($lead)
            ));
            if (false === $moved || '' !== (string) $wpdb->last_error) {
                return false;
            }
        }

        return true;
    }

    /**
     * Queue one reminder. $by_rule marks one that an automatic rule asked for, which goes when the rule does; a
     * reminder the member sets for the event itself takes over a queued one and stays.
     */
    public static function add_notification($event_id, $email, $user_id, $notify_at, $type = 'individual', $remind_before = 0, $by_rule = false) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_notifications';

        // Check for existing pending notification for this email and event
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $table
             WHERE event_id = %d AND email = %s AND status = 'pending'
               AND type = %s AND remind_before = %d",
            $event_id, $email, $type, absint($remind_before)
        ));

        if ($existing) {
            // Update existing pending notification
            $changes = array('notify_at' => $notify_at, 'user_id' => absint($user_id));
            if (!$by_rule) {
                $changes['by_rule'] = 0;
            }
            return $wpdb->update($table, $changes, array('id' => $existing));
        } else {
            // Insert new notification
            return $wpdb->insert($table, array(
                'event_id' => $event_id,
                'email' => $email,
                'user_id' => $user_id,
                'notify_at' => $notify_at,
                'remind_before' => absint($remind_before),
                'token' => wp_generate_password(32, false),
                'type' => $type,
                'by_rule' => $by_rule ? 1 : 0,
                'created_at' => gmdate( 'Y-m-d H:i:s' ),
            ));
        }
    }

    public static function get_pending_notifications() {
        global $wpdb;
        $notifications_table = $wpdb->prefix . 'iarf_cal_notifications';
        $events_table = $wpdb->prefix . 'iarf_cal_events';

        // Get notifications that are due and join with event data
        // Only get for events that are still approved
        $query =
            "SELECT n.*, e.title as event_title, e.start_date as event_start_date, e.slug as event_slug, e.event_timezone
             FROM $notifications_table n
             JOIN $events_table e ON n.event_id = e.id
             WHERE n.notify_at <= UTC_TIMESTAMP() AND n.status = 'pending' AND e.status = 'approved'
             ORDER BY n.notify_at ASC, n.id ASC
             LIMIT 100";

        return $wpdb->get_results($query);
    }

    public static function set_notification_status($notification_id, $status) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_notifications';

        return $wpdb->update($table, array('status' => $status), array('id' => $notification_id));
    }

    /**
     * Minutes to wait before the next try of a reminder, given how many tries it has had, or null when it is given
     * up. A reminder gets four tries in all: the first send and three retries, after 5, 30 and 120 minutes.
     *
     * @param int $tries Tries made so far, including the one that just failed.
     * @return int|null
     */
    public static function reminder_retry_wait_minutes($tries) {
        $waits = array(5, 30, 120);
        $tries = (int) $tries;
        return $tries >= 1 && $tries <= count($waits) ? $waits[$tries - 1] : null;
    }

    /** Put a reminder whose send failed back in the queue for its next try at $retry_at, and release its claim. */
    public static function queue_notification_retry($notification_id, $retry_at) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_notifications';

        return $wpdb->update(
            $table,
            array('status' => 'pending', 'notify_at' => $retry_at, 'claimed_at' => null),
            array('id' => absint($notification_id))
        );
    }

    /**
     * Whether the reminder queue has the attempts column that counts the tries of a reminder. A site whose tables
     * were upgraded by hand may not have it yet.
     *
     * @return bool
     */
    public static function notifications_count_tries() {
        global $wpdb;
        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$wpdb->prefix}iarf_cal_notifications");
        return is_array($columns) && in_array('attempts', $columns, true);
    }

    /**
     * Take a due reminder for this run before it is sent. Only one caller can move a row from pending to sending,
     * and only once its time has come, so overlapping runs cannot send the same reminder twice or a retry early.
     * With $counts_try set, the claim also counts one try. The caller sets it only for a queue that has the column,
     * so a claim never fails on a queue without it.
     *
     * @param int  $notification_id Reminder ID.
     * @param bool $counts_try      Whether the queue has the attempts column.
     * @return bool
     */
    public static function claim_notification($notification_id, $counts_try = false) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_notifications';
        $claimed = $counts_try
            ? $wpdb->query($wpdb->prepare(
                "UPDATE $table SET status = 'sending', claimed_at = %s, attempts = attempts + 1
                 WHERE id = %d AND status = 'pending' AND notify_at <= UTC_TIMESTAMP()",
                gmdate('Y-m-d H:i:s'),
                absint($notification_id)
            ))
            : $wpdb->query($wpdb->prepare(
                "UPDATE $table SET status = 'sending', claimed_at = %s
                 WHERE id = %d AND status = 'pending' AND notify_at <= UTC_TIMESTAMP()",
                gmdate('Y-m-d H:i:s'),
                absint($notification_id)
            ));
        return 1 === (int) $claimed;
    }

    /**
     * Return reminders that a run left in sending to pending, so the next run sends them. A claim older than fifteen
     * minutes is abandoned, because a run finishes well inside its time budget. An account's reminder is still sent
     * only once, through the delivery ledger.
     *
     * @param int|null $now Unix time to measure from, or null for the current time.
     * @return int|false Number of reminders released, or false when the update fails.
     */
    public static function release_stale_claims($now = null) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_notifications';
        $cutoff = gmdate('Y-m-d H:i:s', ($now ?? time()) - 15 * 60);
        $released = $wpdb->query($wpdb->prepare(
            "UPDATE $table SET status = 'pending', claimed_at = NULL WHERE status = 'sending' AND (claimed_at IS NULL OR claimed_at < %s)",
            $cutoff
        ));
        return false === $released ? false : (int) $released;
    }

    // --- Roster Methods ---

    public static function get_roster_for_group($group_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_rosters';
        // Legacy fallback: return the first one if multiple exist
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE group_id = %d ORDER BY id ASC LIMIT 1", $group_id));
    }

    public static function get_rosters_for_group($group_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_rosters';
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE group_id = %d ORDER BY id ASC", $group_id));
    }

    public static function get_roster_by_token($token) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_rosters';
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE share_token = %s", $token));
    }

    /** The share token of a roster, or null when its link is off. */
    public static function get_roster_share_token($roster_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_rosters';
        $token = $wpdb->get_var($wpdb->prepare("SELECT share_token FROM $table WHERE id = %d", (int) $roster_id));
        return null === $token || '' === $token ? null : (string) $token;
    }

    /** The edit token of an item, or null when the item has none. */
    public static function get_roster_item_edit_token($item_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_roster_items';
        $token = $wpdb->get_var($wpdb->prepare("SELECT edit_token FROM $table WHERE id = %d", (int) $item_id));
        return null === $token || '' === $token ? null : (string) $token;
    }

    public static function create_or_update_roster($data) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_rosters';

        $group_id = intval($data['group_id']);
        if (!$group_id) {
            return false;
        }

        $existing = self::get_roster_for_group($group_id);
        if ($existing) {
            // Update
            // The group endpoint reads its first roster; updating by id leaves the group's other rosters alone.
            return $wpdb->update($table, $data + array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array('id' => (int) $existing->id));
        } else {
            // Insert
            $utc_now = gmdate( 'Y-m-d H:i:s' );
            return $wpdb->insert($table, $data + array( 'created_at' => $utc_now, 'updated_at' => $utc_now ));
        }
    }

    public static function get_course_items($course_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_roster_items';
        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table WHERE course_id = %d AND item_type != 'session' ORDER BY date ASC",
            $course_id
        ));

        foreach ($items as $key => $item) {
            if ($item->item_type === 'parent') {
                $sessions_query = $wpdb->prepare(
                    "SELECT * FROM $table WHERE parent_id = %d AND item_type = 'session' ORDER BY date ASC",
                    $item->id
                );
                $items[$key]->sessions = $wpdb->get_results($sessions_query);
            }
        }
        return $items;
    }

    public static function get_roster_items($roster_id, $view = 'upcoming', $filters = array()) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_roster_items';

        $where_clauses = array();
        // Use 'i.' prefix to avoid ambiguity in self-join
        $where_clauses[] = $wpdb->prepare("i.roster_id = %d", $roster_id);
        $where_clauses[] = "i.item_type != 'session'";
        $where_clauses[] = "i.item_type != 'course'";
        $order = 'ASC';

        if ($view === 'upcoming') {
            $where_clauses[] = "(i.date >= UTC_TIMESTAMP() OR (i.end_date IS NOT NULL AND i.end_date >= UTC_TIMESTAMP()))";
            $order = 'ASC';
        } elseif ($view === 'past') {
            $where_clauses[] = "(i.date < UTC_TIMESTAMP() AND (i.end_date IS NULL OR i.end_date < UTC_TIMESTAMP()))";
            $order = 'DESC';
        }

        // Handle specific days filter (e.g., weekends)
        if (!empty($filters['days_of_week'])) { // 0=Sun, 6=Sat
            $days = array_map('intval', (array) $filters['days_of_week']);
            // DAYOFWEEK in MySQL returns 1=Sunday, 7=Saturday. JS usually sends 0=Sunday.
            // Map 0->1, 1->2 ... 6->7.
            $mysql_days = array_map(function($d) { return $d + 1; }, $days);
            $mysql_day_list = implode(',', $mysql_days);
            $where_clauses[] = "DAYOFWEEK(i.date) IN ($mysql_day_list)";
        }

        // If view is 'calendar' or 'all', no date filter is added.
        $where = implode(' AND ', $where_clauses);

        // Fetch items and join with self to get course name if course_id is set
        $query = "
            SELECT i.*, c.name as course_name
            FROM $table i
            LEFT JOIN $table c ON i.course_id = c.id
            WHERE $where
            ORDER BY i.date $order
        ";

        $items = $wpdb->get_results($query);

        // Bulk fetch all child sessions for roster parent items to avoid N+1 query pattern
        $parent_ids = array();
        foreach ($items as $item) {
            if ($item->item_type === 'parent') {
                $parent_ids[] = (int) $item->id;
            }
        }
        if (!empty($parent_ids)) {
            $placeholders = implode(',', $parent_ids);
            $sessions = $wpdb->get_results("SELECT * FROM $table WHERE parent_id IN ($placeholders) AND item_type = 'session' ORDER BY date ASC");

            $sessions_by_parent = array();
            foreach ($sessions as $session) {
                $sessions_by_parent[$session->parent_id][] = $session;
            }

            foreach ($items as $key => $item) {
                $items[$key]->sessions = isset($sessions_by_parent[$item->id]) ? $sessions_by_parent[$item->id] : array();
            }
        } else {
            foreach ($items as $key => $item) {
                $items[$key]->sessions = array();
            }
        }

        return $items;
    }

    public static function get_roster_item($item_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_roster_items';

        $query = "
            SELECT i.*, c.name as course_name
            FROM $table i
            LEFT JOIN $table c ON i.course_id = c.id
            WHERE i.id = %d
        ";
        $item = $wpdb->get_row($wpdb->prepare($query, $item_id));

        if ($item && $item->item_type === 'parent') {
            $sessions_query = $wpdb->prepare(
                "SELECT * FROM $table WHERE parent_id = %d AND item_type = 'session' ORDER BY date ASC",
                $item->id
            );
            $item->sessions = $wpdb->get_results($sessions_query);
        }

        return $item;
    }

    public static function save_roster_item($data) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_roster_items';

        $item_id = isset($data['id']) ? intval($data['id']) : 0;

        if ($item_id > 0) {
            unset($data['id']);
            $result = $wpdb->update($table, $data + array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array('id' => $item_id));
            return $result !== false ? $item_id : false;
        } else {
            $utc_now = gmdate( 'Y-m-d H:i:s' );
            $result = $wpdb->insert($table, $data + array( 'created_at' => $utc_now, 'updated_at' => $utc_now ));
            return $result ? $wpdb->insert_id : false;
        }
    }

    public static function delete_roster_item($item_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_roster_items';

        $item = self::get_roster_item($item_id);
        if (!$item) return false;

        $ids_to_delete = array($item_id);
        if ($item->item_type === 'parent') {
            $child_ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM $table WHERE parent_id = %d", $item_id));
            $ids_to_delete = array_merge($ids_to_delete, $child_ids);
        } elseif ($item->item_type === 'course') {
            $course_children = $wpdb->get_col($wpdb->prepare("SELECT id FROM $table WHERE course_id = %d", $item_id));
            if ($course_children) {
                // The sessions of a lesson do not always carry the course themselves, so they go by their lesson.
                $lessons = implode(',', array_map('intval', $course_children));
                $lesson_sessions = $wpdb->get_col("SELECT id FROM $table WHERE parent_id IN ($lessons)");
                $ids_to_delete = array_unique(array_merge($ids_to_delete, $course_children, $lesson_sessions));
            }
        }

        $ids_list = implode(',', array_map('intval', $ids_to_delete));
        return $wpdb->query("DELETE FROM $table WHERE id IN ($ids_list)");
    }

    /**
     * The condition that makes an event a group's. The group's deletion and its count both use it,
     * so they cannot disagree about which events belong to the group.
     */
    private static function group_event_scope() {
        return 'working_group_id = %d';
    }

    /** Ids of the events a group owns, after a cursor, so a group's deletion can work through them in batches. */
    public static function group_event_ids_after($group_id, $after, $limit) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM $table WHERE " . self::group_event_scope() . " AND id > %d ORDER BY id ASC LIMIT %d",
            (int) $group_id,
            (int) $after,
            (int) $limit
        ));
        return array_map('intval', (array) $ids);
    }

    /**
     * How many events a group owns, and how many of them start at or after $from (UTC, Y-m-d H:i:s).
     * An event without a start date is not counted as still to come.
     */
    public static function group_event_counts($group_id, $from) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN start_date >= %s THEN 1 ELSE 0 END), 0) AS to_come
             FROM $table WHERE " . self::group_event_scope(),
            (string) $from,
            (int) $group_id
        ));
        return array(
            'total' => (int) ($row->total ?? 0),
            'to_come' => (int) ($row->to_come ?? 0),
        );
    }

    /**
     * Delete one event, but only when the group owns it. Returns 0 when the group does not own
     * it (nothing to delete), and false when the group id is invalid or the delete fails.
     */
    public static function delete_group_event($group_id, $event_id) {
        global $wpdb;
        if ((int) $group_id <= 0) return false;
        $table = $wpdb->prefix . 'iarf_cal_events';
        $owner = $wpdb->get_var($wpdb->prepare("SELECT working_group_id FROM $table WHERE id = %d", (int) $event_id));
        if ((int) $owner !== (int) $group_id) return 0;
        $pictures = self::picture_ids_for_events(array((int) $event_id));
        $result = self::delete_event($event_id);
        if (false !== $result && class_exists('IARF_Cal_Protected_Media')) {
            IARF_Cal_Protected_Media::release_unused_pictures($pictures);
        }
        return $result;
    }

    /**
     * The pictures of the given events and of their sessions, read before the rows go.
     */
    public static function picture_ids_for_events($event_ids) {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $event_ids))));
        if (empty($ids)) return array();
        $list = implode(',', $ids);
        $table = $wpdb->prefix . 'iarf_cal_events';
        $rows = $wpdb->get_col("SELECT DISTINCT image_id FROM $table WHERE (id IN ($list) OR parent_id IN ($list)) AND image_id > 0");
        return array_map('intval', (array) $rows);
    }

    /** The condition that makes a roster a group's; the group's deletion and its count both use it. */
    private static function group_roster_scope() {
        return 'group_id = %d';
    }

    /** Ids of a group's rosters, after a cursor. */
    public static function group_roster_ids_after($group_id, $after, $limit) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_rosters';
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM $table WHERE " . self::group_roster_scope() . " AND id > %d ORDER BY id ASC LIMIT %d",
            (int) $group_id,
            (int) $after,
            (int) $limit
        ));
        return array_map('intval', (array) $ids);
    }

    /** How many rosters a group owns. */
    public static function group_roster_count($group_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_rosters';
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table WHERE " . self::group_roster_scope(),
            (int) $group_id
        ));
    }

    /**
     * Delete a roster of the group with its items. Returns the rows the roster delete removed
     * (0 when the roster is not the group's), or false when the database refused a delete.
     */
    public static function delete_group_roster($group_id, $roster_id) {
        global $wpdb;
        $deleted = $wpdb->delete(
            $wpdb->prefix . 'iarf_cal_rosters',
            ['id' => (int) $roster_id, 'group_id' => (int) $group_id],
            ['%d', '%d']
        );
        if (1 !== $deleted) return $deleted;
        $items = $wpdb->delete($wpdb->prefix . 'iarf_cal_roster_items', ['roster_id' => (int) $roster_id], ['%d']);
        return false === $items ? false : 1;
    }
}
