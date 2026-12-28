import { useLocation } from 'react-router';
import { __ } from '@/shared/i18n/wordpress';
import AccessNotice from './AccessNotice';
import type { CourseContentLanguagePreference } from './contentLanguagePreference';
import { useCourseContext } from './courseContextState';
import { CourseLanguageFailure } from './CourseLanguageDialog';
import { contentLanguageLabel } from './courseLanguages';

/** No course to show: a draft this account may not open, a read that failed, or no such course. */
export default function CourseUnavailable({
    languagePreference,
}: {
    languagePreference: CourseContentLanguagePreference;
}) {
    const location = useLocation();
    const { courseLoadFailed, languageLoadFailed, courseRetrying, reloadCourse } =
        useCourseContext();
    return new URLSearchParams(location.search).get('view') === 'working_draft' ? (
        <AccessNotice
            title={__('Draft preview unavailable', 'iarf-network')}
            description={__(
                'Sign in with the account that was given preview access. If access has expired or been withdrawn, ask the item manager for a new grant.',
                'iarf-network',
            )}
            targetPath={`${location.pathname}${location.search}`}
        />
    ) : courseLoadFailed ? (
        <CourseLanguageFailure
            language={
                languageLoadFailed && languagePreference.requestedLanguage
                    ? contentLanguageLabel(languagePreference.requestedLanguage)
                    : null
            }
            onRetry={reloadCourse}
            busy={courseRetrying}
        />
    ) : (
        <div className="p-12 text-center text-red-500">
            {__('Course not found.', 'iarf-network')}
        </div>
    );
}
