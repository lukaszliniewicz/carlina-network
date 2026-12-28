<?php
class IARF_Cal_Admin {

    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
    }

    public function add_admin_menu() {
        if (defined('IARF_CAL_NETWORK_MODULE') && IARF_CAL_NETWORK_MODULE) {
            add_menu_page(
                esc_html( iarf_network_name() ),
                esc_html( iarf_network_name() ),
                IARF_Cal_Database::moderation_capability(),
                'iarf-network',
                array($this, 'network_overview_page'),
                'dashicons-groups',
                30
            );

            add_submenu_page(
                'iarf-network',
                __( 'Network Events', 'iarf-network' ),
                __( 'Events', 'iarf-network' ),
                IARF_Cal_Database::moderation_capability(),
                'iarf-calendar',
                array($this, 'admin_page')
            );

            add_submenu_page(
                'iarf-network',
                __( 'Event Taxonomies', 'iarf-network' ),
                __( 'Event Taxonomies', 'iarf-network' ),
                IARF_Cal_Database::moderation_capability(),
                'iarf-calendar-taxonomies',
                array($this, 'taxonomies_page')
            );

            add_submenu_page(
                'iarf-network',
                __( 'Event Subscribers', 'iarf-network' ),
                __( 'Event Subscribers', 'iarf-network' ),
                IARF_Cal_Database::moderation_capability(),
                'iarf-calendar-subscribers',
                array($this, 'subscribers_page')
            );

            add_submenu_page(
                'iarf-network',
                __( 'Calendar Shortcodes', 'iarf-network' ),
                __( 'Calendar Shortcodes', 'iarf-network' ),
                IARF_Cal_Database::moderation_capability(),
                'iarf-calendar-shortcode',
                array($this, 'shortcode_generator_page')
            );

            add_submenu_page(
                'iarf-network',
                __( 'Event Settings', 'iarf-network' ),
                __( 'Event Settings', 'iarf-network' ),
                'manage_options',
                'iarf-calendar-settings',
                array($this, 'settings_page')
            );
            return;
        }

        add_menu_page(
            esc_html( iarf_network_short_name() . ' Calendar' ),
            esc_html( iarf_network_short_name() . ' Calendar' ),
            IARF_Cal_Database::moderation_capability(),
            'iarf-calendar',
            array($this, 'admin_page'),
            'dashicons-calendar-alt',
            30
        );

        add_submenu_page(
            'iarf-calendar',
            __( 'Manage Events', 'iarf-network' ),
            __( 'Manage Events', 'iarf-network' ),
            IARF_Cal_Database::moderation_capability(),
            'iarf-calendar',
            array($this, 'admin_page')
        );

        add_submenu_page(
            'iarf-calendar',
            __( 'Taxonomies', 'iarf-network' ),
            __( 'Taxonomies', 'iarf-network' ),
            IARF_Cal_Database::moderation_capability(),
            'iarf-calendar-taxonomies',
            array($this, 'taxonomies_page')
        );

        add_submenu_page(
            'iarf-calendar',
            __( 'Subscribers', 'iarf-network' ),
            __( 'Subscribers', 'iarf-network' ),
            IARF_Cal_Database::moderation_capability(),
            'iarf-calendar-subscribers',
            array($this, 'subscribers_page')
        );

        add_submenu_page(
            'iarf-calendar',
            __( 'Shortcode Generator', 'iarf-network' ),
            __( 'Shortcode Generator', 'iarf-network' ),
            IARF_Cal_Database::moderation_capability(),
            'iarf-calendar-shortcode',
            array($this, 'shortcode_generator_page')
        );

        add_submenu_page(
            'iarf-calendar',
            __( 'Settings', 'iarf-network' ),
            __( 'Settings', 'iarf-network' ),
            'manage_options',
            'iarf-calendar-settings',
            array($this, 'settings_page')
        );
    }

    public function network_overview_page() {
        $status = class_exists('IARF_Events_Module') ? IARF_Events_Module::status() : array();
        ?>
        <div class="wrap">
            <h1><?php echo esc_html( iarf_network_name() ); ?></h1>
            <p>The Events module owns the public calendar, group events, rosters, subscriptions, reminders, activity cards, and calendar widgets.</p>
            <div class="card" style="max-width: 760px;">
                <h2>Events module</h2>
                <p><strong>Owner:</strong> <?php echo esc_html($status['effective_owner'] ?? 'unknown'); ?></p>
                <p><strong>Calendar version:</strong> <?php echo esc_html($status['calendar_version'] ?? 'not loaded'); ?></p>
                <p><strong>Events:</strong> <?php echo isset($status['event_count']) ? esc_html((string) $status['event_count']) : 'unavailable'; ?></p>
                <p>
                    <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=iarf-calendar')); ?>">Manage events</a>
                    <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=iarf-calendar-shortcode')); ?>">Create a calendar shortcode</a>
                    <a class="button" href="<?php echo esc_url(home_url('/events/')); ?>">View public events</a>
                </p>
            </div>
        </div>
        <?php
    }

    public function enqueue_admin_scripts($hook) {
        if (strpos($hook, 'iarf-calendar') === false) {
            return;
        }

        $asset_file_path = IARF_CAL_PLUGIN_DIR . 'build/admin.asset.php';
        if (!file_exists($asset_file_path)) {
            return;
        }

        $asset_file = include($asset_file_path);

        wp_enqueue_style(
            'iarf-cal-admin-style',
            IARF_CAL_PLUGIN_URL . 'build/admin.css',
            array(),
            $asset_file['version']
        );

        wp_enqueue_script(
            'iarf-cal-admin-script',
            IARF_CAL_PLUGIN_URL . 'build/admin.js',
            array_unique(array_merge($asset_file['dependencies'], array('wp-i18n'))),
            $asset_file['version'],
            true
        );
        if (function_exists('iarf_network_register_locale_scripts_v1')) {
            iarf_network_register_locale_scripts_v1(array('iarf-cal-admin-script'));
        }

        wp_localize_script('iarf-cal-admin-script', 'iarf_cal_admin_data', array(
            'rest_url' => esc_url_raw(rest_url('iarf-cal/v1/')),
            'rest_nonce' => wp_create_nonce('wp_rest'),
            'organiser_types' => IARF_Cal_Database::get_organiser_types(),
            'widgets' => IARF_Cal_Database::get_widgets(),
        ));

    }

    private function format_admin_event_date($event) {
        if (empty($event->start_date)) {
            return __( 'TBA', 'iarf-network' );
        }

        if (!empty($event->all_day)) {
            try {
                $date = new DateTime($event->start_date, new DateTimeZone('UTC'));
                if (!empty($event->event_timezone)) {
                    $date->setTimezone(new DateTimeZone($event->event_timezone));
                }
                return $date->format('M j, Y');
            } catch (Exception $e) {
                return date('M j, Y', strtotime($event->start_date));
            }
        }

        return date('M j, Y g:i A', strtotime($event->start_date)) . ' UTC';
    }

    public function admin_page() {
        $tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'pending';
        $trash_count = IARF_Cal_Database::count_events_by_status('trash');
        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        ?>
        <div class="wrap">
            <div id="iarf-cal-toast-container"></div>
            <h1>Manage Events</h1>

            <form method="get" style="float: right; margin-bottom: 10px;">
                <input type="hidden" name="page" value="iarf-calendar">
                <input type="hidden" name="tab" value="<?php echo esc_attr($tab); ?>">
                <input type="search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="<?php echo esc_attr__( 'Search events...', 'iarf-network' ); ?>">
                <button type="submit" class="button">Search</button>
            </form>

            <nav class="nav-tab-wrapper">
                <a href="?page=iarf-calendar&tab=pending" class="nav-tab <?php echo $tab === 'pending' ? 'nav-tab-active' : ''; ?>">
                    Pending Events
                    <?php
                    $pending_count = IARF_Cal_Database::count_pending_events();
                    if ($pending_count > 0) {
                        echo ' <span class="awaiting-mod count-' . $pending_count . '"><span class="pending-count">' . $pending_count . '</span></span>';
                    }
                    ?>
                </a>
                <a href="?page=iarf-calendar&tab=all" class="nav-tab <?php echo $tab === 'all' ? 'nav-tab-active' : ''; ?>"><?php echo esc_html__( 'All Events', 'iarf-network' ); ?></a>
                <a href="?page=iarf-calendar&tab=archived" class="nav-tab <?php echo $tab === 'archived' ? 'nav-tab-active' : ''; ?>">Archived</a>
                <a href="?page=iarf-calendar&tab=trash" class="nav-tab <?php echo $tab === 'trash' ? 'nav-tab-active' : ''; ?>">
                    Trash <?php echo $trash_count > 0 ? " <span class='count'>($trash_count)</span>" : ''; ?>
                </a>
            </nav>

            <div class="tab-content">
                <?php
                switch ($tab) {
                    case 'pending':
                        $this->render_pending_events();
                        break;
                    case 'all':
                        $this->render_all_events();
                        break;
                    case 'archived':
                        $this->render_archived_events();
                        break;
                    case 'trash':
                        $this->render_trash_events();
                        break;
                }
                ?>
            </div>
        </div>

        <!-- Event Preview Modal -->
        <div id="event-preview-modal" class="iarf-cal-modal" style="display: none;">
            <div class="iarf-cal-modal-content">
                <span class="iarf-cal-modal-close">&times;</span>
                <div id="event-preview-content"></div>
            </div>
        </div>
        <?php
    }

    public function taxonomies_page() {
        $tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'categories';
        ?>
        <div class="wrap">
            <div id="iarf-cal-toast-container"></div>
            <h1>Manage Taxonomies</h1>

            <nav class="nav-tab-wrapper">
                <a href="?page=iarf-calendar-taxonomies&tab=categories" class="nav-tab <?php echo $tab === 'categories' ? 'nav-tab-active' : ''; ?>">Categories</a>
                <a href="?page=iarf-calendar-taxonomies&tab=types" class="nav-tab <?php echo $tab === 'types' ? 'nav-tab-active' : ''; ?>">Organiser Types</a>
                <a href="?page=iarf-calendar-taxonomies&tab=organisers" class="nav-tab <?php echo $tab === 'organisers' ? 'nav-tab-active' : ''; ?>">Organisers</a>
            </nav>

            <div class="tab-content">
                <?php
                switch ($tab) {
                    case 'categories':
                        $this->render_categories();
                        break;
                    case 'types':
                        $this->render_organiser_types();
                        break;
                    case 'organisers':
                        $this->render_organisers();
                        break;
                }
                ?>
            </div>
        </div>
        <?php
    }

    public function subscribers_page() {
        ?>
        <div class="wrap">
            <div id="iarf-cal-toast-container"></div>
            <h1>Subscribers</h1>
            <?php $this->render_subscribers_list(); ?>
        </div>
        <?php
    }

    public function shortcode_generator_page() {
        ?>
        <div class="wrap">
            <div id="iarf-cal-toast-container"></div>
            <h1>Shortcode Generator</h1>
            <?php $this->render_shortcode_generator(); ?>
        </div>
        <?php
    }

    public function settings_page() {
        if (isset($_POST['sync_shadow_posts'])) {
            check_admin_referer('iarf_cal_settings');
            $after = isset($_POST['sync_after']) ? absint(wp_unslash($_POST['sync_after'])) : 0;
            $batch = IARF_Cal_Database::synchronize_shadow_posts_batch($after, 50);
            if ($batch['more']) {
                /* translators: 1: events synchronized so far, 2: events in all, 3: WordPress posts updated in this batch. */
                $message = sprintf(__('%1$d of %2$d events synchronised; %3$d WordPress posts updated in this batch.', 'iarf-network'), $batch['done'], $batch['total'], $batch['updated']);
            } else {
                /* translators: 1: events in all, 2: WordPress posts updated in the last batch. */
                $message = sprintf(__('All %1$d events are synchronised; %2$d WordPress posts were updated in the last batch.', 'iarf-network'), $batch['total'], $batch['updated']);
            }
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($message) . '</p></div>';
            if ($batch['more']) {
                echo '<form method="post">';
                wp_nonce_field('iarf_cal_settings');
                echo '<input type="hidden" name="sync_after" value="' . (int) $batch['last_id'] . '">';
                echo '<p><button type="submit" name="sync_shadow_posts" class="button button-secondary">' . esc_html__('Continue synchronisation', 'iarf-network') . '</button></p>';
                echo '</form>';
            }
        }

        if (isset($_POST['submit'])) {
            check_admin_referer('iarf_cal_settings');

            update_option('iarf_cal_default_page', intval($_POST['default_page']));
            update_option('iarf_cal_default_image_id', intval($_POST['default_image_id']));
            update_option('iarf_cal_event_url_base', sanitize_text_field(wp_unslash($_POST['event_url_base'])));
            update_option('iarf_cal_notifications_disabled', isset($_POST['notifications_disabled']) ? 1 : 0);
            update_option('iarf_cal_custom_card_enabled', isset($_POST['custom_card_enabled']) ? 1 : 0);
            if (isset($_POST['custom_card_content'])) {
                update_option('iarf_cal_custom_card_content', wp_kses_post(wp_unslash($_POST['custom_card_content'])));
            }

            // Design settings
            update_option('iarf_cal_design_borders_disabled', isset($_POST['iarf_cal_design_borders_disabled']) ? 1 : 0);
            update_option('iarf_cal_design_title_link_only', isset($_POST['iarf_cal_design_title_link_only']) ? 1 : 0);
            update_option('iarf_cal_design_time_options', isset($_POST['iarf_cal_design_time_options']) ? array_map('sanitize_text_field', (array) wp_unslash($_POST['iarf_cal_design_time_options'])) : array());
            update_option('iarf_cal_design_first_day', isset($_POST['iarf_cal_design_first_day']) ? intval($_POST['iarf_cal_design_first_day']) : 0);
            update_option(IARF_Cal_Database::COURSE_CATEGORIES_OPTION, IARF_Cal_Database::course_category_settings(
                isset($_POST['course_session_category']) ? intval($_POST['course_session_category']) : 0,
                isset($_POST['course_webinar_category']) ? intval($_POST['course_webinar_category']) : 0
            ));

            echo '<div class="notice notice-success"><p>Settings saved!</p></div>';
        }

        $default_page = get_option('iarf_cal_default_page', 0);
        $default_image_id = get_option('iarf_cal_default_image_id', iarf_network_default_event_image_id());
        $default_image_url = '';
        if ($default_image_id) {
            $img = wp_get_attachment_image_src($default_image_id, 'thumbnail');
            if ($img) $default_image_url = $img[0];
        }
        $event_url_base = get_option('iarf_cal_event_url_base', 'event');
        $notifications_disabled = get_option('iarf_cal_notifications_disabled', 0);
        $custom_card_enabled = get_option('iarf_cal_custom_card_enabled', 0);
        $custom_card_content = get_option('iarf_cal_custom_card_content', '');
        $course_categories = IARF_Cal_Database::course_categories();
        $calendar_categories = (array) IARF_Cal_Database::get_categories();
        $borders_disabled = get_option('iarf_cal_design_borders_disabled', 0);
        $title_link_only = get_option('iarf_cal_design_title_link_only', 0);
        $time_options = get_option('iarf_cal_design_time_options', array('dropdown', 'local', 'utc'));
        $first_day = get_option('iarf_cal_design_first_day', 0);
        ?>
        <div class="wrap">
            <h1><?php echo esc_html( iarf_network_short_name() ); ?> Calendar Settings</h1>

            <form method="post" action="">
                <?php wp_nonce_field('iarf_cal_settings'); ?>

                <table class="form-table">
                    <tr>
                        <th scope="row">Default Event Image</th>
                        <td>
                            <div class="iarf-cal-media-selector">
                                <input type="hidden" name="default_image_id" id="iarf_cal_default_image_id" value="<?php echo esc_attr($default_image_id); ?>">
                                <div id="iarf_cal_default_image_preview" style="margin-bottom: 10px;">
                                    <?php if ($default_image_url): ?>
                                        <img src="<?php echo esc_url($default_image_url); ?>" style="max-width: 150px; height: auto; border: 1px solid #ddd; padding: 3px;">
                                    <?php endif; ?>
                                </div>
                                <button type="button" class="button" id="iarf_cal_select_default_image">Select Image</button>
                                <button type="button" class="button" id="iarf_cal_remove_default_image" <?php echo $default_image_id ? '' : 'style="display:none;"'; ?>>Remove</button>
                            </div>
                            <p class="description">This image will be used for events that do not have their own image set.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Default Events Page</th>
                        <td>
                            <?php
                            wp_dropdown_pages(array(
                                'name' => 'default_page',
                                'selected' => $default_page,
                                'show_option_none' => __( 'None (use shortcode only)', 'iarf-network' ),
                                'option_none_value' => 0
                            ));
                            ?>
                            <p class="description">Select the page that will act as the template for individual event pages. The event details will be displayed using this page's template (sidebar, etc). This page should ideally contain the <code>[iarf-calendar]</code> shortcode.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Event URL Base</th>
                        <td>
                            <input type="text" name="event_url_base" value="<?php echo esc_attr($event_url_base); ?>" class="regular-text">
                            <p class="description">Base for individual event URLs (e.g., "event" creates URLs like /event/event-title/)</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Disable Email Notifications</th>
                        <td>
                            <label>
                                <input type="checkbox" name="notifications_disabled" value="1" <?php checked($notifications_disabled, 1); ?>>
                                Stop all outgoing email notifications (new events and reminders).
                            </label>
                            <p class="description">Enable this for maintenance. When this is turned off, notifications will only be sent for events created after that time.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Enable Custom First Card</th>
                        <td>
                            <label>
                                <input type="checkbox" name="custom_card_enabled" value="1" <?php checked($custom_card_enabled, 1); ?>>
                                Show a custom card as the first item in the event list.
                            </label>
                            <p class="description">Useful for announcements or featured links. Does not show in Calendar view.</p>
                        </td>
                    </tr>
                    <tr class="custom-card-content-row">
                        <th scope="row">Custom Card Content</th>
                        <td>
                            <?php
                            wp_editor($custom_card_content, 'custom_card_content', array(
                                'textarea_name' => 'custom_card_content',
                                'media_buttons' => false,
                                'textarea_rows' => 7,
                                'quicktags'     => true,
                                'tinymce'       => array(
                                    'toolbar1' => 'bold,italic,link,unlink,undo,redo',
                                    'toolbar2' => '',
                                    'toolbar3' => '',
                                ),
                            ));
                            ?>
                            <p class="description">Enter the HTML content for the custom card. Use basic formatting like paragraphs and links.</p>
                        </td>
                    </tr>
                    <tr><th colspan="2" style="padding-bottom: 1px; padding-top: 30px;"><h2 style="margin: 0;">Design & Layout Settings</h2></th></tr>
                    <tr>
                        <th scope="row">Event Item Borders</th>
                        <td>
                            <label>
                                <input type="checkbox" name="iarf_cal_design_borders_disabled" value="1" <?php checked($borders_disabled, 1); ?>>
                                Disable borders around event cards and list items.
                            </label>
                            <p class="description">Check this to remove the border for a cleaner, more integrated look.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Event Title Link Behavior</th>
                        <td>
                            <label>
                                <input type="checkbox" name="iarf_cal_design_title_link_only" value="1" <?php checked($title_link_only, 1); ?>>
                                <?php echo esc_html__( 'Link event titles directly and hide "View Details" button.', 'iarf-network' ); ?>
                            </label>
                            <p class="description">When checked, the title becomes the primary link to the event details. The separate button is removed.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Calendar Week Start</th>
                        <td>
                            <select name="iarf_cal_design_first_day">
                                <option value="0" <?php selected($first_day, 0); ?>>Sunday</option>
                                <option value="1" <?php selected($first_day, 1); ?>>Monday</option>
                            </select>
                            <p class="description">Select the first day of the week for calendar views.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Timezone Display Options</th>
                        <td>
                            <?php
                            $available_time_options = array(
                                'dropdown' => __( 'Timezone Dropdown', 'iarf-network' ),
                                'local'    => __( '"Event Local" Button', 'iarf-network' ),
                                'utc'      => '"UTC" Button'
                            );
                            foreach ($available_time_options as $key => $label) {
                                echo '<label style="display: block; margin-bottom: 5px;">';
                                echo '<input type="checkbox" name="iarf_cal_design_time_options[]" value="' . esc_attr($key) . '" ' . checked(in_array($key, $time_options), true, false) . '>';
                                echo ' ' . esc_html($label);
                                echo '</label>';
                            }
                            ?>
                            <p class="description">Select which timezone selection tools are available to users on the front-end.</p>
                        </td>
                    </tr>
                    <tr><th colspan="2" style="padding-bottom: 1px; padding-top: 30px;"><h2 style="margin: 0;">Course publication</h2></th></tr>
                    <tr>
                        <th scope="row"><label for="course_session_category">Category for course sessions</label></th>
                        <td>
                            <?php echo $this->course_category_select('course_session_category', $course_categories['session'], $calendar_categories); ?>
                            <p class="description">Each session of a course is published to this category. Until one is set, the calendar refuses those events.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="course_webinar_category">Category for webinars</label></th>
                        <td>
                            <?php echo $this->course_category_select('course_webinar_category', $course_categories['webinar'], $calendar_categories); ?>
                            <p class="description">Each webinar is published to this category. Until one is set, the calendar refuses those events.</p>
                        </td>
                    </tr>
                    <tr><th colspan="2" style="padding-bottom: 1px; padding-top: 30px;"><h2 style="margin: 0;">Maintenance</h2></th></tr>
                    <tr>
                        <th scope="row">Sync Data with WordPress</th>
                        <td>
                            <button type="submit" name="sync_shadow_posts" class="button button-secondary">Run Synchronization</button>
                            <p class="description">If event URLs return 404s, or SEO/Social sharing images are outdated, run this tool to rebuild the background WordPress linkages.</p>
                        </td>
                    </tr>
                </table>

                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    private function print_sortable_column_header($label, $orderby_value, $current_orderby, $current_order) {
        $order = 'ASC';
        $class = 'sortable';
        if ($orderby_value === $current_orderby) {
            $order = ($current_order === 'ASC') ? 'DESC' : 'ASC';
            $class .= ' sorted ' . strtolower($current_order);
        }

        $url = add_query_arg([
            'orderby' => $orderby_value,
            'order' => $order
        ], remove_query_arg('paged'));

        echo '<th scope="col" class="' . esc_attr($class) . '">';
        echo '<a href="' . esc_url($url) . '"><span>' . esc_html($label) . '</span><span class="sorting-indicator"></span></a>';
        echo '</th>';
    }

    /** Rows on one page of an admin event list. */
    const ADMIN_PAGE_SIZE = 50;

    /**
     * One page of an admin event list. The count uses the arguments of the rows; a page past the last one shows the
     * last page.
     *
     * @param array $args Arguments of IARF_Cal_Database::get_events_with_categories(), without the paging.
     * @return array{events: array, paged: int, pages: int}
     */
    private function admin_events_page(array $args) {
        $total = (int) IARF_Cal_Database::get_events_with_categories(array_merge($args, array('count_only' => true)));
        $pages = max(1, (int) ceil($total / self::ADMIN_PAGE_SIZE));
        $paged = isset($_GET['paged']) ? min(max(1, absint($_GET['paged'])), $pages) : 1;
        $events = IARF_Cal_Database::get_events_with_categories(array_merge($args, array(
            'limit' => self::ADMIN_PAGE_SIZE,
            'offset' => ($paged - 1) * self::ADMIN_PAGE_SIZE,
        )));

        return array('events' => $events, 'paged' => $paged, 'pages' => $pages);
    }

    /** The page links under an admin event list. */
    private function print_admin_pagination($paged, $pages) {
        if ($pages < 2) {
            return;
        }
        echo '<div class="tablenav bottom"><div class="tablenav-pages">';
        echo paginate_links(array(
            'base' => add_query_arg('paged', '%#%'),
            'format' => '',
            'current' => $paged,
            'total' => $pages,
        ));
        echo '</div></div>';
    }

    private function render_pending_events() {
        $orderby = isset($_GET['orderby']) ? sanitize_key($_GET['orderby']) : 'start_date';
        $order = isset($_GET['order']) ? strtoupper(sanitize_key($_GET['order'])) : 'ASC';
        if (!in_array($order, ['ASC', 'DESC'], true)) {
            $order = 'ASC';
        }
        $valid_orderby = ['title', 'organiser_detail', 'start_date'];
        if (!in_array($orderby, $valid_orderby, true)) {
            $orderby = 'start_date';
        }

        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $pending_events = IARF_Cal_Database::get_pending_events($search);

        if (!empty($pending_events)) {
            usort($pending_events, function($a, $b) use ($orderby, $order) {
                $val_a = $a->{$orderby} ?? null;
                $val_b = $b->{$orderby} ?? null;

                if ($orderby === 'start_date') {
                    $val_a = !empty($val_a) ? strtotime($val_a) : 0;
                    $val_b = !empty($val_b) ? strtotime($val_b) : 0;
                    if ($val_a === $val_b) return 0;
                    $result = ($val_a < $val_b) ? -1 : 1;
                } else {
                    $result = strcasecmp((string) $val_a, (string) $val_b);
                }

                return ($order === 'ASC') ? $result : -$result;
            });
        }
        ?>
        <div class="iarf-cal-admin-events">
            <h2>Pending Events</h2>

            <?php if (empty($pending_events)): ?>
                <p>No pending events.</p>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <?php $this->print_sortable_column_header( __( 'Title', 'iarf-network' ), 'title', $orderby, $order); ?>
                            <?php $this->print_sortable_column_header( __( 'Organiser', 'iarf-network' ), 'organiser_detail', $orderby, $order); ?>
                            <?php $this->print_sortable_column_header( __( 'Date', 'iarf-network' ), 'start_date', $orderby, $order); ?>
                            <th>Submitted By</th>
                            <th class="actions-column">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pending_events as $event): ?>
                            <tr>
                                <td>
                                    <strong><?php echo esc_html($event->title); ?></strong>
                                    <div class="description"><?php echo esc_html(wp_trim_words($event->description, 20)); ?></div>
                                </td>
                                <td><?php echo esc_html($event->organiser_detail); ?></td>
                                <td>
                                    <?php echo esc_html($this->format_admin_event_date($event)); ?>
                                    <?php if ($event->event_timezone && empty($event->all_day)): ?>
                                        <br><small>(<?php echo esc_html(str_replace('_', ' ', $event->event_timezone)); ?>)</small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                    $user = get_user_by('id', $event->created_by);
                                    echo $user ? esc_html($user->display_name) : esc_html__( 'Unknown', 'iarf-network' );
                                    ?>
                                </td>
                                <td class="actions-column">
                                    <button class="button button-primary button-icon approve-event" title="<?php echo esc_attr__( 'Approve', 'iarf-network' ); ?>" data-event-id="<?php echo esc_attr($event->id); ?>"><span class="iarf-cal-icon iarf-cal-icon--check" aria-hidden="true"></span></button>
                                    <button class="button button-icon reject-event" title="<?php echo esc_attr__( 'Reject', 'iarf-network' ); ?>" data-event-id="<?php echo esc_attr($event->id); ?>"><span class="iarf-cal-icon iarf-cal-icon--times" aria-hidden="true"></span></button>
                                    <button class="button button-icon view-event" title="<?php echo esc_attr__( 'View', 'iarf-network' ); ?>" data-event-id="<?php echo esc_attr($event->id); ?>"><span class="iarf-cal-icon iarf-cal-icon--eye" aria-hidden="true"></span></button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_all_events() {
        $orderby = isset($_GET['orderby']) ? sanitize_key($_GET['orderby']) : 'upcoming_first';
        $order = isset($_GET['order']) ? strtoupper(sanitize_key($_GET['order'])) : 'DESC';
        if (!in_array($order, ['ASC', 'DESC'], true)) {
            $order = 'DESC';
        }
        $valid_orderby = ['title', 'organiser_detail', 'start_date', 'status', 'upcoming_first'];
        if (!in_array($orderby, $valid_orderby, true)) {
            $orderby = 'upcoming_first';
        }

        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        // Both upcoming and past events; by default what is coming comes first.
        $page = $this->admin_events_page(array(
            'status' => array('approved', 'private'),
            'upcoming' => null,
            'prioritize_highlighted' => false,
            'orderby' => $orderby,
            'order' => $order,
            'search' => $search
        ));
        $all_events = $page['events'];
        ?>
        <div class="iarf-cal-admin-events">
            <h2><?php echo esc_html__( 'All Events', 'iarf-network' ); ?></h2>

            <?php if (empty($all_events)): ?>
                <p>No events found.</p>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <?php $this->print_sortable_column_header( __( 'Title', 'iarf-network' ), 'title', $orderby, $order); ?>
                            <?php $this->print_sortable_column_header( __( 'Organiser', 'iarf-network' ), 'organiser_detail', $orderby, $order); ?>
                            <?php $this->print_sortable_column_header( __( 'Date', 'iarf-network' ), 'start_date', $orderby, $order); ?>
                            <?php $this->print_sortable_column_header( __( 'Status', 'iarf-network' ), 'status', $orderby, $order); ?>
                            <th>Event URL</th>
                            <th class="actions-column">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($all_events as $event): ?>
                            <?php
                            $event_url = IARF_Cal_Helpers::get_event_url($event);
                            $is_upcoming = !empty($event->start_date) && strtotime($event->start_date) >= time();
                            $is_highlighted = isset($event->highlighted) && $event->highlighted == 1;
                            ?>
                            <tr class="<?php echo $is_highlighted ? 'row-highlighted' : ''; ?> <?php echo $event->status === 'archived' ? 'status-archived' : ''; ?>" style="<?php echo $is_upcoming ? '' : 'opacity: 0.7;'; ?>">
                                <td>
                                    <strong><?php echo esc_html($event->title); ?></strong>
                                    <?php if ($is_upcoming): ?>
                                        <span style="color: green; font-weight: bold;">[Upcoming]</span>
                                    <?php else: ?>
                                        <span style="color: #666;">[Past]</span>
                                    <?php endif; ?>
                                    <div class="description"><?php echo esc_html(wp_trim_words($event->description, 15)); ?></div>
                                </td>
                                <td><?php echo esc_html($event->organiser_detail); ?></td>
                                <td>
                                    <?php echo esc_html($this->format_admin_event_date($event)); ?>
                                    <?php if ($event->event_timezone && empty($event->all_day)): ?>
                                        <br><small>(<?php echo esc_html(str_replace('_', ' ', $event->event_timezone)); ?>)</small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="status-<?php echo esc_attr($event->status); ?>">
                                        <?php echo esc_html(ucfirst($event->status)); ?>
                                    </span>
                                </td>
                                <td>
                                    <input type="text" value="<?php echo esc_url($event_url); ?>" readonly onclick="this.select()" style="width: 100%; font-size: 11px;">
                                    <small>
                                        <a href="<?php echo esc_url($event_url); ?>" target="_blank"><?php echo esc_html__( 'View', 'iarf-network' ); ?></a> |
                                        <button type="button" onclick="navigator.clipboard.writeText('<?php echo esc_js($event_url); ?>')" style="background: none; border: none; color: #0073aa; cursor: pointer;">Copy</button>
                                    </small>
                                </td>
                                <td class="actions-column">
                                    <button class="button button-icon view-event" title="<?php echo esc_attr__( 'View Details', 'iarf-network' ); ?>" data-event-id="<?php echo esc_attr($event->id); ?>"><span class="iarf-cal-icon iarf-cal-icon--eye" aria-hidden="true"></span></button>
                                    <button class="button button-icon highlight-event <?php echo $is_highlighted ? 'active' : ''; ?>" title="<?php echo $is_highlighted ? 'Unhighlight' : 'Highlight'; ?>" data-event-id="<?php echo esc_attr($event->id); ?>" data-highlighted="<?php echo $is_highlighted ? '1' : '0'; ?>"><span class="iarf-cal-icon iarf-cal-icon--star" aria-hidden="true"></span></button>
                                    <?php if ($event->status !== 'archived'): ?>
                                        <button class="button button-icon archive-event" title="<?php echo esc_attr__( 'Archive', 'iarf-network' ); ?>" data-event-id="<?php echo esc_attr($event->id); ?>"><span class="iarf-cal-icon iarf-cal-icon--archive" aria-hidden="true"></span></button>
                                    <?php else: ?>
                                        <button class="button button-icon unarchive-event" title="<?php echo esc_attr__( 'Unarchive', 'iarf-network' ); ?>" data-event-id="<?php echo esc_attr($event->id); ?>"><span class="iarf-cal-icon iarf-cal-icon--undo" aria-hidden="true"></span></button>
                                    <?php endif; ?>
                                    <button class="button button-icon delete-event-admin" title="<?php echo esc_attr__( 'Trash', 'iarf-network' ); ?>" data-event-id="<?php echo esc_attr($event->id); ?>"><span class="iarf-cal-icon iarf-cal-icon--trash" aria-hidden="true"></span></button>
                                    <?php if (!empty($event->recurrence_id)): ?>
                                        <button class="button button-icon delete-series-admin" title="<?php echo esc_attr__( 'Delete Series', 'iarf-network' ); ?>" data-event-id="<?php echo esc_attr($event->id); ?>"><span class="iarf-cal-icon iarf-cal-icon--unlink" aria-hidden="true"></span></button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php $this->print_admin_pagination($page['paged'], $page['pages']); ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_trash_events() {
        $orderby = isset($_GET['orderby']) ? sanitize_key($_GET['orderby']) : 'upcoming_first';
        $order = isset($_GET['order']) ? strtoupper(sanitize_key($_GET['order'])) : 'DESC';
        if (!in_array($order, ['ASC', 'DESC'], true)) {
            $order = 'DESC';
        }

        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $page = $this->admin_events_page(array(
            'status' => 'trash',
            'upcoming' => null,
            'prioritize_highlighted' => false,
            'orderby' => $orderby,
            'order' => $order,
            'search' => $search
        ));
        $events = $page['events'];
        ?>
        <div class="iarf-cal-admin-events">
            <h2>Trash</h2>

            <?php if (empty($events)): ?>
                <p><?php echo esc_html__( 'Trash is empty.', 'iarf-network' ); ?></p>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <?php $this->print_sortable_column_header( __( 'Title', 'iarf-network' ), 'title', $orderby, $order); ?>
                            <?php $this->print_sortable_column_header( __( 'Date', 'iarf-network' ), 'start_date', $orderby, $order); ?>
                            <th class="actions-column">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $series_protection = array();
                        foreach ($events as $event):
                            $recurrence_id = trim((string) ($event->recurrence_id ?? ''));
                            if ('' !== $recurrence_id && !array_key_exists($recurrence_id, $series_protection)) {
                                // Only positively identified generic series use legacy actions.
                                // An unavailable or inconsistent lookup is protected, not generic.
                                $header = class_exists('IARF_Cal_Worship_Series_Storage')
                                    ? IARF_Cal_Worship_Series_Storage::find_for_series($recurrence_id)
                                    : false;
                                $raw_links = class_exists('IARF_Cal_Worship_Query')
                                    ? IARF_Cal_Worship_Query::series_has_raw_links($recurrence_id)
                                    : null;
                                // With the verified store showing no header, links on a
                                // generic series are deleted with its rows, as before.
                                $generic_verified = null === $header
                                    && IARF_Cal_Worship_Series_Storage::is_available();
                                $links_block = false !== $raw_links && !(true === $raw_links && $generic_verified);
                                $series_protection[$recurrence_id] = null !== $header || $links_block;
                            }
                            $protected = 'structured' === (string) ($event->recurrence_type ?? '')
                                || ('' !== $recurrence_id && $series_protection[$recurrence_id]);
                            ?>
                            <tr>
                                <td><strong><?php echo esc_html($event->title); ?></strong></td>
                                <td><?php echo esc_html($this->format_admin_event_date($event)); ?></td>
                                <td class="actions-column">
                                    <button class="button restore-event" data-event-id="<?php echo esc_attr($event->id); ?>" data-series-protected="<?php echo $protected ? '1' : '0'; ?>">Restore</button>
                                    <button class="button button-link-delete delete-event-permanent" data-event-id="<?php echo esc_attr($event->id); ?>" data-series-protected="<?php echo $protected ? '1' : '0'; ?>">Delete Permanently</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php $this->print_admin_pagination($page['paged'], $page['pages']); ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_archived_events() {
        $orderby = isset($_GET['orderby']) ? sanitize_key($_GET['orderby']) : 'upcoming_first';
        $order = isset($_GET['order']) ? strtoupper(sanitize_key($_GET['order'])) : 'DESC';
        if (!in_array($order, ['ASC', 'DESC'], true)) {
            $order = 'DESC';
        }
        $valid_orderby = ['title', 'organiser_detail', 'start_date', 'status', 'upcoming_first'];
        if (!in_array($orderby, $valid_orderby, true)) {
            $orderby = 'upcoming_first';
        }

        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $page = $this->admin_events_page(array(
            'status' => 'archived',
            'upcoming' => null, // Show both upcoming and past
            'prioritize_highlighted' => false,
            'orderby' => $orderby,
            'order' => $order,
            'search' => $search
        ));
        $archived_events = $page['events'];
        ?>
        <div class="iarf-cal-admin-events">
            <h2>Archived Events</h2>
            <p class="description">Archived events are hidden from all public calendar views.</p>

            <?php if (empty($archived_events)): ?>
                <p>No archived events found.</p>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <?php $this->print_sortable_column_header( __( 'Title', 'iarf-network' ), 'title', $orderby, $order); ?>
                            <?php $this->print_sortable_column_header( __( 'Organiser', 'iarf-network' ), 'organiser_detail', $orderby, $order); ?>
                            <?php $this->print_sortable_column_header( __( 'Date', 'iarf-network' ), 'start_date', $orderby, $order); ?>
                            <?php $this->print_sortable_column_header( __( 'Status', 'iarf-network' ), 'status', $orderby, $order); ?>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($archived_events as $event): ?>
                            <tr class="status-archived">
                                <td>
                                    <strong><?php echo esc_html($event->title); ?></strong>
                                    <div class="description"><?php echo esc_html(wp_trim_words($event->description, 15)); ?></div>
                                </td>
                                <td><?php echo esc_html($event->organiser_detail); ?></td>
                                <td>
                                    <?php echo esc_html($this->format_admin_event_date($event)); ?>
                                    <?php if ($event->event_timezone && empty($event->all_day)): ?>
                                        <br><small>(<?php echo esc_html(str_replace('_', ' ', $event->event_timezone)); ?>)</small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="status-<?php echo esc_attr($event->status); ?>">
                                        <?php echo esc_html(ucfirst($event->status)); ?>
                                    </span>
                                </td>
                                <td>
                                    <button class="button view-event" data-event-id="<?php echo esc_attr($event->id); ?>">View</button>
                                    <button class="button unarchive-event" data-event-id="<?php echo esc_attr($event->id); ?>">Unarchive</button>
                                    <button class="button button-link-delete delete-event-admin" data-event-id="<?php echo esc_attr($event->id); ?>">Trash</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php $this->print_admin_pagination($page['paged'], $page['pages']); ?>
            <?php endif; ?>
        </div>
        <?php
    }

    /** A drop-down of the calendar's categories, with 0 for none. */
    private function course_category_select($name, $selected, array $categories) {
        $html = '<select name="' . esc_attr($name) . '" id="' . esc_attr($name) . '">';
        $html .= '<option value="0"' . selected((int) $selected, 0, false) . '>' . esc_html__('Not set', 'iarf-network') . '</option>';
        foreach ($categories as $category) {
            $html .= '<option value="' . (int) $category->id . '"' . selected((int) $selected, (int) $category->id, false) . '>' . esc_html($category->category_name) . '</option>';
        }
        return $html . '</select>';
    }

    /** The kinds a category can have. The empty kind is a category with no special behaviour. */
    private static function category_kind_options() {
        return array(
            ''         => __('No special kind', 'iarf-network'),
            'deadline' => __('Deadline', 'iarf-network'),
            'course'   => __('Course', 'iarf-network'),
        );
    }

    private static function category_kind_label($kind) {
        $options = self::category_kind_options();
        return $options[$kind] ?? $options[''];
    }

    private function category_kind_select($id, $selected, $class = '', $style = '') {
        $html = '<select id="' . esc_attr($id) . '" class="' . esc_attr($class) . '"'
            . ($style !== '' ? ' style="' . esc_attr($style) . '"' : '')
            . ' aria-label="' . esc_attr__('Kind', 'iarf-network') . '">';
        foreach (self::category_kind_options() as $value => $label) {
            $html .= '<option value="' . esc_attr($value) . '"' . selected($selected, $value, false) . '>' . esc_html($label) . '</option>';
        }
        return $html . '</select>';
    }

    private function render_categories() {
        $categories = IARF_Cal_Database::get_categories();
        ?>
        <div class="iarf-cal-admin-taxonomies">
            <h2>Event Categories</h2>
            <p class="description">Create the categories that fit this site's calendar. Category names can be edited later.</p>

            <div class="iarf-cal-add-form">
                <h3>Add New Category</h3>
                <form id="add-category-form">
                    <input type="text" id="new-category-name" placeholder="<?php echo esc_attr__( 'Category name', 'iarf-network' ); ?>" required>
                    <?php echo $this->category_kind_select('new-category-kind', ''); ?>
                    <button type="submit" class="button button-primary">Add Category</button>
                </form>
            </div>

            <h3>Existing Categories</h3>
            <table class="wp-list-table widefat fixed striped" id="iarf-cal-admin-categories-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Kind</th>
                        <th>Order</th>
                        <th>Events Count</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($categories as $category): ?>
                        <?php
                        global $wpdb;
                        $events_count = $wpdb->get_var($wpdb->prepare(
                            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_cal_events WHERE category_id = %d",
                            $category->id
                        ));
                        ?>
                        <tr data-category-id="<?php echo esc_attr($category->id); ?>" data-kind="<?php echo esc_attr($category->kind ?? ''); ?>">
                            <td>
                                <span class="category-name"><?php echo esc_html($category->category_name); ?></span>
                                <input type="text" class="category-edit-input" value="<?php echo esc_attr($category->category_name); ?>" style="display: none;">
                            </td>
                            <td>
                                <span class="category-kind-name"><?php echo esc_html(self::category_kind_label($category->kind ?? '')); ?></span>
                                <?php echo $this->category_kind_select('category-kind-' . (int) $category->id, $category->kind ?? '', 'category-edit-kind', 'display: none;'); ?>
                            </td>
                            <td><?php echo esc_html($category->category_order); ?></td>
                            <td><?php echo esc_html($events_count); ?></td>
                            <td>
                                <button class="button edit-category">Edit</button>
                                <button class="button save-category" style="display: none;">Save</button>
                                <button class="button cancel-edit-category" style="display: none;">Cancel</button>
                                <?php if ($events_count == 0): ?>
                                    <button class="button button-link-delete delete-category">Delete</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    private function render_subscribers_list() {
        $subscribers = IARF_Cal_Database::get_all_subscribers();
        $all_categories = IARF_Cal_Database::get_categories();
        $category_map = array();
        foreach ($all_categories as $category) {
            $category_map[$category->id] = $category->category_name;
        }

        ?>
        <div class="iarf-cal-admin-subscribers">
            <h2>Subscribers</h2>

            <?php if (empty($subscribers)): ?>
                <p>No subscribers found.</p>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th>Email</th>
                            <th>Subscribed Categories</th>
                            <th>Subscribed Organisers</th>
                            <th>Timezone</th>
                            <th>Status</th>
                            <th>Date Subscribed</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($subscribers as $subscriber): ?>
                            <tr data-subscriber-id="<?php echo esc_attr($subscriber->id); ?>">
                                <td><?php echo esc_html($subscriber->email); ?></td>
                                <td>
                                    <?php
                                    if (empty($subscriber->categories)) {
                                        echo '<em>None</em>';
                                    } else {
                                        $subscribed_cat_ids = explode(',', $subscriber->categories);
                                        $cat_names = array();
                                        foreach ($subscribed_cat_ids as $cat_id) {
                                            if (isset($category_map[$cat_id])) {
                                                $cat_names[] = esc_html($category_map[$cat_id]);
                                            }
                                        }
                                        echo implode(', ', $cat_names);
                                    }
                                    ?>
                                </td>
                                <td>
                                    <?php
                                    $organisers = array_filter(array_map('trim', explode(',', (string) $subscriber->organisers)));
                                    echo $organisers ? esc_html(implode(', ', $organisers)) : '<em>None</em>';
                                    ?>
                                </td>
                                <td><?php echo esc_html($subscriber->timezone); ?></td>
                                <td>
                                    <span class="status-<?php echo esc_attr($subscriber->status); ?>">
                                        <?php echo esc_html(ucfirst($subscriber->status)); ?>
                                    </span>
                                </td>
                                <td><?php echo esc_html(date('M j, Y g:i A', strtotime($subscriber->created_at))); ?></td>
                                <td>
                                    <button class="button button-link-delete delete-subscriber-admin">Delete</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_organiser_types() {
        $types = IARF_Cal_Database::get_organiser_types();
        ?>
        <div class="iarf-cal-admin-taxonomies">
            <h2>Organiser Types</h2>
            <p class="description">Use organiser types to group organisers in forms and filters. The label is editable; the slug is stable for shortcodes and saved data.</p>

            <div class="iarf-cal-add-form">
                <h3>Add New Type</h3>
                <form id="add-type-form">
                    <input type="text" id="new-type-name" placeholder="<?php echo esc_attr__( 'Type name (e.g. Regions)', 'iarf-network' ); ?>" required>
                    <button type="submit" class="button button-primary">Add Type</button>
                </form>
            </div>

            <h3>Existing Types</h3>
            <table class="wp-list-table widefat fixed striped" id="iarf-cal-admin-types-table">
                <thead>
                    <tr><th>Name</th><th>Slug</th><th>Order</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($types as $type): ?>
                        <tr data-type-id="<?php echo esc_attr($type->id); ?>">
                            <td>
                                <span class="type-name"><?php echo esc_html($type->name); ?></span>
                                <input type="text" class="type-edit-input" value="<?php echo esc_attr($type->name); ?>" style="display: none;">
                            </td>
                            <td><code><?php echo esc_html($type->slug); ?></code></td>
                            <td><?php echo esc_html($type->type_order); ?></td>
                            <td>
                                <button class="button edit-type">Edit</button>
                                <button class="button save-type" style="display: none;">Save</button>
                                <button class="button cancel-edit-type" style="display: none;">Cancel</button>
                                <button class="button button-link-delete delete-type">Delete</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    private function render_organisers() {
        $organisers = IARF_Cal_Database::get_organisers();
        $types = IARF_Cal_Database::get_organiser_types();
        ?>
        <div class="iarf-cal-admin-taxonomies">
            <h2>Event Organisers</h2>
            <p class="description">Create organiser types first, then add the organisers users should be able to select.</p>

            <div class="iarf-cal-add-form">
                <h3>Add New Organiser</h3>
                <?php if (empty($types)): ?>
                    <p>Please create an Organiser Type first.</p>
                <?php else: ?>
                <form id="add-organiser-form">
                    <select id="new-organiser-type" required>
                        <option value="">Select Type</option>
                        <?php foreach($types as $type): ?>
                            <option value="<?php echo esc_attr($type->slug); ?>"><?php echo esc_html($type->name); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <input type="text" id="new-organiser-name" placeholder="<?php echo esc_attr__( 'Organiser name', 'iarf-network' ); ?>" required>
                    <button type="submit" class="button button-primary">Add Organiser</button>
                </form>
                <?php endif; ?>
            </div>

            <h3>Existing Organisers</h3>
            <?php
            foreach ($types as $type):
                $type_organisers = array_filter($organisers, function($org) use ($type) {
                    return $org->organiser_type === $type->slug;
                });

                if (empty($type_organisers)) continue;
            ?>
                <h4><?php echo esc_html($type->name); ?></h4>
                <table class="wp-list-table widefat fixed striped" id="iarf-cal-admin-organisers-table-<?php echo esc_attr($type->slug); ?>">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Order</th>
                            <th>Events Count</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($type_organisers as $organiser): ?>
                            <?php
                            global $wpdb;
                            $events_count = $wpdb->get_var($wpdb->prepare(
                                "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_cal_events WHERE FIND_IN_SET(%s, REPLACE(COALESCE(NULLIF(organisers, ''), organiser_detail), ', ', ','))",
                                $organiser->organiser_name
                            ));
                            ?>
                            <tr data-organiser-id="<?php echo esc_attr($organiser->id); ?>">
                                <td>
                                    <span class="organiser-name"><?php echo esc_html($organiser->organiser_name); ?></span>
                                    <input type="text" class="organiser-edit-input" value="<?php echo esc_attr($organiser->organiser_name); ?>" style="display: none;">
                                </td>
                                <td><?php echo esc_html($organiser->organiser_order); ?></td>
                                <td><?php echo esc_html($events_count); ?></td>
                                <td>
                                    <button class="button edit-organiser">Edit</button>
                                    <button class="button save-organiser" style="display: none;">Save</button>
                                    <button class="button cancel-edit-organiser" style="display: none;">Cancel</button>
                                    <?php if ($events_count == 0): ?>
                                        <button class="button button-link-delete delete-organiser">Delete</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endforeach; ?>
        </div>
        <?php
    }

    private function render_shortcode_generator() {
        $categories = IARF_Cal_Database::get_categories();
        $organisers = IARF_Cal_Database::get_organisers();
        $types = IARF_Cal_Database::get_organiser_types();
        $widgets = IARF_Cal_Database::get_widgets();
        ?>
        <div class="iarf-cal-shortcode-generator">
          <div style="display: flex; gap: 30px; flex-wrap: wrap;">
            <div style="flex: 2; min-width: 300px;">
            <h2>Shortcode Generator</h2>
            <p>Use this tool to generate customized shortcodes for displaying the <?php echo esc_html( iarf_network_short_name() ); ?> Calendar.</p>

            <div class="iarf-cal-generator-form">
                <table class="form-table">
                    <tr>
                        <th scope="row">Display Mode</th>
                        <td>
                            <select id="sc-mode">
                                <option value="normal">Normal (List/Cards/Calendar)</option>
                                <option value="carousel">Carousel</option>
                                <option value="ribbon">Ribbon (Next Event)</option>
                            </select>
                            <p class="description">Choose the overall display behavior. Carousel mode shows cards in a slider. Ribbon mode shows a small banner for the very next event.</p>
                        </td>
                    </tr>

                    <tr class="sc-normal-mode-option">
                        <th scope="row">View Type</th>
                        <td>
                            <select id="sc-view">
                                <option value="list">List View</option>
                                <option value="cards">Cards View</option>
                                <option value="calendar">Calendar View</option>
                            </select>
                            <p class="description">How the events should be displayed (for Normal mode).</p>
                        </td>
                    </tr>

                    <tr class="sc-general-option">
                        <th scope="row">Number of Events</th>
                        <td>
                            <input type="number" id="sc-number" value="-1" min="-1">
                            <p class="description">Maximum number of events to show (-1 for unlimited).</p>
                        </td>
                    </tr>

                    <tr class="sc-general-option">
                        <th scope="row">Filter by Category</th>
                        <td>
                            <select id="sc-category">
                                <option value="">All Categories</option>
                                <?php foreach ($categories as $category): ?>
                                    <option value="<?php echo esc_attr($category->id); ?>"><?php echo esc_html($category->category_name); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">Show only events from a specific category.</p>
                        </td>
                    </tr>

                    <tr class="sc-general-option">
                        <th scope="row">Filter by Organiser</th>
                        <td>
                            <select id="sc-organiser">
                                <option value="">All Organisers</option>
                                <?php
                                $current_type = '';
                                foreach ($organisers as $organiser):
                                    if ($organiser->organiser_type !== $current_type) {
                                        if ($current_type !== '') echo '</optgroup>';
                                        $type_label = !empty($organiser->organiser_type_name) ? $organiser->organiser_type_name : ucwords(str_replace(array('_', '-'), ' ', $organiser->organiser_type));
                                        echo '<optgroup label="' . esc_attr($type_label) . '">';
                                        $current_type = $organiser->organiser_type;
                                    }
                                ?>
                                    <option value="<?php echo esc_attr($organiser->organiser_name); ?>"><?php echo esc_html($organiser->organiser_name); ?></option>
                                <?php
                                endforeach;
                                if ($current_type !== '') echo '</optgroup>';
                                ?>
                            </select>
                            <p class="description">Show only events from a specific organiser.</p>
                        </td>
                    </tr>

                    <?php if (function_exists('bp_has_groups')): ?>
                    <tr class="sc-general-option">
                        <th scope="row">Working Group</th>
                        <td>
                            <select id="sc-working-group">
                                <option value=""><?php echo esc_html__( 'All Events', 'iarf-network' ); ?></option>
                                <?php
                                // Get all groups for admin
                                if (IARF_Cal_Database::current_user_can_moderate_events()) {
                                    $groups = groups_get_groups(array('per_page' => -1));
                                    if (!empty($groups['groups'])) {
                                        foreach ($groups['groups'] as $group) {
                                            echo '<option value="' . esc_attr($group->id) . '">' . esc_html($group->name) . '</option>';
                                        }
                                    }
                                }
                                ?>
                            </select>
                            <p class="description">Show only events from a specific working group.</p>
                        </td>
                    </tr>
                    <?php endif; ?>

                    <tr class="sc-general-option">
                        <th scope="row">Hide Menu</th>
                        <td>
                            <label>
                                <input type="checkbox" id="sc-hide-menu"> Hide controls and filters
                            </label>
                            <p class="description">Check this to hide the add event, search, and filter buttons.</p>
                        </td>
                    </tr>

                    <tr class="sc-normal-mode-option">
                        <th scope="row">Show Past Events</th>
                        <td>
                            <label>
                                <input type="checkbox" id="sc-show-past"> Show past events by default
                            </label>
                            <p class="description">Check this to display past events after the upcoming ones. Not applicable for Carousel or Ribbon modes.</p>
                        </td>
                    </tr>

                    <tr class="sc-normal-mode-option" id="sc-past-events-per-page-row" style="display: none;">
                        <th scope="row">Past Events Per Page</th>
                        <td>
                            <input type="number" id="sc-past-events-per-page" value="6" min="1">
                            <p class="description"><?php printf( /* translators: %s: the name of the setting that shows past events. */ esc_html__( 'Number of past events to show per page when "%s" is enabled.', 'iarf-network' ), esc_html__( 'Show Past Events', 'iarf-network' ) ); ?></p>
                        </td>
                    </tr>

                    <tr class="sc-ribbon-mode-option" style="display: none;">
                        <th scope="row">Filter by Organiser Type</th>
                        <td>
                            <select id="sc-organiser-type">
                                <option value="">Any</option>
                                <?php foreach($types as $type): ?>
                                    <option value="<?php echo esc_attr($type->slug); ?>"><?php echo esc_html($type->name); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">For Ribbon mode, show the next event from a specific type of organiser.</p>
                        </td>
                    </tr>
                    <tr class="sc-ribbon-mode-option" style="display: none;">
                        <th scope="row">Before Text</th>
                        <td>
                            <input type="text" id="sc-before-text" placeholder="e.g. The next session is:" class="regular-text">
                            <p class="description">For Ribbon mode, optional text to display before the ribbon.</p>
                        </td>
                    </tr>
                </table>

                <div class="shortcode-output">
                    <h3>Generated Shortcode</h3>
                    <div class="shortcode-display">
                        <textarea id="generated-shortcode" readonly>[iarf-calendar]</textarea>
                        <div style="display: flex; gap: 10px;">
                            <button type="button" class="button button-primary copy-shortcode">Copy Shortcode</button>
                            <input type="text" id="widget-name-input" placeholder="<?php echo esc_attr__( 'Widget Name', 'iarf-network' ); ?>" style="flex:1;">
                            <button type="button" class="button button-secondary save-widget-btn">Save as Widget</button>
                        </div>
                    </div>

                    <h4>Usage Instructions</h4>
                    <ol>
                        <li>Copy the generated shortcode above</li>
                        <li>Go to any page or post where you want to display the calendar</li>
                        <li>Paste the shortcode into the content</li>
                        <li>Save/update the page</li>
                    </ol>

                    <h4>Available Attributes</h4>
                    <ul>
                        <li><code>mode</code> - Display behavior: <code>normal</code>, <code>carousel</code>, or <code>ribbon</code>.</li>
                        <li><code>view</code> - Display type for normal mode: <code>list</code>, <code>cards</code>, or <code>calendar</code>.</li>
                        <li><code>number</code> - Maximum events to show (-1 for unlimited). For carousel, this is the initial load count.</li>
                        <li><code>category</code> - Filter by category ID.</li>
                        <li><code>organiser</code> - Filter by organiser name.</li>
                        <li><code>working_group</code> - Filter by working group ID.</li>
                        <li><code>hide_menu</code> - Hide controls (<code>true</code>/<code>false</code>). Default is true for carousel mode.</li>
                        <li><code>show_past_events</code> - Show past events after upcoming events (<code>true</code>/<code>false</code>).</li>
                        <li><code>past_events_per_page</code> - Number of past events to show per "page" when using `show_past_events`. Default is 6.</li>
                        <li><code>organiser_type</code> - For ribbon mode, filter by an organiser type slug from Organiser Types.</li>
                        <li><code>before_text</code> - For ribbon mode, text to display above the ribbon.</li>
                    </ul>

                    <h4>Examples</h4>
                    <code>[iarf-calendar view="cards" number="6"]</code><br>
                    <code>[iarf-calendar category="1" hide_menu="true"]</code><br>
                    <code>[iarf-calendar organiser="Example Organiser" view="list"]</code><br>
                    <code>[iarf-calendar mode="carousel" category="3"]</code><br>
                    <code>[iarf-calendar mode="ribbon" organiser_type="your-type-slug" before_text="Next event:"]</code>
                </div>
            </div>
            </div>

            <div style="flex: 1; min-width: 250px; background: #fff; padding: 20px; border: 1px solid #ddd; border-top: 4px solid #0073aa;">
                <h3 style="margin-top:0;">Saved Widgets</h3>
                <div id="saved-widgets-list">
                    <?php if (empty($widgets)): ?>
                        <p>No saved widgets yet.</p>
                    <?php else: ?>
                        <?php foreach($widgets as $widget): ?>
                            <div class="saved-widget-item" data-id="<?php echo esc_attr($widget->id); ?>" style="border-bottom: 1px solid #eee; padding-bottom: 15px; margin-bottom: 15px;">
                                <strong><?php echo esc_html($widget->name); ?></strong><br>
                                <code style="display:block; margin: 5px 0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"><?php echo esc_html($widget->shortcode); ?></code>
                                <div style="display:flex; gap: 5px;">
                                    <button type="button" class="button button-small load-widget-btn" data-config="<?php echo esc_attr($widget->config); ?>">Load</button>
                                    <button type="button" class="button button-small copy-widget-btn" data-shortcode="<?php echo esc_attr($widget->shortcode); ?>">Copy</button>
                                    <button type="button" class="button button-small button-link-delete delete-widget-btn">Delete</button>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
          </div>
        </div>

        <style>
        .iarf-cal-shortcode-generator {
            max-width: 800px;
        }

        .shortcode-output {
            margin-top: 30px;
            padding: 20px;
            background: #f9f9f9;
            border: 1px solid #ddd;
        }

        .shortcode-display {
            margin: 15px 0;
        }

        .shortcode-display textarea {
            width: 100%;
            height: 80px;
            font-family: monospace;
            font-size: 14px;
            padding: 10px;
            margin-bottom: 10px;
        }

        .shortcode-output h4 {
            margin-top: 25px;
            color: #23282d;
        }

        .shortcode-output code {
            background: #f1f1f1;
            padding: 2px 6px;
            margin: 2px 0;
            display: inline-block;
        }

        .shortcode-output ul, .shortcode-output ol {
            margin-left: 20px;
        }
        </style>
        <?php
    }
}
