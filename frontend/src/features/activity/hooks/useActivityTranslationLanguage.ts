import { useSearchParams } from 'react-router';
import {
    activityTranslationEnabled,
    activityTranslationLanguage,
} from '../utils/activityTranslation';

export default function useActivityTranslationLanguage() {
    const [params] = useSearchParams();
    const settings = window.IARF_Settings;
    return activityTranslationLanguage(
        activityTranslationEnabled(settings?.activity_translation_enabled),
        params.get('translation_language'),
        settings?.localeContext?.htmlLang || settings?.interface_language || settings?.locale || '',
        Array.isArray(settings?.public_content_languages) ? settings.public_content_languages : [],
        settings?.source_language ?? 'en',
    );
}
