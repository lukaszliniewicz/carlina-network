import test from 'node:test';
import { courseViewSource, readCourseView } from './helpers/course-view-source.mjs';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { courseWizardSource } from './helpers/course-wizard-source.mjs';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const repoRoot = path.resolve(frontendRoot, '..');
const readRepo = (file) => fs.readFileSync(path.join(repoRoot, file), 'utf8');
const readFrontend = (file) => fs.readFileSync(path.join(frontendRoot, file), 'utf8');
const readCourseDomain = () =>
    [
        'wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php',
        'wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php',
        'wp-content/plugins/iarf-network/inc/lms/services/class-iarf-lms-attachment-download-source.php',
        'wp-content/plugins/iarf-network/inc/lms/services/class-iarf-lms-syllabus-download-source.php',
        'wp-content/plugins/iarf-network/inc/lms/services/class-unit-progression.php',
    ]
        .map(readRepo)
        .join('\n');

test('LMS migration preserves old courses as enrollment or member content', () => {
    const installer = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php',
    );
    assert.match(installer, /access_mode varchar\(20\) DEFAULT 'members' NOT NULL/);
    assert.match(installer, /WHEN requires_enrollment = 1 THEN 'enrollment'[\s\S]*ELSE 'members'/);
    assert.doesNotMatch(installer, /ELSE 'public'/);
});

test('LMS API centralizes capabilities and inherited child downloads', () => {
    const service = readCourseDomain();
    const routes = readRepo('wp-content/plugins/iarf-network/inc/lms/api/routes.php');
    const controller = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php',
    );
    const seo = readRepo('wp-content/plugins/iarf-network/inc/seo-handler.php');

    assert.match(service, /IARF_LMS_Access_Policy::capabilities/);
    assert.match(service, /if \( ! \$can_view_content \)/);
    assert.match(service, /strip_item_content\(\s*\$item\s*\)/);
    assert.match(service, /STRIP_FIELDS[\s\S]*'library_item_id'[\s\S]*'subtitle_language'/);
    assert.match(service, /unset\( \$course->library_item_id \)/);
    assert.match(
        service,
        /iarf-lms\/v1\/courses\/\{\$course_id\}\/attachments\/\{\$attachment_id\}\/download/,
    );
    assert.match(service, /\/free-library\/v1\/downloads\/version\//);
    assert.match(service, /get_attachment_download_target[\s\S]*can_view_content/);
    assert.match(service, /get_syllabus_download_target[\s\S]*can_view_content/);
    assert.match(service, /media_url/);
    assert.match(service, /subtitle_url/);
    assert.match(routes, /attachments\/\(\?P<attachment_id>/);
    assert.match(routes, /download\/\(\?P<kind>media\|subtitle\)/);
    assert.match(controller, /login_required[\s\S]*sign in to view and join this discussion/i);
    assert.match(seo, /IARF_LMS_Access_Policy::can_view_overview/);
});

test('published catalogue metadata is public while learning content keeps its access mode', () => {
    const policy = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php',
    );
    const service = readCourseDomain();
    const wizard = courseWizardSource();
    const catalog = readFrontend('src/features/lms/pages/CourseCatalog/index.tsx');
    const catalogHeader = readFrontend('src/features/lms/pages/CourseCatalog/CatalogueHeader.tsx');
    const view = readCourseView('index.tsx');

    assert.match(
        policy,
        /can_view_overview[\s\S]*return self::is_published_lifecycle\( \$course \);/,
    );
    assert.match(
        policy,
        /can_view_content[\s\S]*\$mode === self::ACCESS_PUBLIC[\s\S]*\$mode === self::ACCESS_MEMBERS/,
    );
    assert.match(
        service,
        /const PUBLISHED_LIFECYCLE_SQL = "c\.status IN \('published', 'archived'\) AND c\.published_revision_id > 0";/,
    );
    assert.match(
        service,
        /Logged-out visitors receive the same published catalogue[^\n]*\n[^\n]*\n\s*\$sql \.= ' AND ' \. self::PUBLISHED_LIFECYCLE_SQL;/,
    );
    assert.match(wizard, /Published About pages are always public/);
    assert.match(wizard, /Public About page:[\s\S]*Drafts\s+remain\s+private/);
    assert.doesNotMatch(wizard, /Allow logged-out visitors to view the overview/);
    assert.match(catalog, /<CatalogueHeader\s+header=\{catalogueHeader\}/);
    assert.match(catalogHeader, /<Heading as="h1"/);
    assert.match(
        catalogHeader,
        /shownTitle\.trim\(\) \|\| __\('E-Learning Platform', 'iarf-network'\)/,
    );
    assert.match(
        view,
        /activeTab === 'content' && !contentOpen\)[\s\S]*activeTab === 'resources' && !hasFullAccess\)[\s\S]*<ClosedUnitPage/,
    );
    // Signing in returns to the unit or tab the visitor opened, not the course's first unit.
    assert.match(
        fs.readFileSync(
            new URL('../src/features/lms/pages/CourseView/ClosedUnitPage.tsx', import.meta.url),
            'utf8',
        ),
        /<AccessNotice\s+placement=""\s+\{\.\.\.contentAccessNotice\(course, context\)\}[^<]*targetPath=\{`\$\{location\.pathname\}\$\{location\.search\}`\}/,
    );
});

