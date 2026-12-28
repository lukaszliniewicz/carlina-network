/* eslint-disable @eslint-react/no-array-index-key -- Editable value rows have no independent IDs; positional keys keep inputs mounted while their stored values are edited. */
import { Button, TextField } from '@/shared/components/ui';
import {
    directoryIcons,
    directoryIconLabels,
    type DirectoryIcon,
    type DirectoryValueRule,
} from '@/shared/members/directoryModels';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface Props {
    rules: DirectoryValueRule[];
    fields: { field_key: string; name: string }[];
    onChange: (rules: DirectoryValueRule[]) => void;
}

export default function DirectoryValueRulesEditor({ rules, fields, onChange }: Props) {
    const update = (key: string, patch: Partial<DirectoryValueRule>) =>
        onChange(rules.map((rule) => (rule.field_key === key ? { ...rule, ...patch } : rule)));
    const fieldName = (key: string) =>
        fields.find((field) => field.field_key === key)?.name || 'Unavailable field';
    return (
        <details className="rounded-xl border border-gray-200 bg-white p-4">
            <summary className="cursor-pointer font-semibold">
                {__('Historical values and badges', 'iarf-network')}
            </summary>
            <p className="my-3 text-sm text-gray-600">
                {__(
                    'Match exact stored answers. Labels change their presentation; excluded values are hidden from filters and details. Profile data is preserved.',
                    'iarf-network',
                )}
            </p>
            {rules.map((rule) => (
                <fieldset
                    key={rule.field_key}
                    className="mb-4 min-w-0 space-y-3 rounded-lg border border-gray-200 p-3"
                >
                    <legend className="px-1 font-medium">
                        {fields.find((field) => field.field_key === rule.field_key)?.name ??
                            rule.field_key}
                    </legend>
                    <div className="space-y-2">
                        {rule.excluded_values.map((value, index) => (
                            <div key={index} className="flex gap-2">
                                <TextField
                                    aria-label={sprintf(
                                        /* translators: %1$s is the answer, %2$s is the name of the field. */ __(
                                            'Excluded answer %1$s for %2$s',
                                            'iarf-network',
                                        ),
                                        index + 1,
                                        fieldName(rule.field_key),
                                    )}
                                    value={value}
                                    maxLength={200}
                                    onChange={(event) =>
                                        update(rule.field_key, {
                                            excluded_values: rule.excluded_values.map((entry, i) =>
                                                i === index ? event.target.value : entry,
                                            ),
                                        })
                                    }
                                />
                                <Button
                                    aria-label={sprintf(
                                        /* translators: %1$s is the answer, %2$s is the name of the field. */ __(
                                            'Remove excluded answer %1$s for %2$s',
                                            'iarf-network',
                                        ),
                                        index + 1,
                                        fieldName(rule.field_key),
                                    )}
                                    onClick={() =>
                                        update(rule.field_key, {
                                            excluded_values: rule.excluded_values.filter(
                                                (_, i) => i !== index,
                                            ),
                                        })
                                    }
                                >
                                    {__('Remove', 'iarf-network')}
                                </Button>
                            </div>
                        ))}
                        <Button
                            size="sm"
                            onClick={() =>
                                update(rule.field_key, {
                                    excluded_values: [...rule.excluded_values, ''],
                                })
                            }
                        >
                            {__('Exclude an answer', 'iarf-network')}
                        </Button>
                    </div>
                    <div className="space-y-2">
                        {rule.labels.map((entry, index) => (
                            <div key={index} className="grid gap-2 sm:grid-cols-[1fr_1fr_auto]">
                                <TextField
                                    aria-label={sprintf(
                                        /* translators: %1$s is the answer, %2$s is the name of the field. */ __(
                                            'Historical answer %1$s for %2$s',
                                            'iarf-network',
                                        ),
                                        index + 1,
                                        fieldName(rule.field_key),
                                    )}
                                    maxLength={200}
                                    value={entry.value}
                                    onChange={(event) =>
                                        update(rule.field_key, {
                                            labels: rule.labels.map((value, i) =>
                                                i === index
                                                    ? { ...value, value: event.target.value }
                                                    : value,
                                            ),
                                        })
                                    }
                                />
                                <TextField
                                    aria-label={sprintf(
                                        /* translators: %1$s is the label, %2$s is the name of the field. */ __(
                                            'Historical label %1$s for %2$s',
                                            'iarf-network',
                                        ),
                                        index + 1,
                                        fieldName(rule.field_key),
                                    )}
                                    placeholder={__('Display label', 'iarf-network')}
                                    maxLength={200}
                                    value={entry.label}
                                    onChange={(event) =>
                                        update(rule.field_key, {
                                            labels: rule.labels.map((value, i) =>
                                                i === index
                                                    ? { ...value, label: event.target.value }
                                                    : value,
                                            ),
                                        })
                                    }
                                />
                                <Button
                                    aria-label={sprintf(
                                        /* translators: %1$s is the label, %2$s is the name of the field. */ __(
                                            'Remove historical label %1$s for %2$s',
                                            'iarf-network',
                                        ),
                                        index + 1,
                                        fieldName(rule.field_key),
                                    )}
                                    onClick={() =>
                                        update(rule.field_key, {
                                            labels: rule.labels.filter((_, i) => i !== index),
                                        })
                                    }
                                >
                                    {__('Remove', 'iarf-network')}
                                </Button>
                            </div>
                        ))}
                        <Button
                            size="sm"
                            onClick={() =>
                                update(rule.field_key, {
                                    labels: [...rule.labels, { value: '', label: '' }],
                                })
                            }
                        >
                            {__('Label a historical answer', 'iarf-network')}
                        </Button>
                    </div>
                    <div className="space-y-2">
                        {rule.badges.map((entry, index) => (
                            <div
                                key={index}
                                className="grid gap-2 rounded-lg bg-gray-50 p-2 sm:grid-cols-2"
                            >
                                <label className="min-w-0 space-y-1 text-xs font-medium text-gray-600">
                                    {__('Badge answer', 'iarf-network')}
                                    <TextField
                                        aria-label={sprintf(
                                            /* translators: %1$s is the answer, %2$s is the name of the field. */ __(
                                                'Badge answer %1$s for %2$s',
                                                'iarf-network',
                                            ),
                                            index + 1,
                                            fieldName(rule.field_key),
                                        )}
                                        placeholder={__('Stored answer', 'iarf-network')}
                                        maxLength={200}
                                        value={entry.value}
                                        onChange={(event) =>
                                            update(rule.field_key, {
                                                badges: rule.badges.map((value, i) =>
                                                    i === index
                                                        ? { ...value, value: event.target.value }
                                                        : value,
                                                ),
                                            })
                                        }
                                    />
                                </label>
                                <label className="min-w-0 space-y-1 text-xs font-medium text-gray-600">
                                    {__('Badge identifier', 'iarf-network')}
                                    <TextField
                                        aria-label={sprintf(
                                            /* translators: %1$s is the badge identifier, %2$s is the name of the field. */ __(
                                                'Badge identifier %1$s for %2$s',
                                                'iarf-network',
                                            ),
                                            index + 1,
                                            fieldName(rule.field_key),
                                        )}
                                        placeholder={__('Badge identifier', 'iarf-network')}
                                        maxLength={64}
                                        value={entry.id}
                                        onChange={(event) =>
                                            update(rule.field_key, {
                                                badges: rule.badges.map((value, i) =>
                                                    i === index
                                                        ? { ...value, id: event.target.value }
                                                        : value,
                                                ),
                                            })
                                        }
                                    />
                                </label>
                                <label className="min-w-0 space-y-1 text-xs font-medium text-gray-600">
                                    {__('Badge label', 'iarf-network')}
                                    <TextField
                                        aria-label={sprintf(
                                            /* translators: %1$s is the label, %2$s is the name of the field. */ __(
                                                'Badge label %1$s for %2$s',
                                                'iarf-network',
                                            ),
                                            index + 1,
                                            fieldName(rule.field_key),
                                        )}
                                        placeholder={__('Badge label', 'iarf-network')}
                                        maxLength={200}
                                        value={entry.label}
                                        onChange={(event) =>
                                            update(rule.field_key, {
                                                badges: rule.badges.map((value, i) =>
                                                    i === index
                                                        ? { ...value, label: event.target.value }
                                                        : value,
                                                ),
                                            })
                                        }
                                    />
                                </label>
                                <label className="min-w-0 space-y-1 text-xs font-medium text-gray-600">
                                    {__('Badge icon', 'iarf-network')}
                                    <select
                                        aria-label={sprintf(
                                            /* translators: %1$s is the icon name, %2$s is the name of the field. */ __(
                                                'Badge icon %1$s for %2$s',
                                                'iarf-network',
                                            ),
                                            index + 1,
                                            fieldName(rule.field_key),
                                        )}
                                        className="min-w-0 rounded border border-gray-300 p-2"
                                        value={entry.icon}
                                        onChange={(event) =>
                                            update(rule.field_key, {
                                                badges: rule.badges.map((value, i) =>
                                                    i === index
                                                        ? {
                                                              ...value,
                                                              icon: event.target
                                                                  .value as DirectoryIcon,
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
                                </label>
                                <Button
                                    aria-label={sprintf(
                                        /* translators: %1$s is the badge, %2$s is the name of the field. */ __(
                                            'Remove badge %1$s for %2$s',
                                            'iarf-network',
                                        ),
                                        index + 1,
                                        fieldName(rule.field_key),
                                    )}
                                    size="sm"
                                    onClick={() =>
                                        update(rule.field_key, {
                                            badges: rule.badges.filter((_, i) => i !== index),
                                        })
                                    }
                                >
                                    {__('Remove badge', 'iarf-network')}
                                </Button>
                            </div>
                        ))}
                        <Button
                            size="sm"
                            onClick={() =>
                                update(rule.field_key, {
                                    badges: [
                                        ...rule.badges,
                                        { value: '', id: '', label: '', icon: 'tag' },
                                    ],
                                })
                            }
                        >
                            {__('Show an answer as a badge', 'iarf-network')}
                        </Button>
                    </div>
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() =>
                            onChange(rules.filter((entry) => entry.field_key !== rule.field_key))
                        }
                    >
                        {__('Remove rules for this field', 'iarf-network')}
                    </Button>
                </fieldset>
            ))}
            <label className="block space-y-1 text-sm font-medium">
                {__('Add compatibility rules for a field', 'iarf-network')}
                <select
                    className="block w-full rounded-lg border border-gray-300 p-2"
                    value=""
                    onChange={(event) => {
                        if (event.target.value)
                            onChange([
                                ...rules,
                                {
                                    field_key: event.target.value,
                                    excluded_values: [],
                                    labels: [],
                                    badges: [],
                                },
                            ]);
                    }}
                >
                    <option value="">{__('Choose a field', 'iarf-network')}</option>
                    {fields
                        .filter(
                            (field) => !rules.some((rule) => rule.field_key === field.field_key),
                        )
                        .map((field) => (
                            <option key={field.field_key} value={field.field_key}>
                                {field.name}
                            </option>
                        ))}
                </select>
            </label>
        </details>
    );
}
