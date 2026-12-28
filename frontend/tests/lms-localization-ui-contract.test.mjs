import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import ts from 'typescript';
import { courseViewSource, readCourseView } from './helpers/course-view-source.mjs';
import { jsxElements } from './helpers/jsx-contract.mjs';
import { translationWorkspaceSource } from './helpers/translation-workspace-source.mjs';
import { courseWizardSource } from './helpers/course-wizard-source.mjs';

const read = (relativePath) => readFileSync(new URL(`../${relativePath}`, import.meta.url), 'utf8');

const sourceFiles = (directory) =>
    readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const resolved = path.join(directory, entry.name);
        return entry.isDirectory() ? sourceFiles(resolved) : [resolved];
    });

test('translation workspace wires canonical source fingerprints and guarded navigation', () => {
    const source = translationWorkspaceSource();
    assert.match(source, /localizationResponse\?\.source_entities/);
    assert.match(
        source,
        /currentSourceEntity\?\.source_hash\s*\|\|\s*currentLocalization\?\.source_hash/,
    );
    // Captured identity, serialized payload/revision order and failed autosave
    // behavior are checked against the mounted owner, not its variable names.
    // Unsaved section headings (P7) are asked about first, then the drafts are flushed.
    assert.match(
        source,
        /if \(\(await leaveHeadings\(\)\) && \(await flushWorkspaceDrafts\(\)\)\)\s*setTargetLanguage/,
    );
    assert.match(
        source,
        /if \(\(await leaveHeadings\(\)\) && \(await flushWorkspaceDrafts\(\)\)\) \{\s*setSelectedKey/,
    );
});

test('publication UI polls persistent candidates and exposes explicit retries', () => {
    const workspace = translationWorkspaceSource();
    const publication = read(
        'src/features/lms/pages/CourseWizard/components/CoursePublicationPanel.tsx',
    );
    const publicationHook = read(
        'src/features/lms/pages/CourseWizard/components/useCoursePublication.ts',
    );
    const api = read('src/api/lms.ts');
    assert.match(workspace, /useCoursePublication/);
    assert.match(
        publicationHook,
        /getCoursePublicationRequest\(course\.id, publicationRevisionId(, \{ silent: true \})?\)/,
    );
    assert.match(publicationHook, /refetchInterval:[\s\S]*PUBLICATION_FAST_POLL_MS/);
    assert.match(publicationHook, /retry: false/);
    assert.match(publication, /onRetry\(Number\(job\.id\)\)/);
    assert.match(api, /sync-jobs\/\$\{jobId\}\/retry/);
});

test('publication and localization surfaces follow the independent rollout flag matrix', async () => {
    const source = read('src/features/lms/pages/CourseWizard/featureSurfaces.ts');
    const javascript = ts.transpileModule(source, {
        compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2020 },
    }).outputText;
    const module = await import(
        `data:text/javascript;base64,${Buffer.from(javascript).toString('base64')}`
    );
    const resolve = module.resolveCourseWizardSurfaces;

    assert.deepEqual(
        resolve({ asyncPublicationEnabled: true, localizationEditorEnabled: false, step: 1 }),
        {
            showPublicationPanel: true,
            showTranslationWorkspace: false,
            showLanguageStep: false,
        },
    );
    assert.deepEqual(
        resolve({ asyncPublicationEnabled: true, localizationEditorEnabled: true, step: 3 }),
        {
            showPublicationPanel: true,
            showTranslationWorkspace: false,
            showLanguageStep: true,
        },
    );
    assert.deepEqual(
        resolve({ asyncPublicationEnabled: true, localizationEditorEnabled: true, step: 4 }),
        {
            showPublicationPanel: false,
            showTranslationWorkspace: true,
            showLanguageStep: true,
        },
    );
    assert.deepEqual(
        resolve({ asyncPublicationEnabled: false, localizationEditorEnabled: true, step: 3 }),
        {
            showPublicationPanel: false,
            showTranslationWorkspace: false,
            showLanguageStep: true,
        },
    );
    assert.deepEqual(
        resolve({ asyncPublicationEnabled: false, localizationEditorEnabled: false, step: 1 }),
        {
            showPublicationPanel: false,
            showTranslationWorkspace: false,
            showLanguageStep: false,
        },
    );
});

test('source/settings save keeps the expected revision, stays out of translation mode and guards publication in the workspace', () => {
    const wizard = courseWizardSource();
    const workspace = read('src/features/lms/pages/CourseManagementWorkspace/index.tsx');
    assert.match(wizard, /expected_revision: revision/);
    assert.match(wizard, /wizardSurfaces\.showTranslationWorkspace/);
    assert.match(workspace, /Save your changes in the current section before publishing\./);
});

