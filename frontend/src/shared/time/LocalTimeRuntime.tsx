import { useEffect } from 'react';
import { getBrowserTimezone, localTimeFromElement } from './localTimeElement';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';

const selector =
    'time.iarf-local-time[datetime][data-iarf-source-local][data-iarf-source-timezone]';

/** The date is always there: a bare time says nothing about the day to a reader in another zone. */
const formatInline = (instant: Date, viewerTimezone: string, sourceLocal: string): string => {
    const sourceYear = sourceLocal.match(/^\d{2}-\d{2}-(\d{4})/)?.[1];
    const viewedYear = new Intl.DateTimeFormat('en-CA', {
        timeZone: viewerTimezone,
        year: 'numeric',
    }).format(instant);

    return new Intl.DateTimeFormat(displayLocale(), {
        timeZone: viewerTimezone,
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        ...(sourceYear && viewedYear !== sourceYear ? { year: 'numeric' } : {}),
        hour: 'numeric',
        minute: '2-digit',
    }).format(instant);
};

const formatFull = (instant: Date, timezone: string): string =>
    new Intl.DateTimeFormat(displayLocale(), {
        timeZone: timezone,
        dateStyle: 'full',
        timeStyle: 'short',
    }).format(instant);

const localize = (element: HTMLTimeElement, viewerTimezone: string) => {
    if (element.closest('.ProseMirror')) return;
    const content = localTimeFromElement(element);
    if (!content) return;

    const instant = new Date(content.instant);
    const localFull = formatFull(instant, viewerTimezone);
    const originalFull = formatFull(instant, content.sourceTimezone);
    const inline = formatInline(instant, viewerTimezone, content.sourceLocal);
    const information =
        viewerTimezone === content.sourceTimezone
            ? sprintf(
                  /* translators: 1: date and time, 2: time zone name. */
                  __('%1$s (%2$s). This is already in your time zone.', 'iarf-network'),
                  localFull,
                  viewerTimezone,
              )
            : sprintf(
                  /* translators: 1: local date and time, 2: viewer time zone, 3: original date and time, 4: original time zone. */
                  __(
                      'Your time: %1$s (%2$s). Original: %3$s (%4$s). Converted automatically.',
                      'iarf-network',
                  ),
                  localFull,
                  viewerTimezone,
                  originalFull,
                  content.sourceTimezone,
              );

    element.textContent = inline;
    element.title = information;
    element.setAttribute('aria-label', information);
    element.setAttribute('tabindex', '0');
    element.setAttribute('data-iarf-time-info', information);
    element.setAttribute('data-iarf-viewer-timezone', viewerTimezone);
    element.setAttribute('data-iarf-time-localized', 'true');
};

const candidatesWithin = (node: Node): HTMLTimeElement[] => {
    if (!(node instanceof Element)) return [];
    const direct = node.matches(selector) ? [node as HTMLTimeElement] : [];
    return direct.concat(Array.from(node.querySelectorAll<HTMLTimeElement>(selector)));
};

/** The note that gives the original time and zone of a converted time. */
const createNote = (): HTMLElement => {
    const note = document.createElement('div');
    note.className = 'iarf-local-time-note';
    note.setAttribute('aria-hidden', 'true');
    note.hidden = true;
    // The runtime's own container carries the light and dark colours.
    (document.getElementById('iarf-mermaid-runtime') ?? document.body).appendChild(note);
    return note;
};

const convertedTimeOf = (target: EventTarget | null): HTMLTimeElement | null =>
    target instanceof Element
        ? target.closest<HTMLTimeElement>('time.iarf-local-time[data-iarf-time-localized]')
        : null;

export default function LocalTimeRuntime(): null {
    useEffect(() => {
        const viewerTimezone = getBrowserTimezone();
        document
            .querySelectorAll<HTMLTimeElement>(selector)
            .forEach((element) => localize(element, viewerTimezone));

        const observer = new MutationObserver((records) => {
            records.forEach((record) => {
                record.addedNodes.forEach((node) => {
                    candidatesWithin(node).forEach((element) => localize(element, viewerTimezone));
                });
            });
        });
        observer.observe(document.body, { childList: true, subtree: true });

        // Focus, a tap or Enter opens the note; it follows its time when the page moves.
        const note = createNote();
        let current: HTMLTimeElement | null = null;
        const place = () => {
            if (!current) return;
            const box = current.getBoundingClientRect();
            const rightmost = document.documentElement.clientWidth - note.offsetWidth - 8;
            note.style.left = `${window.scrollX + Math.max(8, Math.min(box.left, rightmost))}px`;
            note.style.top = `${window.scrollY + box.bottom + 6}px`;
        };
        const show = (element: HTMLTimeElement) => {
            current = element;
            note.textContent = element.getAttribute('data-iarf-time-info') || '';
            note.hidden = false;
            place();
        };
        const hide = () => {
            current = null;
            note.hidden = true;
        };
        const onFocusIn = (event: FocusEvent) => {
            const element = convertedTimeOf(event.target);
            if (element) show(element);
        };
        const onFocusOut = (event: FocusEvent) => {
            if (convertedTimeOf(event.target)) hide();
        };
        const onClick = (event: MouseEvent) => {
            const element = convertedTimeOf(event.target);
            if (element) show(element);
            else hide();
        };
        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') hide();
            else if (event.key === 'Enter') {
                const element = convertedTimeOf(event.target);
                if (element) show(element);
            }
        };
        document.addEventListener('focusin', onFocusIn);
        document.addEventListener('focusout', onFocusOut);
        document.addEventListener('click', onClick);
        document.addEventListener('keydown', onKeyDown);
        document.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);

        return () => {
            observer.disconnect();
            document.removeEventListener('focusin', onFocusIn);
            document.removeEventListener('focusout', onFocusOut);
            document.removeEventListener('click', onClick);
            document.removeEventListener('keydown', onKeyDown);
            document.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
            note.remove();
        };
    }, []);

    return null;
}
