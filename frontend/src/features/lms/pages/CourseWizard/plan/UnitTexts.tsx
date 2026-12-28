import { useEffect, useRef, useState } from 'react';
import { Link, useLocation, useNavigate } from 'react-router';
import {
    createCoursePage,
    deleteCoursePage,
    pageApiError,
    reorderCoursePages,
    updateCoursePage,
} from '@/api/lms/pages';
import { confirmDialog, promptDialog, toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import type { Course, CourseTextEntry } from '@/types';
import { courseManagementPath } from '../../../utils/permalinks';
import { readingTimeLabel } from '../../CourseView/texts/courseTexts';
import RowMenu from './RowMenu';
import { sendOverPublication } from './sendOverPublication';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';

const formatWords = (count: number) => new Intl.NumberFormat(displayLocale()).format(count);

/**
 * The Text part of a unit's editor: the unit's texts, each opening in the text
 * editor (whose Back returns here), with a menu to move or delete it, and "Add a
 * text". All of it writes at once, so it waits until the plan has no unsaved
 * changes. Texts whose session was deleted are offered here to be placed again.
 */
/** A text that has just been moved. Saving makes the list anew, so its owner keeps this. */
export interface MovedText {
    id: number;
    message: string;
    /** The course's revision the move made. */
    revision: number;
}

export default function UnitTexts({
    course,
    unitId,
    revision,
    texts,
    strayTexts,
    planDirty,
    unitNoun,
    movedText,
    onMoved,
    onRevision,
}: {
    course: Course;
    unitId: number | null;
    /** The course's revision after the last write of this editor. */
    revision: number;
    texts: CourseTextEntry[];
    strayTexts: Array<{ id: number; title: string }>;
    planDirty: boolean;
    unitNoun: string;
    movedText: MovedText | null;
    onMoved: (moved: MovedText) => void;
    /** Settles when the course has been read again. */
    onRevision: (revision: number) => Promise<void>;
}) {
    const navigate = useNavigate();
    const location = useLocation();
    const [creating, setCreating] = useState(false);
    const [changing, setChanging] = useState(false);
    const listRef = useRef<HTMLUListElement>(null);
    // The change took the focus with it: the keyboard goes on from the text that was moved.
    useEffect(() => {
        if (changing || movedText?.revision !== revision) return;
        if (document.activeElement && document.activeElement !== document.body) return;
        listRef.current
            ?.querySelector<HTMLElement>(`[data-text="${movedText.id}"] [aria-haspopup="menu"]`)
            ?.focus();
    }, [movedText, changing, revision]);
    // The editor's Back link returns here, named as the workspace names this step.
    const returnSearch = new URLSearchParams(location.search);
    if (unitId) returnSearch.set('open', String(unitId));
    const back = {
        returnTo: `${location.pathname}?${returnSearch.toString()}`,
        returnLabel: __('Plan & sessions', 'iarf-network'),
    };
    const editorPath = (textId: number) =>
        `${courseManagementPath(course, 'texts')}${encodeURIComponent(String(textId))}/`;

    /** One change of the course's texts; the list is locked until it shows the result. Zero when nothing changed. */
    const change = async (
        send: Parameters<typeof sendOverPublication<{ content_revision: number }>>[0],
        failed: string,
    ): Promise<number> => {
        setChanging(true);
        try {
            const result = await sendOverPublication(send);
            if (!result) return 0;
            await onRevision(result.content_revision);
            return result.content_revision;
        } catch (error) {
            const refusal = pageApiError(error);
            const current = Number(refusal?.data?.content_revision);
            if (refusal?.code === 'course_revision_conflict' && current > 0) {
                // Somebody else changed the course: show it as it is now, and leave the decision to the author.
                await onRevision(current);
                toast.error(
                    __(
                        'The course has changed in the meantime. Look at the texts again, then try once more.',
                        'iarf-network',
                    ),
                );
            } else {
                toast.error(getApiErrorMessage(error, failed));
            }
            return 0;
        } finally {
            setChanging(false);
        }
    };

    const moveText = async (index: number, by: -1 | 1) => {
        const text = texts[index];
        const other = texts[index + by];
        if (!unitId || !text || !other) return;
        const order = texts.map(({ id }) => id);
        order[index] = other.id;
        order[index + by] = text.id;
        const done = await change(
            (supersede) =>
                reorderCoursePages(course.id, unitId, {
                    page_ids: order,
                    expected_revision: revision,
                    ...supersede,
                }),
            __('The text could not be moved.', 'iarf-network'),
        );
        if (done)
            onMoved({
                id: text.id,
                revision: done,
                message: sprintf(
                    /* translators: 1: title of a text, 2: its place, 3: number of texts. */
                    __('“%1$s” is now text %2$d of %3$d.', 'iarf-network'),
                    text.title,
                    index + by + 1,
                    texts.length,
                ),
            });
    };

    const deleteText = async (text: { id: number; title: string }) => {
        const confirmed = await confirmDialog({
            /* translators: %s: title of a text. */
            title: sprintf(__('Delete “%s”?', 'iarf-network'), text.title),
            message:
                course.status === 'published'
                    ? __(
                          'Its translations are deleted with it. Learners keep the published version until the course is published again.',
                          'iarf-network',
                      )
                    : __(
                          'Its translations are deleted with it. This cannot be undone.',
                          'iarf-network',
                      ),
            confirmLabel: __('Delete text', 'iarf-network'),
            tone: 'danger',
        });
        if (!confirmed) return;
        await change(
            (supersede) =>
                deleteCoursePage(course.id, text.id, { expected_revision: revision, ...supersede }),
            __('The text could not be deleted.', 'iarf-network'),
        );
    };

    const placeText = async (text: { id: number }) => {
        if (!unitId) return;
        await change(
            (supersede) =>
                updateCoursePage(course.id, text.id, {
                    syllabus_id: unitId,
                    expected_revision: revision,
                    ...supersede,
                }),
            __('The text could not be moved.', 'iarf-network'),
        );
    };

    const addText = async () => {
        if (!unitId) return;
        const title = await promptDialog({
            title: __('Add a text', 'iarf-network'),
            message:
                unitNoun === 'lesson'
                    ? __('A reading for this lesson. It opens in the text editor.', 'iarf-network')
                    : __(
                          'A reading for this session. It opens in the text editor.',
                          'iarf-network',
                      ),
            inputLabel: __('Title', 'iarf-network'),
            confirmLabel: __('Add text', 'iarf-network'),
            required: true,
        });
        if (!title?.trim()) return;
        setCreating(true);
        try {
            const created = await sendOverPublication((supersede) =>
                createCoursePage(course.id, unitId, {
                    title: title.trim(),
                    expected_revision: revision,
                    ...supersede,
                }),
            );
            if (!created) return;
            void onRevision(created.content_revision);
            navigate(editorPath(created.id), { state: back });
        } catch (error) {
            toast.error(
                getApiErrorMessage(error, __('The text could not be added.', 'iarf-network')),
            );
        } finally {
            setCreating(false);
        }
    };

    const blocked = !unitId
        ? unitNoun === 'lesson'
            ? __('Save the plan to add a text to this lesson.', 'iarf-network')
            : __('Save the plan to add a text to this session.', 'iarf-network')
        : planDirty
          ? __('Save the plan first: a text opens in its own editor.', 'iarf-network')
          : '';

    return (
        <div className="space-y-3">
            {texts.length > 0 ? (
                <ul
                    ref={listRef}
                    className="m-0 list-none divide-y divide-gray-200 rounded-xl border border-gray-200 p-0"
                >
                    {texts.map((text, index) => (
                        <li
                            key={text.id}
                            data-text={text.id}
                            className="flex items-center gap-3 px-4 py-3"
                        >
                            <span className="min-w-0 flex-1">
                                <span className="block truncate font-semibold text-gray-800">
                                    {text.title}
                                </span>
                                <span className="block text-xs text-gray-500">
                                    {sprintf(
                                        __('%s words', 'iarf-network'),
                                        formatWords(text.word_count),
                                    )}{' '}
                                    · {readingTimeLabel(text.reading_minutes)}
                                </span>
                            </span>
                            {planDirty ? (
                                <button
                                    type="button"
                                    disabled
                                    className="cursor-not-allowed rounded-lg border border-gray-200 px-3 py-1.5 text-sm font-bold text-gray-500"
                                >
                                    {__('Edit', 'iarf-network')}
                                </button>
                            ) : (
                                <Link
                                    to={editorPath(text.id)}
                                    state={back}
                                    className="rounded-lg border border-gray-200 px-3 py-1.5 text-sm font-bold text-gray-700 no-underline hover:bg-gray-50"
                                >
                                    {__('Edit', 'iarf-network')}
                                </Link>
                            )}
                            <RowMenu
                                disabled={planDirty}
                                /* translators: %s: title of a text. */
                                label={sprintf(__('Actions for %s', 'iarf-network'), text.title)}
                                items={[
                                    {
                                        kind: 'action',
                                        label: __('Move up', 'iarf-network'),
                                        disabled: changing || index === 0,
                                        onSelect: () => void moveText(index, -1),
                                    },
                                    {
                                        kind: 'action',
                                        label: __('Move down', 'iarf-network'),
                                        disabled: changing || index === texts.length - 1,
                                        onSelect: () => void moveText(index, 1),
                                    },
                                    {
                                        kind: 'action',
                                        label: __('Delete', 'iarf-network'),
                                        danger: true,
                                        disabled: changing,
                                        onSelect: () => void deleteText(text),
                                    },
                                ]}
                            />
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="text-sm text-gray-500">{__('No texts yet.', 'iarf-network')}</p>
            )}
            {strayTexts.length > 0 && (
                <div className="rounded-xl bg-gray-50 px-4 py-3">
                    <p className="m-0 text-sm text-gray-600">
                        {__(
                            'These texts belonged to a session or lesson that was deleted. Learners do not see them.',
                            'iarf-network',
                        )}
                    </p>
                    <ul className="m-0 mt-2 list-none space-y-2 p-0">
                        {strayTexts.map((text) => (
                            <li
                                key={text.id}
                                className="flex flex-wrap items-center gap-x-4 gap-y-1"
                            >
                                <span className="min-w-0 flex-1 truncate font-semibold text-gray-800">
                                    {text.title}
                                </span>
                                <button
                                    type="button"
                                    disabled={Boolean(blocked) || changing}
                                    onClick={() => void placeText(text)}
                                    aria-label={sprintf(
                                        /* translators: %s: title of a text. */
                                        __('Move “%s” here', 'iarf-network'),
                                        text.title,
                                    )}
                                    className="text-sm font-bold text-primary hover:underline disabled:cursor-not-allowed disabled:text-gray-400 disabled:no-underline"
                                >
                                    {__('Move here', 'iarf-network')}
                                </button>
                                <button
                                    type="button"
                                    disabled={planDirty || changing}
                                    onClick={() => void deleteText(text)}
                                    aria-label={sprintf(
                                        /* translators: %s: title of a text. */
                                        __('Delete “%s”', 'iarf-network'),
                                        text.title,
                                    )}
                                    className="text-sm font-bold text-red-700 hover:underline disabled:cursor-not-allowed disabled:text-gray-400 disabled:no-underline"
                                >
                                    {__('Delete', 'iarf-network')}
                                </button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            <div className="flex flex-wrap items-center gap-3">
                <button
                    type="button"
                    disabled={Boolean(blocked) || creating || changing}
                    onClick={() => void addText()}
                    className="rounded-lg border border-gray-200 px-3 py-1.5 text-sm font-bold text-primary hover:bg-gray-50 disabled:cursor-not-allowed disabled:text-gray-400"
                >
                    {creating ? __('Adding…', 'iarf-network') : __('+ Add a text', 'iarf-network')}
                </button>
                {blocked && <span className="text-xs text-gray-500">{blocked}</span>}
            </div>
        </div>
    );
}