test('wizard preserves material identities and keeps published status behind publication', () => {
    const wizard = courseWizardSource();
    const occurrences = read('src/features/lms/pages/CourseWizard/components/OccurrenceList.tsx');
    const payloads = read('src/features/lms/pages/CourseWizard/courseAuthoringPayloads.ts');
    assert.match(payloads, /\.\.\.\(id \? \{ id \} : \{\}\)/);
    assert.match(wizard, /course_materials\.\$\{idx\}\.id/);
    assert.match(wizard, /attachments\.\$\{attIdx\}\.id/);
    assert.match(wizard, /disabled=\{course\?\.status === 'published'\}/);
    assert.match(payloads, /if \(payload\.status === 'published'\) delete payload\.status/);
    assert.match(occurrences, /Materials for this time/);
    assert.match(occurrences, /const base:/);
    assert.match(occurrences, /`\$\{attachmentPath\(k\)\}\.\$\{attachmentIndex\}`/);
    assert.doesNotMatch(occurrences, /file_version_id|subtitle_version_id|gdrive_file_id/);
    assert.match(occurrences, /editorMediaTrack\(\s*mediaTracks,\s*'syllabus'/);
});

test('variant player uses registry caption codes and timeline-aware switching', () => {
    const player = read('src/features/lms/components/LocalizedMediaPlayer.tsx');
    assert.match(player, /match\?\.youtube_code/);
    assert.match(player, /cc_load_policy: youtubeCaptionCode \? 1 : 0/);
    assert.match(player, /cc_lang_pref: youtubeCaptionCode/);
    assert.match(player, /const playableSources =/);
    assert.match(player, />\s*\{__\('Playback source', 'iarf-network'\)\}\s*<\/label>/);
    assert.match(player, /%s player \(Google Drive\)/);
    assert.match(
        player,
        /__\('Loading %1\$s subtitles in the %2\$s player…', 'iarf-network'\),[\s\S]*?labelForLanguage\(language\)/,
    );
    assert.match(player, /preload="metadata"/);
    assert.match(player, /timeline\(nextAudio\) === timeline\(selectedAudio\)/);
    assert.match(player, /\[captionChoice, setCaptionChoice\] = useState/);
    assert.match(player, /setCaptionChoice\(\{ scope: selectionScope, language \}\)/);
    assert.match(player, /selectedAudioChoice\?\.scope === selectionScope/);
    assert.match(player, /captionChoice\?\.scope === selectionScope/);
    assert.match(player, /captionChoice\?\.language === 'off'[\s\S]*captions\.some/);
    assert.doesNotMatch(
        player,
        /setCaptionLanguage\(defaultCaption\);\s*\}, \[defaultCaption, pageLanguage\]\)/,
    );
    assert.match(player, /resolved\.origin === window\.location\.origin/);
    assert.match(player, />\s*\{__\('Spoken language', 'iarf-network'\)\}\s*<\/label>/);
    assert.match(player, />\s*\{__\('Subtitles', 'iarf-network'\)\}\s*<\/label>/);
    assert.match(player, /audioLabel\(track\)/);
    assert.match(player, /!player\.paused && !player\.ended/);
    assert.match(player, /resumePlaybackRef\.current\) void player\.play\(\)/);
    assert.match(player, /start: Math\.floor\(resumeTimeSeconds\)/);
    assert.match(player, /Switching subtitles…/);
    assert.match(player, /const sourceKey = .*selectedSource\?\.library_version_id/);
    assert.match(player, /const playerKey = .*playbackInstance\.generation.*retryAttempt/);
    assert.match(player, /const combinationDefaultSourceIndex =\s*selectedCaptionHasDirectSource/);
    assert.match(player, /const chooseCaptionSource/);
    assert.match(player, /captionRetries\[captionKeyFor\(track\)\]/);
    assert.match(player, /Retry subtitles/);
    assert.doesNotMatch(player, /unloadModule/);
    assert.doesNotMatch(player, /\{track\.label \|\| labelForLanguage/);
});

test('media editor attaches canonical Library versions instead of naked provider IDs', () => {
    const matrix = read('src/features/lms/pages/CourseWizard/components/MediaTrackMatrix.tsx');
    assert.match(matrix, /library_version_id:\s*Number\(draft\.library_version_id\)/);
    assert.doesNotMatch(matrix, /provider_ref:\s*draft\./);
    assert.match(
        matrix,
        /const canonicalTimeline = canonicalTrack\?\.timeline_group \|\| 'original'/,
    );
    assert.match(matrix, /Provider and (?:timing|timeline)\s+metadata are verified server-side/);
    assert.doesNotMatch(matrix, /Different edit\/timing/);
    assert.match(
        matrix,
        /replacingTrack[\s\S]*updateCourseMediaTrack\(course.id, Number\(replacingTrack.id\), payload\)/,
    );
    assert.match(matrix, /replacingTrack && !sameTiming/);
});

