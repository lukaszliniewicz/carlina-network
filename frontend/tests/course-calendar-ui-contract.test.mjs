import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const root = new URL('../src/', import.meta.url);
const read = (relative) => fs.readFileSync(new URL(relative, root), 'utf8');

const courseToolbar = read('features/lms/pages/CourseView/header/CoursePageToolbar.tsx');
const courseGrid = read('features/lms/pages/CourseCatalog/CourseGrid.tsx');
const headerButton = read('features/lms/components/CourseCalendarHeaderButton.tsx');
const cardAction = read('features/lms/components/CourseCardCalendarAction.tsx');
const dialog = read('features/lms/components/CourseCalendarDialog.tsx');
const utils = read('features/lms/utils/courseCalendarExport.ts');

test('header calendar action sits beside Tour and is not limited to full access', () => {
    assert.match(
        courseToolbar,
        /<CourseCalendarHeaderButton\s+key=\{`calendar-\$\{course\.id\}`\}\s+course=\{course\}\s+compact\s*\/>/,
    );
    const actions = courseToolbar.slice(courseToolbar.indexOf('tour-actions'));
    assert.ok(
        actions.indexOf('CourseCalendarHeaderButton') < actions.indexOf('Take a tour'),
        'calendar button renders before the Tour button in .tour-actions',
    );
    assert.doesNotMatch(headerButton, /hasFullAccess/);
    assert.match(headerButton, /course\.status !== 'published'/);
    assert.match(headerButton, /courseHasUpcomingSessions\(course\)/);
    assert.match(headerButton, /aria-haspopup="dialog"/);
    assert.match(headerButton, /Add to calendar/);
});

test('catalogue cards expose a lazy calendar action outside nested links', () => {
    assert.match(
        courseGrid,
        /<CourseCardCalendarAction course=\{course\} language=\{contentLanguage\} \/>/,
    );
    assert.doesNotMatch(courseGrid, /<Link[^>]*>[^<]*<CourseCardCalendarAction/);
    assert.match(cardAction, /course\.status !== 'published'/);
    assert.match(cardAction, /course\.type === 'self-paced'/);
    assert.match(cardAction, /courseCatalogueGroup\(course\) === 'past'/);
    assert.match(cardAction, /cardHasFutureDate\(course\)/);
    assert.match(cardAction, /getCourse\(course\.slug \|\| course\.id/);
    const renderSection = cardAction
        .slice(0, cardAction.indexOf('const load'))
        .split('\n')
        .filter((line) => !line.trim().startsWith('import '))
        .join('\n');
    assert.doesNotMatch(renderSection, /getCourse\(/);
    assert.match(cardAction, /Retry loading calendar details/);
    assert.match(cardAction, /aria-busy/);
});

test('dialog recomputes upcoming sessions at open and skips the chooser for single sessions', () => {
    assert.match(dialog, /flattenUpcomingCourseSessions\(course, openedAt\)/);
    assert.match(dialog, /sessions\.length > 1/);
    assert.match(dialog, /Save all %d upcoming sessions \(\.ics\)/);
    assert.match(dialog, /courseSessionPath\(course, session\.sessionId\)/);
    assert.doesNotMatch(dialog, /parentId \?\? session\.sessionId/);
    assert.match(dialog, /year: 'numeric'/);
    assert.match(dialog, /timeZoneName/);
    assert.doesNotMatch(dialog, /—/);
    assert.match(dialog, /<dialog/);
    assert.match(dialog, /onCancel/);
    assert.match(dialog, /aria-labelledby/);
});

test('dialog copy stays honest about snapshots and desktop Google import', () => {
    assert.match(dialog, /Saved events do not update automatically/);
    assert.match(dialog, /Prefer automatic updates\?/);
    assert.match(dialog, /for all your enrolled courses and meetings/);
    assert.doesNotMatch(dialog, /download it again/);
    assert.match(dialog, /Settings → Import & export → Import/);
    assert.match(dialog, /on a computer/);
    assert.doesNotMatch(dialog, /one-click/i);
    assert.match(dialog, /can_view_content === false/);
    assert.match(dialog, /Joining details are not/);
    assert.match(dialog, /do not gain joining\s+details later/);
    assert.match(dialog, /target="_blank"/);
    assert.match(dialog, /rel="noopener noreferrer"/);
    assert.match(dialog, /outlookCalendarUrlsForSession/);
    assert.match(dialog, /import \{ downloadIcsFile \}/);
    assert.doesNotMatch(dialog, /await import\(/);
    assert.match(utils, /outlook\.live\.com/);
    assert.match(utils, /outlook\.office\.com/);
});

test('dialog sync note links signed-in owners to their profile and guests through login', () => {
    assert.match(dialog, /Prefer automatic updates\?/);
    assert.match(dialog, /Set up calendar sync once/);
    assert.match(dialog, /for all your enrolled courses and meetings/);
    assert.match(dialog, /app_root/);
    assert.match(dialog, /encodeURIComponent\(settings\.user_slug\)/);
    assert.match(dialog, /\/calendar\?sync=1/);
    assert.match(dialog, /getSafeNavigationHref/);
    assert.match(dialog, /redirect_to/);
    assert.match(dialog, /signedIn \? calendarPath : loginUrl/);
    assert.match(dialog, /Sign in to set up calendar sync once/);
});

test('exports use only authorized fields and never invite or bypass', () => {
    assert.doesNotMatch(utils, /ATTENDEE/);
    assert.doesNotMatch(utils, /ORGANIZER/);
    assert.doesNotMatch(utils, /'METHOD:REQUEST'/);
    assert.match(utils, /'METHOD:PUBLISH'/);
    assert.doesNotMatch(utils, /zoom_meeting_id/);
    assert.match(utils, /isSafeHttpUrl/);
    assert.match(utils, /plainTextTitle/);
    assert.match(utils, /stripControlCharacters/);
    assert.doesNotMatch(utils, /parent\?\.description/);
    assert.doesNotMatch(utils, /manual_zoom_url.*fallback|fallback.*manual_zoom_url/i);
    assert.doesNotMatch(cardAction, /zoom/);
    assert.doesNotMatch(dialog, /zoom_meeting_id/);
    assert.doesNotMatch(dialog, /window\.open/);
});
