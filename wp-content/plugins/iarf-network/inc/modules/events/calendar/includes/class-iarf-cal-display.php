<?php
class IARF_Cal_Display {

    /**
     * Resolve the public calendar preset boundary.
     *
     * Explicit shortcode/embed values win. Unqualified homepage and default
     * events-page renders receive the general-public preset; every other native
     * surface keeps the universal no-preset behavior used by groups, personal
     * calendars and the generic API.
     *
     * @param mixed $preset Raw preset attribute.
     * @return string ''|'general'|'worship'
     */
    private function resolve_public_preset($preset) {
        $preset = is_string($preset) ? strtolower(trim($preset)) : '';
        if (in_array($preset, array('general', 'worship'), true)) {
            return $preset;
        }
        if ($preset !== '') {
            return '';
        }

        $default_page_id = (int) get_option('iarf_cal_default_page', 0);
        if (is_front_page() || ($default_page_id && is_page($default_page_id))) {
            return 'general';
        }

        return '';
    }

    /**
     * Whether the events page prints its first events itself. A page filtered by a shortcode attribute is filtered by
     * the script, so the unfiltered list would be wrong there, and the worship preset has its own catalogue.
     *
     * @param array $atts Shortcode attributes after resolution.
     * @return bool
     */
    private function listing_fallback_allowed(array $atts) {
        return 'worship' !== $atts['preset']
            && '' === (string) $atts['category']
            && '' === (string) $atts['organiser']
            && '' === (string) $atts['working_group']
            && '' === (string) $atts['organiser_type'];
    }

    /**
     * The first twenty public events, drawn as the list view draws them, so that the page reads before the script runs.
     * The query asks for public events whoever the visitor is, so the markup is the same for everyone and the page can be
     * cached. The script replaces it with the visitor's own list.
     *
     * @param string $preset Resolved preset: '' or 'general'.
     * @return string
     */
    private function render_listing_fallback($preset) {
        $args = array(
            'status' => 'approved',
            'upcoming' => true,
            'limit' => 20,
            'offset' => 0,
            'orderby' => 'start_date',
            'order' => 'ASC',
            'requires_start_date' => true,
            'prioritize_highlighted' => false,
            'public_only' => true,
        );
        if ('general' === $preset) {
            $args['categories_exclude'] = IARF_Cal_Worship_Query::general_exclusion();
        }
        $events = IARF_Cal_Database::get_events_with_categories($args);
        if (!is_array($events) || !$events) {
            return '';
        }

        $html = '<div class="iarf-cal-list">';
        foreach ($events as $event) {
            $html .= $this->render_listing_fallback_item($event);
        }
        return $html . '</div>';
    }

    /**
     * One event of the fallback list: its date and time in its own zone, with the zone named.
     *
     * @param object $event Stored event row, with its start in UTC.
     * @return string
     */
    private function render_listing_fallback_item($event) {
        $zone_name = !empty($event->event_timezone) ? (string) $event->event_timezone : 'UTC';
        try {
            $zone = new DateTimeZone($zone_name);
        } catch (Exception $e) {
            $zone = new DateTimeZone('UTC');
            $zone_name = 'UTC';
        }
        $timestamp = (new DateTimeImmutable((string) $event->start_date, new DateTimeZone('UTC')))->getTimestamp();
        $time = !empty($event->all_day)
            ? __('All day', 'iarf-network')
            : wp_date(get_option('time_format'), $timestamp, $zone) . ' (' . str_replace('_', ' ', $zone_name) . ')';
        $organiser = trim((string) ($event->organiser_detail ?? ''));

        return '<div class="iarf-cal-list-item">'
            . '<div class="iarf-cal-list-date-block"><span class="month">' . esc_html(wp_date('M', $timestamp, $zone)) . '</span>'
            . '<span class="day">' . esc_html(wp_date('j', $timestamp, $zone)) . '</span></div>'
            . '<div class="iarf-cal-list-details"><div class="iarf-cal-list-meta">'
            . '<span class="time">' . esc_html($time) . '</span>'
            . ('' !== $organiser ? '<span class="organiser">' . esc_html($organiser) . '</span>' : '')
            . '</div>'
            . '<h3 class="iarf-cal-list-title iarf-cal-list-title-link"><a href="' . esc_url(IARF_Cal_Helpers::get_event_url($event)) . '">'
            . esc_html((string) $event->title) . '</a></h3>'
            . '</div></div>';
    }

