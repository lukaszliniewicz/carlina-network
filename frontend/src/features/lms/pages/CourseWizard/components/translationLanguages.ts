import type { ContentLanguage } from '@/types';
import { __ } from '@/shared/i18n/wordpress';

type LanguageCodeLike = { language?: string; language_code?: string; code?: string };

export const normalizeLanguage = (entry: string | LanguageCodeLike | null | undefined) =>
    typeof entry === 'string'
        ? entry
        : entry?.language || entry?.language_code || entry?.code || '';
export const languageName = (language: ContentLanguage) =>
    language.native_name || language.english_name || language.label || normalizeLanguage(language);
/** Display label for a workflow status code, in the interface language. */
export const workflowLabel = (status: string): string =>
    status === 'in_review'
        ? __('In review', 'iarf-network')
        : status === 'approved'
          ? __('Approved', 'iarf-network')
          : status === 'published'
            ? __('Published', 'iarf-network')
            : __('Draft', 'iarf-network');
export const workflowStyle: Record<string, string> = {
    draft: 'border-gray-200 bg-gray-50 text-gray-700',
    in_review: 'border-amber-200 bg-amber-50 text-amber-800',
    approved: 'border-blue-200 bg-blue-50 text-blue-800',
    published: 'border-green-200 bg-green-50 text-green-800',
};
