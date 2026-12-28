import type { LmsSettings } from '@/api';
import type { Course } from '@/types';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { languageName } from '@/shared/i18n/locale';
import {
    resolveAvailableCourseLanguage,
    type CourseContentLanguagePreference,
} from './contentLanguagePreference';
import type { CourseLanguageChoice } from './CourseLanguageDialog';

interface AvailableCourseLanguage {
    code: string;
    deliveryLevel: 'text' | 'subtitled' | 'dubbed';
    updatePending: boolean;
    source: boolean;
    translatedSessionCount: number;
    learnerReadySessionCount: number;
}
export const contentLanguageLabel = (language: string) => languageName(language);

/** The languages a reader may choose for this course, the one shown, and whether it fell back. */
export function courseLanguages(
    course: Course,
    lmsFeatureSettings: LmsSettings | undefined,
    languagePreference: CourseContentLanguagePreference,
) {
    const localizedPublicReadsEnabled = Boolean(
        course?.feature_flags?.localized_public_reads ??
        lmsFeatureSettings?.localized_public_reads_enabled,
    );
    const availableLanguages: AvailableCourseLanguage[] = (
        localizedPublicReadsEnabled ? course.available_languages || [] : []
    )
        .filter((entry) =>
            typeof entry === 'string'
                ? entry.toLowerCase() === String(course.source_language || 'en').toLowerCase()
                : Boolean(entry.source || entry.has_translated_session),
        )
        .flatMap((entry) => {
            const code = typeof entry === 'string' ? entry : entry.language || entry.language_code;
            if (!code) return [];
            return [
                {
                    code,
                    deliveryLevel:
                        typeof entry === 'string'
                            ? 'text'
                            : entry.available_delivery_level || entry.delivery_level || 'text',
                    updatePending:
                        typeof entry === 'string' ? false : Boolean(entry.carried_forward),
                    source:
                        typeof entry === 'string'
                            ? code.toLowerCase() ===
                              String(course.source_language || 'en').toLowerCase()
                            : Boolean(entry.source),
                    translatedSessionCount:
                        typeof entry === 'string' ? 0 : Number(entry.translated_session_count || 0),
                    learnerReadySessionCount:
                        typeof entry === 'string'
                            ? 0
                            : Number(entry.learner_ready_session_count || 0),
                },
            ];
        });
    const currentContentLanguage =
        resolveAvailableCourseLanguage({
            requestedLanguage:
                course.resolved_language ||
                course.requested_language ||
                languagePreference.requestedLanguage,
            sourceLanguage: course.source_language,
            availableLanguages: availableLanguages.map((language) => language.code),
        }) ||
        course.source_language ||
        'en';
    const currentLanguageAvailability = availableLanguages.find(
        (language) => language.code === currentContentLanguage,
    );
    const sourceLanguageAvailability = availableLanguages.find((language) => language.source);
    const currentLanguageUpdatePending = Boolean(currentLanguageAvailability?.updatePending);
    const sourceSessionCount =
        sourceLanguageAvailability?.learnerReadySessionCount ||
        sourceLanguageAvailability?.translatedSessionCount ||
        0;
    const languageChoices: CourseLanguageChoice[] = availableLanguages.map((language) => ({
        code: language.code,
        name: contentLanguageLabel(language.code),
        source: language.source,
        updatePending: language.updatePending,
        summary: language.source
            ? sourceSessionCount
                ? sprintf(
                      /* translators: %d: the number of sessions. English prints "All" for more than one. */
                      _n(
                          '%d session · original course language',
                          'All %d sessions · original course language',
                          sourceSessionCount,
                          'iarf-network',
                      ),
                      sourceSessionCount,
                  )
                : __('original course language', 'iarf-network')
            : language.deliveryLevel === 'dubbed'
              ? sprintf(
                    /* translators: 1: the number of sessions already available, 2: the total number of sessions. */
                    _n(
                        '%1$d of %2$d session currently available · dubbed audio and subtitles where available',
                        '%1$d of %2$d sessions currently available · dubbed audio and subtitles where available',
                        sourceSessionCount || language.learnerReadySessionCount,
                        'iarf-network',
                    ),
                    language.learnerReadySessionCount,
                    sourceSessionCount || language.learnerReadySessionCount,
                )
              : language.deliveryLevel === 'subtitled'
                ? sprintf(
                      /* translators: 1: the number of sessions already available, 2: the total number of sessions. */
                      _n(
                          '%1$d of %2$d session currently available · subtitles where available',
                          '%1$d of %2$d sessions currently available · subtitles where available',
                          sourceSessionCount || language.learnerReadySessionCount,
                          'iarf-network',
                      ),
                      language.learnerReadySessionCount,
                      sourceSessionCount || language.learnerReadySessionCount,
                  )
                : sprintf(
                      /* translators: 1: the number of sessions already available, 2: the total number of sessions. */
                      _n(
                          '%1$d of %2$d session currently available · translated text where available',
                          '%1$d of %2$d sessions currently available · translated text where available',
                          sourceSessionCount || language.learnerReadySessionCount,
                          'iarf-network',
                      ),
                      language.learnerReadySessionCount,
                      sourceSessionCount || language.learnerReadySessionCount,
                  ),
    }));
    const explicitLanguageFallback = Boolean(
        course.fallback_used &&
        (languagePreference.origin === 'explicit' || languagePreference.origin === 'saved'),
    );
    const automaticLanguageFallback = Boolean(
        course.fallback_used &&
        (languagePreference.origin === 'automatic' ||
            languagePreference.origin === 'site-default') &&
        availableLanguages.length > 1,
    );
    return {
        localizedPublicReadsEnabled,
        availableLanguages,
        currentContentLanguage,
        currentLanguageUpdatePending,
        languageChoices,
        explicitLanguageFallback,
        automaticLanguageFallback,
    };
}

export type CourseLanguages = ReturnType<typeof courseLanguages>;
