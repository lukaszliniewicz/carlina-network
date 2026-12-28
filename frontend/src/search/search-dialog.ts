import './search-dialog.css';
import { __, _n, sprintf } from '../shared/i18n/wordpress';
import { SEARCH_TOKEN_MARK, ensureSearchTokens } from './searchTokens';
import { networkShortName } from '../shared/utils/networkIdentity';
import { addRestLocale } from '../api/restLocale';
import { fetchWithSessionKey, isExpiredKeyAnswer } from '../api/sessionKey';
import { bindAppearanceBoundary } from '../shared/appearance/boundary';
import type { LocaleContext } from '../shared/appearance/boundary';
import type {
    SearchClientSettings,
    SearchOpenOptions,
    SearchProviderDescriptor,
    SearchResponse,
    SearchResult,
} from './types';

const DIALOG_ID = 'iarf-network-search-dialog';

/** The sources and the member's choice for one scope: the global search, or one group's. */
type SourceSet = {
    providers: SearchProviderDescriptor[];
    selected: Set<string>;
    minimumLength: number;
};

type SearchFailureKind = 'offline' | 'session' | 'source' | 'failed' | 'needs_term';

/** A request that could not give a result. The kind says what the member can do about it. */
class SearchFailure extends Error {
    readonly kind: SearchFailureKind;

    constructor(kind: SearchFailureKind) {
        super(kind);
        this.name = 'SearchFailure';
        this.kind = kind;
    }
}

/** What a member reads for a failed request. The browser's and the server's own words never show. */
const failureMessage = (failure: unknown): string => {
    const kind = failure instanceof SearchFailure ? failure.kind : 'failed';
    if (kind === 'offline')
        return __(
            'Search could not reach the site. Check your connection, then try again.',
            'iarf-network',
        );
    if (kind === 'session')
        return __('Your session has ended. Reload the page to sign in again.', 'iarf-network');
    if (kind === 'source')
        return __('This source is temporarily unavailable. Please try again.', 'iarf-network');
    return __('Search could not be completed. Please try again.', 'iarf-network');
};

/** The server's code for an answer. The dialog reads codes: the server's sentences are translated. */
const answerCode = (payload: unknown): string =>
    payload && typeof payload === 'object' && 'code' in payload && typeof payload.code === 'string'
        ? payload.code
        : '';

const keepTypingMessage = (minimum: number): string =>
    sprintf(
        /* translators: %d: minimum number of characters. */
        _n(
            'Keep typing — searches in this view begin at %d character.',
            'Keep typing — searches in this view begin at %d characters.',
            minimum,
            'iarf-network',
        ),
        minimum,
    );

const SEARCH_DELAY_MS = 260;

const searchIcon = `
  <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
    <circle cx="11" cy="11" r="7"></circle>
    <path d="m20 20-3.6-3.6"></path>
  </svg>`;

const closeIcon = `
  <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
    <path d="M18 6 6 18M6 6l12 12"></path>
  </svg>`;

const arrowIcon = `
  <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
    <path d="M5 12h14M13 6l6 6-6 6"></path>
  </svg>`;

type ProviderVisualKind =
    | 'article'
    | 'calendar'
    | 'book'
    | 'course'
    | 'groups'
    | 'discussion'
    | 'member'
    | 'message'
    | 'document';

const providerIcons: Record<ProviderVisualKind, string> = {
    article: `
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H18v18H6.5A2.5 2.5 0 0 1 4 18.5z"></path>
      <path d="M8 7h6M8 11h6M8 15h4"></path>
    </svg>`,
    calendar: `
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path d="M8 2v4M16 2v4M3 10h18"></path>
      <rect x="3" y="4" width="18" height="17" rx="2"></rect>
      <path d="M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01"></path>
    </svg>`,
    book: `
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path d="M3 5.5A2.5 2.5 0 0 1 5.5 3H11v17H5.5A2.5 2.5 0 0 0 3 22z"></path>
      <path d="M21 5.5A2.5 2.5 0 0 0 18.5 3H13v17h5.5A2.5 2.5 0 0 1 21 22z"></path>
    </svg>`,
    course: `
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path d="m2 10 10-5 10 5-10 5z"></path>
      <path d="M6 12.5V17c3.3 2.7 8.7 2.7 12 0v-4.5M22 10v6"></path>
    </svg>`,
    groups: `
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
      <circle cx="9" cy="7" r="4"></circle>
      <path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"></path>
    </svg>`,
    discussion: `
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path d="M21 15a4 4 0 0 1-4 4H8l-5 3V7a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4z"></path>
      <path d="M8 9h8M8 13h5"></path>
    </svg>`,
    member: `
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <circle cx="12" cy="8" r="4"></circle>
      <path d="M4 21a8 8 0 0 1 16 0"></path>
    </svg>`,
    message: `
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <rect x="3" y="5" width="18" height="14" rx="2"></rect>
      <path d="m3 7 9 6 9-6"></path>
    </svg>`,
    document: `
    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
      <path d="M14 2v6h6M8 13h8M8 17h6"></path>
    </svg>`,
};

const providerVisualKind = (provider: SearchProviderDescriptor): ProviderVisualKind => {
    const key = provider.key.toLowerCase();
    const icon = provider.icon.toLowerCase();
    if (['events', 'meetings'].includes(key) || icon === 'calendar') return 'calendar';
    if (key === 'library' || icon === 'book') return 'book';
    if (key === 'courses' || icon === 'graduation') return 'course';
    if (key === 'groups' || icon === 'users') return 'groups';
    if (key === 'activity' || icon === 'messages') return 'discussion';
    if (key === 'members' || icon === 'user') return 'member';
    if (key === 'messages' || icon === 'mail') return 'message';
    if (['gdrive', 'documents'].includes(key) || ['drive', 'file'].includes(icon))
        return 'document';
    return 'article';
};

const providerDescription = (provider: SearchProviderDescriptor): string =>
    provider.description || __('Authorized results available in this search.', 'iarf-network');

/** Translations are inserted into an HTML template, so they must not carry markup. */
const escapeHtml = (value: string): string =>
    value
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');

const safeUrl = (value: string): string => {
    try {
        const url = new URL(value, window.location.origin);
        return ['http:', 'https:'].includes(url.protocol) ? url.href : '';
    } catch {
        return '';
    }
};

const queryHighlightTerms = (query: string): string[] => {
    const terms: string[] = [];
    const pattern = /(-?)"([^"]+)"|(\S+)/g;
    let match: RegExpExecArray | null;
    while ((match = pattern.exec(query)) !== null) {
        if (match[1] === '-' || (match[3] || '').startsWith('-')) continue;
        const term = (match[2] || match[3] || '').trim();
        if (term.length >= 2 && term.length <= 64) terms.push(term);
    }
    return [...new Set(terms)].sort((left, right) => right.length - left.length).slice(0, 10);
};

