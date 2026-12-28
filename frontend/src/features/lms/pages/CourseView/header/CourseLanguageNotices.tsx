import { __, sprintf } from '@/shared/i18n/wordpress';
import { contentLanguageLabel, type CourseLanguages } from '../courseLanguages';

/** Under the title: the course is shown in another language than asked, or an older translation. */
export default function CourseLanguageNotices({ languages }: { languages: CourseLanguages }) {
    const {
        localizedPublicReadsEnabled,
        explicitLanguageFallback,
        automaticLanguageFallback,
        currentLanguageUpdatePending,
        currentContentLanguage,
    } = languages;
    return (
        <>
            {localizedPublicReadsEnabled && explicitLanguageFallback && (
                <div
                    role="status"
                    className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900"
                >
                    {sprintf(
                        /* translators: %s: the name of the language shown instead. */
                        __(
                            'Your selected language is not available for this course. Showing %s instead.',
                            'iarf-network',
                        ),
                        contentLanguageLabel(currentContentLanguage),
                    )}
                </div>
            )}
            {localizedPublicReadsEnabled && automaticLanguageFallback && (
                <div
                    role="status"
                    className="rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-sm text-blue-900"
                >
                    {sprintf(
                        /* translators: %s: the name of the language currently shown. */
                        __(
                            'Showing %s. Use the course language control to choose another available option if you prefer.',
                            'iarf-network',
                        ),
                        contentLanguageLabel(currentContentLanguage),
                    )}
                </div>
            )}
            {localizedPublicReadsEnabled && currentLanguageUpdatePending && (
                <div
                    role="status"
                    className="rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-sm text-blue-900"
                >
                    {sprintf(
                        /* translators: %s: the name of the language currently shown. */
                        __(
                            'You are viewing the last approved %s version while an updated translation is being prepared.',
                            'iarf-network',
                        ),
                        contentLanguageLabel(currentContentLanguage),
                    )}
                </div>
            )}
        </>
    );
}
