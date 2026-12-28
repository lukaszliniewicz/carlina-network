<?php
if (!defined('ABSPATH')) {
    exit;
}
$worship_source = IARF_Cal_Worship_Catalogue::source();
$worship_catalogue_url = null === $worship_source ? null : $worship_source->catalogue_url();
?>
<div class="iarf-cal-modal" id="iarf-cal-form-modal">
    <div class="iarf-cal-modal-content iarf-cal-modal-large">
        <span class="iarf-cal-modal-close">&times;</span>
        <h2 class="iarf-cal-modal-title"><?php esc_html_e('Add Event', 'iarf-network'); ?></h2>

        <?php if (current_user_can('edit_posts') && class_exists('IARF_Cal_REST_Worship_Series_Preview_Controller') && class_exists('IARF_Cal_Worship_Series_Storage') && IARF_Cal_Worship_Series_Storage::is_available() && IARF_Cal_Worship_Query::category_exists(IARF_Cal_Worship_Query::category_id()) && null !== $worship_catalogue_url && $worship_source->has_directory_view()) : ?>
            <div id="iarf-cal-worship-series-entry" class="iarf-cal-form-group" hidden>
                <button type="button" class="iarf-cal-action-btn" data-worship-series-open><?php esc_html_e('Schedule regular worship services', 'iarf-network'); ?></button>
                <small><?php esc_html_e('Select published worship offerings, choose a recurrence rule and review the dated occurrences.', 'iarf-network'); ?></small>
            </div>
            <?php include __DIR__ . '/worship-series-form.php'; ?>
        <?php endif; ?>

        <div class="iarf-cal-form-template-loader">
            <div class="iarf-cal-form-group">
                <label for="iarf-cal-template-search"><?php esc_html_e('Search your past events', 'iarf-network'); ?></label>
                <input type="text" id="iarf-cal-template-search" autocomplete="off" maxlength="100" aria-controls="iarf-cal-template-select">
            </div>
            <div class="iarf-cal-form-group">
                <label for="iarf-cal-template-select"><span class="iarf-cal-icon iarf-cal-icon--magic" aria-hidden="true"></span> <?php esc_html_e('Want to save time? Load an existing event to use as a template.', 'iarf-network'); ?></label>
                <div class="iarf-cal-template-controls">
                    <select id="iarf-cal-template-select">
                        <option value=""><?php esc_html_e('Select an event...', 'iarf-network'); ?></option>
                    </select>
                    <button type="button" id="iarf-cal-load-template-btn" class="iarf-cal-action-btn"><?php esc_html_e('Load', 'iarf-network'); ?></button>
                </div>
                <small id="iarf-cal-template-status" hidden>
                    <span id="iarf-cal-template-status-text" role="status"></span>
                    <button type="button" id="iarf-cal-template-retry" class="iarf-cal-action-btn" hidden><?php esc_html_e('Try again', 'iarf-network'); ?></button>
                </small>
            </div>
        </div>

        <?php if (IARF_Cal_Worship_Catalogue::available()) : ?>
        <section id="iarf-cal-worship-occurrence-panel" hidden tabindex="0" aria-labelledby="iarf-cal-worship-occurrence-heading">
            <h3 id="iarf-cal-worship-occurrence-heading"><?php esc_html_e('Correct this occurrence', 'iarf-network'); ?></h3>
            <p><?php esc_html_e('This service belongs to a linked worship series. Changes here affect only this date. The other occurrences, original recurrence rule and congregation relationships remain unchanged.', 'iarf-network'); ?></p>
            <p id="iarf-cal-worship-occurrence-unavailable" role="status" hidden><?php esc_html_e('This occurrence cannot currently be edited safely. Review the series or its worship links before making changes.', 'iarf-network'); ?></p>
            <form id="iarf-cal-worship-occurrence-form" class="iarf-cal-vertical-form" hidden>
                <div class="iarf-cal-form-group">
                    <label for="iarf-cal-occurrence-title"><?php esc_html_e('Title', 'iarf-network'); ?></label>
                    <input type="text" id="iarf-cal-occurrence-title" name="title" required maxlength="255">
                </div>
                <div class="iarf-cal-form-row">
                    <div class="iarf-cal-form-group">
                        <label for="iarf-cal-occurrence-start"><?php esc_html_e('Local start', 'iarf-network'); ?></label>
                        <input type="datetime-local" id="iarf-cal-occurrence-start" name="start_date" required step="1">
                    </div>
                    <div class="iarf-cal-form-group">
                        <label for="iarf-cal-occurrence-end"><?php esc_html_e('Local end', 'iarf-network'); ?></label>
                        <input type="datetime-local" id="iarf-cal-occurrence-end" name="end_date" required step="1">
                    </div>
                </div>
                <div class="iarf-cal-form-group">
                    <label for="iarf-cal-occurrence-zone"><?php esc_html_e('Service time zone', 'iarf-network'); ?></label>
                    <input type="text" id="iarf-cal-occurrence-zone" name="event_timezone" required maxlength="100" placeholder="Europe/Prague" aria-describedby="iarf-cal-occurrence-zone-help">
                    <small id="iarf-cal-occurrence-zone-help"><?php esc_html_e('Use an IANA time zone. If you change the zone, the entered start and end are interpreted in that zone. Check both times before saving.', 'iarf-network'); ?></small>
                </div>
                <p id="iarf-cal-worship-occurrence-constraints" role="note" hidden></p>
                <p id="iarf-cal-worship-occurrence-status" role="status" aria-live="polite"></p>
                <div class="iarf-cal-form-footer">
                    <button type="button" class="iarf-cal-cancel-btn" data-worship-occurrence-cancel><?php esc_html_e('Cancel', 'iarf-network'); ?></button>
                    <button type="submit" class="iarf-cal-submit-btn"><?php esc_html_e('Save this occurrence', 'iarf-network'); ?></button>
                </div>
            </form>
            <section id="iarf-cal-worship-series-dates" hidden aria-labelledby="iarf-cal-worship-series-dates-heading">
                <h4 id="iarf-cal-worship-series-dates-heading"><?php esc_html_e('Service dates in this series', 'iarf-network'); ?></h4>
                <p><?php esc_html_e('Choose an occurrence to inspect it. Cancelled dates are kept in the series history.', 'iarf-network'); ?></p>
                <ul data-managed-date-list class="iarf-cal-managed-date-list"></ul>
                <button type="button" class="iarf-cal-action-btn" data-managed-series-revise hidden><?php esc_html_e('Revise the future schedule', 'iarf-network'); ?></button>
                <p data-managed-date-status role="status" aria-live="polite"></p>
            </section>
            <section id="iarf-cal-worship-restore" hidden aria-labelledby="iarf-cal-worship-restore-heading">
                <h4 id="iarf-cal-worship-restore-heading"><?php esc_html_e('Restore this cancelled date', 'iarf-network'); ?></h4>
                <p><?php esc_html_e('Restore the original service date with its existing Calendar record and worship relationships. The server will recheck its time, access links and conflicts. No announcement will be sent.', 'iarf-network'); ?></p>
                <label class="iarf-cal-toggle-label"><input type="checkbox" data-occurrence-restore-confirm> <?php esc_html_e('I have confirmed that this service will take place.', 'iarf-network'); ?></label>
                <button type="button" class="iarf-cal-action-btn" data-occurrence-restore-submit disabled><?php esc_html_e('Restore this occurrence', 'iarf-network'); ?></button>
                <p data-occurrence-restore-status role="status" aria-live="polite"></p>
            </section>
            <section id="iarf-cal-worship-cancellation" hidden aria-labelledby="iarf-cal-worship-cancellation-heading">
                <h4 id="iarf-cal-worship-cancellation-heading"><?php esc_html_e('Cancel this service date', 'iarf-network'); ?></h4>
                <p><?php esc_html_e('Cancelling hides this occurrence from the Calendar and keeps its original record. Other service dates are unaffected. No cancellation email will be sent. A future cancelled date can be inspected and restored from the series date list if it is still eligible.', 'iarf-network'); ?></p>
                <label class="iarf-cal-toggle-label"><input type="checkbox" data-occurrence-cancel-confirm> <?php esc_html_e('I confirm that this particular service date should be cancelled.', 'iarf-network'); ?></label>
                <button type="button" class="iarf-cal-action-btn" data-occurrence-cancel-submit disabled><?php esc_html_e('Cancel this occurrence', 'iarf-network'); ?></button>
                <p data-occurrence-cancel-status role="status" aria-live="polite"></p>
            </section>
            <div class="iarf-cal-form-footer" id="iarf-cal-worship-occurrence-close" hidden>
                <button type="button" class="iarf-cal-cancel-btn" data-worship-occurrence-cancel><?php esc_html_e('Close', 'iarf-network'); ?></button>
            </div>
        </section>
        <?php endif; ?>

        <form id="iarf-cal-event-form" class="iarf-cal-vertical-form">
            <input type="hidden" id="iarf-cal-event-id" name="event_id" value="">

            <div class="iarf-cal-form-layout">
                <!-- Left Navigation -->
                <div class="iarf-cal-form-nav">
                    <ul role="tablist" aria-orientation="vertical" aria-label="<?php esc_attr_e('Event form steps', 'iarf-network'); ?>">
                        <li class="active" role="presentation">
                        <button type="button" class="iarf-cal-form-tab" role="tab" id="tab-btn-general" data-tab="tab-general" aria-controls="tab-general" aria-selected="true" tabindex="0">
                            <span class="iarf-cal-tab-icon"><span class="iarf-cal-icon iarf-cal-icon--info-circle" aria-hidden="true"></span></span>
                            <span class="iarf-cal-tab-text"><?php esc_html_e('1. General Info', 'iarf-network'); ?></span>
                            <span class="iarf-cal-tab-error-indicator"><span class="iarf-cal-icon iarf-cal-icon--exclamation-circle" aria-hidden="true"></span></span>
                            <span class="iarf-cal-tab-error-text iarf-cal-sr-only" hidden><?php esc_html_e('Needs attention', 'iarf-network'); ?></span>
                        </button>
                        </li>
                        <li role="presentation">
                        <button type="button" class="iarf-cal-form-tab" role="tab" id="tab-btn-schedule" data-tab="tab-schedule" aria-controls="tab-schedule" aria-selected="false" tabindex="-1">
                            <span class="iarf-cal-tab-icon"><span class="iarf-cal-icon iarf-cal-icon--calendar-alt" aria-hidden="true"></span></span>
                            <span class="iarf-cal-tab-text"><?php esc_html_e('2. Schedule & Format', 'iarf-network'); ?></span>
                            <span class="iarf-cal-tab-error-indicator"><span class="iarf-cal-icon iarf-cal-icon--exclamation-circle" aria-hidden="true"></span></span>
                            <span class="iarf-cal-tab-error-text iarf-cal-sr-only" hidden><?php esc_html_e('Needs attention', 'iarf-network'); ?></span>
                        </button>
                        </li>
                        <li role="presentation">
                        <button type="button" class="iarf-cal-form-tab" role="tab" id="tab-btn-location" data-tab="tab-location" aria-controls="tab-location" aria-selected="false" tabindex="-1">
                            <span class="iarf-cal-tab-icon"><span class="iarf-cal-icon iarf-cal-icon--map-marker-alt" aria-hidden="true"></span></span>
                            <span class="iarf-cal-tab-text"><?php esc_html_e('3. Location & Access', 'iarf-network'); ?></span>
                            <span class="iarf-cal-tab-error-indicator"><span class="iarf-cal-icon iarf-cal-icon--exclamation-circle" aria-hidden="true"></span></span>
                            <span class="iarf-cal-tab-error-text iarf-cal-sr-only" hidden><?php esc_html_e('Needs attention', 'iarf-network'); ?></span>
                        </button>
                        </li>
                        <li role="presentation">
                        <button type="button" class="iarf-cal-form-tab" role="tab" id="tab-btn-organiser" data-tab="tab-organiser" aria-controls="tab-organiser" aria-selected="false" tabindex="-1">
                            <span class="iarf-cal-tab-icon"><span class="iarf-cal-icon iarf-cal-icon--users" aria-hidden="true"></span></span>
                            <span class="iarf-cal-tab-text"><?php esc_html_e('4. Organiser Details', 'iarf-network'); ?></span>
                            <span class="iarf-cal-tab-error-indicator"><span class="iarf-cal-icon iarf-cal-icon--exclamation-circle" aria-hidden="true"></span></span>
                            <span class="iarf-cal-tab-error-text iarf-cal-sr-only" hidden><?php esc_html_e('Needs attention', 'iarf-network'); ?></span>
                        </button>
                        </li>
                        <li role="presentation">
                        <button type="button" class="iarf-cal-form-tab" role="tab" id="tab-btn-advanced" data-tab="tab-advanced" aria-controls="tab-advanced" aria-selected="false" tabindex="-1">
                            <span class="iarf-cal-tab-icon"><span class="iarf-cal-icon iarf-cal-icon--cog" aria-hidden="true"></span></span>
                            <span class="iarf-cal-tab-text"><?php esc_html_e('5. Advanced / Extras', 'iarf-network'); ?></span>
                            <span class="iarf-cal-tab-error-indicator"><span class="iarf-cal-icon iarf-cal-icon--exclamation-circle" aria-hidden="true"></span></span>
                            <span class="iarf-cal-tab-error-text iarf-cal-sr-only" hidden><?php esc_html_e('Needs attention', 'iarf-network'); ?></span>
                        </button>
                        </li>
                    </ul>
                </div>

                <!-- Right Content Panels -->
                <div class="iarf-cal-form-panels">

                    <!-- TAB 1: General Info -->
                    <div class="iarf-cal-form-panel active" id="tab-general" role="tabpanel" aria-labelledby="tab-btn-general">
                        <h3><?php esc_html_e('General Information', 'iarf-network'); ?></h3>
                        <p class="iarf-cal-panel-desc"><?php esc_html_e('The core identity of your event.', 'iarf-network'); ?></p>

                        <div class="iarf-cal-form-group">
                            <label for="iarf-cal-title"><?php esc_html_e('Event Title *', 'iarf-network'); ?></label>
                            <input type="text" id="iarf-cal-title" name="title" required>
                        </div>

                        <div class="iarf-cal-form-group">
                            <label for="iarf-cal-category"><?php esc_html_e('Category *', 'iarf-network'); ?></label>
                            <select id="iarf-cal-category" name="category_id" required>
                                <option value=""><?php esc_html_e('Select Category', 'iarf-network'); ?></option>
                                <?php
                                $categories = IARF_Cal_Database::get_categories();
                                foreach ($categories as $category) {
                                    echo '<option value="' . esc_attr($category->id) . '" data-kind="' . esc_attr($category->kind ?? '') . '">' . esc_html($category->category_name) . '</option>';
                                }
                                ?>
                            </select>
                        </div>

                        <?php if (function_exists('bp_has_groups')): ?>
                            <div class="iarf-cal-form-group">
                                <label for="iarf-cal-working-group"><?php esc_html_e('Assign to Working Group', 'iarf-network'); ?> <span class="iarf-cal-optional"><?php esc_html_e('(Optional)', 'iarf-network'); ?></span></label>
                                <select id="iarf-cal-working-group" name="working_group_id">
                                    <option value=""><?php esc_html_e('Public Event', 'iarf-network'); ?></option>
                                    <?php
                                    if (is_user_logged_in()) {
                                        $user_groups = groups_get_user_groups(get_current_user_id());
                                        if (!empty($user_groups['groups'])) {
                                            foreach ($user_groups['groups'] as $group_id) {
                                                $group = groups_get_group(array('group_id' => $group_id));
                                                echo '<option value="' . esc_attr($group_id) . '">' . esc_html($group->name) . '</option>';
                                            }
                                        }
                                    }
                                    ?>
                                </select>
                                <small><?php esc_html_e('If selected, event will only be visible to group members.', 'iarf-network'); ?></small>
                            </div>

                            <div id="iarf-cal-group-reminders-section" style="display: none;" class="iarf-cal-sub-panel">
                                <div class="iarf-cal-form-group" style="margin-bottom: 0;">
                                    <h4><span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span> <?php esc_html_e('Group Reminders', 'iarf-network'); ?></h4>
                                    <p style="margin-top:0; margin-bottom: 10px; font-size: 13px; line-height: 1.4;"><?php esc_html_e('As a group admin, you can schedule reminder emails for all group members. Reminders will be sent for this event (and all future occurrences if recurring).', 'iarf-network'); ?></p>
                                    <div class="iarf-cal-group-reminder-form" style="display: flex; align-items: center; gap: 10px;">
                                         <label for="iarf-cal-group-reminder-select" style="margin-bottom: 0; font-weight: normal;"><?php esc_html_e('Send reminders:', 'iarf-network'); ?></label>
                                         <select class="iarf-cal-group-reminder-select" id="iarf-cal-group-reminder-select" name="group_reminder_choice" style="flex: 1;">
                                             <option value=""><?php esc_html_e('Do not send reminders', 'iarf-network'); ?></option>
                                             <option value="60"><?php esc_html_e('1 hour before', 'iarf-network'); ?></option>
                                             <option value="1440"><?php esc_html_e('1 day before', 'iarf-network'); ?></option>
                                             <option value="10080"><?php esc_html_e('1 week before', 'iarf-network'); ?></option>
                                             <option value="all"><?php
                                             /* translators: Option that sends all reminders; 1h, 1d and 1w abbreviate 1 hour, 1 day and 1 week. */
                                             esc_html_e('All (1h, 1d, 1w)', 'iarf-network');
                                             ?></option>
                                         </select>
                                    </div>
                                    <small><?php esc_html_e('This setting will be applied when you save the event.', 'iarf-network'); ?></small>
                                </div>
                            </div>
                        <?php endif; ?>

                        <div class="iarf-cal-form-group">
                            <label for="iarf-cal-description"><?php esc_html_e('Description *', 'iarf-network'); ?></label>
                            <?php
                            wp_editor('', 'iarf-cal-description', array(
                                'textarea_name' => 'description',
                                'media_buttons' => true,
                                'textarea_rows' => 10,
                                'quicktags'     => true,
                            ));
                            ?>
                        </div>

                        <?php $iarf_cal_language_choices = function_exists('iarf_cal_event_language_choices') ? iarf_cal_event_language_choices() : null; ?>
                        <?php if (null !== $iarf_cal_language_choices): ?>
                            <div class="iarf-cal-form-group">
                                <label for="iarf-cal-content-language"><?php esc_html_e('Written in', 'iarf-network'); ?></label>
                                <select id="iarf-cal-content-language" name="content_language">
                                    <?php foreach ($iarf_cal_language_choices['languages'] as $iarf_cal_language): ?>
                                        <option value="<?php echo esc_attr($iarf_cal_language['code']); ?>"<?php selected($iarf_cal_language['code'], $iarf_cal_language_choices['default']); ?>><?php echo esc_html($iarf_cal_language['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <small><?php esc_html_e('The language of the title and description. Translations start from it.', 'iarf-network'); ?></small>
                            </div>
                        <?php endif; ?>

                        <div class="iarf-cal-form-group">
                            <label for="iarf-cal-image"><?php esc_html_e('Featured Image', 'iarf-network'); ?> <span class="iarf-cal-optional"><?php esc_html_e('(Optional)', 'iarf-network'); ?></span></label>
                            <small><?php esc_html_e('Recommended for visual cards on the calendar.', 'iarf-network'); ?></small>
                            <button type="button" class="iarf-cal-media-btn" id="iarf-cal-select-image">
                                <span class="iarf-cal-icon iarf-cal-icon--image" aria-hidden="true"></span> <?php esc_html_e('Select Image', 'iarf-network'); ?>
                            </button>
                            <button type="button" class="iarf-cal-media-btn" id="iarf-cal-upload-image">
                                <span class="iarf-cal-icon iarf-cal-icon--image" aria-hidden="true"></span> <?php esc_html_e('Upload Picture', 'iarf-network'); ?>
                            </button>
                            <input type="file" id="iarf-cal-image-file" accept="image/jpeg,image/png,image/gif,image/webp" hidden>
                            <small><?php esc_html_e('A picture chosen from the media library stays public.', 'iarf-network'); ?></small>
                            <input type="hidden" id="iarf-cal-image-id" name="image_id" value="">
                            <input type="hidden" id="iarf-cal-image-url" name="image_url" value="">
                            <div id="iarf-cal-image-preview"></div>
                        </div>
                    </div>

                    <!-- TAB 2: Schedule & Format -->
                    <div class="iarf-cal-form-panel" id="tab-schedule" role="tabpanel" aria-labelledby="tab-btn-schedule">
                        <h3><?php esc_html_e('Schedule & Format', 'iarf-network'); ?></h3>
                        <p class="iarf-cal-panel-desc"><?php esc_html_e('When is this happening and how is it structured?', 'iarf-network'); ?></p>

                        <div class="iarf-cal-form-group">
                            <label for="iarf-cal-event-timezone"><?php esc_html_e('Event Timezone *', 'iarf-network'); ?></label>
                            <small><?php esc_html_e('All times below will be set in this timezone.', 'iarf-network'); ?></small>
                            <div class="iarf-cal-timezone-container">
                                <input type="text" id="iarf-cal-event-timezone" name="event_timezone" placeholder="<?php esc_attr_e('Start typing timezone (e.g., Europe/Amsterdam)', 'iarf-network'); ?>" required>
                                <div class="iarf-cal-timezone-suggestions" id="iarf-cal-timezone-suggestions"></div>
                            </div>
                        </div>

                        <div class="iarf-cal-form-group">
                            <label><?php esc_html_e('Event Format *', 'iarf-network'); ?></label>
                            <div class="iarf-cal-radio-group iarf-cal-format-selector">
                                <label>
                                    <input type="radio" name="event_format" value="single" checked>
                                    <strong><?php esc_html_e('Single Event', 'iarf-network'); ?></strong>
                                    <span><?php esc_html_e('A one-time occurrence.', 'iarf-network'); ?></span>
                                </label>
                                <label>
                                    <input type="radio" name="event_format" value="recurring">
                                    <strong><?php esc_html_e('Recurring Series', 'iarf-network'); ?></strong>
                                    <span><?php esc_html_e('Repeats on a regular schedule (e.g., every week).', 'iarf-network'); ?></span>
                                </label>
                                <label>
                                    <input type="radio" name="event_format" value="multisession">
                                    <strong><?php esc_html_e('Multi-Session Event', 'iarf-network'); ?></strong>
                                    <span><?php esc_html_e('Irregular dates/times under one umbrella (e.g., a conference).', 'iarf-network'); ?></span>
                                </label>
                            </div>
                        </div>

                        <!-- Single & Recurring Dates -->
                        <div id="iarf-cal-format-single-recurring">
                            <div class="iarf-cal-form-group">
                                <label class="iarf-cal-toggle-label">
                                    <input type="checkbox" id="iarf-cal-all-day" name="all_day" value="1">
                                    <?php esc_html_e('No specific time', 'iarf-network'); ?>
                                </label>
                                <small><?php esc_html_e('Only the date will be shown for this event.', 'iarf-network'); ?></small>
                            </div>
                            <div class="iarf-cal-form-row">
                                <div class="iarf-cal-form-group">
                                    <label for="iarf-cal-start-date"><?php esc_html_e('Start Date & Time *', 'iarf-network'); ?></label>
                                    <input type="datetime-local" id="iarf-cal-start-date" name="start_date" required>
                                </div>
                                <div class="iarf-cal-form-group">
                                    <label for="iarf-cal-end-date"><?php esc_html_e('End Date & Time', 'iarf-network'); ?> <span class="iarf-cal-optional"><?php esc_html_e('(Optional)', 'iarf-network'); ?></span></label>
                                    <input type="datetime-local" id="iarf-cal-end-date" name="end_date">
                                </div>
                            </div>
                        </div>

                        <!-- Recurring Options -->
                        <div id="iarf-cal-format-recurring-options" style="display: none;" class="iarf-cal-sub-panel">
                            <div class="iarf-cal-form-group">
                                <label for="iarf-cal-recurrence-type"><?php esc_html_e('Repeats', 'iarf-network'); ?></label>
                                <select id="iarf-cal-recurrence-type" name="recurrence_type">
                                    <option value="weekly"><?php esc_html_e('Weekly', 'iarf-network'); ?></option>
                                    <option value="biweekly"><?php esc_html_e('Every 2 weeks', 'iarf-network'); ?></option>
                                    <option value="triweekly"><?php esc_html_e('Every 3 weeks', 'iarf-network'); ?></option>
                                    <option value="monthly"><?php esc_html_e('Monthly', 'iarf-network'); ?></option>
                                </select>
                            </div>
                            <div class="iarf-cal-form-group">
                                <label><?php esc_html_e('Ends', 'iarf-network'); ?></label>
                                <div class="iarf-cal-radio-group">
                                    <label><input type="radio" name="recurrence_end_type" value="on_date" checked> <?php esc_html_e('On date', 'iarf-network'); ?></label>
                                    <label><input type="radio" name="recurrence_end_type" value="after_occurrences"> <?php esc_html_e('After occurrences', 'iarf-network'); ?></label>
                                </div>
                            </div>
                            <div id="iarf-cal-recurrence-end-date-group" class="iarf-cal-form-group">
                                <label for="iarf-cal-recurrence-end-date"><?php esc_html_e('End Date', 'iarf-network'); ?></label>
                                <input type="date" id="iarf-cal-recurrence-end-date" name="recurrence_end_date">
                            </div>
                            <div id="iarf-cal-recurrence-occurrences-group" class="iarf-cal-form-group" style="display: none;">
                                <label for="iarf-cal-recurrence-occurrences"><?php esc_html_e('Occurrences', 'iarf-network'); ?></label>
                                <input type="number" id="iarf-cal-recurrence-occurrences" name="recurrence_occurrences" value="10" min="2" max="100">
                            </div>
                        </div>

                        <!-- Multi-Session Options -->
                        <div id="iarf-cal-format-multisession-options" style="display: none;" class="iarf-cal-sub-panel">
                            <div class="iarf-cal-form-group">
                                <label><?php esc_html_e('Sessions', 'iarf-network'); ?></label>
                                <div id="iarf-cal-sessions-container"></div>
                                <button type="button" id="iarf-cal-add-session-btn" class="iarf-cal-action-btn" style="margin-top: 10px;">
                                    <span class="iarf-cal-icon iarf-cal-icon--plus" aria-hidden="true"></span> <?php esc_html_e('Add Session', 'iarf-network'); ?>
                                </button>
                            </div>
                        </div>

                    </div>

                    <!-- TAB 3: Location & Access -->
                    <div class="iarf-cal-form-panel" id="tab-location" role="tabpanel" aria-labelledby="tab-btn-location">
                        <h3><?php esc_html_e('Location & Access', 'iarf-network'); ?></h3>
                        <p class="iarf-cal-panel-desc"><?php esc_html_e('Where is it happening, and who is allowed in?', 'iarf-network'); ?></p>

                        <div class="iarf-cal-form-group">
                            <label><?php esc_html_e('Location Type *', 'iarf-network'); ?></label>
                            <div class="iarf-cal-radio-group">
                                <label><input type="radio" name="location_type" value="physical" required> <?php esc_html_e('Physical Location', 'iarf-network'); ?></label>
                                <label><input type="radio" name="location_type" value="online" required> <?php esc_html_e('Online', 'iarf-network'); ?></label>
                                <label><input type="radio" name="location_type" value="hybrid" required> <?php esc_html_e('Hybrid', 'iarf-network'); ?></label>
                            </div>
                        </div>

                        <div id="iarf-cal-physical-location" style="display: none;" class="iarf-cal-sub-panel">
                            <div class="iarf-cal-form-group">
                                <label for="iarf-cal-country"><?php esc_html_e('Country *', 'iarf-network'); ?></label>
                                <div class="iarf-cal-country-container">
                                    <input type="text" id="iarf-cal-country" name="country" placeholder="<?php esc_attr_e('International or country name', 'iarf-network'); ?>">
                                    <div class="iarf-cal-country-suggestions" id="iarf-cal-country-suggestions"></div>
                                </div>
                            </div>
                            <div class="iarf-cal-form-group">
                                <label for="iarf-cal-location-detail"><?php esc_html_e('Address Details *', 'iarf-network'); ?></label>
                                <input type="text" id="iarf-cal-location-detail" name="location_detail">
                            </div>
                        </div>

                        <div id="iarf-cal-online-link" style="display: none;" class="iarf-cal-sub-panel">
                            <div class="iarf-cal-form-group">
                                <label for="iarf-cal-online-link-input">
                                    <?php esc_html_e('Online Link / Zoom', 'iarf-network'); ?> <span id="iarf-cal-online-link-required-indicator">*</span><span id="iarf-cal-online-link-optional-indicator" class="iarf-cal-optional" style="display: none;"><?php esc_html_e('(Optional)', 'iarf-network'); ?></span>
                                </label>
                                <input type="url" id="iarf-cal-online-link-input" name="online_link">
                                <small><?php esc_html_e('Required for online or hybrid events unless there is a registration page or the link will be added later.', 'iarf-network'); ?></small>
                            </div>
                            <div class="iarf-cal-form-group">
                                <label class="iarf-cal-toggle-label">
                                    <input type="checkbox" id="iarf-cal-online-link-pending" name="online_link_pending" value="1">
                                    <?php esc_html_e('Zoom link pending / to be added later', 'iarf-network'); ?>
                                </label>
                            </div>
                            <?php if (current_user_can('edit_posts')): ?>
                                <div class="iarf-cal-form-group">
                                    <label class="iarf-cal-toggle-label">
                                        <input type="checkbox" id="iarf-cal-login-not-required" name="login_not_required" value="1">
                                        <?php esc_html_e('Allow access without logging in', 'iarf-network'); ?>
                                    </label>
                                    <small><?php
                                        /* translators: %s: name of the network. */
                                        echo esc_html( sprintf( __( 'Check this to allow anyone with the link to join the online session, bypassing the %s login requirement.', 'iarf-network' ), iarf_network_name() ) );
                                    ?></small>
                                </div>
                            <?php endif; ?>
                        </div>

                        <hr>

                        <div class="iarf-cal-form-group">
                            <label class="iarf-cal-toggle-label">
                                <input type="checkbox" id="iarf-cal-requires-registration" name="requires_registration" value="1">
                                <?php esc_html_e('Does this require prior registration?', 'iarf-network'); ?>
                            </label>
                        </div>

                        <div id="iarf-cal-registration-fields" style="display: none;" class="iarf-cal-sub-panel">
                            <div class="iarf-cal-form-group">
                                <label for="iarf-cal-registration-link"><?php esc_html_e('Registration Link *', 'iarf-network'); ?></label>
                                <input type="url" id="iarf-cal-registration-link" name="registration_link" placeholder="https://example.com/register">
                            </div>
                            <div class="iarf-cal-form-group">
                                <label for="iarf-cal-registration-deadline"><?php esc_html_e('Registration Deadline', 'iarf-network'); ?> <span class="iarf-cal-optional"><?php esc_html_e('(Optional)', 'iarf-network'); ?></span></label>
                                <input type="datetime-local" id="iarf-cal-registration-deadline" name="registration_deadline">
                            </div>
                        </div>

                        <div class="iarf-cal-form-group" id="iarf-cal-ask-attendance-group">
                            <label class="iarf-cal-toggle-label">
                                <input type="checkbox" id="iarf-cal-ask-attendance" name="ask_attendance" value="1" aria-describedby="iarf-cal-ask-attendance-help">
                                <?php esc_html_e('Ask people whether they are coming', 'iarf-network'); ?>
                            </label>
                            <small id="iarf-cal-ask-attendance-help"><?php esc_html_e('Organisers see who is coming. Everyone else sees only how many.', 'iarf-network'); ?></small>
                        </div>

                        <hr>

                        <?php if (current_user_can('edit_posts')): ?>
                            <div class="iarf-cal-form-group">
                                <label class="iarf-cal-toggle-label">
                                    <input type="checkbox" id="iarf-cal-is-private" name="is_private" value="1">
                                    <?php esc_html_e('Make this event Private (Admins/Editors only)', 'iarf-network'); ?>
                                </label>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- TAB 4: Organiser Details -->
                    <div class="iarf-cal-form-panel" id="tab-organiser" role="tabpanel" aria-labelledby="tab-btn-organiser">
                        <h3><?php esc_html_e('Organiser Details', 'iarf-network'); ?></h3>
                        <p class="iarf-cal-panel-desc"><?php esc_html_e('Who is running this and who can people contact?', 'iarf-network'); ?></p>

                        <div class="iarf-cal-form-group">
                            <label for="iarf-cal-organiser-type"><?php esc_html_e('Organiser Type *', 'iarf-network'); ?></label>
                            <select id="iarf-cal-organiser-type" name="organiser_type" required>
                                <option value=""><?php esc_html_e('Select Type', 'iarf-network'); ?></option>
                                <!-- Populated dynamically by JS -->
                            </select>
                        </div>

                        <div class="iarf-cal-form-group" id="iarf-cal-organiser-detail-group" style="display: none;">
                            <label for="iarf-cal-organiser-select"><?php esc_html_e('Organiser Names *', 'iarf-network'); ?></label>
                            <small><?php esc_html_e('Select one or more configured organisers, or add custom names separated by commas.', 'iarf-network'); ?></small>
                            <select id="iarf-cal-organiser-select" name="organiser_select[]" multiple style="display: none;">
                                <?php
                                $organisers = IARF_Cal_Database::get_organisers();
                                foreach ($organisers as $organiser) {
                                    echo '<option value="' . esc_attr($organiser->organiser_name) . '" data-type="' . esc_attr($organiser->organiser_type) . '">' . esc_html($organiser->organiser_name) . '</option>';
                                }
                                ?>
                            </select>
                            <input type="text" id="iarf-cal-organiser-input" name="organiser_input" placeholder="<?php esc_attr_e('Additional organisers', 'iarf-network'); ?>">
                            <input type="hidden" id="iarf-cal-organiser-detail" name="organiser_detail">
                        </div>

                        <div class="iarf-cal-form-group">
                            <label for="iarf-cal-contact-search"><?php esc_html_e('Contact Person', 'iarf-network'); ?> <span class="iarf-cal-optional"><?php esc_html_e('(Optional)', 'iarf-network'); ?></span></label>
                            <small><?php
                                /* translators: %s: short name of the organisation. */
                                echo esc_html( sprintf( __( 'Choose an %s network member to display their profile on the event page.', 'iarf-network' ), iarf_network_short_name() ) );
                            ?></small>
                            <div class="iarf-cal-user-search-container">
                                <input type="text" id="iarf-cal-contact-search" name="contact_search" placeholder="<?php esc_attr_e('Type to search for users...', 'iarf-network'); ?>">
                                <input type="hidden" id="iarf-cal-contact-user-id" name="contact_user_id">
                                <button type="button" id="iarf-cal-contact-clear" class="iarf-cal-action-btn"><?php esc_html_e('Remove', 'iarf-network'); ?></button>
                                <div class="iarf-cal-user-suggestions"></div>
                            </div>
                        </div>
                    </div>

                    <!-- TAB 5: Advanced / Extras -->
                    <div class="iarf-cal-form-panel" id="tab-advanced" role="tabpanel" aria-labelledby="tab-btn-advanced">
                        <h3><?php esc_html_e('Advanced / Extras', 'iarf-network'); ?></h3>
                        <p class="iarf-cal-panel-desc"><?php esc_html_e('Additional settings and external links.', 'iarf-network'); ?></p>

                        <div class="iarf-cal-form-group">
                            <label for="iarf-cal-tags"><?php esc_html_e('Tags', 'iarf-network'); ?> <span class="iarf-cal-optional"><?php esc_html_e('(Optional)', 'iarf-network'); ?></span></label>
                            <input type="text" id="iarf-cal-tags" name="tags" placeholder="<?php esc_attr_e('tag1, tag2, tag3', 'iarf-network'); ?>">
                            <small><?php esc_html_e('Up to 10, comma separated.', 'iarf-network'); ?></small>
                        </div>

                        <div class="iarf-cal-form-group">
                            <label for="iarf-cal-video-url"><?php esc_html_e('Video Embed', 'iarf-network'); ?> <span class="iarf-cal-optional"><?php esc_html_e('(Optional)', 'iarf-network'); ?></span></label>
                            <input type="url" id="iarf-cal-video-url" name="video_url" placeholder="<?php esc_attr_e('YouTube URL', 'iarf-network'); ?>">
                            <input type="hidden" id="iarf-cal-video-id" name="video_id" value="">
                            <input type="hidden" id="iarf-cal-video-type" name="video_type" value="">
                            <div id="iarf-cal-video-preview"></div>
                        </div>

                        <div class="iarf-cal-form-group" id="iarf-cal-course-link-group" style="display: none;">
                            <label for="iarf-cal-course-link"><?php esc_html_e('Course Link', 'iarf-network'); ?></label>
                            <input type="url" id="iarf-cal-course-link" name="course_link" placeholder="<?php esc_attr_e('Link to the course page', 'iarf-network'); ?>">
                        </div>

                        <div class="iarf-cal-form-group">
                            <label for="iarf-cal-read-more"><?php esc_html_e('Read More Link', 'iarf-network'); ?> <span class="iarf-cal-optional"><?php esc_html_e('(Optional)', 'iarf-network'); ?></span></label>
                            <input type="url" id="iarf-cal-read-more" name="read_more_link" placeholder="<?php esc_attr_e('Link to more information', 'iarf-network'); ?>">
                        </div>

                        <hr>

                        <div class="iarf-cal-form-group">
                            <label class="iarf-cal-toggle-label">
                                <input type="checkbox" id="iarf-cal-use-override-link" name="use_override_link" value="1">
                                <?php esc_html_e('External Link Override', 'iarf-network'); ?>
                            </label>
                            <small><?php
                                /* translators: %s: short name of the organisation. */
                                echo esc_html( sprintf( __( 'Turn this on if you are hosting this event on an external website (like Eventbrite) and do not want an %s calendar detail page.', 'iarf-network' ), iarf_network_short_name() ) );
                            ?></small>
                        </div>

                        <div class="iarf-cal-form-group" id="iarf-cal-override-link-group" style="display: none;">
                            <label for="iarf-cal-override-link"><?php esc_html_e('Custom Event Link *', 'iarf-network'); ?></label>
                            <input type="url" id="iarf-cal-override-link" name="override_link" placeholder="https://example.com/conference-page">
                        </div>
                    </div>

                </div>
            </div>

            <!-- Persistent Footer -->
            <div class="iarf-cal-form-footer">
                <button type="button" class="iarf-cal-cancel-btn"><?php esc_html_e('Cancel', 'iarf-network'); ?></button>
                <span id="iarf-cal-picture-status" class="iarf-cal-picture-status" role="status" hidden><?php esc_html_e('Uploading picture...', 'iarf-network'); ?></span>
                <button type="submit" class="iarf-cal-submit-btn"><?php esc_html_e('Save Event', 'iarf-network'); ?></button>
            </div>
        </form>
    </div>
</div>
