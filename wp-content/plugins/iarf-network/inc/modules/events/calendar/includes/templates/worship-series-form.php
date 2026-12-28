<?php
if (!defined('ABSPATH')) {
    exit;
}
$worship_weekdays = array(1 => __('Monday', 'iarf-network'), 2 => __('Tuesday', 'iarf-network'), 3 => __('Wednesday', 'iarf-network'), 4 => __('Thursday', 'iarf-network'), 5 => __('Friday', 'iarf-network'), 6 => __('Saturday', 'iarf-network'), 7 => __('Sunday', 'iarf-network'));
$worship_ordinals = array(1 => __('First', 'iarf-network'), 2 => __('Second', 'iarf-network'), 3 => __('Third', 'iarf-network'), 4 => __('Fourth', 'iarf-network'), 5 => __('Fifth', 'iarf-network'), -1 => __('Last', 'iarf-network'));
?>
<section id="iarf-cal-worship-series-panel" hidden tabindex="0" aria-label="<?php esc_attr_e('Regular worship schedule', 'iarf-network'); ?>"
    data-category="<?php echo esc_attr((string) IARF_Cal_Worship_Query::category_id()); ?>"
    data-catalogue-url="<?php echo esc_url($worship_catalogue_url); ?>"
    data-preview-url="<?php echo esc_url(rest_url('iarf-cal/v1/worship-series-preview')); ?>"
    data-create-url="<?php echo esc_url(rest_url('iarf-cal/v1/events')); ?>"
    data-revision-preview-url="<?php echo esc_url(rest_url('iarf-cal/v1/worship-series/rec-placeholder/revision-preview')); ?>"
    data-revision-apply-url="<?php echo esc_url(rest_url('iarf-cal/v1/worship-series/rec-placeholder/revise')); ?>"
    data-rest-nonce="<?php echo esc_attr(wp_create_nonce('wp_rest')); ?>">
    <p data-series-create-intro><?php esc_html_e('Use this form for confirmed, regular online worship. Check the original source for dates, local time, duration and exceptions; the catalogue schedule is reference text, not an instruction to create events.', 'iarf-network'); ?></p>
    <form id="iarf-cal-worship-series-form" class="iarf-cal-vertical-form">
        <fieldset class="iarf-cal-form-group" data-series-inputs data-revision-only hidden disabled>
            <legend><?php esc_html_e('Revise future service dates', 'iarf-network'); ?></legend>
            <p data-revision-summary></p>
            <p><?php esc_html_e('Past and started services, individually corrected times and cancelled dates remain protected. Choose a new schedule from the effective date. Removing a future date cancels its existing record; it does not delete it.', 'iarf-network'); ?></p>
            <label for="iarf-cal-series-effective-from"><?php esc_html_e('Apply changes from this local date', 'iarf-network'); ?></label>
            <input id="iarf-cal-series-effective-from" type="date" name="effective_from" required>
            <label class="iarf-cal-toggle-label"><input type="checkbox" name="include_additions" data-revision-additions-enabled> <?php esc_html_e('Supply reviewed service details for any new dates', 'iarf-network'); ?></label>
            <small><?php esc_html_e('You can first preview without new service details. If the replacement adds dates, select their worship offerings and provide the new event details before applying it.', 'iarf-network'); ?></small>
        </fieldset>
        <fieldset class="iarf-cal-form-group" data-series-inputs data-series-content>
            <legend><?php esc_html_e('Worship offerings', 'iarf-network'); ?></legend>
            <div class="iarf-cal-form-row">
                <div class="iarf-cal-form-group">
                    <label for="iarf-cal-series-search"><?php esc_html_e('Search the worship directory', 'iarf-network'); ?></label>
                    <input type="search" id="iarf-cal-series-search" maxlength="160" placeholder="<?php esc_attr_e('Congregation or service', 'iarf-network'); ?>">
                </div>
                <div class="iarf-cal-form-group">
                    <label for="iarf-cal-series-offering-type"><?php esc_html_e('Offering type', 'iarf-network'); ?></label>
                    <select id="iarf-cal-series-offering-type">
                        <option value="live_meeting"><?php esc_html_e('Live meeting', 'iarf-network'); ?></option>
                        <option value="live_broadcast"><?php esc_html_e('Live broadcast', 'iarf-network'); ?></option>
                    </select>
                </div>
            </div>
            <button type="button" class="iarf-cal-action-btn" data-series-search><?php esc_html_e('Search', 'iarf-network'); ?></button>
            <p data-series-search-status role="status" aria-live="polite"></p>
            <div data-series-results></div>
            <div class="iarf-cal-form-row">
                <button type="button" class="iarf-cal-action-btn" data-series-prev disabled><?php esc_html_e('Previous page', 'iarf-network'); ?></button>
                <button type="button" class="iarf-cal-action-btn" data-series-next disabled><?php esc_html_e('Next page', 'iarf-network'); ?></button>
            </div>
            <h4><?php esc_html_e('Selected offerings', 'iarf-network'); ?></h4>
            <div data-series-selected></div>
            <small><?php esc_html_e('Select multiple offerings only if they refer to the same shared service.', 'iarf-network'); ?></small>
        </fieldset>

        <fieldset class="iarf-cal-form-group" data-series-inputs data-series-content>
            <legend><?php esc_html_e('Service details', 'iarf-network'); ?></legend>
            <label for="iarf-cal-series-title"><?php esc_html_e('Event title', 'iarf-network'); ?></label>
            <input id="iarf-cal-series-title" name="title" type="text" maxlength="255" required>
            <label for="iarf-cal-series-description"><?php esc_html_e('Description', 'iarf-network'); ?></label>
            <textarea id="iarf-cal-series-description" name="description" rows="3" required><?php esc_html_e('See the linked worship offerings for access information.', 'iarf-network'); ?></textarea>
            <small><?php esc_html_e('Do not enter meeting passwords or direct private room links.', 'iarf-network'); ?></small>
            <label for="iarf-cal-series-organiser-type"><?php esc_html_e('Organiser type', 'iarf-network'); ?></label>
            <select id="iarf-cal-series-organiser-type" name="organiser_type" required>
                <option value=""><?php esc_html_e('Choose organiser type', 'iarf-network'); ?></option>
                <?php foreach ((array) IARF_Cal_Database::get_organiser_types() as $type) : ?>
                    <option value="<?php echo esc_attr($type->slug); ?>"><?php echo esc_html($type->name); ?></option>
                <?php endforeach; ?>
            </select>
            <div class="iarf-cal-form-group" data-revision-template-fields hidden>
                <label for="iarf-cal-series-content-language"><?php esc_html_e('Language of the new event title and description', 'iarf-network'); ?></label>
                <?php $worship_language_choices = function_exists('iarf_cal_event_language_choices') ? iarf_cal_event_language_choices() : null; ?>
                <?php if (!empty($worship_language_choices['languages'])) : ?>
                    <select id="iarf-cal-series-content-language" name="content_language" required disabled>
                        <option value=""><?php esc_html_e('Choose language', 'iarf-network'); ?></option>
                        <?php foreach ($worship_language_choices['languages'] as $language) : ?>
                            <option value="<?php echo esc_attr($language['code']); ?>"><?php echo esc_html($language['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php else : ?>
                    <input id="iarf-cal-series-content-language" type="text" name="content_language" maxlength="35" placeholder="en" required disabled>
                <?php endif; ?>
                <label for="iarf-cal-series-organiser-detail"><?php esc_html_e('Organiser names (optional)', 'iarf-network'); ?></label>
                <input id="iarf-cal-series-organiser-detail" type="text" name="organiser_detail" maxlength="255" disabled>
            </div>
        </fieldset>
        <fieldset class="iarf-cal-form-group" data-series-inputs>
            <legend><?php esc_html_e('Local dates and time', 'iarf-network'); ?></legend>
            <div class="iarf-cal-form-row">
                <div class="iarf-cal-form-group">
                    <label for="iarf-cal-series-start"><?php esc_html_e('First local start', 'iarf-network'); ?></label>
                    <input type="datetime-local" id="iarf-cal-series-start" name="start_date" required step="1">
                    <div data-series-anchor-guidance hidden>
                        <p data-series-anchor-message role="status"></p>
                        <button type="button" class="iarf-cal-action-btn" data-series-use-first-matching><?php esc_html_e('Use this date', 'iarf-network'); ?></button>
                    </div>
                </div>
                <div class="iarf-cal-form-group">
                    <label for="iarf-cal-series-end"><?php esc_html_e('First local end', 'iarf-network'); ?></label>
                    <input type="datetime-local" id="iarf-cal-series-end" name="end_date" required step="1">
                </div>
            </div>
            <label for="iarf-cal-series-zone"><?php esc_html_e('Service time zone', 'iarf-network'); ?></label>
            <input type="text" id="iarf-cal-series-zone" name="event_timezone" maxlength="100" placeholder="Europe/Prague" required>
            <small><?php esc_html_e('Use the actual service time zone. Every occurrence uses the local clock, including daylight saving changes.', 'iarf-network'); ?></small>
        </fieldset>

        <fieldset class="iarf-cal-form-group" data-series-inputs>
            <legend><?php esc_html_e('Recurrence rule', 'iarf-network'); ?></legend>
            <div class="iarf-cal-form-row">
                <div class="iarf-cal-form-group">
                    <label for="iarf-cal-series-interval"><?php esc_html_e('Repeat every', 'iarf-network'); ?></label>
                    <input id="iarf-cal-series-interval" name="interval" type="number" min="1" max="52" step="1" value="1" required>
                </div>
                <div class="iarf-cal-form-group">
                    <label for="iarf-cal-series-frequency"><?php esc_html_e('Unit', 'iarf-network'); ?></label>
                    <select id="iarf-cal-series-frequency" name="freq">
                        <option value="DAILY"><?php esc_html_e('Day(s)', 'iarf-network'); ?></option>
                        <option value="WEEKLY" selected><?php esc_html_e('Week(s)', 'iarf-network'); ?></option>
                        <option value="MONTHLY"><?php esc_html_e('Month(s)', 'iarf-network'); ?></option>
                        <option value="YEARLY"><?php esc_html_e('Year(s)', 'iarf-network'); ?></option>
                    </select>
                </div>
            </div>
            <fieldset data-series-weekly>
                <legend><?php esc_html_e('Weekdays', 'iarf-network'); ?></legend>
                <?php foreach ($worship_weekdays as $number => $label) : ?>
                    <label class="iarf-cal-toggle-label"><input type="checkbox" name="byweekday" value="<?php echo esc_attr((string) $number); ?>"> <?php echo esc_html($label); ?></label>
                <?php endforeach; ?>
                <small><?php esc_html_e('If none is selected, use the weekday of the first start.', 'iarf-network'); ?></small>
            </fieldset>
            <fieldset data-series-monthly hidden>
                <legend><?php esc_html_e('Monthly pattern', 'iarf-network'); ?></legend>
                <label for="iarf-cal-series-month-mode"><?php esc_html_e('Repeat by', 'iarf-network'); ?></label>
                <select id="iarf-cal-series-month-mode" name="month_mode">
                    <option value="date"><?php esc_html_e('Date of the month', 'iarf-network'); ?></option>
                    <option value="ordinal"><?php esc_html_e('Ordinal weekday (e.g. first Sunday)', 'iarf-network'); ?></option>
                </select>
                <div data-series-month-days>
                    <label for="iarf-cal-series-month-days"><?php esc_html_e('Month days, separated by commas', 'iarf-network'); ?></label>
                    <input id="iarf-cal-series-month-days" type="text" name="bymonthday" placeholder="1, 15, 31" maxlength="100">
                    <small><?php esc_html_e('Leave blank to use the first start day. Dates absent in a month are skipped.', 'iarf-network'); ?></small>
                </div>
                <div data-series-ordinal-panel hidden>
                    <div data-series-ordinal-rows></div>
                    <template data-series-ordinal-template>
                        <div class="iarf-cal-form-row" data-series-ordinal-row>
                            <select aria-label="<?php esc_attr_e('Ordinal', 'iarf-network'); ?>" data-series-ordinal>
                                <?php foreach ($worship_ordinals as $number => $label) : ?>
                                    <option value="<?php echo esc_attr((string) $number); ?>"><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select aria-label="<?php esc_attr_e('Weekday', 'iarf-network'); ?>" data-series-ordinal-weekday>
                                <?php foreach ($worship_weekdays as $number => $label) : ?>
                                    <option value="<?php echo esc_attr((string) $number); ?>"><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="button" class="iarf-cal-action-btn" data-series-remove-ordinal><?php esc_html_e('Remove', 'iarf-network'); ?></button>
                        </div>
                    </template>
                    <button type="button" class="iarf-cal-action-btn" data-series-add-ordinal><?php esc_html_e('Add weekday rule', 'iarf-network'); ?></button>
                </div>
            </fieldset>
            <details>
                <summary><?php esc_html_e('Seasonal restrictions and exceptions', 'iarf-network'); ?></summary>
                <fieldset>
                    <legend><?php esc_html_e('Months when the service takes place (leave all unchecked for every month)', 'iarf-network'); ?></legend>
                    <?php for ($month = 1; $month <= 12; $month++) : ?>
                        <label class="iarf-cal-toggle-label"><input type="checkbox" name="season_months" value="<?php echo esc_attr((string) $month); ?>"> <?php echo esc_html(wp_date('F', gmmktime(12, 0, 0, $month, 15, 2026), new DateTimeZone('UTC'))); ?></label>
                    <?php endfor; ?>
                </fieldset>
                <label for="iarf-cal-series-exclusions"><?php esc_html_e('Excluded local dates (YYYY-MM-DD, one per line)', 'iarf-network'); ?></label>
                <textarea id="iarf-cal-series-exclusions" name="exclude_dates" rows="3" maxlength="1200"></textarea>
            </details>
            <label for="iarf-cal-series-end-mode"><?php esc_html_e('End recurrence', 'iarf-network'); ?></label>
            <select id="iarf-cal-series-end-mode" name="end_mode">
                <option value="count"><?php esc_html_e('After a number of occurrences', 'iarf-network'); ?></option>
                <option value="until"><?php esc_html_e('On a specific local date', 'iarf-network'); ?></option>
            </select>
            <div data-series-count>
                <label for="iarf-cal-series-count"><?php esc_html_e('Number of occurrences (maximum 100)', 'iarf-network'); ?></label>
                <input id="iarf-cal-series-count" type="number" name="count" min="1" max="100" step="1" value="12" required>
            </div>
            <div data-series-until hidden>
                <label for="iarf-cal-series-until"><?php esc_html_e('Inclusive end date', 'iarf-network'); ?></label>
                <input id="iarf-cal-series-until" type="date" name="until">
            </div>
        </fieldset>

        <fieldset class="iarf-cal-form-group">
            <legend><?php esc_html_e('Review the dated occurrences', 'iarf-network'); ?></legend>
            <button type="button" class="iarf-cal-action-btn" data-series-preview><?php esc_html_e('Check schedule and existing events', 'iarf-network'); ?></button>
            <p data-series-status role="status" aria-live="polite"></p>
            <div data-series-review hidden>
                <ol data-series-dates style="max-height: 16rem; overflow: auto;"></ol>
                <div data-series-conflicts role="status"></div>
                <div data-series-reviewed-template></div>
                <label class="iarf-cal-toggle-label"><input type="checkbox" data-series-confirm> <span data-series-confirm-label><?php esc_html_e('I have checked the actual source, duration and all listed dates, and approve publishing this series.', 'iarf-network'); ?></span></label>
            </div>
        </fieldset>
        <div class="iarf-cal-form-footer">
            <button type="button" class="iarf-cal-cancel-btn" data-series-back><?php esc_html_e('Back', 'iarf-network'); ?></button>
            <button type="submit" class="iarf-cal-submit-btn" data-series-publish disabled><?php esc_html_e('Publish reviewed dates', 'iarf-network'); ?></button>
        </div>
    </form>
</section>