const appendHighlightedText = (target: HTMLElement, value: string, query: string) => {
    const terms = queryHighlightTerms(query);
    if (!terms.length) {
        target.textContent = value;
        return;
    }

    const escaped = terms.map((term) => term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
    const matcher = new RegExp(`(${escaped.join('|')})`, 'gi');
    let cursor = 0;
    for (const match of value.matchAll(matcher)) {
        const index = match.index ?? 0;
        if (index > cursor) target.append(document.createTextNode(value.slice(cursor, index)));
        const mark = document.createElement('mark');
        mark.textContent = match[0];
        target.append(mark);
        cursor = index + match[0].length;
    }
    if (cursor < value.length) target.append(document.createTextNode(value.slice(cursor)));
};

const providerInitials = (label: string) =>
    label
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() || '')
        .join('');

const toPlainText = (value: string): string => {
    const parser = new DOMParser();
    return parser.parseFromString(value, 'text/html').body.textContent?.trim() || '';
};

const getSearchSettings = (): SearchClientSettings =>
    window.IARF_Search_Settings || window.IARF_Settings || {};

class NetworkSearchDialog {
    private root: HTMLDivElement;
    private dialog: HTMLElement;
    private title: HTMLElement;
    private input: HTMLInputElement;
    private clearButton: HTMLButtonElement;
    private sources: HTMLElement;
    private filters: HTMLElement;
    private filtersSummary: HTMLElement;
    private mobileFiltersSummary: HTMLElement;
    private mobileSourceTrigger: HTMLButtonElement;
    private mobileSourceMenu: HTMLElement;
    private actorNote: HTMLElement;
    private status: HTMLElement;
    private results: HTMLElement;
    private announcer: HTMLElement;
    private options: SearchOpenOptions = { scope: 'global' };
    private providers: SearchProviderDescriptor[] = [];
    private selectedProviders = new Set<string>();
    private minimumLength = 3;
    private response: SearchResponse | null = null;
    /** The term `response` answers, so Enter knows whether the results on screen are current. */
    private responseTerm = '';
    /** Enter was pressed before results arrived: open the first one when they do. */
    private openFirstWhenReady = false;
    private providerPages = new Map<string, number>();
    private debounceTimer: number | null = null;
    private metadataAbort: AbortController | null = null;
    private searchAbort: AbortController | null = null;
    private moreRequests = new Map<string, AbortController>();
    private sourcesState: 'loading' | 'ready' | 'failed' = 'loading';
    private sourcesKey = '';
    private sourceSets = new Map<string, SourceSet>();
    private actorClass = '';
    private lastFocused: HTMLElement | null = null;
    private previousBodyOverflow = '';
    private inertState: Array<{ element: HTMLElement; inert: boolean; ariaHidden: string | null }> =
        [];
    private openState = false;
    private closeTimer: number | null = null;
    private unbindAppearance: (() => void) | null = null;

    constructor() {
        this.root = document.createElement('div');
        this.root.id = DIALOG_ID;
        this.root.className = 'iarf-network iarf-network-search';
        this.root.hidden = true;
        this.root.setAttribute('aria-hidden', 'true');
        // Owned search chrome follows the shared palette in Theme-host and
        // neutral-theme standalone installs. Binding never moves focus; the
        // dialog's own open/close logic preserves and restores it.
        this.root.setAttribute('data-iarf-appearance', 'v1');
        this.root.setAttribute('data-iarf-product', 'network');
        const localeContext = (
            window as unknown as { IARF_Settings?: { localeContext?: LocaleContext } }
        ).IARF_Settings?.localeContext;
        this.unbindAppearance = bindAppearanceBoundary(this.root, this.root, localeContext);
        this.root.innerHTML = `
      <section
        class="iarf-network-search__panel"
        role="dialog"
        aria-modal="true"
        aria-labelledby="iarf-network-search-title"
        tabindex="-1"
      >
        <header class="iarf-network-search__header">
          <div class="iarf-network-search__heading">
            <h2 id="iarf-network-search-title">${escapeHtml(
                sprintf(
                    /* translators: %s: short name of the organisation. */
                    __('Search %s', 'iarf-network'),
                    networkShortName(),
                ),
            )}</h2>
          </div>
          <button type="button" class="iarf-network-search__close" aria-label="${escapeHtml(__('Close search', 'iarf-network'))}">
            ${closeIcon}
          </button>
        </header>

        <form class="iarf-network-search__form" role="search">
          <label class="iarf-network-search__sr-only" for="iarf-network-search-input">${escapeHtml(__('Search', 'iarf-network'))}</label>
          <span class="iarf-network-search__input-icon">${searchIcon}</span>
          <input
            id="iarf-network-search-input"
            type="search"
            inputmode="search"
            autocomplete="off"
            autocapitalize="none"
            spellcheck="false"
            enterkeyhint="search"
            maxlength="200"
            placeholder="${escapeHtml(
                __('Search articles, events, courses, and more', 'iarf-network'),
            )}"
          />
          <button type="button" class="iarf-network-search__clear" aria-label="${escapeHtml(__('Clear search', 'iarf-network'))}" hidden>
            ${closeIcon}
          </button>
          <span class="iarf-network-search__shortcut" aria-hidden="true">
            <span><kbd>Ctrl</kbd><kbd>K</kbd></span>
          </span>

        </form>

        <div class="iarf-network-search__sources">
          <div class="iarf-network-search__source-toolbar">
          <button
            type="button"
            class="iarf-network-search__mobile-source-trigger"
            aria-expanded="false"
            aria-controls="iarf-network-search-mobile-sources"
          >
            <span class="iarf-network-search__mobile-source-mark" aria-hidden="true">
              <i></i><i></i><i></i><i></i>
            </span>
            <span class="iarf-network-search__mobile-source-copy">
              <strong>${escapeHtml(__('Sources', 'iarf-network'))}</strong>
              <small class="iarf-network-search__mobile-source-summary"></small>
            </span>
            <span class="iarf-network-search__mobile-source-chevron" aria-hidden="true"></span>
          </button>
          <span class="iarf-network-search__input-source-actions" aria-label="${escapeHtml(__('Source selection actions', 'iarf-network'))}">
            <span class="iarf-network-search__sources-summary"></span>
            <button type="button" data-search-select-all>${escapeHtml(__('All', 'iarf-network'))}</button>
            <span aria-hidden="true">·</span>
            <button type="button" data-search-clear-all>${escapeHtml(
                __('Clear', 'iarf-network'),
            )}</button>
          </span>
          </div>

          <div
            id="iarf-network-search-mobile-sources"
            class="iarf-network-search__mobile-source-menu"
            hidden
          >
            <div class="iarf-network-search__mobile-source-header">
              <strong>${escapeHtml(__('Choose sources', 'iarf-network'))}</strong>
              <div class="iarf-network-search__mobile-source-actions">
                <button type="button" data-search-select-all>${escapeHtml(__('Select all', 'iarf-network'))}</button>
                <span aria-hidden="true">·</span>
                <button type="button" data-search-clear-all>${escapeHtml(
                    __('Clear', 'iarf-network'),
                )}</button>
              </div>
            </div>
            <div class="iarf-network-search__mobile-source-list" role="group" aria-label="${escapeHtml(__('Search sources', 'iarf-network'))}"></div>
          </div>

          <p class="iarf-network-search__actor-note"></p>
        </div>

        <div class="iarf-network-search__body">
          <div class="iarf-network-search__status" aria-hidden="true"></div>
          <div class="iarf-network-search__results"></div>
        </div>

        <footer class="iarf-network-search__footer">
          <span>${sprintf(
              /* translators: %s: keyboard shortcut. */
              escapeHtml(__('%s close', 'iarf-network')),
              '<kbd>Esc</kbd>',
          )}</span>
          <span>${sprintf(
              /* translators: %s: keyboard shortcut. */
              escapeHtml(__('%s move through results', 'iarf-network')),
              '<kbd>Tab</kbd>',
          )}</span>
          <span class="iarf-network-search__privacy">${escapeHtml(
              __('Results are checked against your current access.', 'iarf-network'),
          )}</span>
        </footer>

        <p class="iarf-network-search__sr-only" role="status" aria-live="polite" aria-atomic="true"></p>
      </section>`;
        document.body.append(this.root);
        ensureSearchTokens(getSearchSettings().appearance_tokens_url, {
            readToken: (name) => window.getComputedStyle(this.root).getPropertyValue(name),
            hasTokenSheet: () => document.head.querySelector(`link[${SEARCH_TOKEN_MARK}]`) !== null,
            addTokenSheet: (href) => {
                const sheet = document.createElement('link');
                sheet.rel = 'stylesheet';
                sheet.href = href;
                sheet.setAttribute(SEARCH_TOKEN_MARK, '');
                document.head.append(sheet);
            },
        });

        this.dialog = this.required<HTMLElement>('.iarf-network-search__panel');
        this.title = this.required<HTMLElement>('#iarf-network-search-title');
        this.input = this.required<HTMLInputElement>('#iarf-network-search-input');
        this.clearButton = this.required<HTMLButtonElement>('.iarf-network-search__clear');
        this.sources = this.required<HTMLElement>('.iarf-network-search__sources');
        this.filters = this.required<HTMLElement>('.iarf-network-search__mobile-source-list');
        this.filtersSummary = this.required<HTMLElement>('.iarf-network-search__sources-summary');
        this.mobileFiltersSummary = this.required<HTMLElement>(
            '.iarf-network-search__mobile-source-summary',
        );
        this.mobileSourceTrigger = this.required<HTMLButtonElement>(
            '.iarf-network-search__mobile-source-trigger',
        );
        this.mobileSourceMenu = this.required<HTMLElement>(
            '.iarf-network-search__mobile-source-menu',
        );
        this.actorNote = this.required<HTMLElement>('.iarf-network-search__actor-note');
        this.status = this.required<HTMLElement>('.iarf-network-search__status');
        this.results = this.required<HTMLElement>('.iarf-network-search__results');
        this.announcer = this.required<HTMLElement>('[role="status"]');

        this.bindEvents();
    }

