import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

const emails = read('../wp-content/plugins/iarf-network/inc/notifications/emails.php');
const activity = read('../wp-content/plugins/iarf-network/inc/notifications/handlers-activity.php');
const mentions = read('../wp-content/plugins/iarf-network/inc/notifications/handlers-mentions.php');
const chat = read('../wp-content/plugins/iarf-network/inc/notifications/handlers-chat.php');
const rosterReminders = read(
    '../wp-content/plugins/iarf-network/inc/notifications/roster-reminders.php',
);
const personalCalendar = read(
    '../wp-content/plugins/iarf-network/inc/services/class-personal-calendar-reminder-service.php',
);
const groupService = read(
    '../wp-content/plugins/iarf-network/inc/services/class-group-service.php',
);
const lms = read(
    '../wp-content/plugins/iarf-network/inc/lms/services/class-notification-service.php',
);
const calendarTemplates = read(
    '../wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-email-templates.php',
);

test('notification email API separates inbox subjects from presentation metadata', () => {
    assert.match(emails, /function iarf_send_notification_email\( \$args \)/);
    assert.match(emails, /'display_title'\s*=>/);
    assert.match(emails, /'header_label'\s*=>/);
    assert.match(emails, /'preheader'\s*=>/);
    assert.match(emails, /'author_verb'\s*=>/);
    assert.match(emails, /'show_reply_tip'\s*=>/);
    assert.match(emails, /'footer_note'\s*=>/);
    assert.match(emails, /Prefer iarf_send_notification_email\(\)/);
});

test('shared action rows are content-bottom by default and support one secondary action', () => {
    assert.match(emails, /function iarf_build_html_email_cta_row/);
    assert.match(
        emails,
        /\$cta_placement = 'after_title' === \$cta_placement \? 'after_title' : 'bottom'/,
    );
    assert.match(emails, /'cta_placement'\s*=> 'bottom'/);
    assert.match(emails, /\$secondary_button\['link'\]/);
});

test('discussion notifications use semantic headings, verbs, and shared CTAs', () => {
    assert.match(activity, /'display_title' => __\( 'New reply', 'iarf-network' \)/);
    assert.match(activity, /'author_verb' => __\( 'replied:', 'iarf-network' \)/);
    assert.match(activity, /'header_label' => __\( 'Discussion', 'iarf-network' \)/);
    assert.match(mentions, /\$display_title = __\( 'You were mentioned', 'iarf-network' \)/);
    assert.match(mentions, /\$display_title = __\( 'Meeting invitation', 'iarf-network' \)/);
    assert.match(mentions, /\$header_label = __\( 'Meeting', 'iarf-network' \)/);
    assert.match(mentions, /'Open scheduling poll'/);
    assert.match(mentions, /'show_author_header' => false/);
    assert.match(activity, /'display_title' => __\( 'Your post was shared', 'iarf-network' \)/);
    assert.match(activity, /'show_author_header' => false/);
});

test('meeting notifications keep resources in content and actions at the bottom', () => {
    assert.match(
        activity,
        /\$email_display_title = __\( 'Choose a meeting time', 'iarf-network' \)/,
    );
    assert.match(activity, /\$email_display_title = __\( 'Meeting scheduled', 'iarf-network' \)/);
    assert.match(activity, /\$email_header_label = __\( 'Meeting', 'iarf-network' \)/);
    assert.match(
        activity,
        /<strong>\" \. esc_html\( __\( 'Meeting resources', 'iarf-network' \) \) \. \"<\/strong>/,
    );
    assert.match(activity, /esc_html\( \$artifact_title \)/);
    assert.doesNotMatch(activity, />Meeting folder<\/a>/);
    assert.match(activity, /'cta_placement' => 'bottom'/);
    assert.doesNotMatch(activity, /'after_title'\s*:\s*'bottom'/);
});

test('chat keeps its action after new messages but before older history using the shared CTA row', () => {
    assert.match(
        chat,
        /iarf_build_html_email_cta_row\( \$link, __\( 'Reply in App', 'iarf-network' \) \)/,
    );
    assert.match(chat, /iarf_build_html_email_reply_tip\(\)/);
    assert.match(
        chat,
        /'header_label' => _x\( 'Message', 'noun: chat email header label', 'iarf-network' \)/,
    );
    assert.match(chat, /\{\$reply_button_html\}[\s\S]*\{\$history_html\}/);
});

test('course emails use the modern shell and shared action rows', () => {
    assert.match(lms, /'header_label'\s*=> __\( 'Course', 'iarf-network' \)/);
    assert.match(
        lms,
        /iarf_send_notification_email\([\s\S]*'link' => \$course_link,[\s\S]*'button_text' => \$text\['/,
    );
    // The hour-before reminder says it starts soon; the day-before one keeps its title.
    assert.match(
        lms,
        /\$display_title\s*= \$is_hour_before \? __\( 'Starting soon', 'iarf-network' \) : __\( 'Upcoming session', 'iarf-network' \)/,
    );
    assert.match(lms, /'display_title' => \$text\['display_title'\]/);
    assert.match(lms, /'button_text' => \$text\['primary_text'\]/);
    assert.match(lms, /'secondary_button' => \$text\['secondary_button'\]/);
    assert.match(
        lms,
        /'display_title' => \$is_share \? __\( 'Shared to a course', 'iarf-network' \) : \( \$is_announcement \? __\( 'Course announcement', 'iarf-network' \) : __\( 'Course discussion', 'iarf-network' \) \)/,
    );
    assert.match(
        lms,
        /'author_verb'\s*=> \$is_share \? __\( 'shared to a course:', 'iarf-network' \)/,
    );
});

// The words, dates and recipients of these mails are checked by the calendar_*_mail tests in PHP.
test('calendar and roster templates route through the shared email shell', () => {
    for (const template of [
        'get_roster_email_template',
        'get_html_email_template',
        'get_html_group_notification_template',
        'get_html_reminder_email_template',
    ]) {
        const start = calendarTemplates.indexOf(`function ${template}(`);
        assert.notEqual(start, -1, `${template} is missing`);
        const end = calendarTemplates.indexOf('private static function', start);
        assert.match(
            calendarTemplates.slice(start, end === -1 ? undefined : end),
            /return iarf_get_email_template\(/,
            `${template} does not use the shared shell`,
        );
    }
});

test('transactional account, group, roster, and personal calendar emails have meaningful labels', () => {
    assert.match(emails, /'header_label' => __\( 'Account'/);
    assert.match(emails, /'footer_text' => \$brand\['organisation_name'\]/);
    assert.match(emails, /transactional account email from %s/);
    assert.match(groupService, /'header_label' => __\( 'Group'/);
    assert.match(groupService, /because you were added to a %s group/);
    assert.match(rosterReminders, /'header_label' => __\( 'Roster', 'iarf-network' \)/);
    assert.match(personalCalendar, /'header_label' => __\( 'Calendar', 'iarf-network' \)/);
    assert.doesNotMatch(
        personalCalendar,
        /coordinated with your other IARF calendar and course reminders/,
    );
});
