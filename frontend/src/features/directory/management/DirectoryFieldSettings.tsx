import { Button, Heading, TextField } from '@/shared/components/ui';
import type { ProfileManagementState } from '../fields/catalogue';
import {
    directoryIcons,
    directoryIconLabels,
    type DirectoryAdminState,
    type DirectoryComposition,
    type DirectoryIcon,
} from '@/shared/members/directoryModels';
import { moveDirectoryEntry as move } from '../directory/ordering';
import { __, sprintf } from '@/shared/i18n/wordpress';
const control = 'block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm';
const eligibilityHints: Record<string, string> = {
    field_unbound: 'Save this field in Profile fields first.',
    field_disabled: 'This field is disabled.',
    field_archived: 'This field is archived.',
    visibility_restricted: 'This field is private.',
    member_type_restricted: 'This field is restricted to selected member types.',
    field_type_unsupported: 'This field type is not supported in the directory.',
    field_projection_unsupported: 'This field is unavailable for directory display.',
};
interface Props {
    management: ProfileManagementState;
    eligibility: DirectoryAdminState['eligibility'];
    draft: DirectoryComposition;
    change: (patch: Partial<DirectoryComposition>) => void;
}
export default function DirectoryFieldSettings({ management, eligibility, draft, change }: Props) {
    const fields = Object.values(management.catalogue.fields);
    const eligibleFields = fields.filter((field) => !field.field_key.startsWith('buddypress.'));
    const fieldName = (key: string) =>
        management.catalogue.fields[key]?.name || __('Unavailable field', 'iarf-network');
    return (
        <>
            <section className="rounded-xl border border-gray-200 bg-white p-4">
                <Heading as="h3" size="card">
                    {__('Filters', 'iarf-network')}
                </Heading>
                <p className="my-2 text-sm text-gray-600">
                    {__(
                        'Choose fields with a finite list of answers. Private, restricted and multiple-choice fields cannot be filters in this version. Save an unbound field in Profile fields before selecting it here.',
                        'iarf-network',
                    )}
                </p>
                <div className="space-y-2">
                    {fields.map((field) => {
                        const eligible = eligibility.find(
                            (entry) => entry.field_key === field.field_key,
                        );
                        const selected = draft.filters.some(
                            (entry) => entry.field_key === field.field_key,
                        );
                        return (
                            <label key={field.field_key} className="flex items-start gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="mt-1"
                                    aria-label={sprintf(
                                        __('Directory filter: %1$s', 'iarf-network'),
                                        field.name,
                                    )}
                                    checked={selected}
                                    disabled={!selected && !eligible?.filter}
                                    onChange={(event) =>
                                        change({
                                            filters: event.target.checked
                                                ? [
                                                      ...draft.filters,
                                                      { field_key: field.field_key, label: '' },
                                                  ]
                                                : draft.filters.filter(
                                                      (entry) =>
                                                          entry.field_key !== field.field_key,
                                                  ),
                                        })
                                    }
                                />
                                <span>
                                    {field.name}
                                    {!eligible?.filter && (
                                        <span className="ml-2 text-xs text-gray-500">
                                            {(eligible?.reason &&
                                                eligibilityHints[eligible.reason]) ||
                                                __(
                                                    'This field needs a supported list of answers.',
                                                    'iarf-network',
                                                )}
                                        </span>
                                    )}
                                </span>
                            </label>
                        );
                    })}
                </div>
                <div className="mt-4 space-y-2">
                    {draft.filters.map((entry, index) => (
                        <div
                            key={entry.field_key}
                            className="flex flex-wrap items-center gap-2 rounded-lg bg-gray-50 p-2"
                        >
                            <TextField
                                aria-label={sprintf(
                                    __('Filter label: %1$s', 'iarf-network'),
                                    fieldName(entry.field_key),
                                )}
                                placeholder={
                                    management.catalogue.fields[entry.field_key]?.name ||
                                    entry.field_key
                                }
                                value={entry.label}
                                maxLength={200}
                                onChange={(event) =>
                                    change({
                                        filters: draft.filters.map((value) =>
                                            value.field_key === entry.field_key
                                                ? { ...value, label: event.target.value }
                                                : value,
                                        ),
                                    })
                                }
                            />
                            <Button
                                size="sm"
                                aria-label={sprintf(
                                    __('Move filter %1$s up', 'iarf-network'),
                                    fieldName(entry.field_key),
                                )}
                                disabled={index === 0}
                                onClick={() => change({ filters: move(draft.filters, index, -1) })}
                            >
                                {__('Up', 'iarf-network')}
                            </Button>
                            <Button
                                size="sm"
                                aria-label={sprintf(
                                    __('Move filter %1$s down', 'iarf-network'),
                                    fieldName(entry.field_key),
                                )}
                                disabled={index === draft.filters.length - 1}
                                onClick={() => change({ filters: move(draft.filters, index, 1) })}
                            >
                                {__('Down', 'iarf-network')}
                            </Button>
                        </div>
                    ))}
                </div>
            </section>
            <section className="rounded-xl border border-gray-200 bg-white p-4">
                <Heading as="h3" size="card">
                    {__('Card and list details', 'iarf-network')}
                </Heading>
                <p className="my-2 text-sm text-gray-600">
                    {__('Values remain subject to each member’s profile privacy.', 'iarf-network')}
                </p>
                <div className="space-y-2">
                    {fields.map((field) => {
                        const eligible = eligibility.find(
                            (entry) => entry.field_key === field.field_key,
                        );
                        const selected = draft.details.some(
                            (entry) => entry.field_key === field.field_key,
                        );
                        return (
                            <label
                                key={field.field_key}
                                className="flex items-center gap-2 text-sm"
                            >
                                <input
                                    type="checkbox"
                                    aria-label={sprintf(
                                        __('Directory detail: %1$s', 'iarf-network'),
                                        field.name,
                                    )}
                                    checked={selected}
                                    disabled={!selected && !eligible?.detail}
                                    onChange={(event) =>
                                        change({
                                            details: event.target.checked
                                                ? [
                                                      ...draft.details,
                                                      {
                                                          field_key: field.field_key,
                                                          label: '',
                                                          icon: 'tag',
                                                      },
                                                  ]
                                                : draft.details.filter(
                                                      (entry) =>
                                                          entry.field_key !== field.field_key,
                                                  ),
                                        })
                                    }
                                />
                                {field.name}
                            </label>
                        );
                    })}
                </div>
                <div className="mt-4 space-y-2">
                    {draft.details.map((entry, index) => (
                        <div
                            key={entry.field_key}
                            className="flex flex-wrap items-center gap-2 rounded-lg bg-gray-50 p-2"
                        >
                            <TextField
                                aria-label={sprintf(
                                    __('Detail label: %1$s', 'iarf-network'),
                                    fieldName(entry.field_key),
                                )}
                                placeholder={
                                    management.catalogue.fields[entry.field_key]?.name ||
                                    entry.field_key
                                }
                                maxLength={200}
                                value={entry.label}
                                onChange={(event) =>
                                    change({
                                        details: draft.details.map((value) =>
                                            value.field_key === entry.field_key
                                                ? { ...value, label: event.target.value }
                                                : value,
                                        ),
                                    })
                                }
                            />
                            <select
                                className="rounded border border-gray-300 p-2"
                                aria-label={sprintf(
                                    __('Detail icon: %1$s', 'iarf-network'),
                                    fieldName(entry.field_key),
                                )}
                                value={entry.icon}
                                onChange={(event) =>
                                    change({
                                        details: draft.details.map((value) =>
                                            value.field_key === entry.field_key
                                                ? {
                                                      ...value,
                                                      icon: event.target.value as DirectoryIcon,
                                                  }
                                                : value,
                                        ),
                                    })
                                }
                            >
                                {directoryIcons.map((icon) => (
                                    <option key={icon} value={icon}>
                                        {directoryIconLabels[icon]}
                                    </option>
                                ))}
                            </select>
                            <Button
                                size="sm"
                                aria-label={sprintf(
                                    __('Move detail %1$s up', 'iarf-network'),
                                    fieldName(entry.field_key),
                                )}
                                disabled={index === 0}
                                onClick={() => change({ details: move(draft.details, index, -1) })}
                            >
                                {__('Up', 'iarf-network')}
                            </Button>
                            <Button
                                size="sm"
                                aria-label={sprintf(
                                    __('Move detail %1$s down', 'iarf-network'),
                                    fieldName(entry.field_key),
                                )}
                                disabled={index === draft.details.length - 1}
                                onClick={() => change({ details: move(draft.details, index, 1) })}
                            >
                                {__('Down', 'iarf-network')}
                            </Button>
                        </div>
                    ))}
                </div>
                <label className="mt-4 block space-y-1 text-sm font-medium">
                    {__('Summary field', 'iarf-network')}
                    <select
                        className={control}
                        aria-label={__('Summary field', 'iarf-network')}
                        value={draft.summary_field || ''}
                        onChange={(event) => change({ summary_field: event.target.value || null })}
                    >
                        <option value="">{__('No summary', 'iarf-network')}</option>
                        {eligibleFields
                            .filter((field) =>
                                eligibility.some(
                                    (entry) => entry.field_key === field.field_key && entry.detail,
                                ),
                            )
                            .map((field) => (
                                <option key={field.field_key} value={field.field_key}>
                                    {field.name}
                                </option>
                            ))}
                    </select>
                </label>
            </section>
        </>
    );
}
