import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relative) => fs.readFileSync(path.join(frontendRoot, relative), 'utf8');
const app = read('src/App.tsx');
const api = read('src/api/calendar.ts');
const calendar = read('src/features/calendar/pages/PersonalCalendar.tsx');
const personalEventModal = read('src/features/calendar/components/PersonalEventFormModal.tsx');
const personalEventUtils = read('src/features/calendar/components/PersonalEventFormModal.utils.ts');
const styles = read('src/index.css');
const exportDialog = read('src/features/calendar/components/CalendarExportDialog.tsx');
const calendarExport = read('src/features/calendar/utils/calendarExport.ts');
const reminderControls = read('src/features/calendar/components/CalendarReminderControls.tsx');
const workspaceControls = read('src/features/calendar/components/CalendarWorkspaceControls.tsx');
const tours = read('src/features/directory/pages/MemberTours.tsx');
const memberTabs = read('src/features/directory/profile/memberTabs.ts');
const preloads = read('src/shared/navigation/routePreloads.tsx');
const sidebarMenu = read('src/shared/components/sidebar/menu.ts');

test('Calendar is a protected, lazy-loaded profile workspace route with a guarded alias', () => {
    assert.match(app, /path=\{\s*`\$\{ROOT\}\/calendar`\s*\}[\s\S]*OwnProfileCalendarRoute/);
    assert.match(app, /path=\{\s*`\$\{ROOT\}\/calendar`\s*\}[\s\S]*ProtectedRoute/);
    assert.match(app, /path=\{\s*`\$\{ROOT\}\/calendar`\s*\}[\s\S]*AuthenticatedRoute/);
    assert.doesNotMatch(
        app,
        /path=\{\s*`\$\{ROOT\}\/calendar`\s*\}[\s\S]{0,600}Navigate\s+to=\{\s*`\$\{ROOT\}\/members\//,
    );
    assert.match(app, /<Route\s+path="calendar"\s+element=\{<OwnProfileCalendarRoute \/>/);
    assert.match(
        app,
        /encodeURIComponent\(\s*ownSlug\s*\)[\s\S]*\/calendar[\s\S]*location\.search[\s\S]*location\.hash/,
    );
    assert.match(app, /AuthenticatedRoute>[\s\S]*<PersonalCalendar/);
    assert.match(preloads, /import\('@\/features\/calendar\/pages\/PersonalCalendar'\)/);
    assert.match(preloads, /path === '\/calendar'[\s\S]*preload\(PersonalCalendar\)/);
    assert.match(preloads, /path\.includes\('\/calendar'\)[\s\S]*preload\(PersonalCalendar\)/);
    assert.match(memberTabs, /id: 'calendar',\s*label: __\('Calendar', 'iarf-network'\)/);
    assert.match(
        sidebarMenu,
        /label: __\('Calendar', 'iarf-network'\),\s*href: `\$\{me\}\/calendar`/,
    );
});

test('personal Calendar API remains actor-scoped and mutation-safe', () => {
    assert.match(api, /iarf\/v1\/members\/me\/calendar/);
    assert.match(api, /calendar\/saved\/\$\{eventId\}/);
    assert.match(api, /calendar_event_id_or_source_reference/);
    assert.match(api, /members\/me\/calendar\/export/);
    assert.match(api, /members\/me\/calendar\/feed/);
    assert.doesNotMatch(api, /members\/\$\{userId\}\/calendar/);
});

test('private calendar events have typed actor-scoped CRUD, preview, and revision contracts', () => {
    assert.match(api, /calendar\/personal-events\/preview/);
    assert.match(api, /calendar\/personal-events'/);
    assert.match(api, /calendar\/personal-events\/\$\{eventId\}/);
    assert.match(api, /idempotency_key: string/);
    assert.match(api, /expected_revision: number/);
    assert.match(api, /client\s*\.patch/);
    assert.match(api, /data: \{ expected_revision: expectedRevision \}/);
});

test('private-event form converts timezone-aware times and humane inclusive all-day dates', () => {
    assert.match(personalEventUtils, /inputToUTC\(values\.start, values\.timezone\)/);
    assert.match(personalEventUtils, /inputToUTC\(values\.end, values\.timezone\)/);
    assert.match(personalEventUtils, /The end must be after the start/);
    assert.match(personalEventUtils, /end: addCalendarDays\(values\.end, 1\)/);
    assert.match(personalEventUtils, /the API receives an exclusive boundary/i);
    assert.match(personalEventUtils, /createPersonalCalendarIdempotencyKey/);
    assert.match(personalEventModal, /useState\(createPersonalCalendarIdempotencyKey\)/);
    assert.match(personalEventModal, /buildPersonalCalendarPatch\(form, expectedRevision\)/);
    assert.match(personalEventModal, /fieldset\s+disabled=\{!editReady\}/);
});

test('calendar page gates private mutations by owner actions and keeps task deadlines non-remindable', () => {
    assert.match(calendar, /key: 'personal', label: __\('Personal'/);
    assert.match(calendar, /key: 'task',[\s\S]{0,80}label: __\('Tasks'/);
    assert.match(calendar, /item\.sources\.includes\('personal'\)/);
    assert.match(calendar, /item\.sources\.includes\('task'\)/);
    assert.match(calendar, /selected\.owner_actions\?\.can_edit/);
    assert.match(calendar, /selected\.owner_actions\?\.can_delete/);
    assert.match(calendar, /deletePersonalCalendarEvent\(eventId, expectedRevision\)/);
    assert.match(calendar, /selected\.reminder_supported !== false/);
    assert.match(calendar, /Reminders are not available for task deadlines/);
    assert.match(calendar, /Add private event/);
    assert.match(calendar, /eventContent=\{\s*\(arg\)\s*=>\s*calendarEventContent\(\s*arg,/);
    assert.match(calendar, /line-clamp-2/);
    assert.match(calendar, /!compactMonth/);
    assert.match(calendar, /personal-calendar-event-content/);
    assert.match(calendar, /title=\{arg\.event\.title\}/);
    assert.match(personalEventModal, /titleRef\.current\?\.focus\(\)/);
    assert.match(personalEventModal, /toggleAllDay/);
});

test('workspace merges and filters Calendar, group, meeting, course, and saved sources', () => {
    assert.match(calendar, /Group events/);
    assert.match(calendar, /Meetings/);
    assert.match(calendar, /Courses/);
    assert.match(calendar, /Saved events/);
    assert.match(calendar, /Linked items are merged automatically/);
    assert.match(calendar, /item\.sources\.includes\('meeting'\)/);
    assert.match(calendar, /item\.sources\.includes\('course'\)/);
    assert.match(calendar, /item\.saved/);
});

test('FullCalendar is route-scoped and the list/detail fallback is accessible', () => {
    assert.match(calendar, /@fullcalendar\/react/);
    assert.match(calendar, /dayGridMonth,timeGridWeek,listMonth/);
    assert.match(calendar, /@fullcalendar\/react/);
    assert.match(calendar, /timeZone=\{displayTimezone\}/);
    assert.match(calendar, /const \[listRange\] = useState\(initialRange\)/);
    assert.match(calendar, /activeRange = viewMode === 'list' \? listRange : calendarRange/);
    assert.match(calendar, /queryKey: \['personal-calendar', queryFrom, queryTo\]/);
    assert.match(
        calendar,
        /viewMode === 'calendar'[\s\S]*items\.length === 0[\s\S]*calendar arrows[\s\S]*<FullCalendar/,
    );
    assert.match(calendar, /items\.length === 0[\s\S]*Nothing in this timeline/);
    assert.match(calendar, /useModalDialog\(/);
    assert.match(calendar, /role="status"/);
    assert.match(calendar, /sm:grid-cols-\[14rem_minmax\(0,1fr\)_auto\]/);
    assert.match(calendar, /<time\s+dateTime=\{\s*item\.start\s*\|\|\s*undefined\s*\}/);
    assert.doesNotMatch(calendar, /min-w-\[11rem\]/);
});

test('mobile month view uses themed controls and compact, readable event titles', () => {
    assert.match(calendar, /personal-calendar-grid/);
    assert.match(calendar, /matchMedia\('\(max-width: 639px\)'\)/);
    assert.match(
        calendar,
        /eventDisplay=\{\s*isCompactCalendar && calendarView === 'dayGridMonth'\s*\?\s*'list-item'\s*:\s*'block'\s*\}/,
    );
    assert.match(calendar, /setAttribute\('title', info\.event\.title\)/);
    assert.match(calendar, /setAttribute\('aria-label', info\.event\.title\)/);
    assert.match(styles, /\.personal-calendar-grid \.iarf-fc \.iarf-fc-button-primary/);
    assert.match(styles, /grid-template-columns: minmax\(0, 1fr\) auto/);
    assert.match(styles, /\.iarf-fc-toolbar-title[\s\S]*white-space: nowrap/);
    assert.match(styles, /\.iarf-fc-dayGridMonth-view \.iarf-fc-event-main[\s\S]*min-width: 0/);
    assert.match(
        styles,
        /\.iarf-fc-dayGridMonth-view\s+\.personal-calendar-event-content[\s\S]*max-width:\s*100%/,
    );
    assert.match(calendar, /line-clamp-2/);
    assert.match(styles, /\.iarf-fc-dayGridMonth-view \.iarf-fc-daygrid-event-dot/);
});

test('saved views, timezone selection, and conflict review are persisted actor preferences', () => {
    assert.match(api, /members\/me\/calendar\/preferences/);
    assert.match(api, /expected_revision/);
    assert.match(workspaceControls, /Saved views/);
    assert.match(workspaceControls, /Intl|timezones|Time zone/);
    assert.match(workspaceControls, /conflict_warnings/);
    assert.match(calendar, /conflictsOnly/);
    assert.match(calendar, /all-day entries are not treated as conflicts/i);
    assert.match(calendar, /conflict_count/);
});

test('Views & settings saves as the member goes, through one queue that respects the revision guard', () => {
    const queue = read('src/features/calendar/utils/preferenceSaveQueue.ts');
    // The same picker as Settings, Preferences; no separate save buttons.
    assert.match(workspaceControls, /<TimezoneCombobox[\s\S]*?onChange=\{chooseTimezone\}/);
    assert.doesNotMatch(workspaceControls, /Save time zone|Save defaults|Calendar workspace/);
    assert.match(
        workspaceControls,
        /__\('Times in', 'iarf-network'\)[\s\S]{0,200}formatTimezoneLabel\(draft\.timezone\)/,
    );
    assert.match(workspaceControls, /createPreferenceSaveQueue\(/);
    assert.match(workspaceControls, /saveQueue\(\)\.enqueue\(updater/);
    assert.doesNotMatch(workspaceControls, /useMutation/);
    // Every request carries the revision the previous one returned.
    assert.match(queue, /expected_revision: latest\.revision/);
    assert.match(queue, /latest = saved/);
    // A real conflict still reaches the member.
    assert.match(workspaceControls, /Calendar settings changed elsewhere or could not be saved/);
    // At least one reminder channel stays ticked.
    assert.match(workspaceControls, /disabled=\{\s*checked && draft\.channels\.length === 1\s*\}/);
    // The page no longer remounts the controls on every save, which closed the panel.
    assert.doesNotMatch(calendar, /<CalendarWorkspaceControls\s+key=/);
    // Headings, help and first controls line up on a computer.
    assert.match(workspaceControls, /lg:grid-rows-subgrid/);
    assert.match(workspaceControls, /All changes saved/);
    // On the site the theme adds a bottom margin to every paragraph and paints typed fields in its
    // own tone; neither shows in the local harness. Help lines opt out of the margin, and the view
    // name declares its type so it matches the two fields beside it.
    assert.match(workspaceControls, /const helpClassName = 'mb-0 /);
    assert.match(workspaceControls, /id="personal-calendar-view-name"\s+type="text"/);
});

test('private-event dialog: compact header, even field spacing and a zone only for timed events', () => {
    assert.doesNotMatch(personalEventModal, /Private calendar'|bg-gray-50 px-5/);
    assert.doesNotMatch(personalEventModal, /\u2014/);
    assert.match(
        personalEventModal,
        /Only you can see it\. It is included in your private calendar link, if you use one\./,
    );
    // The fieldset is a real box with its own gap: `contents` left every field touching the next.
    assert.match(
        personalEventModal,
        /<fieldset\s+disabled=\{!editReady\}\s+className="[^"]*\bgrid\b[^"]*\bgap-4\b[^"]*"/,
    );
    assert.doesNotMatch(personalEventModal, /className="contents"/);
    // Margin-based spacing loses to the app's fieldset reset, so the gaps are grid gaps.
    assert.doesNotMatch(personalEventModal, /space-y-/);
    assert.match(personalEventModal, /\{!form\.allDay && \(\s*<TimezoneCombobox/);
    assert.match(personalEventModal, /label=\{__\('Time zone', 'iarf-network'\)\}/);
    assert.doesNotMatch(personalEventModal, /Times are interpreted|'Timezone'/);
    assert.match(personalEventModal, /__\('All day', 'iarf-network'\)/);
    // The theme's paragraph margin would add a second gap under the header line and the zone hint.
    assert.match(personalEventModal, /id="personal-event-dialog-description"\s+className="mb-0 /);
    assert.match(personalEventModal, /descriptionClassName="mb-0"/);
});

test('timed reminders expose integrated coverage and remain distinct from announcements', () => {
    assert.match(api, /members\/me\/calendar\/reminders/);
    assert.match(api, /canonical_source_start_lead_channel/);
    assert.match(reminderControls, /you get one reminder, not two/);
    assert.match(reminderControls, /Announcements of new events are separate/);
    assert.match(reminderControls, /only one message will be delivered/);
    assert.match(reminderControls, /deletePersonalCalendarReminder/);
    assert.match(reminderControls, /upsertPersonalCalendarReminder/);
});

test('saved-event control is available without creating duplicate event records', () => {
    assert.match(calendar, /savePersonalCalendarEvent/);
    assert.match(calendar, /unsavePersonalCalendarEvent/);
    assert.match(calendar, /selected\.event_id > 0/);
    assert.doesNotMatch(calendar, /createEvent/);
});

test('calendar export supports stable sync, selected ICS downloads, and one-time Google adds', () => {
    assert.match(calendar, /label=\{__\('Export & sync'/);
    assert.match(calendar, /selected\.google_calendar_url/);
    assert.match(calendar, /Download calendar file/);
    assert.match(exportDialog, /Sync all/);
    assert.match(exportDialog, /Select events/);
    assert.match(exportDialog, /Changes update the same entries rather than adding copies/);
    assert.match(exportDialog, /Other calendars → \+ → From URL/);
    assert.match(exportDialog, /Reset private link/);
    assert.match(exportDialog, /navigator\.clipboard\.writeText/);
    assert.match(exportDialog, /downloadIcsFile\(calendarExport\)/);
    assert.match(calendarExport, /new Blob/);
});

test('calendar deep link ?sync=1 opens export dialog and close clears only sync', () => {
    assert.match(calendar, /get\(\s*['"]sync['"]\s*\)\s*===\s*['"]1['"]/);
    assert.match(calendar, /open=\{\s*exportOpen\s*\|\|\s*syncRequested\s*\}/);
    assert.match(calendar, /setExportOpen\(\s*false\s*\)/);
    assert.match(calendar, /next\.delete\(\s*['"]sync['"]\s*\)/);
    assert.match(calendar, /replace\s*:\s*true/);
    assert.match(calendar, /location\.hash/);
});

test('profile navigation exposes Calendar, Tours, and the translated Library workspace link', () => {
    assert.match(app, /<Route\s+path="tours"[\s\S]*<MemberTours/);
    assert.match(preloads, /MemberTours/);
    assert.match(memberTabs, /has_community_tours[\s\S]*\/tours/);
    assert.match(
        memberTabs,
        /id: 'library',\s*label: __\('My Library', 'iarf-network'\),\s*href: libraryUrl/,
    );
    assert.match(tours, /community-tour\/v1\/users\/me\/tours/);
    assert.match(tours, /isOwnProfile/);
    assert.match(tours, /Open tour/);
    assert.match(tours, /Tour group/);
    // Tour descriptions are read inertly, by the shared plain-text helper.
    assert.match(tours, /import \{ htmlToPlainText \} from '@\/shared\/utils\/plainText';/);
    assert.match(
        read('src/shared/utils/plainText.ts'),
        /new DOMParser\(\)\.parseFromString\(html, 'text\/html'\)/,
    );
    assert.match(tours, /htmlToPlainText\(tour\.description\)/);
});
