import { useRef, useState } from 'react';
import { Link, useNavigate } from 'react-router';
import { confirmDialog } from '@/shared/feedback';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import type { CourseCreateResponse } from '@/api';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import useDocumentScrollLock from '@/shared/hooks/useDocumentScrollLock';
import { __ } from '@/shared/i18n/wordpress';
import CourseWizard from '../CourseWizard';
import WorkspaceViewport from './components/WorkspaceViewport';
import { pathSegment } from '../../utils/permalinks';

const settings = window.IARF_Settings || {};
const ROOT = (settings.app_root || '/network').replace(/\/+$/, '') || '/network';

/**
 * Pre-save state for the canonical course management workspace.
 *
 * We deliberately wait for a valid first form submission before creating a
 * private draft. Once an identity exists, every remaining authoring task is
 * handled at its canonical /manage/* URL.
 */
export default function CourseCreationWorkspace() {
    const navigate = useNavigate();
    const [dirty, setDirty] = useState(false);
    // While a file is being sent, the course editor asks once, for the file and the form together.
    const uploadingRef = useRef(false);
    useUnsavedWork(dirty, {
        confirmLeave: async () =>
            uploadingRef.current ||
            confirmDialog({
                title: __('Discard the new course?', 'iarf-network'),
                message: __('These details have not been saved yet.', 'iarf-network'),
                confirmLabel: __('Discard unsaved changes', 'iarf-network'),
                cancelLabel: __('Keep editing', 'iarf-network'),
                tone: 'danger',
            }),
    });

    useDocumentScrollLock();

    const continueInWorkspace = (course: CourseCreateResponse) => {
        const key = pathSegment(course.slug || course.id);
        navigate(`${ROOT}/courses/${key}/manage/plan`, { replace: true });
    };

    return (
        <WorkspaceViewport className="grid grid-rows-[64px_minmax(0,1fr)]">
            <header className="relative z-30 flex items-center gap-3 border-b border-gray-200 bg-white px-3 shadow-sm sm:px-5">
                <Link
                    to={`${ROOT}/courses`}
                    className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-primary no-underline"
                    title={__('Back to E-Learning', 'iarf-network')}
                >
                    <Icon name="graduation-cap" />
                </Link>
                <div className="flex min-w-0 flex-col justify-center">
                    <div className="flex min-w-0 items-center gap-2">
                        <Heading
                            as="h1"
                            size="body"
                            weight="bold"
                            className="truncate text-sm font-bold text-gray-950 sm:text-base"
                        >
                            {__('New learning item', 'iarf-network')}
                        </Heading>
                        <span className="hidden rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-bold uppercase text-gray-600 sm:inline">
                            {__('Not saved', 'iarf-network')}
                        </span>
                    </div>
                    <p className="m-0 truncate text-xs leading-tight text-gray-500">
                        {__('Course management · create a private draft', 'iarf-network')}
                    </p>
                </div>
                <Link
                    to={`${ROOT}/courses`}
                    className="ml-auto rounded-xl p-2 text-gray-500 no-underline hover:bg-gray-100 hover:text-gray-700"
                    aria-label={__('Cancel course creation', 'iarf-network')}
                >
                    <Icon name="times" />
                </Link>
            </header>

            <main className="min-h-0 overflow-y-auto bg-gray-50">
                <div className="mx-auto w-full max-w-[1500px] p-4 sm:p-6 lg:p-8">
                    <div className="mb-5 rounded-2xl border border-blue-100 bg-blue-50/70 p-4 text-sm text-blue-950">
                        <p className="m-0 leading-6">
                            {__(
                                'Saving creates a private draft that only you and the course team can see. You add the sessions next, and publish the course when it is ready.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                    <CourseWizard
                        initialStep={1}
                        onCreated={continueInWorkspace}
                        onDirtyChange={setDirty}
                        onUploadingChange={(uploading) => {
                            uploadingRef.current = uploading;
                        }}
                    />
                </div>
            </main>
        </WorkspaceViewport>
    );
}
