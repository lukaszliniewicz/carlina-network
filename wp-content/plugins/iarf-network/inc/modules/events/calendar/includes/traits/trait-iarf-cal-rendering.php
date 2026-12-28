<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__, 5 ) . '/notifications/calendar-time.php';

/** legacy shortcode and event HTML rendering. */
trait IARF_Cal_Rendering_Trait {

    public static function render_event_details($event) {
        // Dates are stored in UTC. We will output them as such,
        // and the JS timezone widget will handle display formatting.
        $has_start_date = !empty($event->start_date);
        $start_datetime_utc = $has_start_date ? new DateTime($event->start_date, new DateTimeZone('UTC')) : null;
        $end_datetime_utc = null;
        if ($has_start_date && $event->end_date && $event->end_date !== $event->start_date) {
            $end_datetime_utc = new DateTime($event->end_date, new DateTimeZone('UTC'));
        }
        $event_all_day = self::is_all_day_event($event);
        $start_display_datetime = null;
        if ($start_datetime_utc) {
            $start_display_datetime = $event_all_day ? self::get_event_local_datetime($event->start_date, $event->event_timezone ?? 'UTC') : clone $start_datetime_utc;
        }
        $end_display_datetime = null;
        if ($end_datetime_utc) {
            $end_display_datetime = $event_all_day ? self::get_event_local_datetime($event->end_date, $event->event_timezone ?? 'UTC') : clone $end_datetime_utc;
        }

        $default_page_id = get_option('iarf_cal_default_page', 0);
        $events_page_url = $default_page_id ? get_permalink($default_page_id) : '';
        $image_position = self::normalize_image_position($event->image_position ?? '');
        $image_position_y = self::get_image_position_y($image_position);
        $organiser_names = IARF_Cal_Database::get_event_organisers($event);
        // Escaped by the helper; empty when the text matches the page language.
        $text_lang_attribute = iarf_cal_text_language_attribute($event);
        $cover_detail_items = array();
        $has_sessions = !empty($event->sessions) && is_array($event->sessions);
        $is_recurring_occurrence = !empty($event->recurrence_id) && !empty($event->recurrence_type);
        $show_cover_date_ribbon = !$has_sessions && !$is_recurring_occurrence && $start_display_datetime;
        $cover_date_ribbon = $show_cover_date_ribbon ? self::format_cover_date_ribbon($start_display_datetime, $end_display_datetime, $event_all_day) : null;
        $hero_wrapper_classes = array('iarf-cal-detail-hero-wrapper');
        if ($cover_date_ribbon) {
            $hero_wrapper_classes[] = 'has-date-ribbon';
        }
        if (!empty($cover_date_ribbon['is_range'])) {
            $hero_wrapper_classes[] = 'has-date-range-ribbon';
        }

        if (!empty($organiser_names)) {
            $organiser_value_html = '<span class="iarf-cal-cover-organiser-list">';
            foreach ($organiser_names as $organiser_name) {
                $organiser_value_html .= '<span class="iarf-cal-cover-organiser">' . esc_html($organiser_name) . '</span>';
            }
            $organiser_value_html .= '</span>';
            $cover_detail_items[] = array(
                'label' => count($organiser_names) > 1 ? __('Organisers', 'iarf-network') : __('Organiser', 'iarf-network'),
                'value_html' => $organiser_value_html,
                'class' => 'iarf-cal-cover-detail-organisers',
            );
        }

        if (!empty($event->country)) {
            $cover_detail_items[] = array(
                'label' => __('Country', 'iarf-network'),
                'value_html' => esc_html($event->country),
                'class' => '',
            );
        }

        if (!empty($event->location_type)) {
            $cover_detail_items[] = array(
                'label' => __('Type', 'iarf-network'),
                'value_html' => esc_html(ucfirst($event->location_type)),
                'class' => '',
            );
        }

        if (!empty($event->category_name)) {
            $cover_detail_items[] = array(
                'label' => __('Category', 'iarf-network'),
                'value_html' => esc_html($event->category_name),
                'class' => '',
            );
        }

        if (!empty($event->contact_person) && empty($event->contact_is_bp_user)) {
            $cover_detail_items[] = array(
                'label' => __('Contact', 'iarf-network'),
                'value_html' => esc_html($event->contact_person),
                'class' => '',
            );
        }

        if (!empty($event->working_group_id) && function_exists('groups_get_group')) {
            $group = groups_get_group(array('group_id' => $event->working_group_id));
            if ($group && !empty($group->name)) {
                $cover_detail_items[] = array(
                    'label' => __('Group', 'iarf-network'),
                    'value_html' => esc_html($group->name) . ' <span class="iarf-cal-cover-detail-private">' . esc_html__( '(Private)', 'iarf-network' ) . '</span>',
                    'class' => '',
                );
            }
        }
        ?>
        <div class="iarf-cal-event-details"
             data-event-id="<?php echo esc_attr($event->id); ?>"
             data-start-date-utc="<?php echo $start_datetime_utc ? esc_attr($start_datetime_utc->format('Y-m-d H:i:s')) : ''; ?>"
             data-end-date-utc="<?php echo $end_datetime_utc ? esc_attr($end_datetime_utc->format('Y-m-d H:i:s')) : ''; ?>"
             data-event-timezone="<?php echo esc_attr($event->event_timezone); ?>"
             data-all-day="<?php echo $event_all_day ? '1' : '0'; ?>"
             data-event-json='<?php echo esc_attr(json_encode($event)); ?>'>

            <div class="iarf-cal-detail-header-actions">
                <?php if ($events_page_url): ?>
                <div class="iarf-cal-detail-buttons-row">
                    <a href="<?php echo esc_url($events_page_url); ?>" class="iarf-cal-action-btn iarf-cal-all-events-btn">
                        <span class="iarf-cal-icon iarf-cal-icon--arrow-left" aria-hidden="true"></span> <?php echo esc_html__( 'All Events', 'iarf-network' ); ?>
                    </a>
                </div>
                <?php endif; ?>
                <div class="iarf-cal-timezone-widget-area">
                    <?php $time_options = get_option('iarf_cal_design_time_options', array('dropdown', 'local', 'utc')); ?>
                    <div class="iarf-cal-timezone-info" style="display: none;">
                        <span class="iarf-cal-icon iarf-cal-icon--info-circle" aria-hidden="true"></span>
                        <p id="iarf-cal-tz-infotext">
                            <?php printf( /* translators: %s: the zone the page shows the times in; the page's script fills it in. */ esc_html__( 'Displaying times in %s.', 'iarf-network' ), '<strong class="iarf-cal-tz-current-name-info">...</strong>' ); ?>
                            <?php printf( /* translators: 1: a link to the event's own time zone; 2: a link to choose any other time zone. */ esc_html__( 'You can view this event in %1$s or %2$s.', 'iarf-network' ), '<a href="#" class="iarf-cal-tz-switch-link iarf-cal-link-btn" data-tz-switch-to="event_local">' . esc_html__( 'its local time', 'iarf-network' ) . '</a>', '<a href="#" class="iarf-cal-open-tz-modal iarf-cal-link-btn">' . esc_html__( 'choose any timezone', 'iarf-network' ) . '</a>' ); ?>
                        </p>
                        <button class="iarf-cal-timezone-info-close" title="<?php echo esc_attr__( 'Dismiss', 'iarf-network' ); ?>">&times;</button>
                    </div>
                    <div class="iarf-cal-timezone-widget">
                        <?php if (in_array('utc', $time_options)): ?>
                        <button class="iarf-cal-timezone-btn iarf-cal-tz-utc" title="<?php echo esc_attr__( 'Show in UTC', 'iarf-network' ); ?>">UTC</button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="<?php echo esc_attr(implode(' ', $hero_wrapper_classes)); ?>" data-image-position="<?php echo esc_attr($image_position); ?>" data-image-position-y="<?php echo esc_attr($image_position_y); ?>">
                <div class="iarf-cal-detail-hero">
                    <?php if ($event->image_url): ?>
                        <?php
                        $detail_hero_image = self::render_event_image_markup($event, 'hero', 'iarf-cal-detail-hero-image', 'eager');
                        echo str_replace('<img ', '<img fetchpriority="high" style="object-position: ' . esc_attr($image_position) . ';" ', $detail_hero_image);
                        ?>
                        <?php if (is_user_logged_in() && (IARF_Cal_Database::current_user_can_moderate_events() || (int) $event->created_by === get_current_user_id())): ?>
                            <div class="iarf-cal-cover-position-controls" aria-label="<?php echo esc_attr__( 'Cover image position controls', 'iarf-network' ); ?>">
                                <button type="button" class="iarf-cal-cover-reposition-btn" title="<?php echo esc_attr__( 'Reposition cover image', 'iarf-network' ); ?>">
                                    <span class="iarf-cal-icon iarf-cal-icon--arrows-alt-v" aria-hidden="true"></span> <?php echo esc_html__( 'Reposition Cover', 'iarf-network' ); ?>
                                </button>
                                <div class="iarf-cal-cover-position-actions" hidden>
                                    <button type="button" class="iarf-cal-cover-position-save"><?php echo esc_html__( 'Save', 'iarf-network' ); ?></button>
                                    <button type="button" class="iarf-cal-cover-position-cancel"><?php echo esc_html__( 'Cancel', 'iarf-network' ); ?></button>
                                    <span class="iarf-cal-cover-position-instruction"><?php echo esc_html__( 'Drag image to reposition', 'iarf-network' ); ?></span>
                                </div>
                            </div>
                        <?php endif; ?>
                    <?php else: ?>
                        <div class="iarf-cal-detail-hero-image no-image"></div>
                    <?php endif; ?>
                    <?php if (!empty($cover_detail_items)): ?>
                        <div class="iarf-cal-detail-hero-cover-details" aria-label="<?php echo esc_attr__( 'Event details', 'iarf-network' ); ?>">
                            <?php foreach ($cover_detail_items as $detail_item): ?>
                                <div class="iarf-cal-cover-detail-item <?php echo esc_attr($detail_item['class']); ?>">
                                    <span class="iarf-cal-cover-detail-label"><?php echo esc_html($detail_item['label']); ?></span>
                                    <span class="iarf-cal-cover-detail-value"><?php echo $detail_item['value_html']; ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($cover_date_ribbon): ?>
                        <div class="iarf-cal-cover-date-ribbon <?php echo !empty($cover_date_ribbon['is_range']) ? 'is-range' : ''; ?> <?php echo !empty($cover_date_ribbon['all_day']) ? 'is-all-day' : ''; ?>" aria-label="<?php echo $event_all_day ? esc_attr__( 'Event date', 'iarf-network' ) : esc_attr__( 'Event date and time', 'iarf-network' ); ?>">
                            <span class="date-day"><?php echo esc_html($cover_date_ribbon['day']); ?></span>
                            <span class="date-month"><?php echo esc_html($cover_date_ribbon['month']); ?></span>
                            <?php if (!empty($cover_date_ribbon['time'])): ?>
                                <span class="date-time"><?php echo esc_html($cover_date_ribbon['time']); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($cover_date_ribbon['timezone'])): ?>
                                <span class="date-zone"><?php echo esc_html($cover_date_ribbon['timezone']); ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <div class="iarf-cal-detail-hero-actions">
                        <?php if (is_user_logged_in()): ?>
                        <button class="iarf-cal-notification-btn iarf-cal-action-btn" data-event-id="<?php echo esc_attr($event->id); ?>" title="<?php echo esc_attr__( 'Set notification', 'iarf-network' ); ?>">
                            <span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span><span class="iarf-cal-btn-text"> <?php echo esc_html__( 'Notify', 'iarf-network' ); ?></span>
                        </button>
                        <?php else: // Reminders are for members: a visitor is asked to sign in, not for an address. ?>
                        <a class="iarf-cal-action-btn" href="<?php echo esc_url(wp_login_url(IARF_Cal_Helpers::get_event_url($event))); ?>">
                            <span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span><span class="iarf-cal-btn-text"> <?php echo esc_html__( 'Sign in to get reminders', 'iarf-network' ); ?></span>
                        </a>
                        <?php endif; ?>
                        <button class="iarf-cal-share-btn iarf-cal-action-btn" data-event-id="<?php echo esc_attr($event->id); ?>" title="<?php echo esc_attr__( 'Share or Save Event', 'iarf-network' ); ?>">
                            <span class="iarf-cal-icon iarf-cal-icon--share" aria-hidden="true"></span><span class="iarf-cal-btn-text"> <?php echo esc_html__( 'Share', 'iarf-network' ); ?></span>
                        </button>
                        <?php if (is_user_logged_in()): ?>
                            <?php
                            $saved_event_ids = array_values(array_unique(array_filter(array_map(
                                'absint',
                                (array) get_user_meta(get_current_user_id(), 'iarf_network_saved_calendar_events', true)
                            ))));
                            $is_saved_event = in_array((int) $event->id, $saved_event_ids, true);
                            ?>
                            <button
                                type="button"
                                class="iarf-cal-save-btn iarf-cal-action-btn <?php echo $is_saved_event ? 'is-saved' : ''; ?>"
                                data-event-id="<?php echo esc_attr($event->id); ?>"
                                aria-pressed="<?php echo $is_saved_event ? 'true' : 'false'; ?>"
                                title="<?php echo $is_saved_event ? esc_attr__( 'Saved to My Calendar', 'iarf-network' ) : esc_attr__( 'Save to My Calendar', 'iarf-network' ); ?>"
                            >
                                <span class="iarf-cal-icon iarf-cal-icon--bookmark" aria-hidden="true"></span>
                                <span class="iarf-cal-save-label"><?php echo $is_saved_event ? esc_html__( 'Saved', 'iarf-network' ) : esc_html__( 'Save', 'iarf-network' ); ?></span>
                            </button>
                        <?php endif; ?>
                        <?php
                        $has_reg = !empty($event->requires_registration) && !empty($event->registration_link);
                        $has_course = !empty($event->course_link);
                        if ($has_reg || $has_course):
                            $reg_url = $has_reg ? $event->registration_link : $event->course_link;
                            $btn_text = ' ' . __( 'Register', 'iarf-network' );
                            $btn_icon = 'pencil-alt';
                            if (!empty($event->is_enrolled)) {
                                $btn_text = ' ' . __( 'Go to Course', 'iarf-network' );
                                $btn_icon = 'graduation-cap';
                                $reg_url = !empty($event->course_link) ? $event->course_link : $reg_url;
                            }
                            $primary_action_url = $reg_url;
                        ?>
                            <a href="<?php echo esc_url($reg_url); ?>" target="_blank" rel="noopener" class="iarf-cal-action-btn iarf-cal-primary-btn" aria-label="<?php echo esc_attr(trim($btn_text)); ?>">
                                <span class="iarf-cal-icon iarf-cal-icon--<?php echo esc_attr($btn_icon); ?>" aria-hidden="true"></span><span class="iarf-cal-btn-text"><?php echo esc_html($btn_text); ?></span>
                            </a>
                        <?php elseif ((!empty($event->online_link) || !empty($event->join_requires_sign_in)) && in_array($event->location_type, ['online', 'hybrid'])): ?>
                            <button class="iarf-cal-zoom-btn iarf-cal-action-btn iarf-cal-primary-btn"
                                    data-online-link="<?php echo esc_url($event->online_link); ?>" data-requires-sign-in="<?php echo !empty($event->join_requires_sign_in) ? 'true' : 'false'; ?>"
                                    data-course-link="<?php echo esc_url((string) ($event->course_link ?? '')); ?>"
                                    data-login-not-required="<?php echo $event->login_not_required == '1' ? 'true' : 'false'; ?>"
                                    data-event-id="<?php echo esc_attr($event->id); ?>"
                                    title="<?php echo esc_attr__( 'Join online session', 'iarf-network' ); ?>">
                                <span class="iarf-cal-icon iarf-cal-icon--video" aria-hidden="true"></span><span class="iarf-cal-btn-text"> <?php echo esc_html__( 'Join', 'iarf-network' ); ?></span>
                            </button>
                        <?php endif; ?>
                        <?php
                        if (isset($event->category_kind) && 'course' === $event->category_kind && !empty($event->course_link) && $primary_action_url !== $event->course_link):
                        ?>
                            <a href="<?php echo esc_url($event->course_link); ?>" target="_blank" rel="noopener" class="iarf-cal-action-btn iarf-cal-primary-btn" aria-label="<?php echo esc_attr__( 'Go to Course', 'iarf-network' ); ?>">
                                <span class="iarf-cal-btn-text"><?php echo esc_html__( 'Course', 'iarf-network' ); ?> </span><span class="iarf-cal-icon iarf-cal-icon--graduation-cap" aria-hidden="true"></span>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="iarf-cal-detail-intro">
                <h1 class="iarf-cal-detail-hero-title"<?php echo $text_lang_attribute; ?>><?php echo esc_html($event->title); ?></h1>
            </div>

