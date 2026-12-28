import type { CourseSyllabusFormItem } from '../courseWizardTypes';
import { displayLocale } from '@/shared/i18n/locale';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

const LOCAL_DATE_TIME = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/;

/**
 * A form start time ("2026-11-21T17:00", already in the course's time zone) as
 * "Sat 21 Nov, 17:00". Formatted in UTC so the reader's own zone never shifts it.
 */
export function formatWhen(local: string | null | undefined, locale?: string): string | null {
    const match = LOCAL_DATE_TIME.exec(String(local || ''));
    if (!match) return null;
    const [year, month, day, hour, minute] = match.slice(1).map(Number);
    return new Intl.DateTimeFormat(locale || displayLocale(), {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, day, hour, minute)));
}

export interface UnitFactsInput {
    item: CourseSyllabusFormItem;
    /** Whether units of this course carry dates (not a self-paced course). */
    dated: boolean;
    textCount: number;
    hasRecording: boolean;
    locale?: string;
}

/**
 * The one line under a unit's title in the outline: when it meets, its time
 * slots, texts, materials and recording, in that order, only what is there.
 */
export function unitFacts({ item, dated, textCount, hasRecording, locale }: UnitFactsInput) {
    const facts: string[] = [];
    const slots = item.is_repeated ? (item.occurrences ?? []) : [];
    if (item.is_repeated) {
        const first = slots
            .map((slot) => slot.start_time || '')
            .filter(Boolean)
            .sort()[0];
        const when = formatWhen(first, locale);
        if (when) facts.push(when);
        else if (dated) facts.push(__('date to be announced', 'iarf-network'));
        facts.push(
            sprintf(
                _n('%d time slot', '%d time slots', slots.length, 'iarf-network'),
                slots.length,
            ),
        );
    } else {
        const when = formatWhen(item.start_time, locale);
        if (when) facts.push(when);
        else if (dated) facts.push(__('date to be announced', 'iarf-network'));
    }
    if (textCount > 0)
        facts.push(sprintf(_n('%d text', '%d texts', textCount, 'iarf-network'), textCount));
    const materials = item.attachments?.length ?? 0;
    if (materials > 0)
        facts.push(
            sprintf(_n('%d material', '%d materials', materials, 'iarf-network'), materials),
        );
    if (hasRecording) facts.push('recording');
    return facts;
}

/** The first words of a rich description, as plain text, for a one-line summary. */
export function textExcerpt(html: string, max = 90): string {
    if (!html.trim()) return '';
    const text =
        typeof DOMParser === 'undefined'
            ? html.replace(/<[^>]*>/g, ' ')
            : (new DOMParser().parseFromString(html, 'text/html').body.textContent ?? '');
    const flat = text.replace(/\s+/g, ' ').trim();
    return flat.length > max ? `${flat.slice(0, max - 1).trimEnd()}…` : flat;
}