    public function render($atts) {
        global $post;
        $event_slug = get_query_var('iarf_cal_event');
        if ($event_slug) {
            // One resolution per request: the page, the head and the share data
            // all use the same event, translated for a prefixed page.
            $resolved = function_exists('iarf_cal_get_current_event_for_seo') ? iarf_cal_get_current_event_for_seo() : null;
            if (is_object($resolved)) {
                return $this->render_individual_event($resolved);
            }
            return $this->render_individual_event(sanitize_text_field(wp_unslash($event_slug)));
        }

        if (is_singular('iarf_event') && $post) {
            return $this->render_individual_event($post->post_name);
        }

        $atts = shortcode_atts(array(
            'view' => 'cards',
            'mode' => 'normal',
            'number' => -1,
            'category' => '',
            'organiser' => '',
            'working_group' => '',
            'hide_menu' => null,
            'organiser_type' => '',
            'before_text' => '',
            'show_past_events' => false,
            'past_events_per_page' => 6,
            'preset' => '',
            'embedded' => false
        ), $atts);

        $atts['embedded'] = filter_var($atts['embedded'], FILTER_VALIDATE_BOOLEAN);
        $atts['preset'] = $this->resolve_public_preset($atts['preset']);

        // The worship calendar shows itself only when a catalogue supplies it, so without one it renders nothing.
        if (IARF_Cal_Worship_Catalogue::hides_preset($atts['preset'])) {
            return '';
        }

        if ($atts['mode'] === 'ribbon') {
            return $this->render_ribbon_view($atts);
        }

        if (is_null($atts['hide_menu'])) {
            $atts['hide_menu'] = ($atts['mode'] === 'carousel');
        } else {
            $atts['hide_menu'] = filter_var($atts['hide_menu'], FILTER_VALIDATE_BOOLEAN);
        }

        $atts['show_past_events'] = filter_var($atts['show_past_events'], FILTER_VALIDATE_BOOLEAN);

        if ($atts['mode'] === 'carousel') {
            return $this->render_carousel_embed($atts);
        }

        ob_start();
        $borders_disabled = get_option('iarf_cal_design_borders_disabled', 0);
        $reserve_cards_loading = $atts['view'] === 'cards' && $atts['mode'] !== 'carousel' && !empty($atts['show_past_events']);
        $container_classes = 'iarf-cal-container iarf-cal-root iarf-plugin iarf-plugin--calendar';
        if ($borders_disabled) {
            $container_classes .= ' iarf-cal-no-borders';
        }
        ?>
        <div class="<?php echo esc_attr($container_classes); ?>"
             data-iarf-product="calendar"
             data-iarf-appearance="v1"
             data-iarf-plugin="calendar"
             data-iarf-product-kind="php-scss"
             data-iarf-cal-embed="<?php echo esc_attr($atts['mode']); ?>"
             data-iarf-cal-preset="<?php echo esc_attr($atts['preset']); ?>"
             data-iarf-cal-embedded="<?php echo $atts['embedded'] ? '1' : '0'; ?>"
             <?php if ($atts['embedded']): ?>data-iarf-cal-defer-init="1"<?php endif; ?>
             data-atts='<?php echo esc_attr(wp_json_encode($atts)); ?>'>
            <div id="iarf-cal-toast-container"></div>

            <div class="iarf-cal-timezone-widget-area">
                <?php $time_options = get_option('iarf_cal_design_time_options', array('dropdown', 'local', 'utc')); ?>
                <?php if ($atts['embedded']): ?>
                <p class="iarf-cal-embedded-timezone" data-iarf-cal-timezone-indicator>
                    <span class="iarf-cal-icon iarf-cal-icon--info-circle" aria-hidden="true"></span>
                    <span><?php
                    /* translators: %s: name of the time zone used to display times, in bold. */
                    printf( esc_html__( 'Times shown in %s.', 'iarf-network' ), '<strong class="iarf-cal-embedded-tz-name">...</strong>' );
                    ?></span>
                    <a href="#" class="iarf-cal-open-tz-modal iarf-cal-link-btn"><?php esc_html_e('Change timezone', 'iarf-network'); ?></a>
                    <a href="#" class="iarf-cal-tz-switch-link iarf-cal-link-btn" data-tz-switch-to="event_local"><?php esc_html_e('View original time', 'iarf-network'); ?></a>
                </p>
                <?php else: ?>
                <div class="iarf-cal-timezone-info" style="display: none;">
                    <span class="iarf-cal-icon iarf-cal-icon--info-circle" aria-hidden="true"></span>
                    <p id="iarf-cal-tz-infotext">
                        <?php
                        /* translators: %s: name of the time zone used to display times, in bold. */
                        printf( esc_html__( 'Displaying times in %s.', 'iarf-network' ), '<strong class="iarf-cal-tz-current-name-info">...</strong>' );
                        echo ' ';
                        /* translators: 1: link that switches to each event's local time, 2: link that opens the time zone chooser. */
                        printf( esc_html__( 'You can view events in %1$s or %2$s.', 'iarf-network' ), '<a href="#" class="iarf-cal-tz-switch-link iarf-cal-link-btn" data-tz-switch-to="event_local">' . esc_html__( 'their local time', 'iarf-network' ) . '</a>', '<a href="#" class="iarf-cal-open-tz-modal iarf-cal-link-btn">' . esc_html__( 'choose any timezone', 'iarf-network' ) . '</a>' );
                        ?>
                    </p>
                    <button class="iarf-cal-timezone-info-close" title="<?php esc_attr_e('Dismiss', 'iarf-network'); ?>">&times;</button>
                </div>
                <div class="iarf-cal-timezone-widget">
                    <?php if (in_array('utc', $time_options)): ?>
                    <button class="iarf-cal-timezone-btn iarf-cal-tz-utc" title="<?php esc_attr_e('Show in UTC', 'iarf-network'); ?>">UTC</button>
                    <?php endif; ?>
                    <button class="iarf-cal-timezone-btn" id="iarf-cal-subscribe-btn-widget" title="<?php esc_attr_e('Subscribe to new events', 'iarf-network'); ?>">
                        <span class="iarf-cal-icon iarf-cal-icon--envelope" aria-hidden="true"></span> <?php esc_html_e('Subscribe', 'iarf-network'); ?>
                    </button>
                    <button class="iarf-cal-timezone-btn" id="iarf-cal-reminders-btn-widget" title="<?php esc_attr_e('Get notified before events start', 'iarf-network'); ?>">
                        <span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span> <?php esc_html_e('Notify Me', 'iarf-network'); ?>
                    </button>
                </div>
                <?php endif; ?>
            </div>

            <?php
            $custom_card_enabled = get_option('iarf_cal_custom_card_enabled', 0);
            if ($custom_card_enabled) {
                $custom_card_content = get_option('iarf_cal_custom_card_content', '');
                if (!empty(trim($custom_card_content))) {
                    echo '<div id="iarf-cal-custom-card-content" style="display: none;">' . wp_kses_post(wpautop($custom_card_content)) . '</div>';
                }
            }
            ?>
            <?php if (!$atts['embedded']): ?>
            <h1 class="iarf-cal-page-title" style="position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap;"><?php esc_html_e('Events', 'iarf-network'); ?></h1>
            <?php endif; ?>
            <?php if (!$atts['hide_menu']): ?>
                <div class="iarf-cal-controls">
                    <div class="iarf-cal-action-display-row">
                        <?php if (!$atts['embedded']): ?>
                        <div class="iarf-cal-action-buttons">
                            <?php if (is_user_logged_in()): ?>
                                <button class="iarf-cal-action-btn" id="iarf-cal-add-event">
                                    <span class="iarf-cal-icon iarf-cal-icon--plus" aria-hidden="true"></span> <?php esc_html_e('Add Event', 'iarf-network'); ?>
                                </button>
                            <?php endif; ?>

                            <?php if (current_user_can('edit_posts')): ?>
                                <button class="iarf-cal-action-btn" id="iarf-cal-manage-taxonomies">
                                    <span class="iarf-cal-icon iarf-cal-icon--cog" aria-hidden="true"></span> <?php esc_html_e('Manage', 'iarf-network'); ?>
                                </button>
                            <?php endif; ?>

                            <button class="iarf-cal-action-btn" id="iarf-cal-search-btn">
                                <span class="iarf-cal-icon iarf-cal-icon--search" aria-hidden="true"></span> <?php esc_html_e('Search', 'iarf-network'); ?>
                            </button>
                        </div>
                        <?php endif; ?>

                        <div class="iarf-cal-display-selector">
                            <span class="iarf-cal-display-label"><?php esc_html_e('Display as:', 'iarf-network'); ?></span>
                            <div class="iarf-cal-view-selector" role="group" aria-label="<?php esc_attr_e('Calendar display', 'iarf-network'); ?>">
                                <button class="iarf-cal-view-btn <?php echo $atts['view'] === 'list' ? 'active' : ''; ?>" data-view="list" type="button" aria-label="<?php esc_attr_e('List view', 'iarf-network'); ?>" aria-pressed="<?php echo $atts['view'] === 'list' ? 'true' : 'false'; ?>" title="<?php esc_attr_e('List View', 'iarf-network'); ?>">
                                    <span class="iarf-cal-icon iarf-cal-icon--list" aria-hidden="true"></span><?php if ($atts['embedded']): ?> <span><?php esc_html_e('List', 'iarf-network'); ?></span><?php endif; ?>
                                </button>
                                <?php if (!$atts['embedded']): ?>
                                <button class="iarf-cal-view-btn <?php echo $atts['view'] === 'cards' ? 'active' : ''; ?>" data-view="cards" type="button" aria-label="<?php esc_attr_e('Cards view', 'iarf-network'); ?>" aria-pressed="<?php echo $atts['view'] === 'cards' ? 'true' : 'false'; ?>" title="<?php esc_attr_e('Cards View', 'iarf-network'); ?>">
                                    <span class="iarf-cal-icon iarf-cal-icon--th" aria-hidden="true"></span>
                                </button>
                                <?php endif; ?>
                                <button class="iarf-cal-view-btn <?php echo $atts['view'] === 'calendar' ? 'active' : ''; ?>" data-view="calendar" type="button" aria-label="<?php esc_attr_e('Month view', 'iarf-network'); ?>" aria-pressed="<?php echo $atts['view'] === 'calendar' ? 'true' : 'false'; ?>" title="<?php esc_attr_e('Calendar View', 'iarf-network'); ?>">
                                    <span class="iarf-cal-icon iarf-cal-icon--calendar" aria-hidden="true"></span><?php if ($atts['embedded']): ?> <span><?php esc_html_e('Month', 'iarf-network'); ?></span><?php endif; ?>
                                </button>
                            </div>
                        </div>
                    </div>

                    <?php if (!$atts['embedded']): ?>
                    <div class="iarf-cal-filter-row">
                        <span class="iarf-cal-filter-label"><?php esc_html_e('Filter by:', 'iarf-network'); ?></span>
                        <button class="iarf-cal-filter-btn" id="iarf-cal-organiser-filter-btn">
                            <span class="iarf-cal-icon iarf-cal-icon--users" aria-hidden="true"></span> <?php esc_html_e('Organiser', 'iarf-network'); ?>
                        </button>
                        <button class="iarf-cal-filter-btn" id="iarf-cal-category-filter-btn">
                            <span class="iarf-cal-icon iarf-cal-icon--tags" aria-hidden="true"></span> <?php esc_html_e('Category', 'iarf-network'); ?>
                        </button>
                    </div>

                    <div class="iarf-cal-active-filters" id="iarf-cal-active-filters" style="display: none;">
                        <span class="iarf-cal-active-filters-label"><?php esc_html_e('Active filters:', 'iarf-network'); ?></span>
                        <div class="iarf-cal-active-filters-list"></div>
                        <button class="iarf-cal-filter-btn" id="iarf-cal-clear-filters">
                            <span class="iarf-cal-icon iarf-cal-icon--times" aria-hidden="true"></span> <?php esc_html_e('Clear Filters', 'iarf-network'); ?>
                        </button>
                    </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($atts['embedded']): ?><div class="iarf-cal-results"><?php endif; ?>
            <div class="iarf-cal-loading<?php echo $reserve_cards_loading ? ' active' : ''; ?>" role="status">
                <span class="iarf-cal-icon iarf-cal-icon--spinner is-spinning" aria-hidden="true"></span> <?php esc_html_e('Loading events...', 'iarf-network'); ?>
            </div>

            <div class="iarf-cal-content<?php echo $reserve_cards_loading ? ' is-initial-loading' : ''; ?>"><?php
                if (!$atts['embedded'] && in_array($atts['view'], array('list', 'cards'), true) && $this->listing_fallback_allowed($atts)) {
                    $listing_fallback = $this->render_listing_fallback($atts['preset']);
                    if ('' !== $listing_fallback) {
                        // Only readers without script see this list. With script the page draws its own, so the screen does not change.
                        echo '<noscript>' . $listing_fallback . '</noscript>';
                    }
                }
            ?></div>
            <div class="iarf-cal-embedded-status" data-iarf-cal-status role="status" hidden></div>
            <?php if ($atts['embedded']): ?></div><?php endif; ?>

            <!-- Modals -->
            <?php if (!$atts['embedded']): ?>
            <div class="iarf-cal-modal" id="iarf-cal-search-modal">
                <div class="iarf-cal-modal-content">
                    <span class="iarf-cal-modal-close">&times;</span>
                    <h2 class="iarf-cal-modal-title"><?php esc_html_e('Search Events', 'iarf-network'); ?></h2>
                    <form id="iarf-cal-search-form">
                        <div class="iarf-cal-form-group">
                            <label for="iarf-cal-search-input"><?php esc_html_e('Search for events:', 'iarf-network'); ?></label>
                            <input type="text" id="iarf-cal-search-input" placeholder="<?php esc_attr_e('Enter keywords...', 'iarf-network'); ?>">
                        </div>
                        <div class="iarf-cal-form-group">
                            <label style="display: inline-flex; align-items: center; font-weight: normal; cursor: pointer;">
                                <input type="checkbox" id="iarf-cal-search-include-past" name="search_include_past" value="1" style="width: auto; margin-right: 8px;">
                                <?php esc_html_e('Include past events in search results', 'iarf-network'); ?>
                            </label>
                        </div>
                        <div class="iarf-cal-form-actions">
                            <button type="submit" class="iarf-cal-submit-btn" id="iarf-cal-apply-search">
                                <span class="iarf-cal-icon iarf-cal-icon--search" aria-hidden="true"></span> <?php esc_html_e('Search', 'iarf-network'); ?>
                            </button>
                            <button type="button" class="iarf-cal-cancel-btn"><?php esc_html_e('Cancel', 'iarf-network'); ?></button>
                        </div>
                    </form>
                </div>
            </div>

            <?php $this->render_filter_modals(); ?>
            <?php endif; ?>

            <?php if (is_user_logged_in()): ?>
                <?php $this->render_event_form(); ?>
            <?php endif; ?>

            <div class="iarf-cal-modal" id="iarf-cal-event-modal">
                <div class="iarf-cal-modal-content">
                    <span class="iarf-cal-modal-close">&times;</span>
                    <div class="iarf-cal-modal-body"></div>
                </div>
            </div>

            <!-- Share Modal -->
            <div class="iarf-cal-modal" id="iarf-cal-share-modal">
                <div class="iarf-cal-modal-content">
                    <span class="iarf-cal-modal-close">&times;</span>
                    <h2 class="iarf-cal-modal-title"><?php esc_html_e('Share Event', 'iarf-network'); ?></h2>
                    <div class="iarf-cal-share-content">
                        <p><?php esc_html_e('Share this event via the following platforms or copy the link.', 'iarf-network'); ?></p>
                        <div class="iarf-cal-share-url-container">
                            <input type="text" id="iarf-cal-share-url" readonly>
                            <button id="iarf-cal-copy-share-url" class="iarf-cal-action-btn" style="border-left: none;"><span class="iarf-cal-icon iarf-cal-icon--copy" aria-hidden="true"></span> <?php esc_html_e('Copy', 'iarf-network'); ?></button>
                        </div>
                        <div class="iarf-cal-share-buttons">
                            <a href="#" id="iarf-cal-share-gcal" class="iarf-cal-share-button gcal" target="_blank"><span class="iarf-cal-icon iarf-cal-icon--google" aria-hidden="true"></span> <?php esc_html_e('Add to Google Calendar', 'iarf-network'); ?></a>
                            <a href="#" id="iarf-cal-share-ics" class="iarf-cal-share-button ics" download><span class="iarf-cal-icon iarf-cal-icon--calendar-alt" aria-hidden="true"></span> <?php esc_html_e('Export .ics File', 'iarf-network'); ?></a>
                            <a href="#" id="iarf-cal-share-email" class="iarf-cal-share-button email"><span class="iarf-cal-icon iarf-cal-icon--envelope" aria-hidden="true"></span> <?php esc_html_e('Email', 'iarf-network'); ?></a>
                            <a href="#" id="iarf-cal-share-facebook" class="iarf-cal-share-button facebook" target="_blank"><span class="iarf-cal-icon iarf-cal-icon--facebook-f" aria-hidden="true"></span> Facebook</a>
                            <a href="#" id="iarf-cal-share-twitter" class="iarf-cal-share-button twitter" target="_blank"><span class="iarf-cal-icon iarf-cal-icon--twitter" aria-hidden="true"></span> X</a>
                            <a href="#" id="iarf-cal-share-linkedin" class="iarf-cal-share-button linkedin" target="_blank"><span class="iarf-cal-icon iarf-cal-icon--linkedin-in" aria-hidden="true"></span> LinkedIn</a>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Taxonomy Management Modal -->
            <?php if (current_user_can('edit_posts')): ?>
                <?php $this->render_taxonomy_modal(); ?>
            <?php endif; ?>

            <!-- Subscribe Modal -->
            <?php if (!$atts['embedded']) { $this->render_subscribe_modal(); } ?>

            <!-- Reminders Modal -->
            <?php if (!$atts['embedded']) { $this->render_reminders_modal(); } ?>

            <!-- Timezone Modal -->
            <?php $this->render_timezone_modal(); ?>

            <!-- Login Required Modal -->
            <div class="iarf-cal-modal" id="iarf-cal-login-required-modal">
                <div class="iarf-cal-modal-content">
                    <span class="iarf-cal-modal-close">&times;</span>
                    <h2 class="iarf-cal-modal-title"><span class="iarf-cal-icon iarf-cal-icon--lock" aria-hidden="true"></span> <?php esc_html_e('Sign In Required', 'iarf-network'); ?></h2>
                    <div class="iarf-cal-modal-body">
                        <p><?php
                            /* translators: %s: name of the network. */
                            echo esc_html( sprintf( __( 'You must be signed in to the %s to join this session.', 'iarf-network' ), iarf_network_name() ) );
                        ?></p>
                        <p><?php esc_html_e('If you do not have an account, please sign up.', 'iarf-network'); ?></p>

<?php $membership_paragraphs = iarf_network_membership_paragraphs(); if ( array() !== $membership_paragraphs ) : ?>
                        <div class="iarf-cal-membership-info">
                            <h4><?php esc_html_e('Membership Information', 'iarf-network'); ?></h4>
<?php foreach ( $membership_paragraphs as $membership_paragraph ) : ?>
                            <p><?php echo $membership_paragraph; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup the site sets for its own membership links. ?></p>
<?php endforeach; ?>
                        </div>
<?php endif; ?>

                        <div class="iarf-cal-form-actions">
                            <a href="<?php echo esc_url( iarf_network_signin_login_url( iarf_network_return_url() ) ); ?>" class="iarf-cal-submit-btn" target="_blank">
                                <span class="iarf-cal-icon iarf-cal-icon--sign-in-alt" aria-hidden="true"></span> <?php esc_html_e('Log In', 'iarf-network'); ?>
                            </a>
                            <a href="<?php echo esc_url( iarf_network_signin_register_url() ); ?>" class="iarf-cal-submit-btn iarf-cal-signup-btn" target="_blank">
                                <span class="iarf-cal-icon iarf-cal-icon--user-plus" aria-hidden="true"></span> <?php esc_html_e('Sign Up', 'iarf-network'); ?>
                            </a>
                        </div>

                        <div id="iarf-cal-login-modal-course-info" style="display: none;">
                            <div class="iarf-cal-form-notice" style="margin-top: 30px;">
                                <span class="iarf-cal-icon iarf-cal-icon--info-circle" aria-hidden="true"></span>
                                <span><?php esc_html_e('We also recommend enrolling in the course to get all updates and materials.', 'iarf-network'); ?></span>
                            </div>
                            <div class="iarf-cal-course-link-wrapper">
                                <button id="iarf-cal-login-modal-course-btn" class="iarf-cal-read-more">
                                    <?php esc_html_e('Go to course', 'iarf-network'); ?> <span class="iarf-cal-icon iarf-cal-icon--graduation-cap" aria-hidden="true"></span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Notification Modal -->
            <?php if (!$atts['embedded']) { $this->render_notification_modal(); } ?>

            <!-- Lightbox Modal -->
            <div class="iarf-cal-modal iarf-cal-lightbox" id="iarf-cal-lightbox-modal">
                <div class="iarf-cal-lightbox-content">
                    <span class="iarf-cal-modal-close">&times;</span>
                    <img id="iarf-cal-lightbox-image" src="" alt="<?php esc_attr_e('Event Image', 'iarf-network'); ?>">
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    private function render_carousel_embed($atts) {
        ob_start();
        $borders_disabled = get_option('iarf_cal_design_borders_disabled', 0);
        $container_classes = 'iarf-cal-container iarf-cal-root iarf-plugin iarf-plugin--calendar iarf-cal-carousel-embed';
        if ($borders_disabled) {
            $container_classes .= ' iarf-cal-no-borders';
        }
        ?>
        <div class="<?php echo esc_attr($container_classes); ?>"
             data-iarf-product="calendar"
             data-iarf-appearance="v1"
             data-iarf-plugin="calendar"
             data-iarf-product-kind="php-scss"
             data-iarf-cal-embed="carousel"
             data-iarf-cal-preset="<?php echo esc_attr($atts['preset']); ?>"
             data-iarf-cal-embedded="<?php echo !empty($atts['embedded']) ? '1' : '0'; ?>"
             data-atts='<?php echo esc_attr(wp_json_encode($atts)); ?>'>
            <div id="iarf-cal-toast-container"></div>

            <?php
            $custom_card_enabled = get_option('iarf_cal_custom_card_enabled', 0);
            if ($custom_card_enabled) {
                $custom_card_content = get_option('iarf_cal_custom_card_content', '');
                if (!empty(trim($custom_card_content))) {
                    echo '<div id="iarf-cal-custom-card-content" style="display: none;">' . wp_kses_post(wpautop($custom_card_content)) . '</div>';
                }
            }
            ?>

            <div class="iarf-cal-loading">
                <span class="iarf-cal-icon iarf-cal-icon--spinner is-spinning" aria-hidden="true"></span> <?php esc_html_e('Loading events...', 'iarf-network'); ?>
            </div>

            <div class="iarf-cal-content"></div>
        </div>
        <?php
        return ob_get_clean();
    }

    private function render_notification_modal() {
        ?>
        <div class="iarf-cal-modal" id="iarf-cal-notification-modal">
            <div class="iarf-cal-modal-content">
                <span class="iarf-cal-modal-close">&times;</span>
                <h2 class="iarf-cal-modal-title"><?php esc_html_e('Set Notification', 'iarf-network'); ?></h2>
                <form id="iarf-cal-notification-form">
                    <input type="hidden" id="iarf-cal-notification-event-id" name="event_id" value="">
                    <p><?php
                    /* translators: Followed by the event title in bold. */
                    esc_html_e('Get an email notification for the event:', 'iarf-network');
                    ?> <strong id="iarf-cal-notification-event-title"></strong></p>

                    <?php if (is_user_logged_in()):
                        $current_user = wp_get_current_user();
                        ?>
                        <div class="iarf-cal-form-group">
                            <label><?php esc_html_e('Your Email Address', 'iarf-network'); ?></label>
                            <input type="email" value="<?php echo esc_attr($current_user->user_email); ?>" disabled>
                            <small><?php esc_html_e('You are logged in. The notification will be sent to your registered email.', 'iarf-network'); ?></small>
                        </div>
                    <?php endif; ?>

                    <div class="iarf-cal-form-group">
                        <label for="iarf-cal-remind-before"><?php esc_html_e('Notify me:', 'iarf-network'); ?></label>
                        <select id="iarf-cal-remind-before" name="remind_before">
                            <option value="60"><?php esc_html_e('1 hour before', 'iarf-network'); ?></option>
                            <option value="1440" selected><?php esc_html_e('1 day before', 'iarf-network'); ?></option>
                            <option value="10080"><?php esc_html_e('1 week before', 'iarf-network'); ?></option>
                        </select>
                    </div>

                    <div class="iarf-cal-form-actions">
                        <button type="submit" class="iarf-cal-submit-btn" id="iarf-cal-submit-notification">
                            <span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span> <?php esc_html_e('Set Notification', 'iarf-network'); ?>
                        </button>
                        <button type="button" class="iarf-cal-cancel-btn"><?php esc_html_e('Cancel', 'iarf-network'); ?></button>
                    </div>
                </form>
            </div>
        </div>
        <?php
    }

    private function render_timezone_modal() {
        ?>
        <div class="iarf-cal-modal" id="iarf-cal-timezone-modal">
            <div class="iarf-cal-modal-content">
                <span class="iarf-cal-modal-close">&times;</span>
                <h2 class="iarf-cal-modal-title"><?php esc_html_e('Choose a Timezone', 'iarf-network'); ?></h2>
                <div class="iarf-cal-timezone-modal-body">
                    <input type="text" id="iarf-cal-timezone-search" placeholder="<?php esc_attr_e('Search for a timezone...', 'iarf-network'); ?>">
                    <div class="iarf-cal-timezone-options">
                        <div class="iarf-cal-timezone-option" data-timezone="browser_detected"><?php esc_html_e('My Local Time (Detected)', 'iarf-network'); ?></div>
                        <div class="iarf-cal-timezone-option" data-timezone="event_local"><?php esc_html_e('Event Local Time', 'iarf-network'); ?></div>
                        <?php
                        $timezones = DateTimeZone::listIdentifiers();
                        foreach ($timezones as $timezone) {
                            echo '<div class="iarf-cal-timezone-option" data-timezone="' . esc_attr($timezone) . '">' . esc_html(str_replace('_', ' ', $timezone)) . '</div>';
                        }
                        ?>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    private function render_individual_event($event_or_slug) {
        $event = null;
        if (is_object($event_or_slug)) {
            $event = $event_or_slug;
        } elseif (is_string($event_or_slug) && !empty($event_or_slug)) {
            $event = IARF_Cal_Database::get_event_by_slug_with_category($event_or_slug);
            if ($event) {
                $event = IARF_Cal_Helpers::prepare_event_for_display($event);
            }
        }

        if (!$event) {
            return '<div class="iarf-cal-container iarf-cal-root iarf-plugin iarf-plugin--calendar" data-iarf-product="calendar" data-iarf-appearance="v1" data-iarf-plugin="calendar" data-iarf-product-kind="php-scss"><div class="iarf-cal-error"><p>' . esc_html__('Event not found.', 'iarf-network') . '</p></div></div>';
        }
        $is_archived = ($event->status === 'archived');

        // Attach the public catalogue projection to the server-rendered detail
        // page. The REST detail gets the same allowlisted field from the
        // controller; this keeps direct event URLs and their modal equivalent
        // consistent without exposing staff link data.
        if (class_exists('IARF_Cal_Worship_Query') && IARF_Cal_Worship_Catalogue::available()) {
            $event_id = (int) $event->id;
            IARF_Cal_Worship_Query::preload_links(array($event_id));
            $event->worship_links = IARF_Cal_Worship_Query::links_for_event($event_id, false);
        }

        $time_options = get_option('iarf_cal_design_time_options', array('dropdown', 'local', 'utc'));

        ob_start();
        ?>
        <div class="iarf-cal-container iarf-cal-root iarf-plugin iarf-plugin--calendar iarf-cal-individual-event <?php echo $is_archived ? 'archived' : ''; ?>"
             data-iarf-product="calendar"
             data-iarf-appearance="v1"
             data-iarf-plugin="calendar"
             data-iarf-product-kind="php-scss">
            <div id="iarf-cal-toast-container"></div>

            <?php if ($event->can_edit): ?>
                <div class="iarf-cal-individual-admin-actions">
                    <button class="iarf-cal-edit-btn" data-event-id="<?php echo esc_attr($event->id); ?>">
                        <span class="iarf-cal-icon iarf-cal-icon--edit" aria-hidden="true"></span> <?php esc_html_e('Edit Event', 'iarf-network'); ?>
                    </button>
                    <?php if (IARF_Cal_Database::current_user_can_moderate_events()): ?>
                        <button class="iarf-cal-delete-btn" data-event-id="<?php echo esc_attr($event->id); ?>">
                            <span class="iarf-cal-icon iarf-cal-icon--trash" aria-hidden="true"></span> <?php esc_html_e('Delete Event', 'iarf-network'); ?>
                        </button>
                    <?php endif; ?>
                </div>

                <?php $this->render_event_form(); ?>
            <?php endif; ?>

            <?php IARF_Cal_Helpers::render_event_details($event); ?>
            <?php echo $this->render_worship_catalogue_links($event); ?>

            <!-- Share Modal -->
            <div class="iarf-cal-modal" id="iarf-cal-share-modal">
                <div class="iarf-cal-modal-content">
                    <span class="iarf-cal-modal-close">&times;</span>
                    <h2 class="iarf-cal-modal-title"><?php esc_html_e('Share Event', 'iarf-network'); ?></h2>
                    <div class="iarf-cal-share-content">
                        <p><?php esc_html_e('Share this event via the following platforms or copy the link.', 'iarf-network'); ?></p>
                        <div class="iarf-cal-share-url-container">
                            <input type="text" id="iarf-cal-share-url" readonly>
                            <button id="iarf-cal-copy-share-url" class="iarf-cal-action-btn" style="border-left: none;"><span class="iarf-cal-icon iarf-cal-icon--copy" aria-hidden="true"></span> <?php esc_html_e('Copy', 'iarf-network'); ?></button>
                        </div>
                        <div class="iarf-cal-share-buttons">
                            <a href="#" id="iarf-cal-share-gcal" class="iarf-cal-share-button gcal" target="_blank"><span class="iarf-cal-icon iarf-cal-icon--google" aria-hidden="true"></span> <?php esc_html_e('Add to Google Calendar', 'iarf-network'); ?></a>
                            <a href="#" id="iarf-cal-share-ics" class="iarf-cal-share-button ics" download><span class="iarf-cal-icon iarf-cal-icon--calendar-alt" aria-hidden="true"></span> <?php esc_html_e('Export .ics File', 'iarf-network'); ?></a>
                            <a href="#" id="iarf-cal-share-email" class="iarf-cal-share-button email"><span class="iarf-cal-icon iarf-cal-icon--envelope" aria-hidden="true"></span> <?php esc_html_e('Email', 'iarf-network'); ?></a>
                            <a href="#" id="iarf-cal-share-facebook" class="iarf-cal-share-button facebook" target="_blank"><span class="iarf-cal-icon iarf-cal-icon--facebook-f" aria-hidden="true"></span> Facebook</a>
                            <a href="#" id="iarf-cal-share-twitter" class="iarf-cal-share-button twitter" target="_blank"><span class="iarf-cal-icon iarf-cal-icon--twitter" aria-hidden="true"></span> X</a>
                            <a href="#" id="iarf-cal-share-linkedin" class="iarf-cal-share-button linkedin" target="_blank"><span class="iarf-cal-icon iarf-cal-icon--linkedin-in" aria-hidden="true"></span> LinkedIn</a>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Login Required Modal -->
            <div class="iarf-cal-modal" id="iarf-cal-login-required-modal">
                <div class="iarf-cal-modal-content">
                    <span class="iarf-cal-modal-close">&times;</span>
                    <h2 class="iarf-cal-modal-title"><span class="iarf-cal-icon iarf-cal-icon--lock" aria-hidden="true"></span> <?php esc_html_e('Sign In Required', 'iarf-network'); ?></h2>
                    <div class="iarf-cal-modal-body">
                        <p><?php
                            /* translators: %s: name of the network. */
                            echo esc_html( sprintf( __( 'You must be signed in to the %s to join this session.', 'iarf-network' ), iarf_network_name() ) );
                        ?></p>
                        <p><?php esc_html_e('If you do not have an account, please sign up.', 'iarf-network'); ?></p>

<?php $membership_paragraphs = iarf_network_membership_paragraphs(); if ( array() !== $membership_paragraphs ) : ?>
                        <div class="iarf-cal-membership-info">
                            <h4><?php esc_html_e('Membership Information', 'iarf-network'); ?></h4>
<?php foreach ( $membership_paragraphs as $membership_paragraph ) : ?>
                            <p><?php echo $membership_paragraph; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup the site sets for its own membership links. ?></p>
<?php endforeach; ?>
                        </div>
<?php endif; ?>

                        <div class="iarf-cal-form-actions">
                            <a href="<?php echo esc_url( iarf_network_signin_login_url( iarf_network_return_url() ) ); ?>" class="iarf-cal-submit-btn" target="_blank">
                                <span class="iarf-cal-icon iarf-cal-icon--sign-in-alt" aria-hidden="true"></span> <?php esc_html_e('Log In', 'iarf-network'); ?>
                            </a>
                            <a href="<?php echo esc_url( iarf_network_signin_register_url() ); ?>" class="iarf-cal-submit-btn iarf-cal-signup-btn" target="_blank">
                                <span class="iarf-cal-icon iarf-cal-icon--user-plus" aria-hidden="true"></span> <?php esc_html_e('Sign Up', 'iarf-network'); ?>
                            </a>
                        </div>

                        <div id="iarf-cal-login-modal-course-info" style="display: none;">
                            <div class="iarf-cal-form-notice" style="margin-top: 30px;">
                                <span class="iarf-cal-icon iarf-cal-icon--info-circle" aria-hidden="true"></span>
                                <span><?php esc_html_e('We also recommend enrolling in the course to get all updates and materials.', 'iarf-network'); ?></span>
                            </div>
                            <div class="iarf-cal-course-link-wrapper">
                                <button id="iarf-cal-login-modal-course-btn" class="iarf-cal-read-more">
                                    <?php esc_html_e('Go to course', 'iarf-network'); ?> <span class="iarf-cal-icon iarf-cal-icon--graduation-cap" aria-hidden="true"></span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Notification Modal -->
            <?php $this->render_notification_modal(); ?>

            <!-- Timezone Modal -->
            <?php $this->render_timezone_modal(); ?>

            <!-- Lightbox Modal -->
            <div class="iarf-cal-modal iarf-cal-lightbox" id="iarf-cal-lightbox-modal">
                <div class="iarf-cal-lightbox-content">
                    <span class="iarf-cal-modal-close">&times;</span>
                    <img id="iarf-cal-lightbox-image" src="" alt="<?php esc_attr_e('Event Image', 'iarf-network'); ?>">
                </div>
            </div>

        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Render public catalogue links attached by the worship relationship read
     * projection. Unknown or malformed link rows are ignored; no catalogue
     * metadata is inferred from an event title or organiser string.
     *
     * @param object $event Prepared event.
     * @return string Safe HTML.
     */
    private function render_worship_catalogue_links($event) {
        $links = is_object($event) && isset($event->worship_links) && is_array($event->worship_links)
            ? $event->worship_links
            : array();
        if (!$links) {
            return '';
        }

        $items = array();
        $seen_offerings = array();
        foreach (array_slice($links, 0, 10) as $link) {
            if (!is_array($link)) {
                continue;
            }
            $title = $this->first_public_text($link, array('title'));
            $organisation_name = $this->first_public_text($link, array('organisation_name'));
            $community_name = $this->first_public_text($link, array('community_name'));
            $type = $this->first_public_text($link, array('type'));
            $country = $this->first_public_text($link, array('country'));
            $offering_id = isset($link['offering_id']) && is_scalar($link['offering_id'])
                ? (string) $link['offering_id']
                : '';

            // Resolve the effective language: null inherits the offering
            // languages, [] is explicitly unknown, and a non-empty list is the
            // typed occurrence override.
            $language_override_present = array_key_exists('languages', $link) && $link['languages'] !== null;
            $language_source = $language_override_present
                ? (is_array($link['languages']) ? $link['languages'] : array())
                : (!empty($link['offering_languages']) && is_array($link['offering_languages']) ? $link['offering_languages'] : array());
            $language_unknown = $language_override_present && empty($language_source);
            $languages = array();
            foreach ($language_source as $language) {
                if (!is_string($language) || trim($language) === '') {
                    continue;
                }
                $language = trim($language);
                $languages[] = preg_match('/^[a-z]{2,3}$/i', $language)
                    ? strtoupper($language)
                    : $language;
            }
            $languages = array_values(array_unique($languages));

            $url = $this->first_public_url($link, array('catalogue_url'));
            $has_content = $title !== '' || $community_name !== '' || $organisation_name !== '' || $languages || $language_unknown || $url !== '';
            if (!$has_content) {
                continue;
            }

            // Two links to the same host URL under the same title are one
            // offering shown twice; print it once.
            $dedupe_key = $url . "\x00" . $title;
            if (($url !== '' || $title !== '') && isset($seen_offerings[$dedupe_key])) {
                continue;
            }
            $seen_offerings[$dedupe_key] = true;

            $heading = $title !== ''
                ? $title
                : ($community_name !== '' ? $community_name : ($organisation_name !== '' ? $organisation_name : __('Worship offering', 'iarf-network')));
            $meta = array();
            if ($organisation_name !== '' && $organisation_name !== $heading) {
                $meta[] = esc_html($organisation_name);
            }
            if ($community_name !== '' && $community_name !== $heading && $community_name !== $organisation_name) {
                $meta[] = esc_html($community_name);
            }
            if ($type !== '') {
                $type_labels = array(
                    'live_meeting' => _x('Live meeting', 'worship offering type', 'iarf-network'),
                    'live_broadcast' => _x('Live broadcast', 'worship offering type', 'iarf-network'),
                    'recording' => _x('Recording', 'worship offering type', 'iarf-network'),
                );
                $type_label = isset($type_labels[$type])
                    ? $type_labels[$type]
                    : ucwords(str_replace(array('_', '-'), ' ', $type));
                $meta[] = esc_html($type_label);
            }
            if ($language_unknown) {
                $meta[] = esc_html__('Language not specified', 'iarf-network');
            } elseif ($languages) {
                $language_labels = array();
                foreach ($languages as $language) {
                    $language_label = $this->worship_language_label($language);
                    if ($language_label !== '' && !in_array($language_label, $language_labels, true)) {
                        $language_labels[] = $language_label;
                    }
                }
                if ($language_labels) {
                    $meta[] = esc_html(implode(', ', $language_labels));
                }
            }
            if ($country !== '') {
                $meta[] = esc_html($this->worship_country_label($link, $country));
            }

            $link_html = '<div class="iarf-cal-worship-offering" data-worship-offering-id="' . esc_attr($offering_id) . '">';
            if ($url !== '') {
                $link_html .= '<a class="iarf-cal-worship-catalogue-link" data-worship-directory-link data-worship-offering-id="' . esc_attr($offering_id) . '" href="' . esc_url($url) . '">'
                    . esc_html($heading) . ' <span class="iarf-cal-icon iarf-cal-icon--arrow-right" aria-hidden="true"></span></a>';
            } else {
                $link_html .= '<span class="iarf-cal-worship-offering-title">' . esc_html($heading) . '</span>';
            }
            if ($meta) {
                $link_html .= '<span class="iarf-cal-worship-offering-meta">' . implode(' &middot; ', $meta) . '</span>';
            }
            if ($url !== '') {
                $link_html .= '<a class="iarf-cal-worship-catalogue-back" data-worship-directory-link data-worship-offering-id="' . esc_attr($offering_id) . '" href="' . esc_url($url) . '">'
                    . esc_html__('View in the online worship directory', 'iarf-network') . '</a>';
            }
            $link_html .= '</div>';
            $items[] = $link_html;
        }

        if (!$items) {
            return '';
        }

        return '<div class="iarf-cal-worship-catalogue" data-worship-catalogue>'
            . '<h3>' . esc_html__('Worship catalogue', 'iarf-network') . '</h3>'
            . implode('', $items)
            . '</div>';
    }

    /**
     * Human label for one worship language code, falling back to the code.
     *
     * Names come from the Calendar language choices used by the event and
     * series forms; the intl extension covers codes the registry does not
     * list, and anything else is shown as stored.
     *
     * @param string $language Stored language code or text.
     * @return string
     */
    private function worship_language_label($language) {
        $language = trim((string) $language);
        if ($language === '') {
            return '';
        }
        if (!preg_match('/^[a-z]{2,3}$/i', $language)) {
            return $language;
        }
        $primary = strtolower($language);
        $labels = $this->worship_language_labels();
        if (isset($labels[$primary]) && $labels[$primary] !== '') {
            return $labels[$primary];
        }
        if (class_exists('Locale')) {
            $label = Locale::getDisplayLanguage($primary, 'en');
            if (is_string($label) && trim($label) !== '' && strcasecmp($label, $language) !== 0) {
                return trim($label);
            }
        }
        return strtoupper($language);
    }

    /**
     * Language-choice names keyed by primary code, built once per request.
     *
     * @return array<string,string>
     */
    private function worship_language_labels() {
        static $labels = null;
        if (null !== $labels) {
            return $labels;
        }
        $labels = array();
        $choices = function_exists('iarf_cal_event_language_choices') ? iarf_cal_event_language_choices() : null;
        if (is_array($choices) && !empty($choices['languages']) && is_array($choices['languages'])) {
            foreach ($choices['languages'] as $choice) {
                if (!is_array($choice)) {
                    continue;
                }
                $code = isset($choice['code']) && is_scalar($choice['code']) ? trim((string) $choice['code']) : '';
                $name = isset($choice['name']) && is_scalar($choice['name']) ? trim((string) $choice['name']) : '';
                if ($code === '' || $name === '') {
                    continue;
                }
                $primary = strtolower((string) preg_replace('/[-_].*$/', '', $code));
                if ($primary !== '' && !isset($labels[$primary])) {
                    $labels[$primary] = $name;
                }
            }
        }
        return $labels;
    }

    /**
     * Human label for one worship country, falling back to the stored value.
     *
     * A projected country name wins, then the worship source's name for the
     * code, then the intl extension; ISO codes with no known name stay as stored.
     *
     * @param array<string,mixed> $link    Public link projection.
     * @param string              $country Stored country code or text.
     * @return string
     */
    private function worship_country_label($link, $country) {
        $country = trim((string) $country);
        if ($country === '') {
            return '';
        }
        $name = $this->first_public_text(is_array($link) ? $link : array(), array('country_name'));
        if ($name !== '') {
            return $name;
        }
        $code = strtoupper($country);
        if (!preg_match('/^[A-Z]{2}$/', $code)) {
            return $country;
        }
        $source = IARF_Cal_Worship_Catalogue::source();
        $name = null === $source ? '' : trim((string) $source->country_name($code));
        if ($name !== '') {
            return $name;
        }
        if (class_exists('Locale')) {
            $label = Locale::getDisplayRegion('-' . $code, 'en');
            if (is_string($label) && trim($label) !== '' && strcasecmp($label, $code) !== 0) {
                return trim($label);
            }
        }
        return $code;
    }

    /**
     * First non-empty scalar text field from a public link projection.
     *
     * @param array<string,mixed> $row  Link row.
     * @param array<int,string>   $keys Candidate fields.
     * @return string
     */
    private function first_public_text($row, $keys) {
        foreach ($keys as $key) {
            if (isset($row[$key]) && is_scalar($row[$key])) {
                $value = trim((string) $row[$key]);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        return '';
    }

    /**
     * First public http(s) URL from a link projection.
     *
     * @param array<string,mixed> $row  Link row.
     * @param array<int,string>   $keys Candidate fields.
     * @return string
     */
    private function first_public_url($row, $keys) {
        foreach ($keys as $key) {
            if (empty($row[$key]) || !is_string($row[$key])) {
                continue;
            }
            $url = esc_url_raw(trim($row[$key]));
            $scheme = wp_parse_url($url, PHP_URL_SCHEME);
            if ($url !== '' && in_array($scheme, array('http', 'https'), true)) {
                return $url;
            }
        }
        return '';
    }

    private function render_event_form() {
        include plugin_dir_path(dirname(__FILE__)) . 'includes/templates/event-form.php';
    }

    private function render_filter_modals() {
        ?>
        <div class="iarf-cal-modal" id="iarf-cal-organiser-filter-modal">
            <div class="iarf-cal-modal-content iarf-cal-filter-modal-content">
                <span class="iarf-cal-modal-close">&times;</span>
                <h2 class="iarf-cal-modal-title"><?php esc_html_e('Filter by Organiser', 'iarf-network'); ?></h2>
                <div class="iarf-cal-form-group">
                    <label><?php esc_html_e('Select organisers:', 'iarf-network'); ?></label>
                    <div class="iarf-cal-checkbox-group" id="iarf-cal-organiser-checkboxes">
                        <?php
                        $organisers = IARF_Cal_Database::get_organisers();
                        $current_type = '';
                        foreach ($organisers as $organiser) {
                            if ($organiser->organiser_type !== $current_type) {
                                if ($current_type !== '') {
                                    echo '</div>';
                                }
                                $type_label = !empty($organiser->organiser_type_name) ? $organiser->organiser_type_name : ucwords(str_replace(array('_', '-'), ' ', $organiser->organiser_type));
                                echo '<div class="iarf-cal-checkbox-section">';
                                echo '<h4>' . esc_html($type_label) . '</h4>';
                                $current_type = $organiser->organiser_type;
                            }
                            echo '<label class="iarf-cal-checkbox-item">';
                            echo '<input type="checkbox" name="organisers[]" value="' . esc_attr($organiser->organiser_name) . '">';
                            echo '<span>' . esc_html($organiser->organiser_name) . '</span>';
                            echo '</label>';
                        }
                        if ($current_type !== '') {
                            echo '</div>';
                        }
                        ?>
                    </div>
                </div>
                <div class="iarf-cal-form-actions">
                    <button type="button" class="iarf-cal-submit-btn" id="iarf-cal-apply-organiser-filter">
                        <span class="iarf-cal-icon iarf-cal-icon--filter" aria-hidden="true"></span> <?php esc_html_e('Apply Filter', 'iarf-network'); ?>
                    </button>
                    <button type="button" class="iarf-cal-cancel-btn"><?php esc_html_e('Cancel', 'iarf-network'); ?></button>
                </div>
            </div>
        </div>

        <div class="iarf-cal-modal" id="iarf-cal-category-filter-modal">
            <div class="iarf-cal-modal-content iarf-cal-filter-modal-content">
                <span class="iarf-cal-modal-close">&times;</span>
                <h2 class="iarf-cal-modal-title"><?php esc_html_e('Filter by Category', 'iarf-network'); ?></h2>
                <div class="iarf-cal-form-group">
                    <label><?php esc_html_e('Select categories:', 'iarf-network'); ?></label>
                    <div class="iarf-cal-checkbox-group" id="iarf-cal-category-checkboxes">
                        <?php
                        $categories = IARF_Cal_Database::get_categories();
                        foreach ($categories as $category) {
                            echo '<label class="iarf-cal-checkbox-item">';
                            echo '<input type="checkbox" name="categories[]" value="' . esc_attr($category->id) . '">';
                            echo '<span>' . esc_html($category->category_name) . '</span>';
                            echo '</label>';
                        }
                        ?>
                    </div>
                </div>
                <div class="iarf-cal-form-actions">
                    <button type="button" class="iarf-cal-submit-btn" id="iarf-cal-apply-category-filter">
                        <span class="iarf-cal-icon iarf-cal-icon--filter" aria-hidden="true"></span> <?php esc_html_e('Apply Filter', 'iarf-network'); ?>
                    </button>
                    <button type="button" class="iarf-cal-cancel-btn"><?php esc_html_e('Cancel', 'iarf-network'); ?></button>
                </div>
            </div>
        </div>
        <?php
    }

    private function render_taxonomy_modal() {
        $types = IARF_Cal_Database::get_organiser_types();
        ?>
        <div class="iarf-cal-modal" id="iarf-cal-taxonomy-modal">
            <div class="iarf-cal-modal-content iarf-cal-taxonomy-modal-content">
                <span class="iarf-cal-modal-close">&times;</span>
                <div class="iarf-cal-taxonomy-modal-header">
                    <h2 class="iarf-cal-modal-title"><?php esc_html_e('Manage Categories & Organisers', 'iarf-network'); ?></h2>
                </div>

                <div class="iarf-cal-tabs" role="tablist">
                    <button type="button" class="iarf-cal-tab active" data-tab="categories" role="tab" aria-selected="true">
                        <span class="iarf-cal-icon iarf-cal-icon--tags" aria-hidden="true"></span> <?php esc_html_e('Categories', 'iarf-network'); ?>
                    </button>
                    <button type="button" class="iarf-cal-tab" data-tab="organisers" role="tab" aria-selected="false">
                        <span class="iarf-cal-icon iarf-cal-icon--users" aria-hidden="true"></span> <?php esc_html_e('Organisers', 'iarf-network'); ?>
                    </button>
                </div>

                <div class="iarf-cal-tab-content active" id="iarf-cal-categories-tab" role="tabpanel">
                    <div class="iarf-cal-taxonomy-panel-header">
                        <h3><?php esc_html_e('Event Categories', 'iarf-network'); ?></h3>
                    </div>
                    <div class="iarf-cal-taxonomy-list" id="iarf-cal-categories-list"></div>
                    <div class="iarf-cal-add-taxonomy-form">
                        <input type="text" id="iarf-cal-new-category" placeholder="<?php esc_attr_e('New category name', 'iarf-network'); ?>">
                        <button type="button" class="iarf-cal-add-taxonomy-btn" data-type="category">
                            <span class="iarf-cal-icon iarf-cal-icon--plus" aria-hidden="true"></span> <?php esc_html_e('Add Category', 'iarf-network'); ?>
                        </button>
                    </div>
                </div>

                <div class="iarf-cal-tab-content" id="iarf-cal-organisers-tab" role="tabpanel">
                    <div class="iarf-cal-taxonomy-panel-header">
                        <h3><?php esc_html_e('Event Organisers', 'iarf-network'); ?></h3>
                    </div>
                    <div class="iarf-cal-taxonomy-list" id="iarf-cal-organisers-list"></div>
                    <div class="iarf-cal-add-taxonomy-form">
                        <?php if (empty($types)): ?>
                            <p><?php esc_html_e('Create an organiser type before adding organisers.', 'iarf-network'); ?></p>
                        <?php else: ?>
                            <select id="iarf-cal-new-organiser-type">
                                <?php foreach ($types as $type): ?>
                                    <option value="<?php echo esc_attr($type->slug); ?>"><?php echo esc_html($type->name); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input type="text" id="iarf-cal-new-organiser" placeholder="<?php esc_attr_e('New organiser name', 'iarf-network'); ?>">
                            <button type="button" class="iarf-cal-add-taxonomy-btn" data-type="organiser">
                                <span class="iarf-cal-icon iarf-cal-icon--plus" aria-hidden="true"></span> <?php esc_html_e('Add Organiser', 'iarf-network'); ?>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    private function render_subscribe_modal() {
        ?>
        <div class="iarf-cal-modal" id="iarf-cal-subscribe-modal">
            <div class="iarf-cal-modal-content">
                <span class="iarf-cal-modal-close">&times;</span>
                <h2 class="iarf-cal-modal-title"><?php esc_html_e('Subscribe to Event Notifications', 'iarf-network'); ?></h2>
                <form id="iarf-cal-subscribe-form">
                    <p><?php esc_html_e('Select event categories or organisers you would like to receive notifications for. New events will be sent to your email address.', 'iarf-network'); ?></p>
                    <div class="iarf-cal-form-notice">
                        <span class="iarf-cal-icon iarf-cal-icon--info-circle" aria-hidden="true"></span>
                        <span><?php esc_html_e('To change your choices later, subscribe again here: the new choices replace the old ones. Each email also has a link to stop them.', 'iarf-network'); ?></span>
                    </div>

                    <?php if (is_user_logged_in()):
                        $current_user = wp_get_current_user();
                        ?>
                        <div class="iarf-cal-form-group">
                            <label><?php esc_html_e('Your Email Address', 'iarf-network'); ?></label>
                            <input type="email" value="<?php echo esc_attr($current_user->user_email); ?>" disabled>
                            <small><?php esc_html_e('You are logged in. Notifications will be sent to your registered email.', 'iarf-network'); ?></small>
                        </div>
                    <?php endif; ?>

                    <div class="iarf-cal-form-group">
                        <div class="iarf-cal-collapsible-header" role="button" aria-expanded="false" tabindex="0">
                            <label><?php esc_html_e('Event Categories', 'iarf-network'); ?></label>
                            <span class="iarf-cal-toggle-collapse-icon"></span>
                        </div>
                        <div class="iarf-cal-collapsible-content" style="display: none;">
                            <div class="iarf-cal-select-all-actions">
                                <button type="button" class="iarf-cal-link-btn iarf-cal-select-all" data-target="#iarf-cal-subscribe-category-checkboxes"><?php esc_html_e('Select All', 'iarf-network'); ?></button> |
                                <button type="button" class="iarf-cal-link-btn iarf-cal-deselect-all" data-target="#iarf-cal-subscribe-category-checkboxes"><?php esc_html_e('Deselect All', 'iarf-network'); ?></button>
                            </div>
                            <div class="iarf-cal-checkbox-group" id="iarf-cal-subscribe-category-checkboxes">
                                <?php
                                $categories = IARF_Cal_Database::get_categories();
                                foreach ($categories as $category) {
                                    echo '<label class="iarf-cal-checkbox-item">';
                                    echo '<input type="checkbox" name="subscribe_categories[]" value="' . esc_attr($category->id) . '" checked>';
                                    echo '<span>' . esc_html($category->category_name) . '</span>';
                                    echo '</label>';
                                }
                                ?>
                            </div>
                        </div>
                    </div>

                    <div class="iarf-cal-form-group">
                        <div class="iarf-cal-collapsible-header" role="button" aria-expanded="false" tabindex="0">
                            <label><?php esc_html_e('Event Organisers', 'iarf-network'); ?></label>
                            <span class="iarf-cal-toggle-collapse-icon"></span>
                        </div>
                        <div class="iarf-cal-collapsible-content" style="display: none;">
                             <div class="iarf-cal-select-all-actions">
                                <button type="button" class="iarf-cal-link-btn iarf-cal-select-all" data-target="#iarf-cal-subscribe-organiser-checkboxes"><?php esc_html_e('Select All', 'iarf-network'); ?></button> |
                                <button type="button" class="iarf-cal-link-btn iarf-cal-deselect-all" data-target="#iarf-cal-subscribe-organiser-checkboxes"><?php esc_html_e('Deselect All', 'iarf-network'); ?></button>
                            </div>
                            <div class="iarf-cal-checkbox-group" id="iarf-cal-subscribe-organiser-checkboxes">
                                <?php
                                $organisers = IARF_Cal_Database::get_organisers();
                                foreach ($organisers as $organiser) {
                                    echo '<label class="iarf-cal-checkbox-item">';
                                    echo '<input type="checkbox" name="subscribe_organisers[]" value="' . esc_attr($organiser->organiser_name) . '" checked>';
                                    echo '<span>' . esc_html($organiser->organiser_name) . '</span>';
                                    echo '</label>';
                                }
                                ?>
                            </div>
                        </div>
                    </div>

                    <div class="iarf-cal-form-group">
                        <label for="iarf-cal-subscribe-timezone"><?php esc_html_e('Notification Timezone', 'iarf-network'); ?></label>
                        <select id="iarf-cal-subscribe-timezone" name="timezone">
                            <option value="browser_detected" selected><?php esc_html_e('My Local Time (Detected)', 'iarf-network'); ?></option>
                            <option value="UTC">UTC</option>
                            <option value="event_local"><?php esc_html_e('Event Local Time', 'iarf-network'); ?></option>
                            <optgroup label="<?php esc_attr_e('All Timezones', 'iarf-network'); ?>">
                            <?php
                            $timezones = DateTimeZone::listIdentifiers();
                            foreach ($timezones as $timezone) {
                                if ($timezone === 'UTC') continue;
                                echo '<option value="' . esc_attr($timezone) . '">' . esc_html(str_replace('_', ' ', $timezone)) . '</option>';
                            }
                            ?>
                            </optgroup>
                        </select>
                        <small><?php
                        esc_html_e( 'Select the timezone for event date/time in your email notifications.', 'iarf-network' );
                        echo ' ';
                        /* translators: %s: the visitor's detected time zone, in bold. */
                        printf( esc_html__( 'Your detected timezone is %s.', 'iarf-network' ), '<strong id="iarf-cal-detected-timezone-info">...</strong>' );
                        ?></small>
                    </div>

                    <div class="iarf-cal-form-actions">
                        <button type="submit" class="iarf-cal-submit-btn" id="iarf-cal-submit-subscription">
                            <span class="iarf-cal-icon iarf-cal-icon--envelope" aria-hidden="true"></span> <?php esc_html_e('Subscribe', 'iarf-network'); ?>
                        </button>
                        <button type="button" class="iarf-cal-action-btn" id="iarf-cal-get-subscribe-link-btn" title="<?php esc_attr_e('Copy link to this form', 'iarf-network'); ?>">
                            <span class="iarf-cal-icon iarf-cal-icon--link" aria-hidden="true"></span> <?php esc_html_e('Share subscribe link', 'iarf-network'); ?>
                        </button>
                        <button type="button" class="iarf-cal-cancel-btn"><?php esc_html_e('Cancel', 'iarf-network'); ?></button>
                    </div>
                </form>
            </div>
        </div>
        <?php
    }

    private function render_reminders_modal() {
        ?>
        <div class="iarf-cal-modal" id="iarf-cal-reminders-modal">
            <div class="iarf-cal-modal-content">
                <span class="iarf-cal-modal-close">&times;</span>
                <h2 class="iarf-cal-modal-title"><?php esc_html_e('Set Event Reminders', 'iarf-network'); ?></h2>
                <form id="iarf-cal-reminders-form">
                    <p><?php esc_html_e('Select event categories or organisers to be automatically notified before an event starts.', 'iarf-network'); ?></p>

                    <?php if (!is_user_logged_in()): ?>
                        <div class="iarf-cal-form-group">
                            <label for="iarf-cal-reminders-email"><?php esc_html_e('Your Email Address *', 'iarf-network'); ?></label>
                            <input type="email" id="iarf-cal-reminders-email" name="email" required>
                        </div>
                    <?php else:
                        $current_user = wp_get_current_user();
                        ?>
                        <div class="iarf-cal-form-group">
                            <label><?php esc_html_e('Your Email Address', 'iarf-network'); ?></label>
                            <input type="email" value="<?php echo esc_attr($current_user->user_email); ?>" disabled>
                            <small><?php esc_html_e('You are logged in. Reminders will be sent to your registered email.', 'iarf-network'); ?></small>
                        </div>
                    <?php endif; ?>

                    <div class="iarf-cal-form-group">
                        <div class="iarf-cal-collapsible-header" role="button" aria-expanded="false" tabindex="0">
                            <label><?php esc_html_e('Event Categories', 'iarf-network'); ?></label>
                             <span class="iarf-cal-toggle-collapse-icon"></span>
                        </div>
                        <div class="iarf-cal-collapsible-content" style="display: none;">
                            <div class="iarf-cal-select-all-actions">
                                <button type="button" class="iarf-cal-link-btn iarf-cal-select-all" data-target="#iarf-cal-reminders-category-checkboxes"><?php esc_html_e('Select All', 'iarf-network'); ?></button> |
                                <button type="button" class="iarf-cal-link-btn iarf-cal-deselect-all" data-target="#iarf-cal-reminders-category-checkboxes"><?php esc_html_e('Deselect All', 'iarf-network'); ?></button>
                            </div>
                            <div class="iarf-cal-checkbox-group" id="iarf-cal-reminders-category-checkboxes">
                                <?php
                                $categories = IARF_Cal_Database::get_categories();
                                foreach ($categories as $category) {
                                    echo '<label class="iarf-cal-checkbox-item">';
                                    echo '<input type="checkbox" name="reminders_categories[]" value="' . esc_attr($category->id) . '" checked>';
                                    echo '<span>' . esc_html($category->category_name) . '</span>';
                                    echo '</label>';
                                }
                                ?>
                            </div>
                        </div>
                    </div>

                    <div class="iarf-cal-form-group">
                         <div class="iarf-cal-collapsible-header" role="button" aria-expanded="false" tabindex="0">
                            <label><?php esc_html_e('Event Organisers', 'iarf-network'); ?></label>
                            <span class="iarf-cal-toggle-collapse-icon"></span>
                        </div>
                        <div class="iarf-cal-collapsible-content" style="display: none;">
                            <div class="iarf-cal-select-all-actions">
                                <button type="button" class="iarf-cal-link-btn iarf-cal-select-all" data-target="#iarf-cal-reminders-organiser-checkboxes"><?php esc_html_e('Select All', 'iarf-network'); ?></button> |
                                <button type="button" class="iarf-cal-link-btn iarf-cal-deselect-all" data-target="#iarf-cal-reminders-organiser-checkboxes"><?php esc_html_e('Deselect All', 'iarf-network'); ?></button>
                            </div>
                            <div class="iarf-cal-checkbox-group" id="iarf-cal-reminders-organiser-checkboxes">
                                <?php
                                $organisers = IARF_Cal_Database::get_organisers();
                                foreach ($organisers as $organiser) {
                                    echo '<label class="iarf-cal-checkbox-item">';
                                    echo '<input type="checkbox" name="reminders_organisers[]" value="' . esc_attr($organiser->organiser_name) . '" checked>';
                                    echo '<span>' . esc_html($organiser->organiser_name) . '</span>';
                                    echo '</label>';
                                }
                                ?>
                            </div>
                        </div>
                    </div>

                    <div class="iarf-cal-form-group">
                        <label for="iarf-cal-reminders-before"><?php esc_html_e('Notify me:', 'iarf-network'); ?></label>
                        <select id="iarf-cal-reminders-before" name="remind_before">
                            <option value="60"><?php esc_html_e('1 hour before', 'iarf-network'); ?></option>
                            <option value="1440" selected><?php esc_html_e('1 day before', 'iarf-network'); ?></option>
                            <option value="10080"><?php esc_html_e('1 week before', 'iarf-network'); ?></option>
                        </select>
                    </div>

                    <div class="iarf-cal-form-actions">
                        <button type="submit" class="iarf-cal-submit-btn" id="iarf-cal-submit-reminders">
                            <span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span> <?php esc_html_e('Set Reminders', 'iarf-network'); ?>
                        </button>
                        <button type="button" class="iarf-cal-cancel-btn"><?php esc_html_e('Cancel', 'iarf-network'); ?></button>
                    </div>
                </form>
            </div>
        </div>
        <?php
    }

    /** The zone a ribbon's dates are shown in: the event's own zone, or UTC when the event has no zone PHP knows. */
    private function ribbon_zone($event) {
        try {
            return new DateTimeZone(!empty($event->event_timezone) ? $event->event_timezone : 'UTC');
        } catch (Exception $e) {
            return new DateTimeZone('UTC');
        }
    }

    private function render_ribbon_view($atts) {
        $args = array(
            'status' => 'approved',
            'upcoming' => true,
            'limit' => 10,
            'orderby' => 'start_date',
            'order' => 'ASC',
            'organiser_type' => !empty($atts['organiser_type']) ? $atts['organiser_type'] : '',
            'categories' => '' !== (string) $atts['category'] ? array((int) $atts['category']) : array(),
            'organisers' => '' !== (string) $atts['organiser'] ? array((string) $atts['organiser']) : array(),
            'working_group' => '' !== (string) $atts['working_group'] ? absint($atts['working_group']) : '',
            // The next event is the first one in date order, whichever event is highlighted.
            'prioritize_highlighted' => false,
            'requires_start_date' => true,
        );
        if (IARF_Cal_Worship_Query::PRESET_WORSHIP === $atts['preset']) {
            // As on the events list, the worship preset owns the categories and the audience.
            $worship = IARF_Cal_Worship_Query::collection_args(array());
            if (is_wp_error($worship)) {
                return '';
            }
            foreach (array('categories', 'categories_exclude', 'worship_link_sql', 'public_only', 'requires_start_date', 'single_events_only') as $key) {
                $args[$key] = $worship[$key];
            }
        } elseif (IARF_Cal_Worship_Query::PRESET_GENERAL === $atts['preset']) {
            $args['categories_exclude'] = IARF_Cal_Worship_Query::general_exclusion();
        }

        $events = IARF_Cal_Database::get_events_with_categories($args);

        if (empty($events)) {
            return '';
        }

        $event = null;
        foreach ($events as $candidate_event) {
            if (!empty($candidate_event->start_date)) {
                $event = IARF_Cal_Helpers::prepare_event_for_display($candidate_event);
                break;
            }
        }

        if (!$event) {
            return '';
        }

        $event_url = IARF_Cal_Helpers::get_event_url($event);
        $zone = $this->ribbon_zone($event);

        $day_content = '';
        $month_content = '';
        $is_wide = false;

        // The days are the days in the event's zone: an all-day event is stored as its local midnight, in UTC.
        $start_date = (new DateTime($event->start_date, new DateTimeZone('UTC')))->setTimezone($zone);
        $end_date = ($event->end_date && $event->end_date !== $event->start_date) ? (new DateTime($event->end_date, new DateTimeZone('UTC')))->setTimezone($zone) : null;

        if ($event->event_type === 'parent' && !empty($event->sessions)) {
            $dated_sessions = array_filter($event->sessions, function($s) {
                return !empty($s->start_date);
            });
            $session_dates = array_map(function($s) use ($zone) {
                return (new DateTime($s->start_date, new DateTimeZone('UTC')))->setTimezone($zone);
            }, $dated_sessions);

            $unique_days = array();
            foreach ($session_dates as $date) {
                $unique_days[$date->format('Y-m-d')] = $date;
            }

            if (count($unique_days) > 1) {
                $first_session_date = reset($session_dates);
                $last_session_date = end($session_dates);
                /* translators: 1: first day of the month, 2: last day of the month. */
                $day_content = sprintf(__('%1$s and %2$s', 'iarf-network'), $first_session_date->format('d'), $last_session_date->format('d'));
                $month_content = wp_date('M', $first_session_date->getTimestamp(), $first_session_date->getTimezone());
                if ($first_session_date->format('Y-m') !== $last_session_date->format('Y-m')) {
                    $month_content .= ' - ' . wp_date('M', $last_session_date->getTimestamp(), $last_session_date->getTimezone());
                }
                $is_wide = true;
            } else {
                $day_content = $start_date->format('d');
                $month_content = wp_date('M', $start_date->getTimestamp(), $start_date->getTimezone());
            }
        } elseif ($end_date && $start_date->format('Y-m-d') !== $end_date->format('Y-m-d')) {
            /* translators: 1: first day of the month, 2: last day of the month. */
            $day_content = sprintf(__('%1$s to %2$s', 'iarf-network'), $start_date->format('d'), $end_date->format('d'));
            $month_content = wp_date('M', $start_date->getTimestamp(), $start_date->getTimezone());
            if ($start_date->format('Y-m') !== $end_date->format('Y-m')) {
                $month_content .= ' - ' . wp_date('M', $end_date->getTimestamp(), $end_date->getTimezone());
            }
            $is_wide = true;
        } else {
            $day_content = $start_date->format('d');
            $month_content = wp_date('M', $start_date->getTimestamp(), $start_date->getTimezone());
        }

        ob_start();
        ?>
        <div class="iarf-cal-ribbon-wrapper iarf-cal-root iarf-plugin iarf-plugin--calendar"
             data-iarf-product="calendar"
             data-iarf-appearance="v1"
             data-iarf-plugin="calendar"
             data-iarf-product-kind="php-scss">
            <?php if (!empty($atts['before_text'])): ?>
                <p class="iarf-cal-ribbon-before-text"><?php echo esc_html($atts['before_text']); ?></p>
            <?php endif; ?>
            <a href="<?php echo esc_url($event_url); ?>" class="iarf-cal-ribbon-link">
                <div class="iarf-cal-ribbon">
                    <div class="iarf-cal-ribbon-date <?php if ($is_wide) echo 'wide'; ?>">
                        <span class="day"><?php echo esc_html($day_content); ?></span>
                        <span class="month"><?php echo esc_html($month_content); ?></span>
                    </div>
                    <div class="iarf-cal-ribbon-title">
                        <?php echo esc_html($event->title); ?>
                    </div>
                    <div class="iarf-cal-ribbon-arrow">
                        <span class="iarf-cal-icon iarf-cal-icon--chevron-right" aria-hidden="true"></span>
                    </div>
                </div>
            </a>
        </div>
        <?php
        return ob_get_clean();
    }
}
