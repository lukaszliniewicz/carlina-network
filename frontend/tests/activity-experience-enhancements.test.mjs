import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(frontendRoot, relativePath), 'utf8');

test('the rich-text toolbar offers both list types and adapts labels to its own width', () => {
    const editor = read('src/shared/components/RichTextEditor.tsx');
    const styles = read('src/index.css');

    assert.match(editor, /const listMenu = useMenuButton\(\)/);
    assert.match(editor, /toggleBulletList\(\)/);
    assert.match(editor, /toggleOrderedList\(\)/);
    assert.match(editor, /Bulleted list/);
    assert.match(editor, /Numbered list/);
    assert.match(editor, /wideLabel: __\('Diagram', 'iarf-network'\)/);
    assert.match(editor, /wideLabel: __\('Time', 'iarf-network'\)/);
    assert.match(styles, /\.iarf-rich-text-editor\s*\{[\s\S]*container-type:\s*inline-size/);
    assert.match(styles, /@container \(max-width: 30rem\)/);
});

test('mobile reply editors hide avatars, preserve a compact action footer, and disclose secondary formatting', () => {
    const activityThread = read('src/features/activity/components/ActivityThread.tsx');
    const replyForm = read('src/features/activity/components/ActivityReplyForm.tsx');
    const editor = read('src/shared/components/RichTextEditor.tsx');
    const styles = read('src/index.css');

    assert.equal(
        (activityThread.match(/hidden sm:flex flex-shrink-0 relative z-10/g) || []).length,
        2,
    );
    assert.match(activityThread, /w-full bg-gray-100[\s\S]*sm:flex-1/);
    assert.match(activityThread, /w-full min-w-0 pt-1 sm:flex-1/);

    assert.match(replyForm, /flex flex-nowrap items-center justify-between gap-1 sm:gap-2/);
    assert.match(replyForm, /aria-label=\{__\('Add attachments', 'iarf-network'\)\}/);
    assert.match(replyForm, /__\('Hide video link input', 'iarf-network'\)/);
    assert.match(replyForm, /__\('Add YouTube or Vimeo video', 'iarf-network'\)/);
    assert.match(
        replyForm,
        /<span className="sr-only sm:not-sr-only">[\s\S]{0,80}?Attachments[\s\S]{0,80}?<\/span>/,
    );
    assert.match(
        replyForm,
        /<span className="sr-only sm:not-sr-only">[\s\S]{0,80}?YouTube[\s\S]{0,80}?<\/span>/,
    );
    assert.match(replyForm, /shrink-0 whitespace-nowrap[\s\S]*Cancel/);
    assert.match(replyForm, /flex shrink-0 items-center gap-2 whitespace-nowrap[\s\S]*Reply/);
    assert.match(replyForm, /aria-label=\{__\('Remove video', 'iarf-network'\)\}/);

    assert.match(editor, /showMoreFormatting/);
    assert.match(editor, /moreFormattingMenuId/);
    assert.match(editor, /aria-label=\{__\('More formatting', 'iarf-network'\)\}/);
    assert.match(editor, /aria-controls=\{moreFormattingMenuId\}/);
    assert.match(editor, /aria-haspopup="menu"/);
    assert.match(editor, /role="menu"/);
    assert.match(editor, /role=\{inMoreMenu \? 'menuitem' : undefined\}/);
    assert.match(editor, /closeOnOutsidePointer/);
    assert.match(editor, /closeOnEscape/);
    assert.match(editor, /secondaryToolbarActions/);
    assert.match(editor, /moreFormattingActions/);
    assert.match(editor, /handleMarkdownFileCommand/);
    assert.match(editor, /handleMarkdownPasteCommand/);
    assert.match(styles, /@container \(max-width: 30rem\)/);
    assert.match(styles, /\.iarf-rich-text-toolbar__secondary-actions\s*\{\s*display:\s*none/);
    assert.match(
        styles,
        /\.iarf-rich-text-toolbar__more-formatting\s*\{\s*display:\s*inline-block/,
    );
});

test('activity sidebars are collapsible on all activity surfaces and default to expanded', () => {
    const sidebar = read('src/features/activity/components/CollapsibleActivitySidebar.tsx');
    const activityFeed = read('src/features/activity/pages/ActivityFeed.tsx');
    const feedView = read('src/features/activity/pages/FeedView.tsx');
    const groupDiscussion = read('src/features/groups/pages/GroupDiscussion.tsx');

    assert.match(sidebar, /const STORAGE_KEY = 'iarf_activity_sidebar_collapsed'/);
    assert.match(sidebar, /if \(typeof window === 'undefined'\) return false/);
    assert.match(sidebar, /Collapse activity sidebar/);
    assert.match(sidebar, /Expand activity sidebar/);
    for (const surface of [activityFeed, feedView, groupDiscussion]) {
        assert.match(surface, /<CollapsibleActivitySidebar/);
    }
});

test('activity chrome uses aligned breadcrumbs, pin icons, compact quotes, and hover scrollbars', () => {
    const breadcrumbs = read('src/features/activity/components/ForumBreadcrumbs.tsx');
    const header = read('src/features/activity/components/ActivityHeader.tsx');
    const actions = read('src/features/activity/components/ActivityActions.tsx');
    const icons = read('src/shared/components/Icon.tsx');
    const styles = read('src/index.css');
    const shellStyles = read('src/styles/network-shell-chrome.css');

    assert.match(breadcrumbs, /!m-0[\s\S]*!p-0/);
    assert.match(header, /name="pin"/);
    assert.match(actions, /isPinned \? 'pin-off' : 'pin'/);
    assert.match(icons, /thumbtack:\s*Pin/);
    assert.match(styles, /padding:\s*0\.25rem 0 0\.25rem 0\.875rem/);
    assert.match(styles, /margin-top:\s*0\.5rem/);
    // Hover-only bar (10 December): Chrome gets the -webkit- parts and a repaint on the panel's
    // own style, Firefox the standard properties.
    assert.match(
        shellStyles,
        /\.sidebar-panel-primary:is\(:hover, :focus-within\)::-webkit-scrollbar-thumb/,
    );
    assert.match(
        shellStyles,
        /\.sidebar-panel-primary:is\(:hover, :focus-within\) \{\s*caret-color: currentColor/,
    );
    assert.match(
        shellStyles,
        /@supports not selector\(::-webkit-scrollbar\)[\s\S]*scrollbar-color:\s*transparent transparent/,
    );
});

test('notification totals use the count endpoint without fetching notification pages', () => {
    const counts = read('src/shared/components/sidebar/useSidebarCounts.ts');
    assert.match(counts, /iarf\/v1\/notifications\/unread-count/);
    assert.doesNotMatch(counts, /notifications\?is_new=1|shellRestGetCollectionTotal/);
});

test('quick messages use nearly the full viewport while open', () => {
    const widget = read('src/features/messaging/components/QuickMessagesWidget.tsx');
    const launcher = read('src/features/messaging/components/QuickMessagesShellLauncher.tsx');

    assert.match(widget, /isOpen[\s\S]*isDesktop\s*\? 12/);
    assert.match(widget, /h-\[calc\(100dvh-1\.5rem\)\]/);
    assert.match(widget, /onClose\?: \(\) => void/);
    assert.match(widget, /onClick=\{handleClose\}/);
    assert.doesNotMatch(widget, /\{!isMaximized && !isOpen && \(/);
    assert.match(launcher, /UniversalFloatingActionLauncher/);
    assert.doesNotMatch(widget, /max-h-\[600px\]/);
});

test('meeting cards consolidate poll, calendar, Zoom, and document actions', () => {
    const cards = read('src/shared/components/ActivityCardFactory.tsx');

    // The service is named from the link (video-service.test.ts holds the names).
    assert.match(cards, /aria-label=\{joinServiceLabel\(meeting\.zoom_join_url\)\}/);
    assert.match(cards, /flex flex-col items-stretch sm:flex-row/);
    assert.match(cards, /sm:order-first sm:w-32 sm:flex-col sm:rounded-b-none sm:rounded-l-xl/);
    assert.match(
        cards,
        /flex-1 flex-row items-center justify-center gap-2[\s\S]*sm:flex-col sm:gap-0/,
    );
    assert.match(
        cards,
        /items-center justify-center gap-2 rounded-lg border border-white\/70 bg-transparent/,
    );
    assert.match(cards, /flex flex-col items-center text-center/);
    assert.match(cards, /__\('Join', 'iarf-network'\)/);
    assert.match(cards, /<span>\s*\{videoServiceName\(meeting\.zoom_join_url\) \|\|/);
    assert.doesNotMatch(cards, /border border-white\/70 bg-white\/10/);
    assert.match(cards, /Add to calendar/);
    assert.match(cards, /aria-controls=\{documentsId\}/);
    assert.match(cards, /artifact\.title\s*\|\|\s*artifact\.file_name/);
    assert.match(cards, /Open scheduling poll/);
    assert.doesNotMatch(cards, /Scheduling Poll Open/);
    assert.doesNotMatch(cards, /Date will be set by poll/);
    assert.match(cards, /Google Calendar/);
    assert.match(cards, /Download ICS/);
    assert.match(cards, /buildGoogleCalendarUrl/);
});

test('course activity cards load real course metadata with resilient fallbacks', () => {
    const cards = read('src/shared/components/ActivityCardFactory.tsx');

    assert.match(cards, /case 'new_course':[\s\S]*<CourseActivityCard/);
    assert.match(cards, /queryFn: \(\) => getCourse\(courseId/);
    assert.match(cards, /resolveCatalogueCardImage\(course \?\? null\)/);
    assert.match(cards, /course\?\.description/);
    assert.match(cards, /contributor\.role === 'instructor'/);
    assert.doesNotMatch(cards, /course\?\.manager\?\.avatar/);
    assert.doesNotMatch(cards, /course\?\.manager\?\.name/);
    assert.match(cards, /'Instructor', 'iarf-network'/);
});

test('shared activity cards preserve word spacing when collapsing HTML paragraphs', () => {
    const cards = read('src/shared/components/ActivityCardFactory.tsx');

    assert.match(
        cards,
        /case 'activity_share':[\s\S]*const rawText = htmlToPlainText\(contentHtml\)/,
    );
    assert.doesNotMatch(
        cards,
        /case 'activity_share':[\s\S]*contentHtml\.replace\(\/<\[\^>\]\+>\/g, ''\)/,
    );
});

test('visible reply totals use the full comment tree', () => {
    const activityItem = read('src/features/activity/components/ActivityItem.tsx');
    const actions = read('src/features/activity/components/ActivityActions.tsx');
    const compact = read('src/features/activity/components/CompactActivityCard.tsx');

    assert.match(activityItem, /getActivityReplyCount\(item\)/);
    assert.match(activityItem, /commentCount=\{replyCount\}/);
    assert.match(actions, /commentCount: number/);
    assert.match(compact, /\{replyCount\}/);
});

test('group composer exposes capability-gated poll and meeting creation actions', () => {
    const groupDiscussion = read('src/features/groups/pages/GroupDiscussion.tsx');

    assert.match(groupDiscussion, /onSchedulingPoll=\{\s*canCreateSchedulingPoll \?/);
    assert.match(groupDiscussion, /onMeeting=\{canCreateMeeting \?/);
    assert.match(groupDiscussion, /navSlugs\.has\('polls'\)/);
    assert.match(groupDiscussion, /navSlugs\.has\('meetings'\)/);
    assert.match(groupDiscussion, /<PollCreateModal/);
    assert.match(groupDiscussion, /<MeetingFormModal/);
    assert.match(groupDiscussion, /settings\.is_site_admin/);
});

test('opinion polls retain shared validation with optional preview and immediate publication', () => {
    const modal = read('src/shared/components/PostUpdateModal.tsx');

    assert.match(modal, /<PostPreview/);
    assert.match(modal, /MAX_OPINION_POLL_OPTIONS/);
    assert.match(modal, /MAX_OPINION_POLL_TEXT_LENGTH/);
    assert.match(modal, /Poll options must be unique/);
});

test('failed publications retain the draft', () => {
    const undoContext = read('src/shared/context/UndoContext.tsx');
    const activityFeed = read('src/features/activity/pages/ActivityFeed.tsx');
    const feedView = read('src/features/activity/pages/FeedView.tsx');

    assert.match(undoContext, /await executeApiCall\(payload\)/);
    assert.match(undoContext, /await api\.delete/);
    assert.match(undoContext, /snapshot: action\.snapshot/);
    assert.match(activityFeed, /isComposerOpen \|\| Boolean\(restoredDraft\)/);
    assert.match(feedView, /isModalOpen \|\| Boolean\(restoredDraft\)/);
});

test('the hub layout toggle says which layout is shown and starts on the Feed', () => {
    const activityFeed = read('src/features/activity/pages/ActivityFeed.tsx');
    const groupDiscussion = read('src/features/groups/pages/GroupDiscussion.tsx');

    assert.match(activityFeed, /useState<FeedLayout>\('feed'\)/);
    for (const surface of [activityFeed, groupDiscussion]) {
        assert.match(surface, /<FeedToolbar \{\.\.\.filters\} \/>/);
        assert.match(surface, /<FeedPhoneBar\s/);
    }
});

test('a post title without a group and Copy link fall back to the post page, never the hub', () => {
    const header = read('src/features/activity/components/ActivityHeader.tsx');
    const item = read('src/features/activity/components/ActivityItem.tsx');

    assert.doesNotMatch(header, /: '#'/);
    assert.match(header, /: `\$\{ROOT\}\/activity\/\$\{item\.id\}`/);
    assert.match(item, /item\.link \|\|\s*new URL\(`\$\{ROOT\}\/activity\/\$\{item\.id\}\/`/);
});

test('Messages fill the viewport on wider screens and the page stops scrolling', () => {
    const messages = read('src/features/messaging/pages/Messages.tsx');
    const styles = read('src/index.css');

    assert.doesNotMatch(messages, /100vh-120px/);
    assert.match(messages, /md:h-\[calc\(100dvh-var\(--iarf-messages-top,152px\)-1rem\)\]/);
    assert.match(messages, /ref=\{fitFrame\}/);
    assert.match(messages, /frame\.getBoundingClientRect\(\)\.top \+ window\.scrollY/);
    assert.match(messages, /root\.classList\.remove\(VIEWPORT_FIT_CLASS\)/);
    assert.match(
        styles,
        /@media \(min-width: 768px\) \{\s*html\.iarf-messages-fit,\s*html\.iarf-messages-fit body \{\s*overflow: hidden;/,
    );
});