test('LMS editor offers explicit access modes and warns about inherited public exposure', () => {
    const wizard = courseWizardSource();
    const wizardTypes = readFrontend('src/features/lms/pages/CourseWizard/courseWizardTypes.ts');
    assert.match(wizardTypes, /access_mode: z\.enum\(\['enrollment', 'members', 'public'\]\)/);
    assert.match(wizard, /Fully public \(no account needed\)/);
    assert.match(wizard, /lessons,\s+files,\s+recordings,\s+Zoom\s+links,\s+and\s+passcodes/i);
    assert.match(wizard, /Discussions\s+still\s+require\s+an\s+account/);
});

test('LMS viewer separates public content from account-only interactions', () => {
    const context = readFrontend('src/features/lms/pages/CourseView/CourseContext.tsx');
    const view = readCourseView('index.tsx');
    const aboutAccess = readCourseView('tabs/AboutAccessNotices.tsx');
    const app = readFrontend('src/App.tsx');

    assert.match(context, /opensWholeCourse\(course\)/);
    assert.match(
        readFrontend('src/features/lms/share/shareLinks.ts'),
        /capabilities\?\.can_view_content/,
    );
    assert.match(context, /capabilities\?\.can_join_discussion/);
    assert.match(aboutAccess, /This content is public/);
    assert.match(aboutAccess, /Sign in to join the discussion/);
    assert.match(readCourseView('tabs/CourseParticipantsTab.tsx'), /Participant list is private/);
    assert.match(
        readCourseView('tabs/CourseNotificationsTab.tsx'),
        /Enrolment required for notifications/,
    );
    // A unit's page (CourseUnitPage) shows the session's recording.
    assert.match(
        readFrontend('src/features/lms/pages/CourseView/CourseUnitPage.tsx'),
        /<CourseSessionRecording/,
    );
    const recording = readFrontend('src/features/lms/pages/CourseView/CourseRecordingInfo.tsx');
    assert.match(recording, /media_tracks:\s*tracks/);
    assert.doesNotMatch(courseViewSource(), /currentSession\.media_url/);
    assert.match(view, /activeTab === 'about'/);
    assert.match(app, /path=\{`\$\{ROOT\}\/courses\/:id`\}\s+element=\{<CourseView\s*\/>\}/);
});

