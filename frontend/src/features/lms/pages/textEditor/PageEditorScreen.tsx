import {
    lazy,
    Suspense,
    useEffect,
    useEffectEvent,
    useId,
    useMemo,
    useRef,
    useState,
    useSyncExternalStore,
} from 'react';
import { Link, useLocation } from 'react-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { EditorContent, useEditor } from '@tiptap/react';
import type { Course, CourseMaterial, CourseSyllabusItem } from '@/types';
import { getCourse } from '@/api/lms';
import {
    getCoursePageDraft,
    getPageTranslation,
    pageApiError,
    savePageTranslation,
    updateCoursePage,
    type CoursePage,
    type PageTranslation,
    type PageTranslationSource,
} from '@/api/lms/pages';
import Icon from '@/shared/components/Icon';
import ProductState from '@/shared/components/ProductState';
import { confirmDialog, promptDialog, toast } from '@/shared/feedback';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import MermaidEditorDialog from '@/shared/mermaid/MermaidEditorDialog';
import type { MermaidContent } from '@/shared/mermaid/mermaidContent';
import LocalTimeEditorDialog from '@/shared/time/LocalTimeEditorDialog';
import type { LocalTimeContent } from '@/shared/time/localTime';
import { parseMarkdownForEditor } from '@/shared/editor/markdownImport';
import { holdEmbeds, releaseEmbeds } from '@/shared/security/heldEmbeds';
import { isPageEmbedUrl, sanitizePageHtml } from '@/shared/security/sanitizePageHtml';
import { addQuoteHeadings } from '@/shared/components/quoteHeading';
import WorkspaceViewport from '../CourseManagementWorkspace/components/WorkspaceViewport';
import { createPageExtensions, renderPageHtml } from '../pageSchema';
import { stripTrailingEmptyParagraph } from './trailingEmptyParagraph';
import type { FigureValue } from './FigureDialog';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { PageFigureEditorNode } from './figureNodeView';
import { courseManagementPath, courseSessionPath, courseTextPath } from '../../utils/permalinks';
import { syllabusUnitSchedule, unitMeetsLive } from '../../utils/liveMeetings';
import { displayLocale, languageDirection, languageName } from '@/shared/i18n/locale';
import { Dialog } from '@/shared/components/ui';
import {
    EmbedDialog,
    MarkdownDialog,
    MaterialDialog,
    RecordingTimeDialog,
    type MaterialChoice,
} from './InsertDialogs';
import PageEditorPanel, { type PanelCheck } from './PageEditorPanel';
import PageEditorToolbar from './PageEditorToolbar';
import { PAGE_INSERT_EVENT, PageSlashCommand, type PageInsertId } from './slashCommand';
import {
    clearDeviceDraft,
    readDeviceDraft,
    restoreOffer,
    type DeviceDraft,
} from './pageDeviceDraft';
import { createPageSaver, type SaveTrigger, type SavedCopy } from './pageSaver';
import { fitImportedHeadings } from './importedHeadings';
import { cleanPastedHtml } from './pastePageHtml';
import { editorOutline } from './textEditorValues';
import '../CourseView/texts/courseTexts.css';
import './pageEditor.css';

/** Local storage that never throws (private windows, quotas, blocked storage). */
const deviceStorage = (): Pick<Storage, 'getItem' | 'setItem' | 'removeItem'> => ({
    getItem: (key) => {
        try {
            return window.localStorage.getItem(key);
        } catch {
            return null;
        }
    },
    setItem: (key, value) => window.localStorage.setItem(key, value),
    removeItem: (key) => {
        try {
            window.localStorage.removeItem(key);
        } catch {
            // Nothing to clear when storage is out of reach.
        }
    },
});

type KeptCopy = { title: string; body: string; kind: 'mine' | 'earlier' };
const keptCopyKey = (courseId: number, pageId: number, language: string) =>
    `iarf-lms-text-copy:${courseId}:${pageId}${language ? `:${language}` : ''}`;

/** "Your version" beside the text, kept on the device until the author closes it. */
const readKeptCopy = (
    storage: Pick<Storage, 'getItem'>,
    courseId: number,
    pageId: number,
    language: string,
): KeptCopy | null => {
    try {
        const value: unknown = JSON.parse(
            storage.getItem(keptCopyKey(courseId, pageId, language)) || 'null',
        );
        if (!value || typeof value !== 'object') return null;
        const copy = value as Partial<KeptCopy>;
        return typeof copy.title === 'string' &&
            typeof copy.body === 'string' &&
            (copy.kind === 'mine' || copy.kind === 'earlier')
            ? { title: copy.title, body: copy.body, kind: copy.kind }
            : null;
    } catch {
        return null;
    }
};

/**
 * What the editor works on: a course text, or one language's translation of it. A translation
 * nobody has started opens as a copy of the source: `exists` false and no hash, and the first
 * save creates it.
 */
type EditedText = {
    id: number;
    syllabusId: number | null;
    title: string;
    body: string;
    bodyHash: string | null;
    language: string;
    wordCount: number;
    updatedAt: string | null;
    differsFromPublished: boolean | null;
    exists: boolean;
    translation: {
        source: PageTranslationSource;
        status: 'draft' | 'in_review' | 'ready' | null;
        stale: boolean;
    } | null;
};

const fromPage = (page: CoursePage): EditedText => ({
    id: page.id,
    syllabusId: page.syllabus_id,
    title: page.title,
    body: page.body,
    bodyHash: page.body_hash,
    language: page.language,
    wordCount: page.word_count,
    updatedAt: page.updated_at || null,
    differsFromPublished: page.differs_from_published,
    exists: true,
    translation: null,
});

const fromTranslation = (row: PageTranslation, pageId: number): EditedText => ({
    id: pageId,
    // The translation does not carry the text's session: the screen adds it from the course.
    syllabusId: null,
    title: row.title,
    body: row.body || '',
    // A row saved with a title only has no body and no hash yet.
    bodyHash: row.body_hash || null,
    language: row.language,
    wordCount: row.word_count,
    updatedAt: row.updated_at,
    differsFromPublished: null,
    exists: true,
    translation: { source: row.source, status: row.status, stale: row.stale },
});

const isTranslationSource = (value: unknown): value is PageTranslationSource => {
    const source = value as Partial<PageTranslationSource> | null;
    return (
        Boolean(source) &&
        typeof source?.title === 'string' &&
        typeof source?.body === 'string' &&
        typeof source?.body_hash === 'string'
    );
};