    async open(options: SearchOpenOptions = {}) {
        this.options = this.normalizeOptions(options);
        this.lastFocused =
            options.trigger ||
            (document.activeElement instanceof HTMLElement ? document.activeElement : null);

        if (this.closeTimer !== null) {
            window.clearTimeout(this.closeTimer);
            this.closeTimer = null;
        }
        if (!this.openState) {
            this.openState = true;
            this.previousBodyOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
            this.setBackgroundInert(true);
            this.root.hidden = false;
            this.root.setAttribute('aria-hidden', 'false');
            window.requestAnimationFrame(() => this.root.classList.add('is-open'));
        }
        // Consumers such as the compact theme drawer should react as soon as the
        // modal owns the viewport, not after a potentially slow metadata request.
        window.dispatchEvent(
            new CustomEvent('iarf-network-search-opened', {
                detail: { scope: this.options.scope, groupId: this.options.groupId || 0 },
            }),
        );

        const groupSearch = this.options.scope === 'group';
        const groupName = toPlainText(this.options.groupName || '').slice(0, 120);
        this.title.textContent = groupSearch
            ? sprintf(
                  /* translators: %s: name of the group being searched. */
                  __('Search %s', 'iarf-network'),
                  groupName || __('this group', 'iarf-network'),
              )
            : sprintf(
                  /* translators: %s: short name of the organisation. */
                  __('Search %s', 'iarf-network'),
                  networkShortName(),
              );
        this.input.placeholder = groupSearch
            ? __('Search within this group', 'iarf-network')
            : __('Search articles, events, courses, and more', 'iarf-network');
        this.input.value = (this.options.initialTerm || '').slice(0, 200);
        this.clearButton.hidden = this.input.value === '';
        this.setMobileSourceMenuOpen(false);
        this.switchSources(this.scopeKey());
        if (this.sourcesState !== 'ready') this.renderFilterLoading();
        this.renderWelcome();

        window.requestAnimationFrame(() => this.focusField());

        // The list and the member's choice stay for the life of the page. Only a first open, or a
        // retry after a failed load, asks the server for them.
        if (this.sourcesState !== 'ready') {
            await this.loadSources();
            return;
        }
        if (this.input.value.trim()) this.queueSearch(true);
    }

    close() {
        if (!this.openState) return;
        this.openState = false;
        this.root.classList.remove('is-open');
        this.root.setAttribute('aria-hidden', 'true');
        this.setMobileSourceMenuOpen(false);
        this.abortRequests();
        if (this.debounceTimer !== null) window.clearTimeout(this.debounceTimer);
        this.debounceTimer = null;
        document.body.style.overflow = this.previousBodyOverflow;
        this.setBackgroundInert(false);

        this.closeTimer = window.setTimeout(() => {
            this.root.hidden = true;
            this.closeTimer = null;
        }, 180);
        if (this.lastFocused?.isConnected) this.lastFocused.focus({ preventScroll: true });
        window.dispatchEvent(new CustomEvent('iarf-network-search-closed'));
    }

    isOpen() {
        return this.openState;
    }

    focusField() {
        this.input.focus({ preventScroll: true });
        this.input.setSelectionRange(this.input.value.length, this.input.value.length);
    }

