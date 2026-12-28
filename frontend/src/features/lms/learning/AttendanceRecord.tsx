import type { LearnerLearningRecord } from '@/api';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import { displayLocale, formatMinutes } from '@/shared/i18n/locale';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

const when = (start: string) =>
    new Intl.DateTimeFormat(displayLocale(), { dateStyle: 'medium', timeStyle: 'short' }).format(
        new Date(start),
    );

/** The sessions a register was taken for, with whether this participant was there. */
export default function AttendanceRecord({
    attendance,
}: {
    attendance: NonNullable<LearnerLearningRecord['attendance']>;
}) {
    const present = attendance.filter((session) => session.present);
    return (
        <section className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
            <Heading as="h3" size="card" weight="bold" className="font-bold text-gray-900">
                {__('Attendance', 'iarf-network')}
            </Heading>
            <p className="mt-1 text-sm text-gray-600">
                {sprintf(
                    /* translators: 1: sessions the participant was at, 2: sessions with a register, 3: length of time, for example "4 h 30 min". */
                    _n(
                        'You were at %1$d of %2$d session, %3$s in all.',
                        'You were at %1$d of %2$d sessions, %3$s in all.',
                        attendance.length,
                        'iarf-network',
                    ),
                    present.length,
                    attendance.length,
                    formatMinutes(present.reduce((sum, session) => sum + session.minutes, 0)),
                )}
            </p>
            <ul className="m-0 mt-4 list-none space-y-2 p-0">
                {attendance.map((session) => (
                    <li
                        key={session.session_id}
                        className="flex items-center gap-3 rounded-xl bg-gray-50 p-3"
                    >
                        <span
                            className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-full ${session.present ? 'bg-emerald-100 text-emerald-700' : 'bg-white text-gray-500'}`}
                        >
                            <Icon name={session.present ? 'check' : 'circle'} />
                        </span>
                        <span className="min-w-0 flex-1">
                            <span className="block break-words text-sm font-bold text-gray-800">
                                {session.title}
                            </span>
                            <span className="text-xs text-gray-600">
                                {when(session.start)} ·{' '}
                                {session.present
                                    ? formatMinutes(session.minutes)
                                    : __('not present', 'iarf-network')}
                            </span>
                        </span>
                    </li>
                ))}
            </ul>
        </section>
    );
}
