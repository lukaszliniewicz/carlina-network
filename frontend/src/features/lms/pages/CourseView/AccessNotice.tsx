import { Link } from 'react-router';
import type { CourseRefusal } from '@/types';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { cardRefusals } from './courseAccess';
import { useCourseContext } from './courseContextState';
import CourseRefusalText from './CourseRefusalText';
import { getLoginUrl } from './courseLoginUrl';
import { REGISTER_URL } from './courseSettings';

/** Why a part of the course is closed to this reader, with the way in: sign in or enrol. */
export default function AccessNotice({
    title,
    description,
    refusal,
    targetPath,
    aboutPath,
    placement = 'mx-auto my-12',
}: {
    title: string;
    description: string;
    /** The site's reason for closing the content, shown instead of the title and description. */
    refusal?: CourseRefusal | null;
    targetPath: string;
    /** The course's About page, offered to a member who cannot enrol. */
    aboutPath?: string;
    /** Where it sits: centred on its own, or at a tab body's left edge. */
    placement?: string;
}) {
    const { isLoggedIn, canEnroll, enrolRefusal, enrollMutation } = useCourseContext();
    const reasons = cardRefusals(refusal, enrolRefusal);
    return (
        <div
            className={`max-w-2xl ${placement} rounded-2xl border border-blue-100 bg-gradient-to-r from-blue-50 to-indigo-50 p-8 text-center shadow-sm`}
        >
            <Icon
                name={isLoggedIn ? 'user-lock' : 'arrow-right-from-bracket'}
                className="text-3xl text-primary mb-4"
            />
            {reasons.view ? (
                <p className="text-sm leading-relaxed text-blue-900/75 mb-5">
                    <CourseRefusalText refusal={reasons.view} />
                </p>
            ) : (
                <>
                    <h2 className="text-xl font-bold text-blue-950 mb-2">{title}</h2>
                    <p className="text-sm leading-relaxed text-blue-900/75 mb-5">{description}</p>
                </>
            )}
            {!isLoggedIn ? (
                <div className="flex flex-wrap justify-center gap-3">
                    <a
                        href={getLoginUrl(targetPath)}
                        className="inline-flex h-11 box-border items-center justify-center rounded-lg border border-transparent bg-primary px-5 py-2.5 text-sm font-bold leading-5 text-white no-underline hover:opacity-90"
                    >
                        {__('Sign in', 'iarf-network')}
                    </a>
                    <a
                        href={REGISTER_URL}
                        className="inline-flex h-11 box-border items-center justify-center rounded-lg border border-blue-200 bg-white px-5 py-2.5 text-sm font-bold leading-5 text-primary no-underline hover:bg-blue-50"
                    >
                        {__('Create an account', 'iarf-network')}
                    </a>
                </div>
            ) : canEnroll ? (
                <button
                    onClick={() => enrollMutation.mutate()}
                    disabled={enrollMutation.isPending}
                    className="rounded-lg bg-primary px-5 py-2.5 text-sm font-bold text-white hover:opacity-90 disabled:opacity-60"
                >
                    {enrollMutation.isPending
                        ? __('Enrolling…', 'iarf-network')
                        : __('Enrol now', 'iarf-network')}
                </button>
            ) : (
                <>
                    {reasons.enrol && (
                        <p className="text-sm font-bold text-blue-900 mb-3 last:mb-0">
                            <CourseRefusalText refusal={reasons.enrol} />
                        </p>
                    )}
                    {aboutPath && (
                        <Link to={aboutPath} className="text-sm font-bold text-primary underline">
                            {__('About this course', 'iarf-network')}
                        </Link>
                    )}
                </>
            )}
        </div>
    );
}
