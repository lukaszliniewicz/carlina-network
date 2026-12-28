import { useQuery } from '@tanstack/react-query';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { getRegisters, type RegisterSession } from '@/api/lms/registers';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { SectionHeading } from '../components/WorkspacePrimitives';
import { formatDateTime } from '../components/workspaceFormatters';
import { presentLine, typedLine } from './registerDraft';
import SessionRegister from './SessionRegister';

const sessionState = (session: RegisterSession) => {
    if (session.taken) return presentLine(session.present, session.marked);
    if (session.open) return __('Not taken yet', 'iarf-network');
    return sprintf(
        /* translators: %s: date and time. */
        __('Opens %s', 'iarf-network'),
        formatDateTime(session.opens_at),
    );
};

function SessionRow({ session }: { session: RegisterSession }) {
    return (
        <li>
            <Link
                to={{ search: `?session=${session.session_id}` }}
                className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 text-inherit no-underline hover:bg-gray-50 focus-visible:outline-primary sm:px-5"
            >
                <span className="w-full text-sm text-gray-600 sm:w-44 sm:shrink-0">
                    {formatDateTime(session.start)}
                </span>
                <span className="min-w-0 flex-1 break-words font-semibold text-gray-900">
                    {session.title}
                    {!session.in_plan && (
                        <span className="block text-sm font-normal text-gray-600">
                            {__('No longer in the course plan', 'iarf-network')}
                        </span>
                    )}
                </span>
                <span
                    className={`text-sm ${session.open && !session.taken ? 'font-semibold text-amber-800' : 'text-gray-600'}`}
                >
                    {sessionState(session)}
                </span>
                <Icon name="chevron-right" className="shrink-0 text-xs text-gray-500" />
            </Link>
        </li>
    );
}

function SessionList({ course }: { course: Course }) {
    const query = useQuery({
        queryKey: ['lms-registers', course.id],
        queryFn: ({ signal }) => getRegisters(course.id, signal),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });
    const list = query.data;
    if (query.isLoadingError)
        return (
            <LoadFailed
                query={query}
                message={__('The sessions could not be loaded.', 'iarf-network')}
            />
        );
    if (!list)
        return (
            <p role="status" className="text-gray-600">
                {__('Loading the sessions…', 'iarf-network')}
            </p>
        );
    if (list.sessions.length === 0)
        return (
            <p className="text-gray-600">
                {list.published
                    ? __('This course has no sessions with a date.', 'iarf-network')
                    : __('Sessions appear here once the course is published.', 'iarf-network')}
            </p>
        );
    return (
        <>
            {list.typed_minutes > 0 && (
                <p className="mb-4 max-w-3xl text-sm text-gray-600">
                    {typedLine(list.typed_minutes)}
                </p>
            )}
            <ul className="m-0 list-none divide-y divide-gray-200 overflow-hidden rounded-xl border border-gray-200 bg-white p-0">
                {list.sessions.map((session) => (
                    <SessionRow key={session.session_id} session={session} />
                ))}
            </ul>
        </>
    );
}

/** Who was at which session. The session being marked is in the address, so Back leads to the list. */
export default function AttendanceModule({
    course,
    onDirtyChange,
}: {
    course: Course;
    onDirtyChange: (dirty: boolean) => void;
}) {
    const navigate = useNavigate();
    const [params] = useSearchParams();
    const requested = params.get('session') ?? '';
    const sessionId = /^[1-9][0-9]*$/.test(requested) ? Number(requested) : 0;

    if (!sessionId)
        return (
            <div className="max-w-4xl">
                <SectionHeading
                    title={__('Attendance', 'iarf-network')}
                    description={__(
                        "Tick who was at each session. Everyone's attendance is added up from these registers.",
                        'iarf-network',
                    )}
                />
                <SessionList course={course} />
            </div>
        );
    return (
        <div className="max-w-3xl">
            <Link
                to={{ search: '' }}
                className="mb-4 inline-flex items-center gap-2 text-sm font-semibold text-primary"
            >
                <Icon name="arrow-left" className="text-xs rtl:rotate-180" />
                {__('All sessions', 'iarf-network')}
            </Link>
            <SessionRegister
                key={sessionId}
                courseId={course.id}
                sessionId={sessionId}
                onDirtyChange={onDirtyChange}
                back={() => void navigate({ search: '' }, { replace: true })}
            />
        </div>
    );
}