/** A translation, or, when there is none yet, a copy of the source to translate over. */
const loadTranslation = async (
    courseId: number,
    pageId: number,
    language: string,
): Promise<EditedText> => {
    try {
        return fromTranslation(await getPageTranslation(courseId, pageId, language), pageId);
    } catch (failure) {
        const parsed = pageApiError(failure);
        const source = parsed?.data?.source;
        if (parsed?.code !== 'page_translation_not_found' || !isTranslationSource(source))
            throw failure;
        return {
            id: pageId,
            syllabusId: null,
            title: source.title,
            body: source.body,
            bodyHash: null,
            language,
            wordCount: 0,
            updatedAt: null,
            differsFromPublished: null,
            exists: false,
            translation: { source, status: null, stale: false },
        };
    }
};

const clockTime = (at: number) => {
    const date = new Date(at);
    const sameDay = date.toDateString() === new Date().toDateString();
    return new Intl.DateTimeFormat(displayLocale(), {
        hour: '2-digit',
        minute: '2-digit',
        ...(sameDay ? {} : { day: 'numeric', month: 'short' }),
    }).format(date);
};

/** The server's word count rule (IARF_LMS_Page_Normalizer::count_words), live as one writes. */
const countWords = (text: string, language: string) => {
    const primary = language.toLowerCase().replace('_', '-').split('-')[0];
    if (['ja', 'zh', 'ko'].includes(primary)) return text.replace(/\s+/gu, '').length;
    return text.split(/\s+/u).filter(Boolean).length;
};
const readingMinutesFor = (words: number, language: string) => {
    if (words === 0) return 0;
    const primary = language.toLowerCase().replace('_', '-').split('-')[0];
    return Math.max(1, Math.ceil(words / (['ja', 'zh', 'ko'].includes(primary) ? 500 : 220)));
};

/** What a paste that left pictures out says: how many, named when each has alt text, and where to add them. */
const picturesNotPastedMessage = (pictures: string[]): string => {
    const count = pictures.length;
    const names = pictures.filter(Boolean);
    if (names.length === count)
        return sprintf(
            _n(
                /* translators: 1: how many pictures were not pasted, 2: their alt texts, separated by commas. */
                '%1$d picture was not pasted: %2$s. Use the Image button to add it.',
                '%1$d pictures were not pasted: %2$s. Use the Image button to add them.',
                count,
                'iarf-network',
            ),
            count,
            names.join(', '),
        );
    return sprintf(
        _n(
            /* translators: %d: how many pictures were not pasted. */
            '%d picture was not pasted. Use the Image button to add it.',
            '%d pictures were not pasted. Use the Image button to add them.',
            count,
            'iarf-network',
        ),
        count,
    );
};

/** Text copied inside the editor keeps its marks; text from elsewhere is cleaned first. */
const transformPastedHTML = (html: string) => {
    if (/data-pm-slice=/.test(html)) return html;
    const cleaned = cleanPastedHtml(
        fitImportedHeadings(releaseEmbeds(html), 'paste'),
        isPageEmbedUrl,
    );
    if (cleaned.pictures.length > 0) toast.warning(picturesNotPastedMessage(cleaned.pictures));
    return cleaned.html;
};

const materialHref = (material: CourseMaterial, fallback: string) =>
    material.url || material.reader_url || material.download_url || fallback;

function unitLabelFor(course: Course, unit: CourseSyllabusItem | undefined): string {
    if (!unit) return __('Course', 'iarf-network');
    const index =
        (course.syllabus ?? []).findIndex((item) => String(item.id) === String(unit.id)) + 1;
    return unitMeetsLive(syllabusUnitSchedule(unit), course)
        ? sprintf(
              /* translators: %d: the number of the session in the course. */
              __('Session %d', 'iarf-network'),
              index,
          )
        : sprintf(
              /* translators: %d: the number of the lesson in the course. */
              __('Lesson %d', 'iarf-network'),
              index,
          );
}

/**
 * The text editor (lessons plan 6.7, P4): `/courses/{course}/manage/texts/{id}`. It replaces
 * the workspace shell, as Translations does, and is its own lazy chunk.
 */
export default function PageEditorScreen({
    course,
    pageId,
    language = '',
    onRevision,
}: {
    course: Course;
    pageId: number;
    /** Set to edit this language's translation of the text, beside its source. */
    language?: string;
    onRevision: (revision: number) => void;
}) {
    const syllabusId =
        course.structure?.pages?.find((entry) => Number(entry.id) === pageId)?.syllabus_id ?? null;
    const pageQuery = useQuery({
        queryKey: ['lms-page-draft', course.id, pageId, language || 'source'],
        queryFn: () =>
            language
                ? loadTranslation(Number(course.id), pageId, language)
                : getCoursePageDraft(course.id, pageId).then(fromPage),
        staleTime: 0,
        gcTime: 0,
        retry: false,
        refetchOnWindowFocus: false,
        // The editor holds its text and checks each save against the server's revision, so a
        // re-read on reconnect is not needed.
        refetchOnReconnect: false,
    });
    // The working syllabus: the unit's title, time slots and materials as the author sees them.
    const workingQuery = useQuery({
        queryKey: ['lms-course', course.id, 'working-draft'],
        queryFn: () => getCourse(course.id, undefined, { view: 'working_draft' }),
        staleTime: 30_000,
        retry: false,
    });

    if (pageQuery.isPending) {
        return (
            <WorkspaceViewport className="iarf-text-editor grid grid-cols-[minmax(0,1fr)] grid-rows-[64px_minmax(0,1fr)]">
                <div className="animate-pulse border-b border-slate-200 bg-white" />
                <div className="mx-auto mt-16 w-full max-w-[44rem] space-y-4 px-6">
                    {[78, 100, 92, 96, 64].map((width) => (
                        <div
                            key={width}
                            className="h-4 animate-pulse rounded bg-slate-200"
                            style={{ width: `${width}%` }}
                        />
                    ))}
                </div>
            </WorkspaceViewport>
        );
    }
    // A failed re-read keeps the text on screen; the error page is for a text that never opened.
    if (pageQuery.isError && !pageQuery.data) {
        const failure = pageApiError(pageQuery.error);
        const status = failure?.status;
        if (failure?.code === 'page_translations_unavailable') {
            return (
                <WorkspaceViewport className="overflow-y-auto p-8">
                    <ProductState
                        kind="error"
                        title={__('Texts cannot be translated on this site yet', 'iarf-network')}
                        message={__(
                            'The site needs an update before texts can be translated. The rest of the course can be translated as usual.',
                            'iarf-network',
                        )}
                    />
                </WorkspaceViewport>
            );
        }
        return (
            <WorkspaceViewport className="overflow-y-auto p-8">
                <ProductState
                    kind="error"
                    title={
                        status === 404
                            ? __('This text was not found', 'iarf-network')
                            : __('The text could not be opened', 'iarf-network')
                    }
                    message={
                        status === 404
                            ? __(
                                  'It may have been deleted, or texts may be switched off for this course.',
                                  'iarf-network',
                              )
                            : __('Check the connection and try again.', 'iarf-network')
                    }
                    actions={
                        status === 404 ? undefined : (
                            <button
                                type="button"
                                className="font-bold text-primary"
                                onClick={() => void pageQuery.refetch()}
                            >
                                {__('Try again', 'iarf-network')}
                            </button>
                        )
                    }
                />
            </WorkspaceViewport>
        );
    }
    return (
        <PageEditorSession
            key={`${pageQuery.data.id}:${language}`}
            course={workingQuery.data ?? course}
            text={
                pageQuery.data.syllabusId === null
                    ? { ...pageQuery.data, syllabusId }
                    : pageQuery.data
            }
            onRevision={onRevision}
        />
    );
}

