import { useEffect } from 'react';
import { __ } from '@/shared/i18n/wordpress';

const copyButtonClass = 'iarf-code-block-copy';
const runtimeButtonAttribute = 'data-iarf-code-copy-runtime';
const copyCandidateSelector = '.iarf-network pre > code';
const relevantRootSelector = '.iarf-network';
const excludedAncestorSelector =
    '.ProseMirror, figure, .iarf-mermaid, .iarf-mermaid-source, .iarf-mermaid-stage, .iarf-mermaid-rendered, .iarf-mermaid-editor-preview';

const isCopyCandidate = (
    code: HTMLElement,
): code is HTMLElement & { parentElement: HTMLPreElement } => {
    const pre = code.parentElement;
    if (!pre || pre.tagName !== 'PRE' || pre.firstElementChild !== code) return false;
    if (pre.closest(excludedAncestorSelector)) {
        return false;
    }
    return !pre.querySelector(`:scope > .${copyButtonClass}`);
};

const fallbackCopy = (text: string): boolean => {
    try {
        const textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.setAttribute('readonly', '');
        textarea.style.position = 'fixed';
        textarea.style.opacity = '0';
        document.body.appendChild(textarea);
        textarea.select();
        const copied = document.execCommand('copy');
        textarea.remove();
        return copied;
    } catch {
        return false;
    }
};

const copyText = async (text: string): Promise<boolean> => {
    if (navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch {
            // Fall through to the older document command when permissions reject
            // the async clipboard request.
        }
    }
    return fallbackCopy(text);
};

const setButtonFeedback = (button: HTMLButtonElement, copied: boolean) => {
    button.textContent = copied
        ? __('Copied', 'iarf-network')
        : __('Copy unavailable', 'iarf-network');
    button.setAttribute(
        'aria-label',
        copied
            ? __('Code copied', 'iarf-network')
            : __('Copy unavailable; select the code manually', 'iarf-network'),
    );
    window.setTimeout(() => {
        if (!button.isConnected) return;
        button.textContent = __('Copy code', 'iarf-network');
        button.setAttribute('aria-label', __('Copy code', 'iarf-network'));
    }, 1800);
};

const isRuntimeButton = (node: Node): node is HTMLButtonElement =>
    node instanceof HTMLButtonElement &&
    node.classList.contains(copyButtonClass) &&
    node.hasAttribute(runtimeButtonAttribute);

const isRuntimeButtonValid = (button: HTMLButtonElement): boolean => {
    const pre = button.parentElement;
    const code = pre?.firstElementChild;
    if (
        !(code instanceof HTMLElement) ||
        code.tagName !== 'CODE' ||
        !pre ||
        pre.tagName !== 'PRE' ||
        pre.firstElementChild !== code
    )
        return false;
    return Boolean(pre.closest(relevantRootSelector)) && !pre.closest(excludedAncestorSelector);
};

const addCopyButton = (code: HTMLElement) => {
    if (!isCopyCandidate(code)) return;
    const pre = code.parentElement;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = copyButtonClass;
    button.setAttribute(runtimeButtonAttribute, 'true');
    button.textContent = __('Copy code', 'iarf-network');
    button.setAttribute('aria-label', __('Copy code', 'iarf-network'));
    button.title = __('Copy code', 'iarf-network');
    button.addEventListener('click', () => {
        void copyText(code.textContent || '').then((copied) => setButtonFeedback(button, copied));
    });
    pre.appendChild(button);
};

const asElement = (node: Node): Element | null => {
    const element = node instanceof Element ? node : node.parentElement;
    if (!element?.isConnected || element === document.body) return null;
    return element;
};

