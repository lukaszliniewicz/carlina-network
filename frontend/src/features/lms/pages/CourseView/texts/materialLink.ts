import type { CourseMaterial } from '@/types';
import { getReaderUrl, withCurrentRestNonce } from '../../../utils/materialReader';
import {
    chooseDocumentChoice,
    getChoiceItemId,
    getChoiceVersionActions,
    isSafeHttpUrl,
} from '../../../utils/resourceDocumentTranslations';

export interface MaterialOpenAction {
    url: string;
    newTab: boolean;
    /** 'pdf' or 'epub' when the address is the Library reader. */
    readerFormat: string;
}

/**
 * What a material's primary button opens before the reader picks anything: the Library reader,
 * else the download, else the link (MaterialCard's rules, for a material named from elsewhere,
 * such as a reference in a course text). Null when nothing can be opened.
 */
export const materialOpenAction = (att: CourseMaterial): MaterialOpenAction | null => {
    if (att.members_only) return null;
    const choices = Array.isArray(att.document_choices) ? att.document_choices : [];
    if (choices.length > 0) {
        const resolved = chooseDocumentChoice(
            {
                choices,
                selected_document_item_id: att.selected_document_item_id,
                document_requested_language: att.document_requested_language,
                document_fallback_used: att.document_fallback_used,
                document_selection_reason: att.document_selection_reason,
            },
            { library_item_id: att.library_item_id },
            null,
        );
        const active =
            choices.find((choice) => getChoiceItemId(choice) === Number(resolved.activeItemId)) ||
            choices[0];
        if (!active || active.available === false) return null;
        const actions = getChoiceVersionActions(active, [], att.document_requested_language);
        const url = withCurrentRestNonce(
            actions.readerUrl || actions.downloadUrl || actions.externalUrl,
        );
        if (!url || !actions.version) return null;
        return {
            url,
            newTab: Boolean(actions.readerUrl || !actions.downloadUrl),
            readerFormat: actions.readerUrl
                ? String(actions.version.file_type || '').toLowerCase()
                : '',
        };
    }
    const rawMaterialUrl = att.download_url || att.url || '';
    const readerUrl = getReaderUrl(att);
    const isProtectedDownload =
        rawMaterialUrl.includes('/iarf-lms/v1/courses/') ||
        rawMaterialUrl.includes('/free-library/v1/downloads/');
    const isLink = typeof att.url === 'string' && !isProtectedDownload && isSafeHttpUrl(att.url);
    const materialUrl =
        att.download_available === false && !isLink ? '' : withCurrentRestNonce(rawMaterialUrl);
    const url = readerUrl || materialUrl;
    if (!url) return null;
    return {
        url,
        newTab: Boolean(readerUrl || isLink),
        readerFormat: readerUrl ? String(att.reader_format || '') : '',
    };
};