// The figure dialog and its upload client load when an image is first added or edited.
const FigureDialog = lazy(() => loadChunkWithRecovery(() => import('./FigureDialog')));

type DialogState =
    | { kind: 'recordingTime'; initial: { seek: number; slot: number | null } | null }
    | { kind: 'material'; initial: { resourceId: number; page: number | null } | null }
    | { kind: 'diagram'; initial: Partial<MermaidContent> | null }
    | { kind: 'image'; initial: FigureValue | null }
    | { kind: 'localTime'; initial: Partial<LocalTimeContent> | null }
    | { kind: 'embed' }
    | { kind: 'markdown' }
    | { kind: 'panel' }
    | null;

function PageEditorSession({
    course,
    text,
    onRevision,
}: {
    course: Course;
    text: EditedText;
    onRevision: (revision: number) => void;
}) {
    /** The translation's language, or '' for the text itself: it also keys what the device keeps. */
    const translating = text.translation ? text.language : '';
    const queryClient = useQueryClient();
    const location = useLocation();
    const titleId = useId();
    const statusId = useId();
    const [storage] = useState(deviceStorage);
    const keepCopy = (copy: KeptCopy | null) => {
        setCopySource(copy);
        const key = keptCopyKey(Number(course.id), text.id, translating);
        try {
            if (copy) storage.setItem(key, JSON.stringify(copy));
            else storage.removeItem(key);
        } catch {
            // Storage out of reach: the copy stays beside the text for this visit.
        }
    };
    // The course read sends unit ids as strings ("134"), the text's syllabus_id as a number.
    const unit = (course.syllabus ?? []).find(
        (item) => text.syllabusId !== null && Number(item.id) === Number(text.syllabusId),
    );
    const [title, setTitle] = useState(text.title);
    const titleRef = useRef(text.title);
    const [dialog, setDialog] = useState<DialogState>(null);
    /** A version to copy from: mine after a conflict, or what this device kept for an older text. */
    const [copySource, setCopySource] = useState<KeptCopy | null>(() =>
        readKeptCopy(deviceStorage(), Number(course.id), text.id, translating),
    );
    const revisionRef = useRef(Number(course.content_revision || 0));
    const onRevisionRef = useRef(onRevision);
    useEffect(() => {
        onRevisionRef.current = onRevision;
        revisionRef.current = Math.max(revisionRef.current, Number(course.content_revision || 0));
    }, [course.content_revision, onRevision]);

    // The editor's own serialisation of the server copy: the saver starts from it, so a text
    // opened and left alone is never sent back, and it is what a kept copy is compared with.
    const [baseline] = useState(() => stripTrailingEmptyParagraph(renderPageHtml(text.body)));
    const [saver] = useState(() => {
        const source = text.translation?.source;
        return createPageSaver({
            courseId: Number(course.id),
            pageId: text.id,
            ...(translating ? { language: translating } : {}),
            initial: { title: text.title, body: baseline, body_hash: text.bodyHash },
            exists: text.exists,
            api: source
                ? {
                      // The source hash goes with every body: it is the source this body
                      // translates, and saying so is what clears "the source has changed".
                      write: async (params) => {
                          const result = await savePageTranslation(
                              course.id,
                              text.id,
                              translating,
                              {
                                  ...params,
                                  ...(params.body !== undefined
                                      ? { source_body_hash: source.body_hash }
                                      : {}),
                              },
                          );
                          // The workspace's outline and review of this text are out of date.
                          void queryClient.invalidateQueries({
                              queryKey: ['lms-section-headings', Number(course.id)],
                          });
                          void queryClient.invalidateQueries({
                              queryKey: ['lms-page-translation', Number(course.id), text.id],
                          });
                          return result;
                      },
                      read: (): Promise<SavedCopy> =>
                          getPageTranslation(course.id, text.id, translating).then((row) => ({
                              title: row.title,
                              body: row.body || '',
                              body_hash: row.body_hash || null,
                          })),
                  }
                : {
                      write: (params) => updateCoursePage(course.id, text.id, params),
                      read: () => getCoursePageDraft(course.id, text.id),
                  },
            getRevision: () => revisionRef.current,
            setRevision: (revision) => {
                revisionRef.current = revision;
                onRevisionRef.current(revision);
            },
            storage,
            now: () => Date.now(),
            normalise: renderPageHtml,
        });
    });
    const state = useSyncExternalStore(saver.subscribe, saver.getState);
    const [conflictHidden, setConflictHidden] = useState(false);
    // What this device kept from an earlier visit, read once when the text opens.
    const [deviceOffer, setDeviceOffer] = useState<{
        kind: 'same_base' | 'other_base';
        draft: DeviceDraft;
    } | null>(() => {
        const draft = readDeviceDraft(storage, Number(course.id), text.id, translating);
        const offer = restoreOffer(
            { title: text.title, body: baseline, body_hash: text.bodyHash },
            draft,
        );
        return draft && offer !== 'none' ? { kind: offer, draft } : null;
    });

    const sessionPath = unit ? courseSessionPath(course, unit) : null;
    // Opened from elsewhere in the workspace (the plan), Back returns there under that name.
    const returnState = location.state as { returnTo?: string; returnLabel?: string } | null;
    const backTarget =
        returnState?.returnTo ||
        (translating
            ? `${courseManagementPath(course, 'translations')}?${new URLSearchParams({ language: translating, text: String(text.id) }).toString()}`
            : sessionPath
              ? `${sessionPath}?view=working_draft`
              : courseManagementPath(course, 'plan'));
    const previewPath = unit
        ? `${courseTextPath(course, unit, text.id)}?view=working_draft${translating ? `&lang=${encodeURIComponent(translating)}` : ''}`
        : null;

    const [extensions] = useState(() => [
        // The figure shows its image while editing; the schema's own node writes the stored form.
        ...createPageExtensions().map((extension) =>
            extension.name === PageFigureEditorNode.name ? PageFigureEditorNode : extension,
        ),
        PageSlashCommand,
    ]);
    const editor = useEditor({
        extensions,
        content: text.body,
        shouldRerenderOnTransaction: true,
        editorProps: {
            attributes: {
                class: 'course-text-body prose iarf-text-editor-body',
                role: 'textbox',
                'aria-multiline': 'true',
                'aria-label': __('Text', 'iarf-network'),
                lang: text.language,
                ...(translating ? { dir: languageDirection(translating) } : {}),
            },
            transformPastedHTML,
            handleDoubleClickOn: (_view, _pos, node) => {
                if (node.type.name !== 'pageFigure') return false;
                setDialog({ kind: 'image', initial: node.attrs as FigureValue });
                return true;
            },
        },
        onUpdate: ({ editor: changed }) => {
            saver.change({
                title: titleRef.current,
                body: stripTrailingEmptyParagraph(changed.getHTML()),
            });
        },
    });

    const save = (trigger: SaveTrigger, supersede = false) =>
        saver.save(trigger, supersede ? { supersede: true } : undefined);

    const pressSave = async () => {
        if (saver.getState().status === 'conflict') {
            setConflictHidden(false);
            return;
        }
        if (saver.getState().status === 'waiting') {
            const since = saver.getState().waitingSince;
            const confirmed = await confirmDialog({
                title: __('Save now and stop the publication?', 'iarf-network'),
                message: since
                    ? sprintf(
                          /* translators: %s: the time a publication started. */
                          __(
                              'A publication of this course has been running since %s. Saving now cancels it; it can be started again from the workspace.',
                              'iarf-network',
                          ),
                          clockTime(Date.parse(since)),
                      )
                    : __(
                          'A publication of this course is running. Saving now cancels it; it can be started again from the workspace.',
                          'iarf-network',
                      ),
                confirmLabel: __('Save and cancel the publication', 'iarf-network'),
                cancelLabel: __('Keep waiting', 'iarf-network'),
                tone: 'danger',
            });
            if (confirmed) await save('button', true);
            return;
        }
        await save('button');
    };

    // Ctrl/Cmd+S, a background save at most once a minute, and a save when the tab is left.
    // The saver is the same object for the whole visit, so these are set up once.
    useEffect(() => {
        const keydown = (event: KeyboardEvent) => {
            if (
                (event.metaKey || event.ctrlKey) &&
                !event.altKey &&
                event.key.toLowerCase() === 's'
            ) {
                event.preventDefault();
                void saver.save('shortcut');
            }
        };
        const timer = window.setInterval(() => {
            if (saver.shouldBackgroundSave()) void saver.save('background');
        }, 5_000);
        const hidden = () => {
            if (document.visibilityState === 'hidden' && saver.getState().dirty)
                void saver.save('leave');
        };
        window.addEventListener('keydown', keydown);
        document.addEventListener('visibilitychange', hidden);
        return () => {
            window.removeEventListener('keydown', keydown);
            document.removeEventListener('visibilitychange', hidden);
            window.clearInterval(timer);
        };
    }, [saver]);

    // A save by someone without approve rights sends a ready translation back for review
    // (TR-66b). The checks tab may be closed, so it is said once for that save as well.
    const sentForReview =
        state.lastWrite?.checks.some((check) => check.code === 'translation_sent_for_review') ??
        false;
    const sentForReviewSaidRef = useRef<unknown>(null);
    useEffect(() => {
        if (!sentForReview || sentForReviewSaidRef.current === state.lastWrite) return;
        sentForReviewSaidRef.current = state.lastWrite;
        toast.info(
            __(
                'This translation was ready, so your change has sent it back for review. Learners will not see it until an approver for this language marks it ready.',
                'iarf-network',
            ),
        );
    }, [sentForReview, state.lastWrite]);

    /**
     * Save before leaving, as the Back link and the browser's Back both do. True to go on:
     * saved, nothing to save, or kept for a running publication; on a failed save, the
     * author chooses (the changes stay on this device either way).
     */
    const saveBeforeLeaving = async (): Promise<boolean> => {
        const result = await save('leave');
        if (result === 'waiting') {
            toast.info(
                __(
                    'A publication is running: your changes are kept on this device and saved when you come back.',
                    'iarf-network',
                ),
            );
        } else if (result === 'error' || result === 'conflict') {
            return confirmDialog({
                title: __('Leave without saving?', 'iarf-network'),
                message: __(
                    'The text could not be saved. Your changes stay on this device and are offered when you open it again.',
                    'iarf-network',
                ),
                confirmLabel: __('Leave', 'iarf-network'),
                cancelLabel: __('Stay', 'iarf-network'),
            });
        }
        return true;
    };
    // Every way out of the page with unsaved changes saves first, as the Back link does.
    useUnsavedWork(state.dirty, { confirmLeave: saveBeforeLeaving });

    const preview = async () => {
        if (!previewPath) return;
        // Opened in the click, filled after the save: a window opened later is a blocked pop-up.
        const opened = window.open('about:blank', '_blank');
        const result = await save('preview');
        const url = new URL(previewPath, window.location.origin).toString();
        if (opened) {
            opened.opener = null;
            opened.location.href = url;
        } else {
            window.location.assign(url);
        }
        if (result === 'waiting' || result === 'error' || result === 'conflict') {
            toast.info(
                __(
                    'The preview shows the last saved draft. Your newest changes are not in it.',
                    'iarf-network',
                ),
            );
        }
    };

    const changeTitle = (value: string) => {
        setTitle(value);
        titleRef.current = value;
        if (editor)
            saver.change({ title: value, body: stripTrailingEmptyParagraph(editor.getHTML()) });
    };

    const insertHtml = (html: string) => {
        if (!editor) return;
        editor.chain().focus().insertContent(sanitizePageHtml(html)).run();
    };

    const runInsert = (id: PageInsertId) => {
        if (!editor) return;
        const chain = () => editor.chain().focus();
        switch (id) {
            case 'paragraph':
                chain().setParagraph().run();
                return;
            case 'heading2':
                chain().setHeading({ level: 2 }).run();
                return;
            case 'heading3':
                chain().setHeading({ level: 3 }).run();
                return;
            case 'bulletList':
                chain().toggleBulletList().run();
                return;
            case 'orderedList':
                chain().toggleOrderedList().run();
                return;
            case 'quote':
                chain().toggleBlockquote().run();
                return;
            case 'table':
                chain().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run();
                return;
            case 'codeBlock':
                chain().toggleCodeBlock().run();
                return;
            case 'divider':
                chain().setHorizontalRule().run();
                return;
            case 'image':
                setDialog({
                    kind: 'image',
                    initial: editor.isActive('pageFigure')
                        ? (editor.getAttributes('pageFigure') as FigureValue)
                        : null,
                });
                return;
            case 'diagram':
                setDialog({
                    kind: 'diagram',
                    initial: editor.isActive('mermaid') ? editor.getAttributes('mermaid') : null,
                });
                return;
            case 'localTime':
                setDialog({
                    kind: 'localTime',
                    initial: editor.isActive('localTime')
                        ? editor.getAttributes('localTime')
                        : null,
                });
                return;
            case 'recordingTime': {
                const attrs = editor.getAttributes('lmsSeek');
                setDialog({
                    kind: 'recordingTime',
                    initial:
                        editor.isActive('lmsSeek') && attrs.seek !== null
                            ? {
                                  seek: Number(attrs.seek),
                                  slot: attrs.slot ? Number(attrs.slot) : null,
                              }
                            : null,
                });
                return;
            }
            case 'material': {
                const attrs = editor.getAttributes('lmsMaterial');
                setDialog({
                    kind: 'material',
                    initial:
                        editor.isActive('lmsMaterial') && attrs.resourceId
                            ? {
                                  resourceId: Number(attrs.resourceId),
                                  page: attrs.page ? Number(attrs.page) : null,
                              }
                            : null,
                });
                return;
            }
            case 'embed':
                setDialog({ kind: 'embed' });
                return;
            case 'markdown':
                setDialog({ kind: 'markdown' });
                return;
        }
    };
    // While this device's copy is on offer, the text waits for the author's answer: typing first
    // would overwrite that copy, and restoring it afterwards would drop what was typed.
    useEffect(() => {
        // No update event: an "unchanged" update would drop the very copy on offer.
        editor?.setEditable(!deviceOffer, false);
    }, [editor, deviceOffer]);

    // The `/` menu names an item; the screen inserts it.
    const insertChosen = useEffectEvent((id: PageInsertId) => runInsert(id));
    useEffect(() => {
        const dom = editor?.view.dom;
        if (!dom) return undefined;
        const chosen = (event: Event) => insertChosen((event as CustomEvent<PageInsertId>).detail);
        dom.addEventListener(PAGE_INSERT_EVENT, chosen);
        return () => dom.removeEventListener(PAGE_INSERT_EVENT, chosen);
    }, [editor]);

    const editLink = async () => {
        if (!editor) return;
        const previous = editor.getAttributes('link').href as string | undefined;
        const url = await promptDialog({
            title: __('Edit link', 'iarf-network'),
            message: __(
                'Enter the destination URL, or clear it to remove the link.',
                'iarf-network',
            ),
            inputLabel: __('URL', 'iarf-network'),
            initialValue: previous,
        });
        if (url === null) return;
        if (url.trim() === '') {
            editor.chain().focus().extendMarkRange('link').unsetLink().run();
            return;
        }
        if (editor.state.selection.empty && !editor.isActive('link')) {
            editor
                .chain()
                .focus()
                .insertContent({
                    type: 'text',
                    text: url.trim(),
                    marks: [{ type: 'link', attrs: { href: url.trim() } }],
                })
                .run();
            return;
        }
        editor.chain().focus().extendMarkRange('link').setLink({ href: url.trim() }).run();
    };

    /** Applies a mark to the selection, or writes `label` with the mark where nothing is selected. */
    const applyMark = (
        type: 'lmsSeek' | 'lmsMaterial',
        attrs: Record<string, unknown>,
        label: string,
    ) => {
        if (!editor) return;
        if (editor.isActive(type)) {
            editor.chain().focus().extendMarkRange(type).setMark(type, attrs).run();
        } else if (!editor.state.selection.empty) {
            editor.chain().focus().setMark(type, attrs).run();
        } else {
            editor
                .chain()
                .focus()
                .insertContent([{ type: 'text', text: label, marks: [{ type, attrs }] }])
                .run();
        }
    };

    const slots = (unit?.occurrences ?? []).map((occurrence, index) => ({
        id: occurrence.id,
        label:
            occurrence.title && occurrence.title !== unit?.title
                ? occurrence.title
                : sprintf(
                      /* translators: %d: the number of a time slot within a session. */
                      __('Time slot %d', 'iarf-network'),
                      index + 1,
                  ),
    }));
    const materialChoices: MaterialChoice[] = [
        ...(unit?.attachments ?? []).map((material) => ({ material, scope: 'unit' as const })),
        ...(course.course_materials ?? []).map((material) => ({
            material,
            scope: 'course' as const,
        })),
    ];

    const doc = editor?.state.doc;
    const outline = useMemo(() => {
        const headings: Array<{ pos: number; level: number; text: string }> = [];
        doc?.descendants((node, pos) => {
            if (node.type.name === 'heading')
                headings.push({ pos, level: Number(node.attrs.level), text: node.textContent });
            return node.type.name !== 'heading';
        });
        return editorOutline(headings);
    }, [doc]);
    const words = useMemo(
        () =>
            doc
                ? countWords(doc.textBetween(0, doc.content.size, ' ', ' '), text.language)
                : text.wordCount,
        [doc, text.language, text.wordCount],
    );

    const jumpTo = (pos: number) => {
        if (!editor) return;
        editor
            .chain()
            .focus()
            .setTextSelection(pos + 1)
            .run();
        const dom = editor.view.nodeDOM(pos);
        if (dom instanceof HTMLElement) dom.scrollIntoView({ block: 'center' });
        if (dialog?.kind === 'panel') setDialog(null);
    };
    const jumpToCheck = (check: PanelCheck) => {
        if (!editor) return;
        let target: number | null = null;
        editor.state.doc.descendants((node, pos) => {
            if (target !== null) return false;
            if (check.code === 'heading_level_skipped' || check.code === 'empty_heading') {
                if (node.type.name === 'heading' && node.attrs.id && node.attrs.id === check.anchor)
                    target = pos;
            } else if (node.isText) {
                const mark = node.marks.find((candidate) =>
                    check.code === 'material_not_attached'
                        ? candidate.type.name === 'lmsMaterial'
                        : candidate.type.name === 'lmsSeek',
                );
                if (
                    mark &&
                    (check.code !== 'material_not_attached' ||
                        !materialChoices.some(
                            (choice) =>
                                String(choice.material.id) === String(mark.attrs.resourceId),
                        ))
                )
                    target = pos - 1;
            }
            return true;
        });
        if (target !== null) jumpTo(target);
    };

    const lastWrite = state.lastWrite ?? null;
    const checks: PanelCheck[] | null = lastWrite ? lastWrite.checks : null;
    const differs = lastWrite ? lastWrite.differs_from_published : text.differsFromPublished;
    // A translation's own state: a first save creates it as a draft, and a body saved
    // against the current source is no longer out of date.
    const translationStatus = lastWrite?.status ?? text.translation?.status ?? null;
    const sourceMoved = lastWrite?.stale ?? text.translation?.stale ?? false;
    const status = state.status ?? 'saved';
    const savedAt = state.savedAt ?? (text.updatedAt ? Date.parse(text.updatedAt) : null);
    const statusText =
        !text.exists && state.savedAt === null && status === 'saved'
            ? __('Not started', 'iarf-network')
            : status === 'kept'
              ? state.deviceKept
                  ? __('Kept on this device', 'iarf-network')
                  : __('Not saved', 'iarf-network')
              : status === 'saving'
                ? __('Saving…', 'iarf-network')
                : status === 'waiting'
                  ? __('Waiting for the publication to finish', 'iarf-network')
                  : status === 'conflict'
                    ? __('Changed elsewhere', 'iarf-network')
                    : status === 'error'
                      ? __('Not saved', 'iarf-network')
                      : savedAt
                        ? sprintf(
                              /* translators: %s: a time of day, such as 12:04. */
                              __('Saved %s', 'iarf-network'),
                              clockTime(savedAt),
                          )
                        : __('Saved', 'iarf-network');

    const panel = (
        <PageEditorPanel
            outline={outline}
            onJump={jumpTo}
            checks={checks}
            checksCurrent={!state.dirty}
            onCheckJump={jumpToCheck}
            wordCount={words}
            readingMinutes={readingMinutesFor(words, text.language)}
            differsFromPublished={differs ?? null}
            source={text.translation?.source ?? null}
        />
    );

    if (!editor) return null;

    return (
        <WorkspaceViewport className="iarf-text-editor grid grid-cols-[minmax(0,1fr)] grid-rows-[auto_auto_minmax(0,1fr)]">
            <header className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-2 border-b border-slate-200 bg-white px-3 py-2.5 sm:flex-nowrap sm:px-5">
                <Link
                    to={backTarget}
                    className="inline-flex shrink-0 items-center gap-2 rounded-lg px-2 py-1.5 text-sm font-semibold text-slate-700 no-underline hover:bg-slate-100"
                >
                    <Icon name="chevron-left" />
                    <span>
                        {returnState?.returnTo && returnState.returnLabel
                            ? returnState.returnLabel
                            : translating
                              ? __('Translation', 'iarf-network')
                              : unitLabelFor(course, unit)}
                    </span>
                </Link>
                {translating && (
                    <span className="hidden shrink-0 rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-bold text-indigo-800 md:inline">
                        {sprintf(
                            /* translators: 1: a language name, 2: where its translation stands (Draft, In review, Ready, Not started). */
                            __('%1$s · %2$s', 'iarf-network'),
                            languageName(translating),
                            translationStatus === 'ready'
                                ? __('Ready', 'iarf-network')
                                : translationStatus === 'in_review'
                                  ? __('In review', 'iarf-network')
                                  : translationStatus === 'draft'
                                    ? __('Draft', 'iarf-network')
                                    : __('Not started', 'iarf-network'),
                        )}
                    </span>
                )}
                <div className="flex min-w-0 flex-1 items-center gap-2">
                    <label
                        htmlFor={titleId}
                        className="sr-only shrink-0 text-sm text-slate-600 sm:not-sr-only"
                    >
                        {__('Text:', 'iarf-network')}
                    </label>
                    <input
                        id={titleId}
                        value={title}
                        onChange={(event) => changeTitle(event.target.value)}
                        readOnly={Boolean(deviceOffer)}
                        maxLength={200}
                        className="min-w-0 flex-1 rounded-lg border border-transparent bg-transparent px-2 py-1.5 text-base font-semibold text-slate-950 hover:border-slate-200 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/25"
                    />
                </div>
                <div className="ml-auto flex shrink-0 items-center gap-2">
                    <span
                        id={statusId}
                        role="status"
                        aria-live="polite"
                        className={`sr-only text-sm sm:not-sr-only ${status === 'error' || status === 'conflict' ? 'text-red-700' : status === 'waiting' ? 'text-amber-800' : 'text-slate-600'}`}
                    >
                        {statusText}
                    </span>
                    {previewPath && (
                        <button
                            type="button"
                            onClick={() => void preview()}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-bold text-slate-700 hover:bg-slate-50"
                        >
                            <Icon name="eye" aria-hidden="true" />
                            <span className="sr-only sm:not-sr-only">
                                {__('Preview', 'iarf-network')}
                            </span>
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={() => void pressSave()}
                        disabled={status === 'saving' || (!state.dirty && status === 'saved')}
                        aria-describedby={statusId}
                        className="rounded-lg bg-primary px-4 py-1.5 text-sm font-bold text-white hover:bg-primary-dark disabled:cursor-default disabled:opacity-50"
                    >
                        {__('Save', 'iarf-network')}
                    </button>
                </div>
            </header>
            <div className="min-w-0">
                <PageEditorToolbar
                    editor={editor}
                    inert={Boolean(deviceOffer)}
                    onInsert={runInsert}
                    onLink={() => void editLink()}
                    trailing={
                        <button
                            type="button"
                            className="inline-flex h-9 items-center gap-1.5 rounded-lg px-2 text-sm font-semibold text-slate-700 hover:bg-slate-100 lg:hidden"
                            onClick={() => setDialog({ kind: 'panel' })}
                        >
                            <Icon name="list" />
                            {copySource
                                ? __('Your version', 'iarf-network')
                                : __('Outline', 'iarf-network')}
                        </button>
                    }
                />
                <EditorNotices
                    status={status}
                    waitingSince={state.waitingSince ?? null}
                    error={state.error ?? null}
                    deviceOffer={deviceOffer}
                    onSaveAnyway={() => void pressSave()}
                    onRetry={() => void save('button')}
                    onRestore={() => {
                        if (!deviceOffer) return;
                        const { draft } = deviceOffer;
                        setDeviceOffer(null);
                        if (deviceOffer.kind === 'same_base') {
                            editor.commands.setContent(draft.body, { emitUpdate: false });
                            changeTitle(draft.title);
                            saver.change({
                                title: draft.title,
                                body: stripTrailingEmptyParagraph(editor.getHTML()),
                            });
                        } else {
                            keepCopy({ title: draft.title, body: draft.body, kind: 'earlier' });
                            clearDeviceDraft(storage, Number(course.id), text.id, translating);
                            // The copy lives in the side panel, which only wide screens show.
                            if (!window.matchMedia('(min-width: 64rem)').matches)
                                setDialog({ kind: 'panel' });
                        }
                    }}
                    onDiscard={() => {
                        setDeviceOffer(null);
                        clearDeviceDraft(storage, Number(course.id), text.id, translating);
                    }}
                />
                {sourceMoved && (
                    <p className="m-0 border-b border-amber-200 bg-amber-50 px-5 py-2 text-sm text-amber-950">
                        {__(
                            'The source has changed since this translation was saved. Compare it under Source; saving the translation’s text marks it as up to date.',
                            'iarf-network',
                        )}
                    </p>
                )}
            </div>
            <div className="flex min-h-0">
                <div className="iarf-text-editor-scroll min-w-0 flex-1 overflow-y-auto bg-white">
                    <div className="mx-auto w-full max-w-[44rem] px-5 pb-32 pt-10 sm:px-8">
                        <EditorContent editor={editor} />
                    </div>
                </div>
                <aside
                    aria-label={__('Outline and checks', 'iarf-network')}
                    className="hidden w-80 shrink-0 border-l border-slate-200 bg-slate-50 lg:block"
                >
                    {copySource ? (
                        <CopySource source={copySource} onClose={() => keepCopy(null)} />
                    ) : (
                        panel
                    )}
                </aside>
            </div>

            {dialog?.kind === 'panel' && (
                <Dialog
                    title={
                        copySource
                            ? __('Your version', 'iarf-network')
                            : __('Outline and checks', 'iarf-network')
                    }
                    onClose={() => setDialog(null)}
                    footer={
                        <button
                            type="button"
                            onClick={() => setDialog(null)}
                            className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-bold text-slate-700"
                        >
                            {__('Close', 'iarf-network')}
                        </button>
                    }
                >
                    <div className="-mx-5 -my-5 h-[60dvh]">
                        {copySource ? (
                            <CopySource source={copySource} onClose={() => keepCopy(null)} />
                        ) : (
                            panel
                        )}
                    </div>
                </Dialog>
            )}
            {state.status === 'conflict' && state.conflict && !conflictHidden && (
                <Dialog
                    title={__('This text was changed elsewhere', 'iarf-network')}
                    description={__(
                        'Someone saved a different version after you opened it, so yours was not saved over it. Your version is kept on this device.',
                        'iarf-network',
                    )}
                    onClose={() => setConflictHidden(true)}
                    footer={
                        <>
                            <button
                                type="button"
                                data-autofocus
                                onClick={() => {
                                    const next = saver.resolveConflict('copy');
                                    editor.commands.setContent(next.body, { emitUpdate: false });
                                    changeTitle(next.title);
                                    if (next.mine) {
                                        keepCopy({ ...next.mine, kind: 'mine' });
                                    }
                                    setConflictHidden(false);
                                    if (!window.matchMedia('(min-width: 64rem)').matches)
                                        setDialog({ kind: 'panel' });
                                }}
                                className="rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white"
                            >
                                {__('Load theirs, keep mine to copy from', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    const next = saver.resolveConflict('theirs');
                                    editor.commands.setContent(next.body, { emitUpdate: false });
                                    changeTitle(next.title);
                                    setConflictHidden(false);
                                }}
                                className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-bold text-slate-700"
                            >
                                {__('Load theirs and drop mine', 'iarf-network')}
                            </button>
                        </>
                    }
                >
                    <p className="text-sm text-slate-700">
                        {__(
                            'Load their version to go on from it. You can keep yours beside it to copy passages across.',
                            'iarf-network',
                        )}
                    </p>
                </Dialog>
            )}
            {dialog?.kind === 'recordingTime' && (
                <RecordingTimeDialog
                    initial={dialog.initial}
                    slots={slots}
                    onClose={() => setDialog(null)}
                    onSave={({ seek, slot, label }) => {
                        setDialog(null);
                        applyMark(
                            'lmsSeek',
                            { seek: String(seek), slot: slot ? String(slot) : null },
                            label,
                        );
                    }}
                />
            )}
            {dialog?.kind === 'material' && (
                <MaterialDialog
                    choices={materialChoices}
                    initial={dialog.initial}
                    onClose={() => setDialog(null)}
                    onSave={({ material, page: pageNumber, label }) => {
                        setDialog(null);
                        const fallback = sessionPath
                            ? new URL(sessionPath, window.location.origin).toString()
                            : '';
                        applyMark(
                            'lmsMaterial',
                            {
                                resourceId: String(material.id),
                                page: pageNumber ? String(pageNumber) : null,
                                href: materialHref(material, fallback),
                            },
                            label,
                        );
                    }}
                />
            )}
            {dialog?.kind === 'image' && (
                <Suspense fallback={null}>
                    <FigureDialog
                        courseId={course.id}
                        pageId={text.id}
                        language={translating || null}
                        initial={dialog.initial}
                        onClose={() => setDialog(null)}
                        onSave={(value) => {
                            setDialog(null);
                            if (dialog.initial && editor.isActive('pageFigure'))
                                editor.chain().focus().updateAttributes('pageFigure', value).run();
                            else
                                editor
                                    .chain()
                                    .focus()
                                    .insertContent([
                                        { type: 'pageFigure', attrs: value },
                                        { type: 'paragraph' },
                                    ])
                                    .run();
                        }}
                    />
                </Suspense>
            )}
            {dialog?.kind === 'diagram' && (
                <MermaidEditorDialog
                    initialValue={dialog.initial || undefined}
                    onClose={() => setDialog(null)}
                    onSave={(content) => {
                        setDialog(null);
                        if (editor.isActive('mermaid'))
                            editor.chain().focus().updateAttributes('mermaid', content).run();
                        else
                            editor
                                .chain()
                                .focus()
                                .insertContent([
                                    { type: 'mermaid', attrs: content },
                                    { type: 'paragraph' },
                                ])
                                .run();
                    }}
                />
            )}
            {dialog?.kind === 'localTime' && (
                <LocalTimeEditorDialog
                    initialValue={dialog.initial || undefined}
                    onClose={() => setDialog(null)}
                    onSave={(content) => {
                        setDialog(null);
                        if (editor.isActive('localTime'))
                            editor.chain().focus().updateAttributes('localTime', content).run();
                        else
                            editor
                                .chain()
                                .focus()
                                .insertContent([
                                    { type: 'localTime', attrs: content },
                                    { type: 'text', text: ' ' },
                                ])
                                .run();
                    }}
                />
            )}
            {dialog?.kind === 'embed' && (
                <EmbedDialog
                    onClose={() => setDialog(null)}
                    onSave={(src) => {
                        setDialog(null);
                        editor
                            .chain()
                            .focus()
                            .insertContent([
                                { type: 'iframe', attrs: { src } },
                                { type: 'paragraph' },
                            ])
                            .run();
                    }}
                />
            )}
            {dialog?.kind === 'markdown' && (
                <MarkdownDialog
                    onClose={() => setDialog(null)}
                    onSave={(markdown) => {
                        setDialog(null);
                        void parseMarkdownForEditor(markdown).then((html) =>
                            insertHtml(fitImportedHeadings(html, 'markdown')),
                        );
                    }}
                />
            )}
        </WorkspaceViewport>
    );
}

function EditorNotices({
    status,
    waitingSince,
    error,
    deviceOffer,
    onSaveAnyway,
    onRetry,
    onRestore,
    onDiscard,
}: {
    status: string;
    waitingSince: string | null;
    error: { code?: string; message: string } | null;
    deviceOffer: { kind: 'same_base' | 'other_base'; draft: DeviceDraft } | null;
    onSaveAnyway: () => void;
    onRetry: () => void;
    onRestore: () => void;
    onDiscard: () => void;
}) {
    const notice =
        'flex flex-wrap items-center gap-x-4 gap-y-2 border-b px-4 py-2.5 text-sm sm:px-6';
    const action = 'rounded-md px-2 py-1 font-bold underline-offset-2 hover:underline';
    return (
        <>
            {deviceOffer && (
                <div className={`${notice} border-blue-200 bg-blue-50 text-blue-950`}>
                    <span className="min-w-0 flex-1">
                        {deviceOffer.kind === 'same_base'
                            ? sprintf(
                                  /* translators: %s: when the changes were kept, such as 12:04. */
                                  __(
                                      'This device kept changes from %s that were not saved.',
                                      'iarf-network',
                                  ),
                                  clockTime(deviceOffer.draft.keptAt),
                              )
                            : sprintf(
                                  /* translators: %s: when the changes were kept, such as 12:04. */
                                  __(
                                      'This device kept changes from %s, made to an earlier version of this text.',
                                      'iarf-network',
                                  ),
                                  clockTime(deviceOffer.draft.keptAt),
                              )}
                    </span>
                    <button type="button" className={action} onClick={onRestore}>
                        {deviceOffer.kind === 'same_base'
                            ? __('Restore them', 'iarf-network')
                            : __('Show them to copy from', 'iarf-network')}
                    </button>
                    <button type="button" className={action} onClick={onDiscard}>
                        {__('Discard', 'iarf-network')}
                    </button>
                </div>
            )}
            {status === 'waiting' && (
                <div className={`${notice} border-amber-200 bg-amber-50 text-amber-950`}>
                    <span className="min-w-0 flex-1">
                        {waitingSince
                            ? sprintf(
                                  /* translators: %s: the time a publication started, such as 12:04. */
                                  __(
                                      'A publication has been running since %s. Your changes are kept on this device.',
                                      'iarf-network',
                                  ),
                                  clockTime(Date.parse(waitingSince)),
                              )
                            : __(
                                  'A publication is running. Your changes are kept on this device.',
                                  'iarf-network',
                              )}
                    </span>
                    <button type="button" className={action} onClick={onSaveAnyway}>
                        {__('Save anyway…', 'iarf-network')}
                    </button>
                </div>
            )}
            {status === 'error' && error && (
                <div className={`${notice} border-red-200 bg-red-50 text-red-950`} role="alert">
                    <span className="min-w-0 flex-1">
                        {error.code === 'page_markup_refused'
                            ? __(
                                  'The server refused part of the text, so it was not saved:',
                                  'iarf-network',
                              )
                            : __(
                                  'The text could not be saved. Your changes are kept on this device.',
                                  'iarf-network',
                              )}{' '}
                        {error.message}
                    </span>
                    <button type="button" className={action} onClick={onRetry}>
                        {__('Try again', 'iarf-network')}
                    </button>
                </div>
            )}
        </>
    );
}

/** A version to copy passages from, read-only beside the text. */
function CopySource({ source, onClose }: { source: KeptCopy; onClose: () => void }) {
    const html = useMemo(() => addQuoteHeadings(sanitizePageHtml(source.body)), [source.body]);
    const shownHtml = useMemo(() => holdEmbeds(html), [html]);
    const copy = async () => {
        try {
            if (typeof ClipboardItem !== 'undefined' && navigator.clipboard?.write) {
                const text = new DOMParser().parseFromString(html, 'text/html').body.innerText;
                await navigator.clipboard.write([
                    new ClipboardItem({
                        'text/html': new Blob([html], { type: 'text/html' }),
                        'text/plain': new Blob([text], { type: 'text/plain' }),
                    }),
                ]);
            } else {
                await navigator.clipboard.writeText(html);
            }
            toast.success(__('Copied', 'iarf-network'));
        } catch {
            toast.error(
                __('Could not copy. Select the passages and copy them instead.', 'iarf-network'),
            );
        }
    };
    return (
        <div className="flex h-full min-h-0 flex-col">
            <div className="flex items-start justify-between gap-3 border-b border-slate-200 px-4 py-3">
                <div className="min-w-0">
                    <p className="font-semibold text-slate-950">
                        {source.title || __('Your version', 'iarf-network')}
                    </p>
                    <p className="mt-0.5 text-xs text-slate-600">
                        {source.kind === 'mine'
                            ? __(
                                  'Your version, not saved. Copy what you need into the text.',
                                  'iarf-network',
                              )
                            : __(
                                  'Kept on this device for an earlier version of this text.',
                                  'iarf-network',
                              )}
                    </p>
                </div>
                <button
                    type="button"
                    onClick={onClose}
                    className="rounded-lg p-1.5 text-slate-500 hover:bg-slate-200"
                    aria-label={__('Close your version', 'iarf-network')}
                >
                    <Icon name="xmark" />
                </button>
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto bg-white px-4 py-3">
                <div
                    className="course-text-body prose iarf-text-editor-copy"
                    // eslint-disable-next-line @eslint-react/dom-no-dangerously-set-innerhtml -- passes the page policy (sanitizePageHtml) in the memo above.
                    dangerouslySetInnerHTML={{ __html: shownHtml }}
                />
            </div>
            <div className="border-t border-slate-200 px-4 py-3">
                <button
                    type="button"
                    onClick={() => void copy()}
                    className="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-bold text-slate-700 hover:bg-slate-50"
                >
                    <Icon name="copy" />
                    {__('Copy all', 'iarf-network')}
                </button>
            </div>
        </div>
    );
}