test('LMS syllabus writes are previewed and use the canonical write contract', () => {
    const api = readFrontend('src/api/lms.ts');
    const wizard = courseWizardSource();

    const commands = readFrontend(
        'src/features/lms/pages/CourseWizard/useCourseAuthoringCommands.ts',
    );
    const payloads = readFrontend('src/features/lms/pages/CourseWizard/courseAuthoringPayloads.ts');
    const formValues = readFrontend(
        'src/features/lms/pages/CourseWizard/courseSyllabusFormValues.ts',
    );
    assert.match(wizard, /useCourseAuthoringCommands\(/);
    assert.match(
        wizard,
        /contentRevision: Number\(courseRevision \|\| course\?\.content_revision \|\| 0\)/,
    );

    assert.match(api, /previewCourseSyllabus[\s\S]*courses\/\$\{id\}\/syllabus\/preview/);
    assert.match(commands, /if \(activeCourseId === null\)/);
    assert.match(commands, /previewCourseSyllabus\(activeCourseId, data\)/);
    assert.match(
        commands,
        /expected_revision:\s*Number\(\s*preview\?\.content_revision\s*\|\|\s*contentRevision,?\s*\)/,
    );
    assert.match(
        commands,
        /expected_syllabus_revision:\s*syllabusRevision\?\.\(\)\s*\|\|\s*preview\.current_revision\s*\|\|\s*preview\.syllabus_revision/,
    );
    // Translation/source conflict behavior is covered by mounted 409 regressions.
    assert.match(wizard, /syllabusReplacementPayload\(data, courseZone\)/);
    assert.match(payloads, /normalizeSyllabusItemForWrite\(item, timezone\)/);
    assert.match(
        payloads,
        /library_item_id:\s*nonNegativeInteger\(attachment\?\.library_item_id\)/,
    );
    assert.match(payloads, /start_time:\s*inputToUTC/);
    assert.match(payloads, /duration:\s*Math\.max\(1, nonNegativeInteger/);
    assert.match(
        payloads,
        /if \(Array\.isArray\(item\?\.attachments\)\)[\s\S]*normalized\.attachments/,
    );
    assert.match(formValues, /s\.start_time \|\| s\.start_date/);
    assert.match(formValues, /o\.start_time \|\| o\.start_date/);
    assert.doesNotMatch(
        payloads.match(/const normalizeSyllabusItemForWrite[\s\S]*?^};/m)?.[0] || '',
        /start_date|duration_minutes|zoom_join_url|calendar_event_id/,
    );
});

test('LMS separates private managers from canonical public contributors', () => {
    const installer = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php',
    );
    const contributorService = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php',
    );
    const courseService = readCourseDomain();
    const helpers = readRepo('wp-content/plugins/iarf-network/inc/helpers.php');
    const routes = readRepo('wp-content/plugins/iarf-network/inc/lms/api/routes.php');
    const wizard = readFrontend(
        'src/features/lms/pages/CourseWizard/components/CourseIdentityEditor.tsx',
    );

    assert.match(installer, /manager_user_id bigint\(20\) DEFAULT 0 NOT NULL/);
    assert.match(installer, /iarf_lms_course_contributors/);
    assert.match(contributorService, /unset\( \$course->manager_user_id, \$course->manager \)/);
    assert.match(contributorService, /relationship-only|relationship table|canonical bridge/i);
    assert.match(routes, /replacement_fields' => \[ 'contributors', 'organisers' \]/);
    assert.match(routes, /Mutation only occurs when apply=true/);
    assert.match(courseService, /'%s published a new course\.', 'by the organisation'/);
    assert.match(courseService, /'action' => \$activity_action/);
    assert.match(helpers, /IARF_Resource_Activity_Service/);
    const resourceActivity = readRepo(
        'wp-content/plugins/iarf-network/inc/services/activity/class-resource-activity-service.php',
    );
    assert.match(resourceActivity, /array\(\s*'action',\s*'content',\s*'component'/);
    assert.match(wizard, /Private course manager/);
    assert.match(wizard, /Public contributors/);
    assert.match(wizard, /Preview duplicates/);
});

test('LMS Calendar payload contains snapshots and never maps manager to public contact', () => {
    const service = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php',
    );
    assert.match(service, /'source_type' => 'iarf_lms'/);
    assert.match(service, /'contributors' => \$contributors/);
    assert.match(service, /'contact_user_id' => 0/);
    assert.doesNotMatch(service, /'contact_user_id' => \(int\) \$course->manager_user_id/);
});

test('course images resolve from durable media identities with responsive fallbacks', () => {
    const service = readCourseDomain();
    const mediaService = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/services/class-course-image-media-service.php',
    );
    const catalog = readFrontend('src/features/lms/pages/CourseCatalog/CourseGrid.tsx');
    const header = readCourseView('header/CoursePageHeader.tsx');
    const cover = readFrontend('src/features/lms/components/CourseCover.tsx');

    assert.match(service, /hydrate_course_image/);
    assert.match(service, /image_attachment_id', 'image_thumbnail_path'/);
    assert.match(
        service,
        /IARF_LMS_Course_Image_Media_Service::delivery_fields\( \$attachment_id \)/,
    );
    assert.match(mediaService, /IARF_Media_Delivery_Service::url_for\( \$object, 'original' \)/);
    assert.match(mediaService, /const WORKING_ROLE = 'image_working'/);
    assert.match(mediaService, /const PUBLISHED_ROLE = 'image_published'/);
    assert.match(mediaService, /'visibility'\s*=>\s*'public'/);
    assert.match(mediaService, /'visibility'\s*=>\s*'user_private'/);
    assert.match(service, /free_library_get_thumbnail_image_data/);
    assert.match(service, /course_image_attachment_id_from_url/);
    assert.match(catalog, /resolveCatalogueCardImage\(course\)/);
    assert.match(catalog, /srcSet=\{card\.srcset \|\| undefined\}/);
    assert.match(catalog, /image\.src = card\.originalUrl/);
    assert.match(header, /<CourseCover/);
    assert.match(
        cover,
        /sizes=\{layout === 'split' \? '\(min-width: 768px\) 48vw, 100vw' : '100vw'\}/,
    );
    assert.match(cover, /resolveCourseHeaderImage\(course, session\)/);
    assert.match(header, /session=\{activeTab === 'content' \? selectedSession : null\}/);
    assert.match(cover, /image\.src = hero\.originalUrl/);
});