    private normalizeOptions(options: SearchOpenOptions): SearchOpenOptions {
        const groupId = Number(options.groupId || 0);
        if (options.scope === 'group' && Number.isFinite(groupId) && groupId > 0) {
            return { ...options, scope: 'group', groupId };
        }
        return { ...options, scope: 'global', groupId: undefined };
    }

    private bindEvents() {
        this.required<HTMLButtonElement>('.iarf-network-search__close').addEventListener(
            'click',
            () => this.close(),
        );
        this.clearButton.addEventListener('click', () => {
            this.input.value = '';
            this.clearButton.hidden = true;
            this.abortSearch();
            this.renderWelcome();
            this.input.focus();
        });
        this.required<HTMLFormElement>('.iarf-network-search__form').addEventListener(
            'submit',
            (event) => {
                event.preventDefault();
                // Enter opens the first result. A focused result opens itself (it is a
                // link), so this only runs from the field: open what is on screen if it
                // answers the current text, otherwise search now and open it on arrival.
                const term = this.input.value.trim();
                if (
                    this.response &&
                    this.responseTerm === term &&
                    this.debounceTimer === null &&
                    this.openFirstResult()
                )
                    return;
                this.queueSearch(true);
                this.openFirstWhenReady = this.searchAbort !== null;
            },
        );
        this.input.addEventListener('input', () => {
            this.openFirstWhenReady = false;
            this.clearButton.hidden = this.input.value === '';
            this.setMobileSourceMenuOpen(false);
            this.queueSearch(false);
        });
        this.input.addEventListener('focus', () => this.setMobileSourceMenuOpen(false));
        this.input.addEventListener('keydown', (event) => {
            if (event.key !== 'ArrowDown') return;
            const firstResult = this.results.querySelector<HTMLElement>('a[href]');
            if (firstResult) {
                event.preventDefault();
                firstResult.focus();
            }
        });
        this.root.addEventListener('mousedown', (event) => {
            if (event.target === this.root) this.close();
        });
        this.root.addEventListener('click', (event) => {
            if (
                window.innerWidth > 640 &&
                !this.mobileSourceMenu.hidden &&
                event.target instanceof Node &&
                !this.sources.contains(event.target)
            ) {
                this.setMobileSourceMenuOpen(false);
            }
        });
        this.mobileSourceTrigger.addEventListener('click', () => {
            this.setMobileSourceMenuOpen(Boolean(this.mobileSourceMenu.hidden));
        });
        this.root
            .querySelectorAll<HTMLButtonElement>('[data-search-select-all]')
            .forEach((button) => {
                button.addEventListener('click', () => {
                    this.selectedProviders = new Set(
                        this.providers.map((provider) => provider.key),
                    );
                    this.handleSourceSelectionChange();
                });
            });
        this.root
            .querySelectorAll<HTMLButtonElement>('[data-search-clear-all]')
            .forEach((button) => {
                button.addEventListener('click', () => {
                    this.selectedProviders.clear();
                    this.handleSourceSelectionChange();
                });
            });
        window.addEventListener('resize', () => this.setMobileSourceMenuOpen(false), {
            passive: true,
        });
        document.addEventListener('keydown', (event) => {
            if (!this.openState) return;
            if (event.key === 'Escape') {
                event.preventDefault();
                if (!this.mobileSourceMenu.hidden) {
                    this.setMobileSourceMenuOpen(false);
                    this.mobileSourceTrigger.focus();
                    return;
                }
                this.close();
                return;
            }
            if (event.key === 'Tab') this.trapFocus(event);
        });
    }

    /** The global search and a group's search list different sources, so each keeps its own. */
    private scopeKey(): string {
        return this.options.scope === 'group' ? `group:${this.options.groupId}` : 'global';
    }

    private switchSources(key: string) {
        if (key === this.sourcesKey) return;
        if (this.sourcesState === 'ready') {
            this.sourceSets.set(this.sourcesKey, {
                providers: this.providers,
                selected: this.selectedProviders,
                minimumLength: this.minimumLength,
            });
        }
        this.sourcesKey = key;
        const saved = this.sourceSets.get(key);
        if (!saved) {
            this.providers = [];
            this.selectedProviders = new Set();
            this.sourcesState = 'loading';
            return;
        }
        this.providers = saved.providers;
        this.selectedProviders = saved.selected;
        this.minimumLength = saved.minimumLength;
        this.sourcesState = 'ready';
        this.renderFilters();
        this.renderActorNote();
    }

    /** Loads the sources, then searches for whatever was typed while they were on their way. */
    private async loadSources() {
        await this.loadMetadata();
        if (this.openState && this.sourcesState === 'ready' && this.input.value.trim()) {
            this.queueSearch(true);
        }
    }

    private async loadMetadata() {
        this.metadataAbort?.abort();
        const controller = new AbortController();
        const key = this.sourcesKey;
        this.metadataAbort = controller;
        this.sourcesState = 'loading';
        try {
            const response = await this.fetchResponse('', [], controller.signal);
            if (!this.openState || this.metadataAbort !== controller || this.sourcesKey !== key)
                return;
            this.minimumLength = Math.max(2, Number(response.meta.minimum_length || 3));
            this.providers = Array.isArray(response.meta.providers) ? response.meta.providers : [];
            this.selectedProviders = new Set(
                this.providers
                    .filter((provider) => provider.default_enabled)
                    .map((provider) => provider.key),
            );
            this.actorClass = response.meta.actor_class;
            this.sourcesState = 'ready';
            this.renderFilters();
            this.renderActorNote();
            this.renderWelcome();
        } catch (error) {
            if ((error as Error).name === 'AbortError' || this.sourcesKey !== key) return;
            this.sourcesState = 'failed';
            this.providers = [];
            this.filters.replaceChildren();
            this.filtersSummary.textContent = __('Sources unavailable', 'iarf-network');
            this.mobileFiltersSummary.textContent = __('Sources unavailable', 'iarf-network');
            this.mobileSourceTrigger.disabled = true;
            this.renderError(error);
        }
    }