test('wizard uploads through exact course-scoped typed lifecycle endpoints', () => {
    const wizard = courseWizardSource();
    const api = read('src/api/lms.ts');
    const upload = read('src/features/lms/pages/CourseWizard/courseMediaUpload.ts');
    assert.match(wizard, /uploadCourseMedia\(input, \{/);
    assert.doesNotMatch(upload, /free-library\/v1\/uploads/);
    assert.doesNotMatch(wizard, /free-library\/v1\/uploads/);
    for (const endpoint of [
        'media-uploads/file',
        'media-uploads/google-drive',
        'media-uploads/google-drive/complete',
        'media-uploads/youtube',
        'media-uploads/youtube/claim',
    ])
        assert.match(api, new RegExp(endpoint.replaceAll('/', '\\/')));
    assert.match(upload, /entity_type: entityType/);
    assert.match(upload, /entity_id: Number\(entityId\)/);
    assert.match(upload, /expected_revision: expectedRevision/);
    assert.match(upload, /library_version_id: video\.staged\.library_version_id/);
    assert.match(upload, /media_track\?\.id/);

    const payloads = read('src/features/lms/pages/CourseWizard/courseAuthoringPayloads.ts');
    const attachmentNormalizer = payloads.slice(
        payloads.indexOf('const normalizeAttachmentForWrite'),
        payloads.indexOf('const normalizeSyllabusItemForWrite'),
    );
    const syllabusNormalizer = payloads.slice(
        payloads.indexOf('const normalizeSyllabusItemForWrite'),
        payloads.indexOf('const prepareDraftCoursePayload'),
    );
    for (const legacyField of [
        'file_version_id',
        'gdrive_file_id',
        'is_encrypted',
        'original_filename',
    ]) {
        assert.doesNotMatch(attachmentNormalizer, new RegExp(`${legacyField}:`));
    }
    for (const legacyField of [
        'file_version_id',
        'subtitle_version_id',
        'gdrive_file_id',
        'subtitle_gdrive_id',
        'youtube_id',
    ]) {
        assert.doesNotMatch(syllabusNormalizer, new RegExp(`${legacyField}:`));
    }
});

test('course editor revision tokens advance monotonically and reset only on course identity change', () => {
    const wizard = courseWizardSource();
    const matrix = read('src/features/lms/pages/CourseWizard/components/MediaTrackMatrix.tsx');
    const publicationHook = read(
        'src/features/lms/pages/CourseWizard/components/useCoursePublication.ts',
    );

    assert.match(wizard, /if \(revisionCourseIdRef\.current !== courseKey\) return/);
    assert.match(wizard, /if \(next <= courseRevisionRef\.current\) return/);
    assert.match(wizard, /resetCourseRevision\(course\.content_revision, course\.id\)/);
    const textDraft = read(
        'src/features/lms/pages/CourseWizard/components/useTranslationTextDraft.ts',
    );
    assert.match(textDraft, /next <= workingRevisionRef\.current/);
    assert.match(textDraft, /revisionCourseIdRef\.current !== String\(courseId\)/);
    assert.match(matrix, /next <= acceptedRevisionRef\.current/);
    assert.match(publicationHook, /next <= publicationRevisionIdRef\.current/);
    assert.match(publicationHook, /onRevisionChange\?\.\(next\)/);
});

test('language management preserves assignments and exposes review workflow controls', () => {
    const workspace = translationWorkspaceSource();
    const api = read('src/api/lms.ts');
    assert.match(workspace, /Reviewer/);
    assert.match(api, /translation-assignees/);
    assert.match(workspace, /setMobilePane\('source'\)/);
    assert.match(workspace, /setDesktopPane\('both'\)/);
    assert.match(workspace, /Side by side/);
});

test('translation workspace provides spacious drawers, semantic segments, and clear draft state', () => {
    const workspace = translationWorkspaceSource();
    const publication = read(
        'src/features/lms/pages/CourseWizard/components/CoursePublicationPanel.tsx',
    );
    const mermaidDialog = read('src/shared/mermaid/MermaidEditorDialog.tsx');
    const feedbackHost = read('src/shared/feedback/FeedbackHost.tsx');
    assert.match(workspace, /useDescriptionPassages/);
    assert.match(
        workspace,
        /count = Math\.max\(source\.passages\.list\.length, target\.passages\.list\.length, 1\)/,
    );
    assert.match(workspace, /Array\.from\(\s*\{ length: count \}/);
    assert.match(workspace, /updateTargetPassage/);
    assert.match(workspace, /setOutlineOpen/);
    assert.match(workspace, /Close open side panels/);
    assert.match(workspace, /hover-scrollbar/);
    assert.match(workspace, /Draft saved automatically/);
    assert.match(publication, /Working version/);
    assert.match(publication, /Working draft differs from public version/);
    assert.doesNotMatch(publication, />\{course\.sync_state\}</);
    assert.match(workspace, /Managed automatically when the course is published/);
    assert.match(workspace, /fixed inset-0 z-\[10055\]/);
    assert.match(mermaidDialog, /<Dialog\b/);
    assert.match(feedbackHost, /fixed inset-0 z-\[10200\]/);
});

test('side-by-side translation keeps editable source and target segments aligned in one scroll surface', () => {
    const workspace = translationWorkspaceSource();
    const editor = read('src/shared/components/RichTextEditor.tsx');
    const api = read('src/api/lms.ts');
    assert.match(api, /translation-source\/\$\{encodeURIComponent\(entityType\)\}\/\$\{entityId\}/);
    assert.match(workspace, /Aligned source and target editors with synchronized scrolling/);
    assert.match(workspace, /grid grid-cols-1 items-stretch \$\{both \? 'lg:grid-cols-2' : ''\}/);
    assert.match(workspace, /updateSourcePassage/);
    assert.match(workspace, /growWithContent/);
    assert.match(editor, /growWithContent \? 'flex h-full min-h-0 flex-col overflow-visible'/);
    assert.match(workspace, /onExitToSource/);
    assert.match(workspace, /ScopedPortal/, 'focus-mode portal stays on the owned boundary');
    assert.match(
        workspace,
        /@\/shared\/components\/ScopedPortal/,
        'workspace portals through the scoped boundary component',
    );
    assert.doesNotMatch(
        workspace,
        /createPortal\(/,
        'focus-mode portal must not use a raw body portal',
    );
});

test('published courses can return to a retained working draft', () => {
    const api = read('src/api/lms.ts');
    const publication = read(
        'src/features/lms/pages/CourseWizard/components/CoursePublicationPanel.tsx',
    );
    const publicationHook = read(
        'src/features/lms/pages/CourseWizard/components/useCoursePublication.ts',
    );
    assert.match(api, /publication\/withdraw/);
    assert.match(publicationHook, /withdrawCoursePublication/);
    assert.match(publicationHook, /course\.status === 'published'/);
    assert.match(publication, /Return this course to draft\?/);
    assert.match(publication, /Return to draft/);
    assert.match(publication, /Last public version/);
});

test('subtitle uploads can compare an original and translation cue by cue', () => {
    const matrix = read('src/features/lms/pages/CourseWizard/components/MediaTrackMatrix.tsx');
    assert.match(matrix, /parseSubtitleCues/);
    assert.match(matrix, /Source subtitle for review \(optional\)/);
    assert.match(matrix, /Pair review/);
    assert.match(matrix, /timingDifferences/);
    assert.match(matrix, /Showing the first 50 cues/);
});

test('course navigation and catalogue filters adapt without horizontal scrollbars', () => {
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    const courseGrid = read('src/features/lms/pages/CourseCatalog/CourseGrid.tsx');
    const languageDialog = read('src/features/lms/pages/CourseView/CourseLanguageDialog.tsx');
    const selectionBar = read('src/shared/components/ResponsiveSelectionBar.tsx');
    const navigationMenu = read('src/shared/components/ResponsiveNavigationMenu.tsx');
    assert.match(catalogue, /ResponsiveSelectionBar/);
    assert.match(catalogue, /course-catalog-filters/);
    assert.match(catalogue, /Status/);
    assert.match(catalogue, /Type/);
    assert.match(catalogue, /Language/);
    assert.match(catalogue, /window\.matchMedia\('\(min-width: 1024px\)'\)\.matches/);
    assert.match(
        catalogue,
        /role="group"\s+aria-labelledby="course-filter-status-label"\s+className="mt-3"/,
    );
    assert.match(catalogue, /id="course-filter-type-label"\s+className="mb-3/);
    assert.doesNotMatch(catalogue, /<fieldset/);
    assert.match(courseGrid, /grid-cols-1 gap-6 md:grid-cols-2 xl:grid-cols-3/);
    assert.match(readCourseView('header/CoursePageHeader.tsx'), /<ResponsiveNavigationMenu/);
    assert.match(
        readCourseView('header/CourseLanguageSwitch.tsx'),
        /<CourseLanguageControl\s+choices=\{languageChoices\}/,
    );
    assert.doesNotMatch(courseViewSource(), /Preferred course language/);
    assert.match(readCourseView('courseLanguages.ts'), /learnerReadySessionCount/);
    assert.match(
        languageDialog,
        /aria-label=\{sprintf\([\s\S]*?__\('Course language: %s', 'iarf-network'\),[\s\S]*?currentChoice\?\.name \|\| currentLanguage,/,
    );
    assert.match(languageDialog, /course-language-control/);
    assert.match(languageDialog, /useModalDialog\(onClose\)/);
    assert.match(
        languageDialog,
        /This sets the default for translated text, spoken audio, and subtitles/,
    );
    assert.match(
        languageDialog,
        /combine\s+any available spoken language and subtitles\s+independently/,
    );
    assert.match(
        languageDialog,
        /Sessions that are not translated yet remain in the original language/,
    );
    assert.match(readCourseView('tabs/AboutDescription.tsx'), /Read more/);
    assert.match(selectionBar, /More sections/);
    assert.match(selectionBar, /aria-pressed=\{active\}/);
    assert.match(selectionBar, /ellipsis-vertical/);
    assert.match(navigationMenu, /ellipsis-vertical/);
});

test('translation editing follows the canonical workspace module navigation', () => {
    const wizard = courseWizardSource();
    const management = read('src/features/lms/pages/CourseManagementWorkspace/index.tsx');
    assert.match(wizard, /const selectWizardStep = useCallback/);
    assert.match(wizard, /onEmbeddedStepChange\?\.\(nextStep/);
    assert.match(wizard, /onExitToSource=\{\(\) => selectWizardStep\(1\)\}/);
    assert.match(management, /4: 'translations'/);
    assert.doesNotMatch(wizard, /params\.set\('workspace', 'translations'\)/);
});

test('administrators can manage the shared language registry without exposing disabled languages publicly', () => {
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    const api = read('src/api/lms.ts');
    const registry = read('src/features/lms/pages/CourseCatalog/CatalogueLanguageRegistry.tsx');
    assert.match(catalogue, /CatalogueLanguageRegistry/);
    assert.match(registry, /include_disabled: true/);
    assert.match(registry, /Make default/);
    assert.match(
        registry.replace(/\s+/g, ' '),
        /languages already in use are disabled, never deleted/,
    );
    assert.match(api, /createContentLanguage/);
    assert.match(api, /updateContentLanguage/);
});

test('migration-ready controls and deep links make the translation workspace discoverable', () => {
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    const wizard = courseWizardSource();
    const panel = read('src/features/lms/pages/CourseCatalog/CatalogueSettingsPanel.tsx');
    assert.match(catalogue, /CatalogueSettingsPanel/);
    assert.match(panel, /LocalizationFeaturePanel/);
    assert.match(panel, /localization_migration_ready/);
    assert.match(panel, /localization_editor_enabled/);
    assert.match(panel, /localized_public_reads_enabled/);
    assert.match(panel, /async_publication_enabled/);
    assert.match(catalogue, /panel === 'settings'\) return 'manage_settings'/);
    assert.match(catalogue, /scope === 'manage_settings'/);
    assert.match(wizard, /Languages and translation are turned off on this site/);
    assert.match(
        readCourseView('header/CourseManagerMenu.tsx'),
        /courseManagementPath\(\s*course,\s*'translations',?\s*\)/,
    );
});

test('assigned translators can discover and open their workspace', () => {
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    const courseGrid = read('src/features/lms/pages/CourseCatalog/CourseGrid.tsx');
    assert.match(catalogue, /getCourses\(\{ scope: 'translations' \}\)/);
    assert.match(catalogue, /translationAssignments\.length/);
    assert.match(courseGrid, /courseManagementPath\(course, 'translations'\)/);
    assert.match(courseGrid, /Open translation workspace/);
});

test('assigned translators can review source materials and receive only scoped subtitle controls', () => {
    const workspace = translationWorkspaceSource();
    assert.match(workspace, /selectedMediaTracks/);
    assert.match(workspace, /LocalizedMediaPlayer/);
    assert.match(workspace, /pageLanguage=\{source\.language\}/);
    // Mounted outline checks select a material and verify its visible canonical source link.
    assert.match(workspace, /mediaManagerOpen && canManage &&/);
    assert.match(workspace, /canManageMedia=\{canManage\}/);
    assert.doesNotMatch(workspace, /canManageMedia=\{canManage \|\| canEditSourceSubtitles\}/);
    const mediaManager = read(
        'src/features/lms/pages/CourseWizard/components/TranslationMediaManager.tsx',
    );
    assert.match(mediaManager, /Media & translated materials/);
});

test('public reads hydrate saved content-language preference without persisting automatic locale', () => {
    const context = read('src/features/lms/pages/CourseView/CourseContext.tsx');
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    const courseGrid = read('src/features/lms/pages/CourseCatalog/CourseGrid.tsx');
    const courseView = readCourseView('index.tsx');
    const languageSwitch = readCourseView('header/CourseLanguageSwitch.tsx');
    // How the choice is made is in tests/page-language.test.ts.
    for (const source of [context, catalogue, courseView])
        assert.match(source, /pageLanguagePreference\(/);
    assert.match(catalogue, /writeContentLanguageChoice\(language\)/);
    assert.match(catalogue, /clearContentLanguageChoice\(\)/);
    assert.match(catalogue, /<option value="automatic">\s*\{__\(\s*'Automatic — use each course/);
    assert.match(courseGrid, /entry\.carried_forward/);
    assert.match(
        readCourseView('header/CourseLanguageNotices.tsx'),
        /last approved[\s\S]*updated\s+translation is\s+being prepared/,
    );
    assert.match(
        languageSwitch,
        /const switchContentLanguage = \(language: string\)[\s\S]*writeContentLanguageChoice\(language\)/,
    );
    assert.equal((courseViewSource().match(/writeContentLanguageChoice\(/g) || []).length, 1);
});

test('the theme control owns the page content language when the server says so', () => {
    const context = read('src/features/lms/pages/CourseView/CourseContext.tsx');
    // The course forwarder leaves the loaded route to the theme.
    assert.match(
        context,
        /const forwardedEquivalentRef = useRef\(''\);\s*useEffect\(\(\) => \{\s*if \(!course \|\| previewDraft \|\| typeof window === 'undefined'\) return;\s*if \(themeDecidedRoute\(settings\)\) return;\s*const target = resolveCourseEquivalentRedirect\(/,
    );
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    // The browser fallback is a standalone-mode convenience only: "Automatic" leaves it
    // out too when the theme renders the control (the pages: tests/page-language.test.ts).
    assert.match(catalogue, /browserLanguage: CONTENT_LANGUAGE_OWNED\s*\?\s*undefined/);
    assert.match(catalogue, /themeOwnsContentLanguage\(settings\)/);
    // "Read in" is the global choice under another name, so owned pages render
    // only the "Language" heading and the "Available in" filter. A
    // language-prefixed catalogue has its language in the address and hides it too.
    assert.match(
        catalogue,
        /\{!CONTENT_LANGUAGE_OWNED && !ROUTE_PREFIX && \(\s*<label className="block text-xs font-bold text-gray-600">\s*\{__\('Read in', 'iarf-network'\)\}/,
    );
    assert.match(
        catalogue,
        /CONTENT_LANGUAGE_OWNED \|\| ROUTE_PREFIX\s*\?\s*'block text-xs font-bold text-gray-600'\s*:\s*'mt-3 block text-xs font-bold text-gray-600'/,
    );
    assert.doesNotMatch(
        catalogue,
        /className="mt-3 block text-xs font-bold text-gray-600">\s*Available in/,
    );
});

test('every content-language read and write goes through the choice helper', () => {
    const root = fileURLToPath(new URL('../src', import.meta.url));
    const rawKey = /localStorage\.(?:get|set|remove)Item\(\s*['"]iarf-content-language['"]/;
    const sources = sourceFiles(root).filter((file) => /\.tsx?$/.test(file));
    const offenders = sources
        .filter((file) => rawKey.test(readFileSync(file, 'utf8')))
        .map((file) => path.relative(root, file));
    const keyOwners = sources
        .filter((file) =>
            /CONTENT_LANGUAGE_KEY|iarf-content-language/.test(readFileSync(file, 'utf8')),
        )
        .map((file) => path.relative(root, file));

    assert.deepEqual(offenders, []);
    assert.deepEqual(keyOwners, ['features/lms/contentLanguageChoice.ts']);
});

test('learner language choices require at least one coherent approved session and declared media coverage', () => {
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    const courseGrid = read('src/features/lms/pages/CourseCatalog/CourseGrid.tsx');
    const workspace = translationWorkspaceSource();
    const types = read('src/types/index.ts');
    const service = read(
        '../wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php',
    );
    const controller = read(
        '../wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php',
    );

    assert.match(service, /add_learning_content_coverage/);
    assert.match(service, /translated_session_count/);
    assert.match(service, /learner_ready_session_count/);
    assert.match(service, /source_recording_count/);
    assert.match(service, /translated_recording_count/);
    assert.match(service, /\[ 'approved', 'published' \]/);
    assert.match(service, /'subtitle' === \$role/);
    assert.match(service, /'dub' !== \$role/);
    assert.match(service, /localized_text_is_present/);
    assert.match(
        service,
        /! empty\( \$row\['source'\] \) \|\| ! empty\( \$row\['has_translated_session'\] \)/,
    );
    assert.match(controller, /'has_translated_session' => ! empty/);
    assert.match(controller, /add_learning_content_coverage/);
    assert.match(types, /has_translated_session\?: boolean/);
    assert.match(types, /available_delivery_level\?: CourseDeliveryLevel/);
    assert.match(types, /translated_recording_count\?: number/);
    assert.match(courseGrid, /entry\.available_delivery_level/);
    assert.match(catalogue, /const learnerContentLanguages = useMemo/);
    assert.match(catalogue, /!entry\.source && entry\.has_translated_session !== true/);
    assert.match(catalogue, /learnerContentLanguages\.map/);
    assert.match(courseGrid, /entry\.source \|\| entry\.has_translated_session/);
    assert.match(
        readCourseView('courseLanguages.ts'),
        /entry\.source \|\| entry\.has_translated_session/,
    );
    assert.match(workspace, /Learner language rule:/);
    // Media-incomplete target status is exercised in the mounted dirty-refresh test.
});

test('catalogue search includes canonical and contributed instructor names', () => {
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    assert.match(catalogue, /c\.instructor\?\.name/);
    assert.match(catalogue, /c\.instructor_name_override/);
    assert.match(catalogue, /c\.contributors/);
    assert.match(catalogue, /c\.organisers/);
    assert.match(catalogue, /Title, description, or instructor/);
});

test('direct course language preference distinguishes authoritative choices from automatic locale fallback', async () => {
    const source = read('src/features/lms/pages/CourseView/contentLanguagePreference.ts');
    const javascript = ts.transpileModule(source, {
        compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2020 },
    }).outputText;
    const module = await import(
        `data:text/javascript;base64,${Buffer.from(javascript).toString('base64')}`
    );
    const resolve = module.resolveCourseContentLanguagePreference;
    const resolveAvailable = module.resolveAvailableCourseLanguage;
    const preserveLanguage = module.preserveCourseContentLanguage;

    assert.deepEqual(
        resolve({
            explicitLanguage: 'de-AT',
            savedLanguage: 'pl',
            browserLanguage: 'fr-FR',
            siteLocale: 'en',
        }),
        { requestedLanguage: 'de-AT', useSiteDefaultFallback: false, origin: 'explicit' },
    );
    assert.deepEqual(
        resolve({
            explicitLanguage: '',
            savedLanguage: 'pl',
            browserLanguage: 'fr-FR',
            siteLocale: 'en',
        }),
        { requestedLanguage: 'pl', useSiteDefaultFallback: false, origin: 'saved' },
    );
    assert.deepEqual(
        resolve({
            savedLanguage: '',
            browserLanguage: 'fr-FR',
            siteLocale: 'en',
        }),
        { requestedLanguage: 'fr-FR', useSiteDefaultFallback: false, origin: 'automatic' },
    );
    assert.deepEqual(resolve({}), {
        requestedLanguage: undefined,
        useSiteDefaultFallback: false,
        origin: 'site-default',
    });

    assert.equal(
        resolveAvailable({
            requestedLanguage: 'fr-FR',
            sourceLanguage: 'en',
            availableLanguages: ['en', 'pl'],
        }),
        'en',
    );
    assert.equal(
        resolveAvailable({
            requestedLanguage: 'fr-FR',
            sourceLanguage: 'en',
            availableLanguages: ['en', 'fr'],
        }),
        'fr',
    );
    assert.equal(
        resolveAvailable({
            requestedLanguage: 'de',
            sourceLanguage: 'pl',
            availableLanguages: ['pl', 'en'],
        }),
        'pl',
    );
    assert.equal(
        preserveLanguage('/network/courses/example/content/', '?lang=de'),
        '/network/courses/example/content/?lang=de',
    );
    assert.equal(
        preserveLanguage('/network/courses/example/content/?lang=en', '?lang=de'),
        '/network/courses/example/content/?lang=de',
    );
    assert.equal(
        preserveLanguage('/network/courses/example/content/', '?session=12'),
        '/network/courses/example/content/',
    );

    const context = read('src/features/lms/pages/CourseView/CourseContext.tsx');
    const api = read('src/api/lms.ts');
    assert.match(context, /getCourse\(id!, requestedLanguage, \{\s*useSiteDefaultFallback,/);
    assert.match(context, /previewDraft \? \{ view: 'working_draft'/);
    assert.equal(
        preserveLanguage('/network/courses/example/content/#session', '?view=working_draft'),
        '/network/courses/example/content/?view=working_draft#session',
    );
    assert.equal(
        preserveLanguage(
            '/network/courses/example/content/?session=12#materials',
            '?lang=de&view=working_draft',
        ),
        '/network/courses/example/content/?session=12&lang=de&view=working_draft#materials',
    );
    assert.equal(
        preserveLanguage('/network/courses/example/content/', '?view=unrecognised'),
        '/network/courses/example/content/',
    );
    assert.match(
        read('src/api/courseReads.ts'),
        /locale_fallback: options\.useSiteDefaultFallback \? 'site' : undefined/,
    );
});

test('catalogue keeps automatic locale transient and links each course at its resolved available language', () => {
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    const courseGrid = read('src/features/lms/pages/CourseCatalog/CourseGrid.tsx');
    const languageNotices = readCourseView('header/CourseLanguageNotices.tsx');

    assert.match(catalogue, /resolveCourseContentLanguagePreference/);
    assert.match(catalogue, /selectedContentLanguage/);
    assert.match(catalogue, /clearContentLanguageChoice\(\)/);
    assert.match(catalogue, /<option value="automatic">\s*\{__\(\s*'Automatic — use each course/);
    assert.match(
        catalogue,
        /const contentLanguageSelectorValue = usesAutomaticContentLanguage[\s\S]*\? 'automatic'/,
    );
    assert.doesNotMatch(catalogue, /setContentLanguagePreference/);
    assert.doesNotMatch(
        catalogue,
        /localStorage\.setItem\('iarf-content-language', contentLanguage\)/,
    );
    assert.match(courseGrid, /resolveAvailableCourseLanguage/);
    assert.match(courseGrid, /course\.resolved_language \|\| contentLanguage/);
    assert.match(courseGrid, /encodeURIComponent\(resolvedCourseLanguage\)/);
    assert.match(languageNotices, /Your selected language is not available for this course/);
    assert.match(
        languageNotices,
        /Showing %s\. Use the course language control[\s\S]*?contentLanguageLabel\(currentContentLanguage\)/,
    );
    assert.match(readCourseView('useContentLanguagePath.ts'), /preserveCourseContentLanguage/);
    assert.match(
        readCourseView('tabs/CourseContentTab.tsx'),
        /This session isn’t available in %1\$s yet\. Showing the %2\$s original\.[\s\S]*?contentLanguageLabel\(currentContentLanguage\)/,
    );
    assert.doesNotMatch(
        courseViewSource(),
        /This course is not yet available in the requested language/,
    );
});

test('LMS mobile controls retain accessible actions without wasting the narrow layout', () => {
    const toolbar = readCourseView('header/CoursePageToolbar.tsx');
    const managerMenu = readCourseView('header/CourseManagerMenu.tsx');
    const students = read('src/features/lms/components/CourseStudents.tsx');
    const notifications = read('src/features/lms/components/CourseNotifications.tsx');

    assert.match(
        toolbar,
        /aria-label=\{__\('Take a tour', 'iarf-network'\)\}[\s\S]*course-utility-button--worded/,
    );
    assert.match(managerMenu, /aria-label=\{__\('Edit', 'iarf-network'\)\}/);
    assert.match(managerMenu, /aria-label=\{__\(\s*'Manage learning',\s*'iarf-network',?\s*\)\}/);
    assert.match(
        managerMenu,
        /aria-label=\{__\(\s*'Languages and translation',\s*'iarf-network',?\s*\)\}/,
    );
    assert.match(toolbar, /course-timezone[\s\S]*<Icon name="clock"/);
    const [timezone] = jsxElements(toolbar, 'TimezoneCombobox');
    assert.ok(timezone, 'Course display timezone must use the shared accessible control');
    assert.deepEqual(
        { value: timezone.value, onChange: timezone.onChange },
        {
            value: 'displayTz',
            onChange: 'setDisplayTz',
        },
    );
    assert.match(timezone.label, /Times converted to your timezone:/);
    // Production browser coverage checks the rendered name, keyboard/cancel
    // behavior, popup placement and scheduled-date conversion at both widths.
    assert.doesNotMatch(courseViewSource(), /\(change\)/);
    // Participants and Notifications sit in the course's own column at the banner's edge,
    // whose gutter is 20 px on a phone (lessons plan, P1b).
    assert.match(
        readCourseView('tabs/CourseParticipantsTab.tsx'),
        /className="course-tab-body">\s*<CourseStudents/,
    );
    assert.match(
        read('src/features/lms/pages/CourseView/courseView.css'),
        /--course-gutter: clamp\(1\.25rem,/,
    );
    // The title, "Add people" and "Copy Emails" share a line that breaks where it has to.
    assert.match(students, /mb-6 flex flex-wrap items-center gap-3/);
    assert.match(students, /flex min-w-0 flex-col gap-3 overflow-hidden/);
    assert.match(students, /truncate text-xs text-gray-500/);
    assert.match(students, /sm:flex-col sm:items-end/);
    // Since 10 December every tab body fills the course column: the six notification choices
    // are cards in one radio group across it.
    assert.match(notifications, /className="animate-fade-in tour-notifications-area"/);
    assert.match(notifications, /role="radiogroup"/);
    assert.match(notifications, /name=\{`course-notifications-\$\{courseId\}`\}/);
    assert.doesNotMatch(notifications, /max-w-2xl mx-auto p-8/);
});