const removeInvalidButtons = (root: Element) => {
    const buttons = [
        ...(root.matches(`.${copyButtonClass}`) ? [root] : []),
        ...Array.from(root.querySelectorAll<HTMLButtonElement>(`.${copyButtonClass}`)),
    ];
    buttons.forEach((button) => {
        const pre = button.parentElement;
        const code = pre?.firstElementChild;
        if (!(code instanceof HTMLElement) || !isCopyCandidateWithoutButton(code)) button.remove();
    });
};

const isCopyCandidateWithoutButton = (code: HTMLElement): boolean => {
    const pre = code.parentElement;
    if (code.tagName !== 'CODE' || !pre || pre.tagName !== 'PRE' || pre.firstElementChild !== code)
        return false;
    return Boolean(pre.closest(relevantRootSelector)) && !pre.closest(excludedAncestorSelector);
};

const processRoot = (root: Element) => {
    const relevantRoot = asElement(root);
    if (!relevantRoot) return;

    removeInvalidButtons(relevantRoot);
    if (!relevantRoot.closest(relevantRootSelector)) return;
    const candidates: HTMLElement[] = [
        ...(relevantRoot.matches(copyCandidateSelector) ? [relevantRoot as HTMLElement] : []),
        ...Array.from(relevantRoot.querySelectorAll<HTMLElement>(copyCandidateSelector)),
    ];
    candidates.forEach(addCopyButton);
};

const initialScan = () => {
    document.querySelectorAll<HTMLElement>(relevantRootSelector).forEach(processRoot);
};

export default function CodeBlockRuntime(): null {
    useEffect(() => {
        initialScan();

        const pendingRoots = new Set<Element>();
        let flushScheduled = false;

        const queueRoot = (node: Node) => {
            const root = asElement(node);
            if (!root) return false;
            const hasNetworkScope = Boolean(root.closest(relevantRootSelector));
            const hasRuntimeButton =
                root.matches(`.${copyButtonClass}`) ||
                Boolean(root.querySelector(`.${copyButtonClass}`));
            if (!hasNetworkScope && !hasRuntimeButton) return false;
            pendingRoots.add(root);
            return true;
        };

        const flush = () => {
            flushScheduled = false;
            const roots = Array.from(pendingRoots);
            pendingRoots.clear();

            // A parent and its newly-added child may both be reported in one
            // observer batch. Keep only the smallest set of relevant roots so each
            // affected subtree is inspected once.
            roots
                .filter((root) => !roots.some((other) => other !== root && other.contains(root)))
                .forEach(processRoot);
        };

        const scheduleFlush = () => {
            if (flushScheduled) return;
            flushScheduled = true;
            queueMicrotask(flush);
        };

        const observer = new MutationObserver((records) => {
            let hasRelevantMutation = false;
            records.forEach((record) => {
                const addedNodes = Array.from(record.addedNodes);
                const removedNodes = Array.from(record.removedNodes);
                const canIgnoreGeneratedButtons =
                    removedNodes.length === 0 &&
                    addedNodes.length > 0 &&
                    addedNodes.every(isRuntimeButton) &&
                    addedNodes.every((node) => isRuntimeButtonValid(node));

                if (canIgnoreGeneratedButtons) return;

                // The target is needed when a code child/button is removed from an
                // existing <pre>. Added and removed nodes cover newly-mounted or
                // moved content, including a runtime button moved out of the app.
                hasRelevantMutation = queueRoot(record.target) || hasRelevantMutation;
                addedNodes.forEach((node) => {
                    hasRelevantMutation = queueRoot(node) || hasRelevantMutation;
                });
                removedNodes.forEach((node) => {
                    hasRelevantMutation = queueRoot(node) || hasRelevantMutation;
                });
            });
            if (hasRelevantMutation) scheduleFlush();
        });
        observer.observe(document.body, { childList: true, subtree: true });
        return () => {
            observer.disconnect();
            pendingRoots.clear();
            document
                .querySelectorAll(`.${copyButtonClass}[${runtimeButtonAttribute}]`)
                .forEach((button) => button.remove());
        };
    }, []);

    return null;
}
