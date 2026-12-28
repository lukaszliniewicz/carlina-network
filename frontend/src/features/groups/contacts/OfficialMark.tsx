import type { ContactOfficial, ContactRecord } from '@/api';
import { countryName } from '@/shared/i18n/countryNames';
import { formatList, languageName } from '@/shared/i18n/locale';
import { __ } from '@/shared/i18n/wordpress';
import { formatMonth } from './contactDates';
import { hintClass, labelClass, quietLinkClass } from './contactUi';
import { officialStatusText } from './officialText';

/** The badge, the scopes that brought the record in, and a link to the source for those who may open it. */
export function OfficialMark({ official }: { official: ContactOfficial }) {
    const linked = official.status === 'linked';
    return (
        <div className="space-y-0.5 pt-1">
            <p className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
                <span
                    className={
                        linked
                            ? 'inline-flex items-center rounded-full border border-primary/40 px-2.5 py-0.5 text-xs font-medium text-primary'
                            : 'inline-flex items-center rounded-full border border-gray-300 px-2.5 py-0.5 text-xs text-gray-600'
                    }
                >
                    {official.badge}
                </span>
                {linked && official.scopes.length > 0 && (
                    <span className="text-gray-600">{formatList(official.scopes)}</span>
                )}
                {linked && official.url && (
                    <a href={official.url} className={quietLinkClass}>
                        {__('Open the official record', 'iarf-network')}
                    </a>
                )}
            </p>
            <p className="text-xs leading-relaxed text-gray-500">{officialStatusText(official)}</p>
        </div>
    );
}

/** In the edit form: the contact details the official source owns, shown but not editable. */
export function OfficialDetails({ record, owned }: { record: ContactRecord; owned: string[] }) {
    const emails = [...record.emails].sort((a, b) => Number(b.is_primary) - Number(a.is_primary));
    const rows: Array<[string, string]> = [];
    if (owned.includes('emails'))
        rows.push([
            __('Email addresses', 'iarf-network'),
            emails.map((email) => email.email).join(', '),
        ]);
    if (owned.includes('phones'))
        rows.push([
            __('Phone numbers', 'iarf-network'),
            record.phones.map((phone) => phone.number).join(', '),
        ]);
    if (owned.includes('website')) rows.push([__('Website', 'iarf-network'), record.website]);
    if (owned.includes('web_profiles'))
        rows.push([
            __('Web profiles', 'iarf-network'),
            record.web_profiles.map((profile) => profile.url).join(', '),
        ]);
    if (owned.includes('country'))
        rows.push([
            __('Country', 'iarf-network'),
            record.country ? countryName(record.country) : '',
        ]);
    if (owned.includes('languages'))
        rows.push([
            __('Languages', 'iarf-network'),
            formatList(record.languages.map((code) => languageName(code, code))),
        ]);
    if (owned.includes('verified_month'))
        rows.push([__('Details last checked', 'iarf-network'), formatMonth(record.verified_month)]);
    return (
        <div className="space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3">
            <dl className="space-y-1.5 text-sm">
                {rows.map(([label, value]) => (
                    <div key={label} className="grid gap-x-3 sm:grid-cols-[10rem_1fr]">
                        <dt className={labelClass}>{label}</dt>
                        <dd className="break-words text-gray-800">
                            {value || __('None', 'iarf-network')}
                        </dd>
                    </div>
                ))}
            </dl>
            <p className={hintClass}>
                {__(
                    'These details come from the official record and are changed there. You can still add the group’s own location, notes and history.',
                    'iarf-network',
                )}
            </p>
        </div>
    );
}
