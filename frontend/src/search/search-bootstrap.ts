import type { SearchOpenOptions } from './types';
import { installChunkRecovery } from '@/shared/utils/chunkRecovery';

installChunkRecovery();

const BRIDGE_VERSION = '1.1.0';
const SEARCH_SHORTCUT_KEYS = new Set(['k']);
let dialogModulePromise: Promise<typeof import('./search-dialog')> | null = null;

const loadDialog = () => {
    if (!dialogModulePromise) {
        dialogModulePromise = import('./search-dialog').catch((error) => {
            // A transient chunk/network failure should not poison every later open
            // attempt for the remainder of the page session.
            dialogModulePromise = null;
            throw error;
        });
    }
    return dialogModulePromise;
};

const fallbackUrl = (trigger?: HTMLElement | null): string => {
    if (trigger instanceof HTMLAnchorElement && trigger.href) return trigger.href;
    return String(
        window.IARF_Search_Settings?.search_fallback_url ||
            window.IARF_Settings?.search_fallback_url ||
            '/?s=',
    );
};

const open = async (options: SearchOpenOptions = {}) => {
    const dialog = await loadDialog();
    await dialog.openSearchDialog(options);
};

const close = async () => {
    const dialog = await loadDialog();
    dialog.closeSearchDialog();
};

// A shortcut pressed inside the open dialog must not clear the search or change where focus returns.
const openFromShortcut = async (trigger: HTMLElement | null) => {
    const dialog = await loadDialog();
    if (dialog.focusOpenSearchDialog()) return;
    await dialog.openSearchDialog({ scope: 'global', trigger });
};

window.IARFNetworkSearch = { version: BRIDGE_VERSION, open, close };

const optionsFromTrigger = (trigger: HTMLElement): SearchOpenOptions => {
    const groupId = Number.parseInt(trigger.dataset.iarfSearchGroupId || '', 10);
    const scope =
        trigger.dataset.iarfSearchScope === 'group' && Number.isFinite(groupId) && groupId > 0
            ? 'group'
            : 'global';

    return {
        scope,
        groupId: scope === 'group' ? groupId : undefined,
        groupName: trigger.dataset.iarfSearchGroupName || '',
        groupSlug: trigger.dataset.iarfSearchGroupSlug || '',
        initialTerm: trigger.dataset.iarfSearchTerm || '',
        trigger,
    };
};

document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element)) return;
    const trigger = event.target.closest<HTMLElement>('[data-iarf-search-trigger]');
    if (!trigger) return;
    if (
        event instanceof MouseEvent &&
        (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey)
    ) {
        return;
    }

    event.preventDefault();
    void open(optionsFromTrigger(trigger)).catch(() => {
        window.location.assign(fallbackUrl(trigger));
    });
});

document.addEventListener('iarf-open-search', (event) => {
    const detail =
        event instanceof CustomEvent && event.detail && typeof event.detail === 'object'
            ? (event.detail as SearchOpenOptions)
            : {};
    void open(detail).catch(() => {
        window.location.assign(fallbackUrl(detail.trigger));
    });
});

document.addEventListener('keydown', (event) => {
    if (
        event.defaultPrevented ||
        event.altKey ||
        event.shiftKey ||
        !(event.ctrlKey || event.metaKey) ||
        !SEARCH_SHORTCUT_KEYS.has(event.key.toLowerCase())
    ) {
        return;
    }
    const target = event.target;
    if (
        target instanceof HTMLElement &&
        (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))
    ) {
        return;
    }

    event.preventDefault();
    const trigger = target instanceof HTMLElement ? target : null;
    void openFromShortcut(trigger).catch(() => {
        window.location.assign(fallbackUrl(trigger));
    });
});

window.dispatchEvent(
    new CustomEvent('iarf-network-search-ready', {
        detail: { version: BRIDGE_VERSION },
    }),
);