    private queueSearch(immediate: boolean) {
        if (this.debounceTimer !== null) window.clearTimeout(this.debounceTimer);
        this.abortSearch();
        const term = this.input.value.trim();

        if (term === '') {
            this.renderWelcome();
            return;
        }
        const minimum =
            /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Hangul}]/u.test(
                queryHighlightTerms(term).join(' '),
            )
                ? 2
                : this.minimumLength;
        if (term.replace(/\s+/g, '').length < minimum) {
            this.renderPrompt(keepTypingMessage(minimum));
            return;
        }
        if (this.sourcesState !== 'ready') {
            // A failed load keeps its own message and Try again button on screen.
            if (this.sourcesState === 'loading')
                this.renderPrompt(__('Loading sources…', 'iarf-network'));
            return;
        }
        if (this.selectedProviders.size === 0) {
            this.renderPrompt(__('Choose at least one source to search.', 'iarf-network'));
            return;
        }

        if (immediate) {
            void this.runSearch(term);
            return;
        }
        this.debounceTimer = window.setTimeout(() => {
            this.debounceTimer = null;
            void this.runSearch(this.input.value.trim());
        }, SEARCH_DELAY_MS);
    }

    private async runSearch(term: string) {
        const controller = new AbortController();
        this.searchAbort = controller;
        this.renderLoading();
        this.response = null;
        this.responseTerm = '';
        this.providerPages.clear();
        try {
            const response = await this.fetchResponse(
                term,
                [...this.selectedProviders],
                controller.signal,
            );
            if (
                !this.openState ||
                this.searchAbort !== controller ||
                term !== this.input.value.trim()
            )
                return;
            // The server counts the query for itself, and its count decides what is too short.
            if (response.meta.input_state === 'too_short') {
                this.minimumLength = Math.max(2, Number(response.meta.minimum_length || 3));
                this.renderPrompt(keepTypingMessage(this.minimumLength));
                return;
            }
            this.response = response;
            this.responseTerm = term;
            for (const provider of this.selectedProviders) this.providerPages.set(provider, 1);
            this.setMobileSourceMenuOpen(false);
            this.renderSearchResponse(response, term);
            if (this.openFirstWhenReady) {
                this.openFirstWhenReady = false;
                this.openFirstResult();
            }
        } catch (error) {
            if ((error as Error).name === 'AbortError') return;
            this.openFirstWhenReady = false;
            if (error instanceof SearchFailure && error.kind === 'needs_term') {
                this.renderPrompt(
                    __(
                        'Add at least one word or quoted phrase to search for. A word with a minus sign only leaves results out.',
                        'iarf-network',
                    ),
                );
                return;
            }
            this.renderError(error);
        }
    }

    private async fetchResponse(
        term: string,
        providers: string[],
        signal: AbortSignal,
        page = 1,
    ): Promise<SearchResponse> {
        const settings = getSearchSettings();
        const restRoot = String(settings.root || `${window.location.origin}/wp-json/`);
        const root = restRoot.endsWith('/') ? restRoot : `${restRoot}/`;
        const path =
            this.options.scope === 'group'
                ? `iarf/v1/groups/${Number(this.options.groupId)}/search`
                : 'iarf/v1/search';
        const url = addRestLocale(new URL(path, root));
        if (term !== '') url.searchParams.set('term', term);
        url.searchParams.set('prioritize_titles', 'true');
        url.searchParams.set('page', String(page));
        url.searchParams.set('per_page', this.options.scope === 'group' ? '8' : '6');
        for (const provider of providers) url.searchParams.append('filters[]', provider);

        let response: Response;
        try {
            response = await fetchWithSessionKey(url, {
                method: 'GET',
                headers: { Accept: 'application/json' },
                signal,
                cache: 'no-store',
            });
        } catch (error) {
            if ((error as Error).name === 'AbortError') throw error;
            // The browser rejects only when no answer came back at all.
            throw new SearchFailure('offline');
        }
        let payload: unknown = null;
        try {
            payload = await response.json();
        } catch {
            payload = null;
        }
        if (response.status === 401 || isExpiredKeyAnswer(response.status, payload))
            throw new SearchFailure('session');
        // A query that only leaves results out is refused; the member is asked to add a word.
        if (!response.ok && answerCode(payload) === 'search_positive_term_required')
            throw new SearchFailure('needs_term');
        // A page that is not a search answer is a failure, whatever its status.
        if (!response.ok || !payload || typeof payload !== 'object')
            throw new SearchFailure('failed');
        return payload as SearchResponse;
    }

    private renderFilters() {
        this.filters.replaceChildren();
        this.mobileSourceTrigger.disabled = this.providers.length === 0;
        for (const provider of this.providers) {
            this.filters.append(this.createMobileSourceRow(provider));
        }
        this.updateFilterSummary();
    }

    private createProviderVisual(provider: SearchProviderDescriptor): HTMLSpanElement {
        const kind = providerVisualKind(provider);
        const visual = document.createElement('span');
        visual.className = `iarf-network-search__source-visual is-${kind}`;
        visual.setAttribute('aria-hidden', 'true');
        visual.innerHTML = providerIcons[kind];
        return visual;
    }

    private createMobileSourceRow(provider: SearchProviderDescriptor): HTMLButtonElement {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'iarf-network-search__mobile-source-row';
        button.dataset.searchProvider = provider.key;
        button.setAttribute('role', 'checkbox');
        button.setAttribute(
            'aria-checked',
            this.selectedProviders.has(provider.key) ? 'true' : 'false',
        );

        const visual = this.createProviderVisual(provider);
        const label = document.createElement('span');
        label.className = 'iarf-network-search__mobile-source-label';
        label.textContent = provider.label;
        const check = document.createElement('span');
        check.className = 'iarf-network-search__source-check';
        check.textContent = '✓';
        check.setAttribute('aria-hidden', 'true');
        button.append(visual, label, check);
        button.addEventListener('click', () => this.toggleProvider(provider.key));
        return button;
    }

    private createSourceTile(provider: SearchProviderDescriptor): HTMLButtonElement {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'iarf-network-search__source-tile';
        button.dataset.searchProvider = provider.key;
        button.setAttribute('role', 'checkbox');
        button.setAttribute(
            'aria-checked',
            this.selectedProviders.has(provider.key) ? 'true' : 'false',
        );

        const visual = this.createProviderVisual(provider);
        const copy = document.createElement('span');
        copy.className = 'iarf-network-search__source-copy';
        const label = document.createElement('span');
        label.className = 'iarf-network-search__source-label';
        label.textContent = provider.label;
        const description = document.createElement('span');
        description.className = 'iarf-network-search__source-description';
        description.textContent = providerDescription(provider);
        copy.append(label, description);

        const check = document.createElement('span');
        check.className = 'iarf-network-search__source-check';
        check.textContent = '✓';
        check.setAttribute('aria-hidden', 'true');
        button.append(visual, copy, check);
        button.addEventListener('click', () => this.toggleProvider(provider.key));
        return button;
    }

    private toggleProvider(key: string) {
        if (this.selectedProviders.has(key)) {
            this.selectedProviders.delete(key);
        } else {
            this.selectedProviders.add(key);
        }
        this.handleSourceSelectionChange();
    }

    private handleSourceSelectionChange() {
        this.updateFilterSummary();
        if (this.input.value.trim()) {
            this.queueSearch(true);
        } else {
            this.renderWelcome();
        }
    }

    private setMobileSourceMenuOpen(open: boolean) {
        const shouldOpen = open && this.providers.length > 0 && !this.mobileSourceTrigger.disabled;
        this.mobileSourceMenu.hidden = !shouldOpen;
        this.mobileSourceTrigger.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
    }

    private renderFilterLoading() {
        this.filters.replaceChildren();
        for (let index = 0; index < 4; index += 1) {
            const row = document.createElement('span');
            row.className = 'iarf-network-search__mobile-source-row-skeleton';
            row.setAttribute('aria-hidden', 'true');
            this.filters.append(row);
        }
        this.filtersSummary.textContent = __('Loading sources…', 'iarf-network');
        this.mobileFiltersSummary.textContent = __('Loading sources…', 'iarf-network');
        this.mobileSourceTrigger.disabled = true;
        this.setMobileSourceMenuOpen(false);
        this.actorNote.textContent = '';
    }

    private updateFilterSummary() {
        const count = this.selectedProviders.size;
        const total = this.providers.length;
        this.filtersSummary.textContent =
            count === total && total > 0
                ? sprintf(
                      /* translators: %d: number of search sources. */
                      _n(
                          'All %d source selected',
                          'All %d sources selected',
                          total,
                          'iarf-network',
                      ),
                      total,
                  )
                : count === 0
                  ? __('No sources selected', 'iarf-network')
                  : sprintf(
                        /* translators: 1: number of selected sources, 2: total number of sources. */
                        __('%1$d of %2$d selected', 'iarf-network'),
                        count,
                        total,
                    );
        this.mobileFiltersSummary.textContent =
            count === total && total > 0
                ? sprintf(
                      /* translators: %d: number of search sources. */
                      __('All %d selected', 'iarf-network'),
                      total,
                  )
                : count === 0
                  ? __('No sources selected', 'iarf-network')
                  : sprintf(
                        /* translators: 1: number of selected sources, 2: total number of sources. */
                        __('%1$d of %2$d selected', 'iarf-network'),
                        count,
                        total,
                    );

        this.root.querySelectorAll<HTMLElement>('[data-search-provider]').forEach((control) => {
            const key = control.dataset.searchProvider || '';
            control.setAttribute(
                'aria-checked',
                this.selectedProviders.has(key) ? 'true' : 'false',
            );
        });
        this.root
            .querySelectorAll<HTMLButtonElement>('[data-search-select-all]')
            .forEach((button) => {
                button.disabled = total === 0 || count === total;
            });
        this.root
            .querySelectorAll<HTMLButtonElement>('[data-search-clear-all]')
            .forEach((button) => {
                button.disabled = count === 0;
            });
        const alert = this.results.querySelector<HTMLElement>(
            '.iarf-network-search__selection-alert',
        );
        if (alert) alert.hidden = count > 0;
    }

    private renderActorNote() {
        const messages: Record<string, string> = {
            anonymous: __(
                'You are seeing public results. Sign in to include member results.',
                'iarf-network',
            ),
            // A signed-in account without member access is one still waiting for approval.
            restricted: __('Member results appear once your account is approved.', 'iarf-network'),
            approved_member: __('Member results are included in these searches.', 'iarf-network'),
            administrator: __(
                'Administrator view includes eligible unpublished content for review.',
                'iarf-network',
            ),
        };
        this.actorNote.textContent = messages[this.actorClass] || '';
    }

    private renderWelcome() {
        if (!this.openState) return;
        this.status.textContent = '';
        this.results.replaceChildren();
        const welcome = document.createElement('div');
        welcome.className = 'iarf-network-search__welcome iarf-network-search__welcome--sources';
        const alert = document.createElement('div');
        alert.className = 'iarf-network-search__selection-alert';
        alert.textContent = __(
            'Choose at least one source, or select all, before searching.',
            'iarf-network',
        );
        alert.hidden = this.selectedProviders.size > 0;
        welcome.append(alert);

        const tiles = document.createElement('div');
        tiles.className = 'iarf-network-search__source-grid';
        tiles.setAttribute('role', 'group');
        tiles.setAttribute('aria-label', __('Available search sources', 'iarf-network'));
        if (this.providers.length) {
            for (const provider of this.providers) tiles.append(this.createSourceTile(provider));
        } else {
            tiles.classList.add('is-loading');
            for (let index = 0; index < 4; index += 1) {
                const skeleton = document.createElement('span');
                skeleton.className = 'iarf-network-search__source-tile-skeleton';
                skeleton.setAttribute('aria-hidden', 'true');
                tiles.append(skeleton);
            }
        }
        welcome.append(tiles);

        const tip = document.createElement('div');
        tip.className = 'iarf-network-search__search-tip';
        const tipLabel = document.createElement('strong');
        tipLabel.textContent = __('Search tip', 'iarf-network');
        /* translators: example search phrase shown next to the quoting tip. */
        const phraseExampleText = __('"religious freedom"', 'iarf-network');
        /* translators: example search term that excludes a word. */
        const excludeExampleText = __('-archive', 'iarf-network');
        /* translators: 1: example search phrase in quotation marks, 2: example search term to exclude. */
        const tipSentence = __(
            'Use quotes for an exact phrase %1$s or exclude a word with %2$s',
            'iarf-network',
        );
        const phraseExample = document.createElement('code');
        phraseExample.textContent = phraseExampleText;
        const excludeExample = document.createElement('code');
        excludeExample.textContent = excludeExampleText;
        tip.append(tipLabel);
        for (const part of tipSentence.split(/(%1\$s|%2\$s)/)) {
            if (part === '%1$s') {
                tip.append(phraseExample);
            } else if (part === '%2$s') {
                tip.append(excludeExample);
            } else if (part.trim()) {
                // Keep text runs as spans: the tip's layout spaces them by CSS gap.
                const fragment = document.createElement('span');
                fragment.textContent = part;
                tip.append(fragment);
            }
        }
        welcome.append(tip);

        this.results.append(welcome);
        this.updateFilterSummary();
        this.announce(
            this.providers.length
                ? __('Search is ready.', 'iarf-network')
                : __('Loading search sources.', 'iarf-network'),
        );
    }

    private renderPrompt(message: string) {
        this.status.textContent = '';
        this.results.replaceChildren();
        const prompt = document.createElement('div');
        prompt.className = 'iarf-network-search__prompt';
        prompt.textContent = message;
        this.results.append(prompt);
        this.announce(message);
    }

    private renderLoading() {
        this.status.textContent = __('Searching…', 'iarf-network');
        this.results.replaceChildren();
        const list = document.createElement('div');
        list.className = 'iarf-network-search__skeleton-list';
        list.setAttribute('aria-hidden', 'true');
        for (let index = 0; index < 4; index += 1) {
            const row = document.createElement('span');
            row.className = 'iarf-network-search__result-skeleton';
            list.append(row);
        }
        this.results.append(list);
        this.announce(__('Searching.', 'iarf-network'));
    }

    private renderSearchResponse(response: SearchResponse, term: string) {
        const results = Array.isArray(response.results) ? response.results : [];
        const failedProviders = (response.meta.provider_status || []).filter(
            (provider) => provider.status === 'unavailable',
        ).length;
        const totalLabel = sprintf(
            /* translators: %d: number of search results. */
            _n('%d result', '%d results', results.length, 'iarf-network'),
            results.length,
        );
        this.status.textContent =
            failedProviders > 0
                ? sprintf(
                      /* translators: 1: result count summary, 2: number of unavailable sources. */
                      _n(
                          '%1$s · %2$d source is temporarily unavailable',
                          '%1$s · %2$d sources are temporarily unavailable',
                          failedProviders,
                          'iarf-network',
                      ),
                      totalLabel,
                      failedProviders,
                  )
                : sprintf(
                      /* translators: 1: result count summary, 2: number of searched sources. */
                      _n(
                          '%1$s · ranked across %2$d source',
                          '%1$s · ranked across %2$d sources',
                          this.selectedProviders.size,
                          'iarf-network',
                      ),
                      totalLabel,
                      this.selectedProviders.size,
                  );
        this.results.replaceChildren();

        if (!results.length) {
            const empty = document.createElement('div');
            empty.className = 'iarf-network-search__empty';
            const heading = document.createElement('h3');
            heading.textContent = sprintf(
                /* translators: %s: search term. */
                __('No results for “%s”', 'iarf-network'),
                term,
            );
            const detail = document.createElement('p');
            detail.textContent = __(
                'Try a broader term, remove an exclusion, or turn on another source.',
                'iarf-network',
            );
            empty.append(heading, detail);
            this.results.append(empty);
            this.announce(
                sprintf(
                    /* translators: %s: search term. */
                    __('No results found for %s.', 'iarf-network'),
                    term,
                ),
            );
            return;
        }

        const list = document.createElement('ol');
        list.className = 'iarf-network-search__result-list';
        for (const result of results) {
            const item = this.createResult(result, term);
            if (item) list.append(item);
        }
        this.results.append(list);
        const more = document.createElement('div');
        more.className = 'iarf-network-search__more';
        for (const provider of response.meta.provider_status || []) {
            if (!provider.has_more || (this.providerPages.get(provider.key) || 1) >= 10) continue;
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.searchMore = provider.key;
            // A source still loading keeps its state when another source's results are drawn.
            const loading = this.moreRequests.has(provider.key);
            button.disabled = loading;
            button.textContent = loading
                ? __('Loading more…', 'iarf-network')
                : sprintf(
                      __('More from %s', 'iarf-network'),
                      this.providers.find((entry) => entry.key === provider.key)?.label ||
                          provider.key,
                  );
            button.addEventListener('click', () => void this.loadMore(provider.key, term, button));
            more.append(button);
        }
        if (more.childElementCount) this.results.append(more);
        if (
            (response.meta.provider_status || []).some(
                (provider) =>
                    provider.limited ||
                    (provider.has_more && (this.providerPages.get(provider.key) || 1) >= 10),
            )
        ) {
            const note = document.createElement('p');
            note.className = 'iarf-network-search__limit-note';
            note.textContent = __(
                'Search is limited in some sources. Narrow your search to find a specific item.',
                'iarf-network',
            );
            this.results.append(note);
        }
        this.announce(
            sprintf(
                /* translators: %d: number of search results. */
                _n(
                    '%d search result found.',
                    '%d search results found.',
                    results.length,
                    'iarf-network',
                ),
                results.length,
            ),
        );
    }

    private async loadMore(key: string, term: string, button: HTMLButtonElement) {
        if (!this.response || term !== this.input.value.trim()) return;
        const page = (this.providerPages.get(key) || 1) + 1;
        // Each source has its own request, so a click on one "More from" never cancels another.
        this.moreRequests.get(key)?.abort();
        const controller = new AbortController();
        this.moreRequests.set(key, controller);
        button.disabled = true;
        button.textContent = __('Loading more…', 'iarf-network');
        try {
            const next = await this.fetchResponse(term, [key], controller.signal, page);
            if (
                !this.openState ||
                this.moreRequests.get(key) !== controller ||
                term !== this.input.value.trim() ||
                !this.response
            )
                return;
            if (
                next.meta.provider_status.some(
                    (provider) => provider.key === key && provider.status === 'unavailable',
                )
            )
                throw new SearchFailure('source');
            const fingerprint = (result: SearchResult) =>
                [
                    result.provider,
                    result.resource_id,
                    result.url.replace(/\/+$/, '').toLowerCase(),
                    toPlainText(result.title)
                        .normalize('NFKD')
                        .replace(/\p{M}/gu, '')
                        .toLowerCase()
                        .replace(/\s+/g, ' ')
                        .trim(),
                ].join('|');
            const oldIds = new Set(this.response.results.map(fingerprint));
            const added = next.results.filter((result) => !oldIds.has(fingerprint(result)));
            this.providerPages.set(key, page);
            this.moreRequests.delete(key);
            this.response = {
                ...this.response,
                results: [...this.response.results, ...added],
                meta: {
                    ...this.response.meta,
                    provider_status: this.response.meta.provider_status.map((provider) =>
                        provider.key === key
                            ? next.meta.provider_status.find((status) => status.key === key) ||
                              provider
                            : provider,
                    ),
                },
            };
            this.renderSearchResponse(this.response, term);
            if (added[0])
                this.results
                    .querySelector<HTMLElement>(
                        `[data-search-result-id="${CSS.escape(added[0].id)}"] a`,
                    )
                    ?.focus();
        } catch (error) {
            if (this.moreRequests.get(key) !== controller) return;
            this.moreRequests.delete(key);
            // The button may have been drawn again while the request was on its way.
            const current =
                this.results.querySelector<HTMLButtonElement>(
                    `[data-search-more="${CSS.escape(key)}"]`,
                ) || button;
            current.disabled = false;
            current.textContent = __('Retry loading more', 'iarf-network');
            this.status.textContent = failureMessage(error);
            this.announce(this.status.textContent);
        }
    }

    private createResult(result: SearchResult, term: string): HTMLLIElement | null {
        const url = safeUrl(result.url);
        if (!url) return null;
        const item = document.createElement('li');
        item.dataset.searchResultId = result.id;
        const link = document.createElement('a');
        link.className = 'iarf-network-search__result';
        link.href = url;

        const media = document.createElement('span');
        media.className = `iarf-network-search__media is-${result.image_shape || 'square'}`;
        const imageUrl = result.image ? safeUrl(result.image) : '';
        if (imageUrl) {
            const image = document.createElement('img');
            image.src = imageUrl;
            image.alt = result.image_alt || '';
            image.loading = 'lazy';
            image.decoding = 'async';
            if (result.image_srcset) image.srcset = result.image_srcset;
            image.sizes = '(max-width: 640px) 62px, 76px';
            if (result.image_width > 0) image.width = result.image_width;
            if (result.image_height > 0) image.height = result.image_height;
            image.addEventListener('error', () => {
                image.remove();
                media.classList.add('is-placeholder');
                media.textContent = providerInitials(result.provider_label);
            });
            media.append(image);
        } else {
            media.classList.add('is-placeholder');
            media.textContent = providerInitials(result.provider_label);
        }

        const content = document.createElement('span');
        content.className = 'iarf-network-search__result-content';
        const top = document.createElement('span');
        top.className = 'iarf-network-search__result-top';
        const provider = document.createElement('span');
        provider.className = 'iarf-network-search__provider';
        provider.textContent = result.provider_label;
        top.append(provider);
        for (const badgeText of (result.badges || []).slice(0, 2)) {
            if (!badgeText || badgeText.toLowerCase() === result.provider_label.toLowerCase())
                continue;
            const badge = document.createElement('span');
            badge.className = 'iarf-network-search__badge';
            badge.textContent = badgeText;
            top.append(badge);
        }
        const title = document.createElement('strong');
        title.className = 'iarf-network-search__result-title';
        appendHighlightedText(title, result.title, term);
        content.append(top, title);
        if (result.excerpt) {
            const excerpt = document.createElement('span');
            excerpt.className = 'iarf-network-search__result-excerpt';
            appendHighlightedText(excerpt, result.excerpt, term);
            content.append(excerpt);
        }
        if (result.meta) {
            const meta = document.createElement('span');
            meta.className = 'iarf-network-search__result-meta';
            meta.textContent = result.meta;
            content.append(meta);
        }

        const arrow = document.createElement('span');
        arrow.className = 'iarf-network-search__result-arrow';
        arrow.innerHTML = arrowIcon;
        arrow.setAttribute('aria-hidden', 'true');
        link.append(media, content, arrow);
        link.addEventListener('click', (event) => this.handleResultNavigation(event, url));
        item.append(link);
        return item;
    }

    private handleResultNavigation(event: MouseEvent, targetUrl: string) {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0)
            return;
        const url = new URL(targetUrl);
        const rawAppRoot = String(getSearchSettings().app_root || '/network');
        const appRoot =
            new URL(rawAppRoot, window.location.origin).pathname.replace(/\/+$/, '') || '/';
        const appMounted = Boolean(
            document.getElementById('iarf-network-app-root') ||
            document.querySelector('[data-iarf-mount="app"][data-iarf-app="network"]'),
        );
        if (
            url.origin === window.location.origin &&
            (url.pathname === appRoot || url.pathname.startsWith(`${appRoot}/`)) &&
            appMounted
        ) {
            event.preventDefault();
            this.close();
            window.dispatchEvent(
                new CustomEvent('iarf-app-navigate', {
                    detail: { path: `${url.pathname}${url.search}${url.hash}` },
                }),
            );
        }
    }

    private renderError(failure: unknown) {
        const message = failureMessage(failure);
        this.status.textContent = __('Search unavailable', 'iarf-network');
        this.results.replaceChildren();
        const error = document.createElement('div');
        error.className = 'iarf-network-search__error';
        const heading = document.createElement('h3');
        heading.textContent = __('We could not complete this search', 'iarf-network');
        const detail = document.createElement('p');
        detail.textContent = message;
        const action = document.createElement('button');
        action.type = 'button';
        if (failure instanceof SearchFailure && failure.kind === 'session') {
            action.textContent = __('Reload', 'iarf-network');
            action.addEventListener('click', () => window.location.reload());
        } else {
            action.textContent = __('Try again', 'iarf-network');
            action.addEventListener('click', () => {
                if (this.sourcesState === 'ready') this.queueSearch(true);
                else void this.loadSources();
            });
        }
        error.append(heading, detail, action);
        this.results.append(error);
        this.announce(
            sprintf(
                /* translators: %s: error message. */
                __('Search unavailable. %s', 'iarf-network'),
                message,
            ),
        );
    }

    private trapFocus(event: KeyboardEvent) {
        const focusable = [
            ...this.dialog.querySelectorAll<HTMLElement>(
                'a[href], button:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])',
            ),
        ].filter((element) => !element.hidden && element.getClientRects().length > 0);
        if (!focusable.length) {
            event.preventDefault();
            this.dialog.focus();
            return;
        }
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }

    private setBackgroundInert(enabled: boolean) {
        if (enabled) {
            this.inertState = [];
            for (const child of [...document.body.children]) {
                if (!(child instanceof HTMLElement) || child === this.root) continue;
                if (['SCRIPT', 'STYLE', 'LINK'].includes(child.tagName)) continue;
                this.inertState.push({
                    element: child,
                    inert: child.inert,
                    ariaHidden: child.getAttribute('aria-hidden'),
                });
                child.inert = true;
                child.setAttribute('aria-hidden', 'true');
            }
            return;
        }

        for (const state of this.inertState) {
            if (!state.element.isConnected) continue;
            state.element.inert = state.inert;
            if (state.ariaHidden === null) state.element.removeAttribute('aria-hidden');
            else state.element.setAttribute('aria-hidden', state.ariaHidden);
        }
        this.inertState = [];
    }

    /** Follows the first result link as a click would; false when there is none. */
    private openFirstResult(): boolean {
        const link = this.results.querySelector<HTMLAnchorElement>(
            'a.iarf-network-search__result[href]',
        );
        if (!link) return false;
        link.click();
        return true;
    }

    private abortSearch() {
        this.searchAbort?.abort();
        this.searchAbort = null;
        // A search that was replaced or closed must not open its first result later.
        this.openFirstWhenReady = false;
        for (const request of this.moreRequests.values()) request.abort();
        this.moreRequests.clear();
    }

    private abortRequests() {
        this.metadataAbort?.abort();
        this.metadataAbort = null;
        this.abortSearch();
    }

    private announce(message: string) {
        this.announcer.textContent = '';
        window.requestAnimationFrame(() => {
            this.announcer.textContent = message;
        });
    }

    private required<T extends Element>(selector: string): T {
        const element = this.root.querySelector<T>(selector);
        if (!element) throw new Error(`Search dialog is missing ${selector}.`);
        return element;
    }
}

let dialog: NetworkSearchDialog | null = null;

export const openSearchDialog = async (options: SearchOpenOptions = {}) => {
    if (!dialog) dialog = new NetworkSearchDialog();
    await dialog.open(options);
};

export const closeSearchDialog = () => {
    dialog?.close();
};

/** While the dialog is open, a shortcut only moves the cursor to the field. Returns false when it is closed. */
export const focusOpenSearchDialog = (): boolean => {
    if (!dialog?.isOpen()) return false;
    dialog.focusField();
    return true;
};
