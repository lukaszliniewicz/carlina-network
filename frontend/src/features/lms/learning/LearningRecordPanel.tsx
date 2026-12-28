import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router';
import type { Course } from '@/types';
import {
    getMyCertificates,
    renderCertificate,
    type CertificateAward,
    type LearnerLearningRecord,
} from '@/api';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale, formatMinutes, formatPercent } from '@/shared/i18n/locale';
import { useContentLanguagePath } from '../pages/CourseView/useContentLanguagePath';
import { findCourseUnit } from '../utils/courseUnits';
import { courseSessionPath } from '../utils/permalinks';
import AttendanceRecord from './AttendanceRecord';
import CertificateViewer from './CertificateViewer';
import { planItemsOf } from './learningPlanItems';

const duration = (seconds: number) => formatMinutes(Math.max(0, Number(seconds || 0)) / 60);

const date = (value?: string | null) =>
    value
        ? new Intl.DateTimeFormat(displayLocale(), {
              dateStyle: 'medium',
          }).format(new Date(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`))
        : '—';

const completionStatusLabel = (status: string) => {
    switch (status) {
        case 'not_started':
            return _x('not started', 'learning completion status', 'iarf-network');
        case 'in_progress':
            return _x('in progress', 'learning completion status', 'iarf-network');
        case 'completed':
            return _x('completed', 'learning completion status', 'iarf-network');
        default:
            return status.replaceAll('_', ' ');
    }
};

const sessionStatusLabel = (completed: boolean) =>
    completed
        ? _x('completed', 'learning item status', 'iarf-network')
        : _x('not started', 'learning item status', 'iarf-network');

export default function LearningRecordPanel({
    course,
    courseId,
    record,
}: {
    course: Course;
    courseId: number;
    record: LearnerLearningRecord;
}) {
    const contentLanguagePath = useContentLanguagePath();
    const [opening, setOpening] = useState(0);
    const [viewing, setViewing] = useState<{
        title: string;
        html: string;
        filename: string;
    } | null>(null);
    const certificatesQuery = useQuery({
        queryKey: ['lms-my-certificates', courseId],
        queryFn: () => getMyCertificates(courseId),
        enabled:
            record.profile.credential_mode !== 'none' ||
            record.summary.certificate_status !== 'none',
        staleTime: 5 * 60_000,
        retry: false,
    });
    const summary = record.summary;
    const sessions = planItemsOf(record);
    const completedSessions = sessions.filter((session) => session.completed).length;
    const leftSessions = sessions.length - completedSessions;
    // The certificate is fetched before anything opens: a new window opened after the wait would be
    // blocked as a pop-up, and nothing would say so.
    const openCertificate = async (award: CertificateAward) => {
        setOpening(award.id);
        try {
            const rendered = await renderCertificate(courseId, award.id);
            setViewing({
                title: award.course_title || __('Course certificate', 'iarf-network'),
                html: rendered.html,
                filename: rendered.filename,
            });
        } catch (error) {
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Your certificate could not be opened.', 'iarf-network'),
                ),
            );
        } finally {
            setOpening(0);
        }
    };

    const hasActiveLearning = summary.active_learning_seconds > 0;
    const hasMediaCoverage = summary.video_unique_seconds > 0 || summary.video_active_seconds > 0;
    const hasCourseWork = summary.assessments_required > 0 || summary.assignments_submitted > 0;

    return (
        <div>
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p className="text-xs font-bold uppercase tracking-wider text-primary">
                        {__('Your learning record', 'iarf-network')}
                    </p>
                    <Heading
                        as="h2"
                        size="section"
                        weight="bold"
                        className="mt-1 text-2xl font-heading font-bold text-gray-950"
                    >
                        {__('Progress and credentials', 'iarf-network')}
                    </Heading>
                    <p className="mt-1 max-w-2xl text-sm leading-6 text-gray-500">
                        {__(
                            'Your sessions in this course, with the ones you have completed and the ones still to do.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                <span
                    className={`rounded-full px-3 py-1 text-xs font-bold uppercase ${summary.completion_status === 'completed' ? 'bg-emerald-50 text-emerald-700' : 'bg-blue-50 text-primary'}`}
                >
                    {completionStatusLabel(summary.completion_status)}
                </span>
            </div>

            {(summary.progress_basis === 'rules' || sessions.length > 0) && (
                <div className="mt-6 rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                    <p className="text-xs font-bold uppercase tracking-wider text-gray-500">
                        {__('Overall progress', 'iarf-network')}
                    </p>
                    <div className="mt-3 flex flex-wrap items-baseline gap-x-4 gap-y-1">
                        <span className="text-3xl font-bold text-gray-950">
                            {formatPercent(summary.progress_percent)}
                        </span>
                        <span className="text-sm text-gray-600">
                            {summary.progress_basis === 'rules'
                                ? sprintf(
                                      /* translators: 1: completion requirements met, 2: all completion requirements of the course. */
                                      _n(
                                          '%1$d of %2$d requirement met',
                                          '%1$d of %2$d requirements met',
                                          summary.rules_total ?? 0,
                                          'iarf-network',
                                      ),
                                      summary.rules_met ?? 0,
                                      summary.rules_total ?? 0,
                                  )
                                : sprintf(
                                      /* translators: 1: sessions completed, 2: sessions still to do. */
                                      __('%1$d done, %2$d left', 'iarf-network'),
                                      completedSessions,
                                      leftSessions,
                                  )}
                        </span>
                    </div>
                    <div className="mt-3 h-2 overflow-hidden rounded-full bg-gray-100">
                        <div
                            className="h-full rounded-full bg-primary"
                            style={{
                                width: `${Math.max(0, Math.min(100, summary.progress_percent))}%`,
                            }}
                        />
                    </div>
                </div>
            )}

            {(record.profile.credential_mode !== 'none' ||
                record.summary.certificate_status !== 'none') && (
                <section className="mt-6 rounded-2xl border border-amber-200 bg-gradient-to-br from-amber-50 to-white p-5 shadow-sm">
                    <div className="flex items-start gap-4">
                        <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-xl text-amber-700">
                            <Icon name="graduation-cap" />
                        </span>
                        <div className="min-w-0 flex-1">
                            <Heading
                                as="h3"
                                size="card"
                                weight="bold"
                                className="font-bold text-amber-950"
                            >
                                {__('Certificates', 'iarf-network')}
                            </Heading>
                            <p className="mt-1 text-xs leading-5 text-amber-900/75">
                                {record.profile.credential_mode === 'attendance'
                                    ? __(
                                          'This item awards an attendance credential after its published requirements are met.',
                                          'iarf-network',
                                      )
                                    : record.profile.credential_mode === 'achievement'
                                      ? __(
                                            'This item awards an achievement credential after its published requirements are met.',
                                            'iarf-network',
                                        )
                                      : record.profile.credential_mode !== 'none'
                                        ? __(
                                              'This item awards a completion credential after its published requirements are met.',
                                              'iarf-network',
                                          )
                                        : __(
                                              'Previously issued credentials remain in your learning record even when the current course no longer awards one.',
                                              'iarf-network',
                                          )}
                            </p>
                            {certificatesQuery.isLoadingError ? (
                                <div className="mt-4 rounded-xl border border-amber-200 bg-white/70">
                                    <LoadFailed
                                        query={certificatesQuery}
                                        message={__(
                                            'Your certificates could not be loaded.',
                                            'iarf-network',
                                        )}
                                    />
                                </div>
                            ) : (
                                <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    {(certificatesQuery.data?.awards || []).map((award) => (
                                        <button
                                            key={award.id}
                                            type="button"
                                            onClick={() => void openCertificate(award)}
                                            disabled={opening === award.id}
                                            className="flex items-center gap-3 rounded-xl border border-amber-200 bg-white p-4 text-left shadow-sm hover:border-amber-400 disabled:opacity-50"
                                        >
                                            <Icon name="id-card" className="text-amber-600" />
                                            <span className="min-w-0 flex-1">
                                                <span className="block truncate text-sm font-bold text-gray-900">
                                                    {award.course_title ||
                                                        __('Course certificate', 'iarf-network')}
                                                </span>
                                                <span className="text-xs text-gray-500">
                                                    {award.status === 'issued'
                                                        ? sprintf(
                                                              /* translators: %s: the date the certificate was issued. */
                                                              __('Issued %s', 'iarf-network'),
                                                              date(award.issued_at),
                                                          )
                                                        : award.status === 'revoked'
                                                          ? sprintf(
                                                                /* translators: %s: the date the certificate was issued. */
                                                                __(
                                                                    'Issued %s · revoked',
                                                                    'iarf-network',
                                                                ),
                                                                date(award.issued_at),
                                                            )
                                                          : sprintf(
                                                                /* translators: %s: the date the certificate was issued. */
                                                                __(
                                                                    'Issued %s · expired',
                                                                    'iarf-network',
                                                                ),
                                                                date(award.issued_at),
                                                            )}
                                                </span>
                                            </span>
                                            <Icon
                                                name="external-link-alt"
                                                className="text-gray-400"
                                            />
                                        </button>
                                    ))}
                                    {!certificatesQuery.isLoading &&
                                        !(certificatesQuery.data?.awards || []).length && (
                                            <div className="rounded-xl border border-dashed border-amber-200 bg-white/70 p-4 text-sm text-amber-900">
                                                {__(
                                                    'No certificate has been issued yet. Your record will update when the published requirements are met.',
                                                    'iarf-network',
                                                )}
                                            </div>
                                        )}
                                </div>
                            )}
                        </div>
                    </div>
                </section>
            )}

            <div className="mt-6 grid grid-cols-1 gap-6 lg:grid-cols-2">
                <section className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                    <Heading as="h3" size="card" weight="bold" className="font-bold text-gray-900">
                        {__('Sessions', 'iarf-network')}
                    </Heading>
                    <div className="mt-4 space-y-2">
                        {sessions.map((session) => (
                            <div
                                key={session.syllabus_id}
                                className="flex items-center gap-3 rounded-xl bg-gray-50 p-3"
                            >
                                <span
                                    className={`flex h-8 w-8 items-center justify-center rounded-full ${session.completed ? 'bg-emerald-100 text-emerald-700' : 'bg-white text-gray-500'}`}
                                >
                                    <Icon name={session.completed ? 'check' : 'circle'} />
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-sm font-bold text-gray-800">
                                        {session.title}
                                    </span>
                                    <span className="text-xs capitalize text-gray-500">
                                        {sessionStatusLabel(session.completed)}
                                    </span>
                                </span>
                            </div>
                        ))}
                        {!sessions.length && (
                            <p className="rounded-xl bg-gray-50 p-4 text-sm text-gray-500">
                                {__(
                                    'No required plan items are currently published.',
                                    'iarf-network',
                                )}
                            </p>
                        )}
                    </div>
                </section>
                {record.attendance && record.attendance.length > 0 && (
                    <AttendanceRecord attendance={record.attendance} />
                )}
                {record.media.length > 0 && (
                    <section className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                        <Heading
                            as="h3"
                            size="card"
                            weight="bold"
                            className="font-bold text-gray-900"
                        >
                            {__('Media timelines', 'iarf-network')}
                        </Heading>
                        <div className="mt-4 space-y-3">
                            {record.media.map((media) => {
                                const title =
                                    media.session_title || __('Course media', 'iarf-network');
                                const session = findCourseUnit(course, media.syllabus_id);
                                return (
                                    <div
                                        key={media.logical_media_key}
                                        className="rounded-xl bg-gray-50 p-3"
                                    >
                                        <div className="flex items-center justify-between gap-3 text-xs">
                                            <span className="truncate font-bold text-gray-700">
                                                {session ? (
                                                    <Link
                                                        to={contentLanguagePath(
                                                            courseSessionPath(course, session),
                                                        )}
                                                        className="text-inherit hover:text-primary"
                                                    >
                                                        {title}
                                                    </Link>
                                                ) : (
                                                    title
                                                )}
                                            </span>
                                            <span className="font-bold text-primary">
                                                {formatPercent(media.coverage_percent)}
                                            </span>
                                        </div>
                                        <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-white">
                                            <div
                                                className="h-full rounded-full bg-violet-500"
                                                style={{
                                                    width: `${Math.max(0, Math.min(100, media.coverage_percent))}%`,
                                                }}
                                            />
                                        </div>
                                        <div className="mt-2 flex justify-between text-xs text-gray-500">
                                            <span>
                                                {sprintf(
                                                    /* translators: %s: the length of unique timeline coverage, for example "12m". */
                                                    __('%s unique', 'iarf-network'),
                                                    duration(media.unique_covered_seconds),
                                                )}
                                            </span>
                                            <span>
                                                {sprintf(
                                                    /* translators: %s: the length of active playback, for example "12m". */
                                                    __('%s active', 'iarf-network'),
                                                    duration(media.active_seconds),
                                                )}
                                            </span>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </section>
                )}
            </div>

            {(hasActiveLearning || hasMediaCoverage || hasCourseWork) && (
                <div className="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {hasActiveLearning && (
                        <div className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                            <p className="text-xs font-bold uppercase tracking-wider text-gray-500">
                                {__('Active learning', 'iarf-network')}
                            </p>
                            <div className="mt-3 text-3xl font-bold text-gray-950">
                                {duration(summary.active_learning_seconds)}
                            </div>
                            <p className="mt-2 text-xs text-gray-500">
                                {sprintf(
                                    /* translators: %s: the date of the last recorded activity. */
                                    __('Last activity %s', 'iarf-network'),
                                    date(summary.last_activity_at),
                                )}
                            </p>
                        </div>
                    )}
                    {hasMediaCoverage && (
                        <div className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                            <p className="text-xs font-bold uppercase tracking-wider text-gray-500">
                                {__('Media coverage', 'iarf-network')}
                            </p>
                            <div className="mt-3 text-3xl font-bold text-gray-950">
                                {duration(summary.video_unique_seconds)}
                            </div>
                            <p className="mt-2 text-xs text-gray-500">
                                {sprintf(
                                    /* translators: %s: the length of active playback, for example "12m". */
                                    __('%s active playback', 'iarf-network'),
                                    duration(summary.video_active_seconds),
                                )}
                            </p>
                            <p className="mt-2 text-xs text-gray-500">
                                {__(
                                    'Coverage includes recording that played with the screen off or this page in the background. Active playback counts only while this page is in view. These figures are not presented as proof of attention.',
                                    'iarf-network',
                                )}
                            </p>
                        </div>
                    )}
                    {hasCourseWork && (
                        <div className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                            <p className="text-xs font-bold uppercase tracking-wider text-gray-500">
                                {__('Course Work', 'iarf-network')}
                            </p>
                            {summary.assessments_required > 0 && (
                                <div className="mt-3 text-3xl font-bold text-gray-950">
                                    {summary.assessments_passed}/{summary.assessments_required}
                                </div>
                            )}
                            {summary.assignments_submitted > 0 && (
                                <p className="mt-2 text-xs text-gray-500">
                                    {sprintf(
                                        /* translators: 1: graded submissions, 2: submitted assignments. */
                                        _n(
                                            '%1$d of %2$d submission graded',
                                            '%1$d of %2$d submissions graded',
                                            summary.assignments_submitted,
                                            'iarf-network',
                                        ),
                                        summary.assignments_graded,
                                        summary.assignments_submitted,
                                    )}
                                </p>
                            )}
                        </div>
                    )}
                </div>
            )}

            {viewing && (
                <CertificateViewer
                    title={viewing.title}
                    html={viewing.html}
                    filename={viewing.filename}
                    onClose={() => setViewing(null)}
                />
            )}
        </div>
    );
}