            <div class="iarf-cal-detail-body-content">
                <?php if (is_user_logged_in() && IARF_Attendance_Replies::gathering_of_event($event)): // Filled in the browser, for the reader; attendanceBox() in attendance.js writes the same for the window. ?>
                    <div class="iarf-cal-detail-section iarf-cal-attendance" data-attendance-event="<?php echo esc_attr((string) $event->id); ?>" data-start="<?php echo esc_attr((string) $event->start_date); ?>" data-timezone="<?php echo esc_attr((string) $event->event_timezone); ?>" data-all-day="<?php echo $event_all_day ? '1' : '0'; ?>" hidden></div>
                <?php endif; ?>
                <div class="iarf-cal-detail-section">
                    <h3><?php echo esc_html__( 'Description', 'iarf-network' ); ?></h3>
                    <div class="iarf-cal-detail-description"<?php echo $text_lang_attribute; ?>>
                        <?php echo $event->description; ?>
                    </div>
                </div>

                <?php if (!$show_cover_date_ribbon): ?>
                    <div class="iarf-cal-detail-section">
                        <h3><?php echo $event_all_day ? esc_html__( 'Date', 'iarf-network' ) : esc_html__( 'Date & Time', 'iarf-network' ); ?></h3>
                        <?php if ($has_sessions): ?>
                        <div class="iarf-cal-sessions-info-box">
                            <div class="iarf-cal-form-notice">
                                <span class="iarf-cal-icon iarf-cal-icon--info-circle" aria-hidden="true"></span>
                                <span><?php echo esc_html__( 'To accommodate our members from different parts of the globe, this event will be repeated.', 'iarf-network' ); ?></span>
                            </div>
                            <ul class="iarf-cal-session-list">
                                <?php foreach ($event->sessions as $session):
                                    $session_all_day = self::is_all_day_event($session);
                                    $session_start_utc = !empty($session->start_date) ? new DateTime($session->start_date, new DateTimeZone('UTC')) : null;
                                    $session_end_utc = (!empty($session->start_date) && $session->end_date && $session->end_date !== $session->start_date) ? new DateTime($session->end_date, new DateTimeZone('UTC')) : null;
                                    $session_display_start = null;
                                    if ($session_start_utc) {
                                        $session_display_start = $session_all_day ? self::get_event_local_datetime($session->start_date, $session->event_timezone ?? 'UTC') : clone $session_start_utc;
                                    }
                                ?>
                                     <li class="iarf-cal-session-list-item<?php echo ($session->id == $event->id) ? ' current-session' : ''; ?>"
                                         data-start-date-utc="<?php echo $session_start_utc ? esc_attr($session_start_utc->format('Y-m-d H:i:s')) : ''; ?>"
                                         data-end-date-utc="<?php echo $session_end_utc ? esc_attr($session_end_utc->format('Y-m-d H:i:s')) : ''; ?>"
                                         data-event-timezone="<?php echo esc_attr($session->event_timezone); ?>"
                                         data-all-day="<?php echo $session_all_day ? '1' : '0'; ?>">
                                         <div class="iarf-cal-session-item-title"><?php echo esc_html($session->title); ?></div>
                                         <div class="iarf-cal-session-item-time">
                                             <span class="iarf-cal-icon iarf-cal-icon--clock" aria-hidden="true"></span>
                                             <span class="iarf-cal-formatted-session-date">
                                                 <?php
                                                 if (!$session_start_utc) {
                                                     echo esc_html__( 'TBA', 'iarf-network' );
                                                 } else {
                                                     echo $session_all_day ? esc_html(iarf_calendar_day_wording($session_display_start->format('Y-m-d'))) : esc_html(iarf_calendar_span_wording(DateTimeImmutable::createFromMutable($session_start_utc), null, new DateTimeZone('UTC')));
                                                 }
                                                 ?>
                                             </span>
                                         </div>
                                     </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php else: ?>
                        <p class="iarf-cal-formatted-date">
                            <?php
                            if (!$start_datetime_utc) {
                                echo esc_html__( 'TBA', 'iarf-network' );
                            } else {
                                echo $event_all_day ? esc_html(iarf_calendar_day_wording($start_display_datetime->format('Y-m-d'))) : esc_html(iarf_calendar_span_wording(DateTimeImmutable::createFromMutable($start_datetime_utc), null, new DateTimeZone('UTC')));
                            }
                            ?>
                        </p>
                        <?php if ($event->recurrence_id && $event->recurrence_type): ?>
                             <p class="iarf-cal-recurrence-notice"><span class="iarf-cal-icon iarf-cal-icon--sync" aria-hidden="true"></span> <?php echo esc_html__( 'This is a recurring event. Please check the calendar for all occurrences.', 'iarf-network' ); ?></p>
                        <?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($event->contributors) && is_array($event->contributors)): ?>
                <div class="iarf-cal-detail-section iarf-cal-contact-section">
                    <h3><?php esc_html_e('Instructors & Contributors', 'iarf-network'); ?></h3>
                    <div class="iarf-cal-contributor-profiles">
                    <?php foreach ($event->contributors as $contributor):
                        $contributor_name = sanitize_text_field($contributor['name'] ?? '');
                        if ($contributor_name === '') continue;
                    ?>
                        <div class="iarf-cal-contact-profile">
                            <?php if (!empty($contributor['photo_url'])): ?>
                                <div class="iarf-cal-contact-avatar"><img src="<?php echo esc_url($contributor['photo_url']); ?>" alt="<?php echo esc_attr($contributor_name); ?>" class="avatar avatar-150 photo"></div>
                            <?php endif; ?>
                            <div class="iarf-cal-contact-info">
                                <h4 class="iarf-cal-contact-name">
                                    <?php if (!empty($contributor['profile_url'])): ?><a href="<?php echo esc_url($contributor['profile_url']); ?>" target="_blank" rel="noopener"><?php echo esc_html($contributor_name); ?></a><?php else: echo esc_html($contributor_name); endif; ?>
                                </h4>
                                <?php if (!empty($contributor['role'])): ?><div class="iarf-cal-contributor-role"><?php echo esc_html(ucwords(str_replace('_', ' ', $contributor['role']))); ?></div><?php endif; ?>
                                <?php if (!empty($contributor['bio'])): ?><div class="iarf-cal-contact-bio"><?php echo wp_kses_post(wpautop($contributor['bio'])); ?></div><?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php
                $show_contact = false;
                $contact_name = '';
                $contact_avatar_html = '';
                $contact_bio_text = '';
                $contact_url = '';
                $contact_header = sprintf( /* translators: %s: the network's name. */ __( '%s Contact', 'iarf-network' ), iarf_network_name() );

                if (!empty($event->contact_is_bp_user) && !empty($event->contact_bp_url)) {
                    $show_contact = true;
                    $contact_name = $event->contact_display_name;
                    $contact_avatar_html = $event->contact_avatar;
                    $contact_bio_text = $event->contact_bio;
                    $contact_url = $event->contact_bp_url;
                    $contact_header = sprintf( /* translators: %s: the network's name. */ __( '%s Contact', 'iarf-network' ), iarf_network_name() );
                }

                if ($show_contact && !empty($contact_name)):
                ?>
                <div class="iarf-cal-detail-section iarf-cal-contact-section">
                    <h3><?php echo esc_html($contact_header); ?></h3>
                    <div class="iarf-cal-contact-profile">
                        <?php if (!empty($contact_avatar_html)): ?>
                            <div class="iarf-cal-contact-avatar">
                                <?php echo $contact_avatar_html; ?>
                            </div>
                        <?php endif; ?>
                        <div class="iarf-cal-contact-info">
                            <h4 class="iarf-cal-contact-name">
                                <?php if (!empty($contact_url)): ?>
                                    <a href="<?php echo esc_url($contact_url); ?>" target="_blank"><?php echo esc_html($contact_name); ?></a>
                                <?php else: ?>
                                    <?php echo esc_html($contact_name); ?>
                                <?php endif; ?>
                            </h4>
                            <?php if (!empty($contact_bio_text)): ?>
                                <div class="iarf-cal-contact-bio">
                                    <?php echo wpautop(esc_html($contact_bio_text)); ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <?php
                $reg_link = !empty($event->registration_link) ? $event->registration_link : '';
                if (empty($reg_link) && !empty($event->course_link)) {
                    $reg_link = $event->course_link;
                }
                $show_reg = !empty($event->requires_registration) || !empty($event->course_link);
                if ($show_reg && !empty($reg_link)):
                ?>
                <div class="iarf-cal-detail-section">
                    <h3><?php echo esc_html__( 'Registration', 'iarf-network' ); ?></h3>
                    <p><?php printf( /* translators: %s: a link whose text is "here", to the registration page. */ esc_html__( 'You can register for the event %s.', 'iarf-network' ), '<a href="' . esc_url($reg_link) . '" target="_blank" rel="noopener">' . esc_html__( 'here', 'iarf-network' ) . '</a>' ); ?></p>
                    <?php if (!empty($event->registration_deadline)):
                        $deadline_utc = new DateTime($event->registration_deadline, new DateTimeZone('UTC'));
                    ?>
                    <p class="iarf-cal-registration-deadline"><?php printf( /* translators: %s: the registration deadline with its date, time and zone. */ esc_html__( 'The registration deadline is %s.', 'iarf-network' ), '<span class="iarf-cal-formatted-deadline" data-deadline-utc="' . esc_attr($deadline_utc->format('Y-m-d H:i:s')) . '">' . esc_html(iarf_calendar_span_wording(DateTimeImmutable::createFromMutable($deadline_utc), null, new DateTimeZone('UTC'))) . '</span>' ); ?></p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if (in_array($event->location_type, ['physical', 'hybrid']) && !empty($event->location_detail)): ?>
                <div class="iarf-cal-detail-section">
                    <h3><?php echo esc_html__( 'Address', 'iarf-network' ); ?></h3>
                    <p><?php echo esc_html($event->location_detail); ?></p>
                    <?php if ($event->location_type === 'hybrid' && $event->online_link): ?>
                        <p><strong><?php echo esc_html__( 'Online Link:', 'iarf-network' ); ?></strong> <a href="<?php echo esc_url($event->online_link); ?>" target="_blank"><?php echo esc_html__( 'Join Online', 'iarf-network' ); ?></a></p>
                    <?php elseif ($event->location_type === 'hybrid' && !empty($event->online_link_pending)): ?>
                        <p><strong><?php echo esc_html__( 'Online Access:', 'iarf-network' ); ?></strong> <?php echo esc_html__( 'The online link will be added later.', 'iarf-network' ); ?></p>
                    <?php endif; ?>
                </div>
                <?php elseif ($event->location_type === 'online' && !empty($event->online_link)): ?>
                <div class="iarf-cal-detail-section">
                    <h3><?php echo esc_html__( 'Link', 'iarf-network' ); ?></h3>
                    <p><a href="<?php echo esc_url($event->online_link); ?>" target="_blank"><?php echo esc_html__( 'Join Online', 'iarf-network' ); ?></a></p>
                </div>
                <?php elseif ($event->location_type === 'online' && !empty($event->online_link_pending)): ?>
                <div class="iarf-cal-detail-section">
                    <h3><?php echo esc_html__( 'Online Access', 'iarf-network' ); ?></h3>
                    <p><?php echo esc_html__( 'The online link will be added later.', 'iarf-network' ); ?></p>
                </div>
                <?php endif; ?>

                <?php if ($event->video_url): ?>
                    <div class="iarf-cal-detail-section">
                        <h3><?php echo esc_html__( 'Video', 'iarf-network' ); ?></h3>
                        <div class="iarf-cal-detail-video">
                            <?php if ($event->video_type === 'youtube'): $video_id = self::get_youtube_id($event->video_url); ?>
                                <?php if ($video_id): // The field waits for a press (video-start.js); without the script it is a link. ?>
                                    <a class="iarf-cal-video-start" href="<?php echo esc_url('https://www.youtube.com/watch?v=' . $video_id); ?>" target="_blank" rel="noopener noreferrer" data-iarf-cal-video="<?php echo esc_attr($video_id); ?>"><span class="iarf-cal-video-mark" aria-hidden="true"></span><span class="iarf-cal-video-action"><?php echo esc_html__( 'Play video', 'iarf-network' ); ?></span><span class="iarf-cal-video-note"><?php echo esc_html__( 'Loads from YouTube when you press', 'iarf-network' ); ?></span></a>
                                <?php endif; ?>
                            <?php else: ?>
                                <video controls><source src="<?php echo esc_url($event->video_url); ?>" type="video/mp4"></video>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (!empty($event->tags)): ?>
                    <div class="iarf-cal-detail-section">
                        <h3><?php echo esc_html__( 'Tags', 'iarf-network' ); ?></h3>
                        <div class="iarf-cal-detail-tags">
                            <?php foreach ($event->tags as $tag): ?>
                                <span class="iarf-cal-tag"><?php echo esc_html($tag); ?></span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($event->read_more_link): ?>
                    <div class="iarf-cal-detail-section">
                        <h3><?php echo esc_html__( 'More Information', 'iarf-network' ); ?></h3>
                        <div class="iarf-cal-detail-actions">
                            <div class="iarf-cal-detail-actions-buttons">
                                <button onclick="window.open('<?php echo esc_js(esc_url($event->read_more_link)); ?>', '_blank')" class="iarf-cal-read-more">
                                    <?php echo esc_html__( 'Read More', 'iarf-network' ); ?> <span class="iarf-cal-icon iarf-cal-icon--external-link" aria-hidden="true"></span>
                                </button>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php
    }

}
