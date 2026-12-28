import { useId } from 'react';
import { useNavigate } from 'react-router';
import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import { coursePath } from '../../utils/permalinks';
import { useCourseContext } from './courseContextState';
import { useContentLanguagePath } from './useContentLanguagePath';
import useModalDialog from '@/shared/components/ui/useModalDialog';

/** After enrolling: a welcome, with the offer of the guided tour. */
export default function CourseWelcomePrompt({
    course,
    onContent,
}: {
    course: Course;
    /** Whether they enrolled on a session or text: they stay on it. */
    onContent: boolean;
}) {
    const navigate = useNavigate();
    const contentLanguagePath = useContentLanguagePath();
    const { setShowWelcomePrompt, setTourStepIndex, setRunTour } = useCourseContext();
    const titleId = useId();
    const dialog = useModalDialog(() => setShowWelcomePrompt(false), { closeOnBackdrop: false });
    const closeOnContent = () => {
        setShowWelcomePrompt(false);
        if (!onContent) navigate(contentLanguagePath(coursePath(course, 'content')));
    };

    return (
        <div
            {...dialog.backdrop}
            className="fixed inset-0 z-[10060] flex items-center justify-center bg-black/60 backdrop-blur-sm p-4 animate-fade-in"
        >
            <div
                {...dialog.frame}
                aria-labelledby={titleId}
                className="bg-white rounded-2xl shadow-2xl max-w-md w-full p-8 text-center"
            >
                <div className="w-16 h-16 bg-green-100 text-green-600 rounded-full flex items-center justify-center mx-auto mb-4 text-3xl">
                    <Icon name="graduation-cap" />
                </div>
                <h2 id={titleId} className="text-2xl font-bold text-gray-900 mb-2">
                    {__("You're Enrolled!", 'iarf-network')}
                </h2>
                <p className="text-gray-600 mb-8">
                    {interpolate(
                        __(
                            'Welcome to <course/>. Would you like a quick tour of the course features to get started?',
                            'iarf-network',
                        ),
                        { course: <strong>{course.title}</strong> },
                    )}
                </p>
                <div className="flex flex-col sm:flex-row gap-3 justify-center">
                    <button
                        onClick={() => {
                            closeOnContent();
                        }}
                        className="px-6 py-2.5 text-gray-600 font-bold hover:bg-gray-100 rounded-lg transition-colors border border-gray-300"
                    >
                        {__('Skip Tour', 'iarf-network')}
                    </button>
                    <button
                        onClick={() => {
                            closeOnContent();
                            setTimeout(() => {
                                setTourStepIndex(0);
                                setRunTour(true);
                            }, 600);
                        }}
                        className="bg-primary text-white px-8 py-2.5 rounded-lg hover:opacity-90 font-bold shadow-md transition-all"
                    >
                        {__('Start Tour', 'iarf-network')}
                    </button>
                </div>
            </div>
        </div>
    );
}
