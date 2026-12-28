import { useId } from 'react';
import { Link } from 'react-router';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import { __ } from '@/shared/i18n/wordpress';
import { coursesPath } from '../../../utils/permalinks';

const courseStatus = (status: Course['status']) => {
    if (status === 'published') return __('Published', 'iarf-network');
    if (status === 'archived') return __('Archived', 'iarf-network');
    return __('Draft', 'iarf-network');
};

/** The course's name, whether what is saved is live, and the ways out. */
export default function WorkspaceHeader({
    course,
    coursePath,
    editorDirty,
    hasUnpublishedChanges,
    canPublish,
    publishOff = false,
    settingsPath,
    publicationOpen,
    onTogglePublication,
    onOpenNavigation,
}: {
    course: Course;
    coursePath: string;
    editorDirty: boolean;
    hasUnpublishedChanges: boolean;
    canPublish: boolean;
    publishOff?: boolean;
    settingsPath?: string;
    publicationOpen: boolean;
    onTogglePublication: () => void;
    onOpenNavigation: () => void;
}) {
    const reasonId = useId();
    let authoringStatus = courseStatus(course.status);
    if (editorDirty) authoringStatus = __('Unsaved changes', 'iarf-network');
    else if (hasUnpublishedChanges)
        authoringStatus = __('Unpublished changes · saved edits are not live yet', 'iarf-network');

    return (
        <header className="relative z-30 flex min-w-0 items-center gap-3 border-b border-gray-200 bg-white px-3 shadow-sm sm:px-5">
            <button
                type="button"
                onClick={onOpenNavigation}
                className="rounded-xl p-2 text-gray-600 hover:bg-gray-100 lg:hidden"
                aria-label={__('Open management navigation', 'iarf-network')}
            >
                <Icon name="list" />
            </button>
            <Link
                to={coursesPath()}
                className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-primary no-underline"
                title={__('Back to all courses', 'iarf-network')}
            >
                <Icon name="graduation-cap" />
            </Link>
            <div className="flex min-w-0 flex-col justify-center">
                <div className="flex min-w-0 items-center gap-2">
                    <Heading
                        as="h1"
                        size="body"
                        weight="bold"
                        className="truncate text-sm font-bold leading-tight text-gray-950 sm:text-base"
                    >
                        {course.title}
                    </Heading>
                    <span
                        className={`hidden rounded-full px-2 py-0.5 text-[11px] font-bold uppercase sm:inline ${course.status === 'published' ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-600'}`}
                    >
                        {courseStatus(course.status)}
                    </span>
                </div>
                <p
                    role="status"
                    className={`m-0 truncate text-xs leading-tight ${editorDirty || hasUnpublishedChanges ? 'text-amber-700' : 'text-gray-500'}`}
                >
                    {authoringStatus}
                </p>
            </div>
            <div className="ml-auto flex items-center gap-2">
                {(canPublish || publishOff) && (
                    <>
                        {publishOff && (
                            <p
                                id={reasonId}
                                className="m-0 max-w-[15rem] text-right text-xs leading-snug text-gray-600"
                            >
                                {__('Publishing is switched off for this site.', 'iarf-network')}{' '}
                                {settingsPath ? (
                                    <Link to={settingsPath} className="font-bold text-primary">
                                        {__('Open the settings to switch it on.', 'iarf-network')}
                                    </Link>
                                ) : (
                                    __('A site administrator can switch it on.', 'iarf-network')
                                )}
                            </p>
                        )}
                        <button
                            type="button"
                            disabled={!canPublish}
                            aria-describedby={publishOff ? reasonId : undefined}
                            aria-expanded={canPublish ? publicationOpen : undefined}
                            aria-controls={canPublish ? 'course-publication-panel' : undefined}
                            onClick={onTogglePublication}
                            className={`inline-flex shrink-0 items-center gap-1.5 rounded-xl border px-3 py-2 text-xs font-bold disabled:cursor-not-allowed disabled:opacity-60 ${publicationOpen ? 'border-blue-300 bg-blue-50 text-primary' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}
                        >
                            <Icon name="cloud-upload-alt" />{' '}
                            <span>{__('Publish', 'iarf-network')}</span>
                        </button>
                    </>
                )}
                <Link
                    to={coursePath}
                    className="inline-flex items-center gap-1.5 rounded-xl border border-gray-200 px-3 py-2 text-xs font-bold text-gray-600 no-underline hover:bg-gray-50"
                >
                    <Icon name="eye" />{' '}
                    <span className="sr-only sm:not-sr-only">
                        {__('Participant view', 'iarf-network')}
                    </span>
                </Link>
                <Link
                    to={coursesPath()}
                    className="rounded-xl p-2 text-gray-500 no-underline hover:bg-gray-100 hover:text-gray-700"
                    aria-label={__('Close workspace', 'iarf-network')}
                >
                    <Icon name="times" />
                </Link>
            </div>
        </header>
    );
}
