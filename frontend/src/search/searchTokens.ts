/**
 * The dialog's colours come from the shared appearance tokens. A page whose theme does not load them gets the token
 * sheet once, beside the dialog. A page that already resolves the tokens gets no extra sheet.
 */
export const SEARCH_TOKEN_MARK = 'data-iarf-search-tokens';

/** One token that the shared sheet defines; resolving it means the sheet is already on the page. */
const SENTINEL_TOKEN = '--iarf-appearance-link';

export interface SearchTokenPage {
    readToken: (name: string) => string;
    hasTokenSheet: () => boolean;
    addTokenSheet: (href: string) => void;
}

/** Returns true when it added the sheet. */
export function ensureSearchTokens(href: string | undefined, page: SearchTokenPage): boolean {
    if (!href || page.hasTokenSheet() || page.readToken(SENTINEL_TOKEN).trim() !== '') {
        return false;
    }
    page.addTokenSheet(href);
    return true;
}