test('LMS viewer presents canonical public contributors without exposing private contact data', () => {
    const courseTabs = readCourseView('useCourseTabs.ts');
    const contentTab = readCourseView('tabs/CourseContentTab.tsx');
    const aboutPeople = readCourseView('tabs/AboutPeople.tsx');
    const profiles = readFrontend('src/features/lms/components/CourseContributorProfiles.tsx');
    const navigationMenu = readFrontend('src/shared/components/ResponsiveNavigationMenu.tsx');

    assert.match(courseTabs, /id: 'contributors',\s+label: labelContributors/);
    assert.match(contentTab, /sessionContributors[\s\S]*currentSession\.effective_contributors/);
    assert.match(contentTab, /contributors=\{sessionContributors\}/);
    assert.match(readCourseView('index.tsx'), /activeTab === 'about' && \(\s*<CourseAboutTab/);
    assert.match(readCourseView('tabs/CourseAboutTab.tsx'), /<AboutPeople course=\{course\} \/>/);
    assert.match(aboutPeople, /sidebar[\s\S]*title=\{labelContributors\}/);
    assert.match(readCourseView('header/CoursePageHeader.tsx'), /<ResponsiveNavigationMenu/);
    assert.match(courseTabs, /href: contentLanguagePath\(\s*coursePath\(course \|\| id/);
    assert.match(navigationMenu, /aria-current=\{item\.id === activeId \? 'page' : undefined\}/);
    assert.match(profiles, /messages\?new_to=\$\{Number\(contributor\.network_user_id\)\}/);
    assert.match(profiles, /contributor\.profile_url/);
    assert.match(profiles, /contributor\.network_profile_url \|\| contributor\.profile_url/);
    assert.match(
        profiles,
        /shouldLinkName = Boolean\(preferredProfileUrl\) && \(sidebar \|\| compact\)/,
    );
    assert.match(profiles, /flex items-center gap-4 text-gray-900/);
    assert.match(profiles, /min-w-0 flex-1 space-y-0\.5/);
    assert.match(profiles, /\$\{sizeClasses\} block shrink-0 object-cover/);
    assert.match(profiles, /editorial \? '' : 'rounded-full border border-gray-200'/);
    assert.match(
        profiles,
        /<Heading\s+as=\{headingAs === 'h3' \? 'h4' : 'h3'\}\s+size="body"\s+weight="bold"/,
    );
    (/\(contributor\.profile_url \|\| canMessage\) && \(\s*<div className=\"course-person-links\">/,
        assert.match(profiles, /showContact[\s\S]*isLoggedIn[\s\S]*network_user_id/));
    assert.match(profiles, /line-clamp-3[\s\S]*line-clamp-5/);
    assert.match(profiles, /aria-expanded=\{expanded\}/);
    assert.match(profiles, /__\('Show less', 'iarf-network'\) : __\('Read more', 'iarf-network'\)/);
    assert.doesNotMatch(profiles, /manager_user_id|email|user_email/);
});

test('LMS course chrome keeps status, navigation, and progress indicators visually consistent', () => {
    const header = readCourseView('header/CoursePageHeader.tsx');
    const navigationMenu = readFrontend('src/shared/components/ResponsiveNavigationMenu.tsx');

    assert.match(navigationMenu, /border-b-\[3px\]/);
    assert.match(navigationMenu, /border-primary text-primary/);
    assert.match(header, /border-b border-gray-200[^"\n]*tour-tabs/);
    assert.doesNotMatch(courseViewSource(), /-mb-\[2px\]/);
    assert.match(header, /course-hero-meta[\s\S]*Registered/);
    assert.match(header, /flex w-full flex-col gap-3 tour-header/);
    assert.match(
        readCourseView('tabs/CourseContentTab.tsx'),
        /<aside\s+aria-label=\{__\('Session outline', 'iarf-network'\)\}\s+className="course-session-outline/,
    );
    const styles = readFrontend('src/features/lms/pages/CourseView/courseView.css');
    assert.match(styles, /position: sticky/);
    // The sticky outline stops under the site's header and the course's row.
    assert.match(styles, /max-height: calc\(100vh - var\(--course-covered-top, 0px\) - 3rem\)/);
    // The outline (CourseOutline) carries the course's progress.
    const outline = readFrontend('src/features/lms/pages/CourseView/CourseOutline.tsx');
    assert.match(
        outline,
        /role="progressbar"[\s\S]*aria-label=\{__\('Course progress', 'iarf-network'\)\}/,
    );
    assert.match(
        outline,
        /<span>\{__\('Progress', 'iarf-network'\)\}<\/span>[\s\S]*<progress\/>% Complete[\s\S]*progress: <span>\{progressPercent\}<\/span>/,
    );
});

test('LMS publishes stable pretty course and session permalinks with numeric compatibility', () => {
    const app = readFrontend('src/App.tsx');
    const courseGrid = readFrontend('src/features/lms/pages/CourseCatalog/CourseGrid.tsx');
    const permalinks = readFrontend('src/features/lms/utils/permalinks.ts');
    const installer = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php',
    );
    const service = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/services/class-permalink-service.php',
    );
    const routes = readRepo('wp-content/plugins/iarf-network/inc/lms/api/routes.php');
    const seo = readRepo('wp-content/plugins/iarf-network/inc/seo-handler.php');

    assert.match(installer, /slug varchar\(191\) DEFAULT NULL/);
    assert.match(installer, /UNIQUE KEY course_slug \(course_id, slug\)/);
    assert.match(service, /backfill_missing_slugs/);
    assert.match(service, /wp_safe_redirect\( \$target, 301, 'iarf-network' \)/);
    assert.match(service, /unset\( \$query\['session'\] \)/);
    assert.match(routes, /courses\/by-slug\/\(\?P<slug>/);
    assert.match(seo, /preg_match\( '~\/courses\/\(\[\^\/\?#\]\+\)~'/);
    assert.doesNotMatch(seo, /preg_match\( '#\/courses\/\(\[\^\/\?#\]\+\)#'/);
    assert.match(app, /courses\/:id\/content\/:session/);
    assert.match(permalinks, /course\.slug \|\| course\.id/);
    // The outline's links and the redirects build session addresses with the helper.
    assert.match(readCourseView('courseOutlineProps.ts'), /courseSessionPath\(course, row\)/);
    assert.match(
        readCourseView('useCourseAddress.ts'),
        /courseSessionPath\(course, canonicalSession\)/,
    );
    assert.doesNotMatch(courseViewSource(), /content\?session=/);
    assert.match(
        courseGrid,
        /scope === 'translations'[\s\S]*courseManagementPath\(course, 'translations'\)[\s\S]*`\$\{coursePath\(course, scope === 'mine' \? mineTab : 'about'\)\}/,
    );
    assert.match(courseGrid, /to=\{localizedCoursePath\}/);
});

test('LMS stores ordered per-session contributors for authoring and Calendar snapshots', () => {
    const installer = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php',
    );
    const contributorService = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php',
    );
    const courseService = readCourseDomain();
    const wizard = courseWizardSource();
    const selector = readFrontend(
        'src/features/lms/pages/CourseWizard/components/SessionContributorSelector.tsx',
    );

    assert.match(installer, /iarf_lms_syllabus_contributors/);
    assert.match(
        installer,
        /UNIQUE KEY syllabus_author_role \(syllabus_id, library_author_id, role\)/,
    );
    assert.match(contributorService, /save_for_syllabus/);
    assert.match(contributorService, /session_contributor_not_on_course/);
    assert.match(courseService, /effective_contributors/);
    const calendarIntegration = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php',
    );
    assert.match(
        calendarIntegration,
        /calendar_snapshot\( \(int\) \$course->id, \(int\) \$syllabus_id \)/,
    );
    const payloads = readFrontend('src/features/lms/pages/CourseWizard/courseAuthoringPayloads.ts');
    assert.match(payloads, /normalized\.contributors = item\.contributors\.map/);
    assert.match(selector, /Choose one or more people for this session/);
    assert.match(selector, /inherits the parent session or full course team/);
});

test('A course that has been published leaves through Return to draft, never Archived', () => {
    // The server refuses a status change on a course with a published revision
    // (publication_lifecycle_required), and withdrawal keeps that revision.
    const wizard = courseWizardSource();
    const controller = readRepo(
        'wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php',
    );
    assert.match(
        controller,
        /published_revision_id \)[^\n]*publication_lifecycle_required|publication_lifecycle_required/,
    );
    assert.match(wizard, /const wasPublished = Number\(course\?\.published_revision \?\? 0\) > 0;/);
    assert.match(wizard, /<option value="archived" disabled=\{wasPublished\}>/);
    assert.match(wizard, /choose Return to draft there/);
});
