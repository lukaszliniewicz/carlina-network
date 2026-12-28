import { __ } from '@/shared/i18n/wordpress';
import WorkspaceViewport from './WorkspaceViewport';

const SKELETON_NAV_GROUPS = [
    { id: 'content', rows: 3 },
    { id: 'learning', rows: 4 },
    { id: 'people', rows: 2 },
];

/**
 * The workspace's boxes while it loads (P9): the header's back tile, title and actions, the
 * module list from lg up (off-canvas below, as in the real layout) and the module's panel.
 */
export default function WorkspaceSkeleton() {
    return (
        <WorkspaceViewport className="grid grid-rows-[64px_minmax(0,1fr)]">
            <div
                className="flex min-w-0 items-center gap-3 border-b border-gray-200 bg-white px-3 shadow-sm sm:px-5"
                aria-hidden="true"
            >
                <div className="h-9 w-9 shrink-0 animate-pulse rounded-xl bg-gray-200 lg:hidden" />
                <div className="h-9 w-9 shrink-0 animate-pulse rounded-xl bg-blue-50" />
                <div className="grid min-w-0 gap-1.5">
                    <div className="h-4 w-48 max-w-full animate-pulse rounded bg-gray-200 sm:w-72" />
                    <div className="h-3 w-24 animate-pulse rounded bg-gray-100" />
                </div>
                <div className="ml-auto flex items-center gap-2">
                    <div className="h-9 w-24 animate-pulse rounded-xl bg-gray-100 sm:w-36" />
                    <div className="h-9 w-9 animate-pulse rounded-xl bg-gray-100" />
                </div>
            </div>
            <div className="grid min-h-0 min-w-0 lg:grid-cols-[230px_minmax(0,1fr)]">
                <div
                    className="hidden border-r border-gray-200 bg-white p-3 lg:block"
                    aria-hidden="true"
                >
                    {SKELETON_NAV_GROUPS.map(({ id, rows }) => (
                        <div key={id} className="mb-5">
                            <div className="mx-3 mb-3 h-2.5 w-20 animate-pulse rounded bg-gray-100" />
                            {Array.from({ length: rows }, (_, row) => (
                                <div
                                    key={row}
                                    className="mb-1 h-10 animate-pulse rounded-xl bg-gray-50"
                                />
                            ))}
                        </div>
                    ))}
                </div>
                <div
                    className="min-w-0 p-4 sm:p-8"
                    role="status"
                    aria-label={__('Loading course management…', 'iarf-network')}
                >
                    <div className="h-9 w-72 max-w-full animate-pulse rounded bg-gray-200" />
                    <div className="mt-7 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        {Array.from({ length: 8 }, (_, index) => (
                            <div
                                key={index}
                                className="h-32 animate-pulse rounded-2xl bg-gray-200"
                            />
                        ))}
                    </div>
                </div>
            </div>
        </WorkspaceViewport>
    );
}
