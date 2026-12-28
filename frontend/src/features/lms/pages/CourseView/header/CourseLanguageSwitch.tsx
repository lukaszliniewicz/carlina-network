import { useLocation, useNavigate } from 'react-router';
import type { Course } from '@/types';
import { writeContentLanguageChoice } from '../../../contentLanguageChoice';
import CourseLanguageControl from '../CourseLanguageDialog';
import type { CourseLanguages } from '../courseLanguages';
import { ROOT, settings } from '../courseSettings';
import {
    courseSubPath,
    isCourseOverviewPath,
    resolveCourseLanguageChoice,
} from '../prefixedContentLanguage';

/** The course's language control, where it has more than one; choosing opens the page in it. */
export default function CourseLanguageSwitch({
    course,
    languages,
}: {
    course: Course;
    languages: CourseLanguages;
}) {
    const navigate = useNavigate();
    const location = useLocation();
    const { availableLanguages, languageChoices, currentContentLanguage } = languages;
    const switchContentLanguage = (language: string) => {
        writeContentLanguageChoice(language);
        const choice = resolveCourseLanguageChoice({
            language,
            sourceLanguage: course.source_language,
            equivalents: course.equivalents,
            bareUrl: course.bare_url,
            contentLanguage: settings.content_language,
            isOverviewRoute: isCourseOverviewPath(location.pathname, ROOT),
            subPath: courseSubPath(location.pathname, ROOT),
        });
        if (choice.kind === 'navigate') {
            window.location.assign(choice.url);
            return;
        }
        const params = new URLSearchParams(location.search);
        params.set('lang', language);
        navigate({ pathname: location.pathname, search: `?${params.toString()}` });
    };
    if (availableLanguages.length <= 1) return null;
    return (
        <CourseLanguageControl
            choices={languageChoices}
            currentLanguage={currentContentLanguage}
            onChoose={switchContentLanguage}
        />
    );
}
