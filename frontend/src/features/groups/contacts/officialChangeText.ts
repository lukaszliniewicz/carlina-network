import type { ContactOfficialChange, ContactOfficialField } from '@/api';
import { countryName } from '@/shared/i18n/countryNames';
import { formatList, languageName } from '@/shared/i18n/locale';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { changeChannel } from './changeLog';
import { formatLocalDateTime, formatMonth } from './contactDates';

function withLabel(value: string, label: unknown): string {
    if (typeof label !== 'string' || label.trim() === '') return value;
    return sprintf(
        /* translators: 1: a phone number or web address, 2: what it is, such as "Mobile" or "LinkedIn". */
        __('%1$s (%2$s)', 'iarf-network'),
        value,
        label.trim(),
    );
}

/** One value an official record held, in words, for the list of changes. */
export function officialValueText(field: ContactOfficialField, value: unknown): string {
    const none = __('None', 'iarf-network');
    if (value === null || value === undefined || value === '') return none;
    if (Array.isArray(value)) {
        if (value.length === 0) return none;
        if (field === 'languages')
            return formatList(value.map((code) => languageName(String(code), String(code))));
        return value
            .map((item) => {
                if (typeof item === 'string') return item;
                if (item && typeof item === 'object') {
                    const entry = item as Record<string, unknown>;
                    const main = String(entry.number ?? entry.url ?? entry.email ?? '');
                    return withLabel(main, entry.label);
                }
                return String(item);
            })
            .filter((text) => text !== '')
            .join(', ');
    }
    if (typeof value !== 'string') return String(value);
    if (field === 'country') return countryName(value);
    if (field === 'verified_month') return formatMonth(value);
    return value;
}

/** Who made a change, when, and how when it was not in the app. */
export function officialChangeByline(change: ContactOfficialChange): string {
    const name = change.by?.name || __('Someone who has left', 'iarf-network');
    const when = formatLocalDateTime(change.at);
    const line =
        change.role === 'steward'
            ? sprintf(
                  /* translators: 1: a person's name, 2: a date and time. */
                  __('Changed by %1$s, a steward, on %2$s', 'iarf-network'),
                  name,
                  when,
              )
            : sprintf(
                  /* translators: 1: a person's name, 2: a date and time. */
                  __('Changed by %1$s on %2$s', 'iarf-network'),
                  name,
                  when,
              );
    return change.via === 'app' ? line : `${line} · ${changeChannel(change.via)}`;
}

/** What became of a change since: undone, or an undo itself. */
export function officialChangeAfterword(change: ContactOfficialChange): string {
    if (change.undone)
        return sprintf(
            /* translators: 1: a person's name, 2: a date and time. */
            __('Undone by %1$s on %2$s.', 'iarf-network'),
            change.undone.by?.name || __('Someone who has left', 'iarf-network'),
            formatLocalDateTime(change.undone.at),
        );
    if (change.undo_of) return __('This put back an earlier change.', 'iarf-network');
    return '';
}
