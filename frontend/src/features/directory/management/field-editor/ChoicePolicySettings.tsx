/* eslint-disable @eslint-react/no-array-index-key -- Fixed-list rows have no separate IDs; positional identity keeps the focused input mounted while its stored value is edited. */
import { Button, TextField } from '@/shared/components/ui';
import type {
    CatalogueField,
    ProfilePolicy,
    RegistrationIntegrations,
} from '../../fields/catalogue';
import { __, sprintf } from '@/shared/i18n/wordpress';

const listNames: Record<string, string> = {
    'core.countries': 'Countries',
    'core.languages': 'Languages',
};

interface Props {
    field?: CatalogueField;
    kind: string;
    policy: ProfilePolicy;
    onChange: (policy: ProfilePolicy) => void;
    integrations: RegistrationIntegrations;
}

export default function ChoicePolicySettings({
    field,
    kind,
    policy,
    onChange,
    integrations,
}: Props) {
    const source = policy.choice_source;
    const choiceKind = ['text', 'single_choice', 'multi_choice'].includes(kind);
    const hasChoices = Boolean(
        source || field?.choices.length || ['single_choice', 'multi_choice'].includes(kind),
    );
    const presentation = policy.presentation ?? { widget: 'auto', width: 'full' };
    const selectClass =
        'min-h-11 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm';
    return (
        <fieldset className="space-y-5 rounded-lg border border-gray-200 p-4">
            <legend className="px-1 text-sm font-semibold">
                {__('Choices and presentation', 'iarf-network')}
            </legend>
            {choiceKind && !field?.wp_user_key && (
                <>
                    <label className="block space-y-2 text-sm font-medium">
                        {__('Choice source', 'iarf-network')}
                        <select
                            aria-label={__('Profile choice source', 'iarf-network')}
                            className={selectClass}
                            value={source?.kind ?? 'native'}
                            onChange={(event) => {
                                const value = event.target.value;
                                onChange({
                                    ...policy,
                                    choice_source:
                                        value === 'catalogue'
                                            ? {
                                                  kind: 'catalogue',
                                                  key:
                                                      Object.keys(integrations.choice_sources)[0] ??
                                                      'core.countries',
                                              }
                                            : value === 'fixed'
                                              ? { kind: 'fixed', options: [] }
                                              : null,
                                    choice_labels: [],
                                    presentation: { ...presentation, widget: 'auto' },
                                });
                            }}
                        >
                            <option value="native">
                                {__('Native field choices', 'iarf-network')}
                            </option>
                            <option value="catalogue">
                                {__('Reusable catalogue', 'iarf-network')}
                            </option>
                            <option value="fixed">{__('Custom list', 'iarf-network')}</option>
                        </select>
                    </label>
                    {source?.kind === 'catalogue' && (
                        <label className="block space-y-2 text-sm font-medium">
                            {__('Catalogue', 'iarf-network')}
                            <select
                                aria-label={__('Choice catalogue', 'iarf-network')}
                                className={selectClass}
                                value={source.key}
                                onChange={(event) =>
                                    onChange({
                                        ...policy,
                                        choice_source: {
                                            kind: 'catalogue',
                                            key: event.target.value,
                                        },
                                    })
                                }
                            >
                                {Object.keys(integrations.choice_sources).map((key) => (
                                    <option key={key} value={key}>
                                        {listNames[key] ?? key}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                    {source?.kind === 'fixed' && (
                        <div className="space-y-3">
                            <p className="text-xs leading-relaxed text-gray-600">
                                {__(
                                    'Stored values identify answers. Display labels can change without rewriting profiles.',
                                    'iarf-network',
                                )}
                            </p>
                            {source.options.map((option, index) => (
                                <div key={index} className="grid gap-2 sm:grid-cols-[1fr_1fr_auto]">
                                    <TextField
                                        aria-label={sprintf(
                                            __('Stored value %1$s', 'iarf-network'),
                                            index + 1,
                                        )}
                                        placeholder={__('Stored value', 'iarf-network')}
                                        value={option.value}
                                        maxLength={200}
                                        onChange={(event) =>
                                            onChange({
                                                ...policy,
                                                choice_source: {
                                                    kind: 'fixed',
                                                    options: source.options.map(
                                                        (entry, position) =>
                                                            position === index
                                                                ? {
                                                                      ...entry,
                                                                      value: event.target.value,
                                                                  }
                                                                : entry,
                                                    ),
                                                },
                                            })
                                        }
                                    />
                                    <TextField
                                        aria-label={sprintf(
                                            __('Choice label %1$s', 'iarf-network'),
                                            index + 1,
                                        )}
                                        placeholder={__('Display label', 'iarf-network')}
                                        value={option.label}
                                        maxLength={200}
                                        onChange={(event) =>
                                            onChange({
                                                ...policy,
                                                choice_source: {
                                                    kind: 'fixed',
                                                    options: source.options.map(
                                                        (entry, position) =>
                                                            position === index
                                                                ? {
                                                                      ...entry,
                                                                      label: event.target.value,
                                                                  }
                                                                : entry,
                                                    ),
                                                },
                                            })
                                        }
                                    />
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() =>
                                            onChange({
                                                ...policy,
                                                choice_source: {
                                                    kind: 'fixed',
                                                    options: source.options.filter(
                                                        (_, position) => position !== index,
                                                    ),
                                                },
                                            })
                                        }
                                    >
                                        {__('Remove', 'iarf-network')}
                                    </Button>
                                </div>
                            ))}
                            <Button
                                type="button"
                                disabled={source.options.length >= 1000}
                                onClick={() =>
                                    onChange({
                                        ...policy,
                                        choice_source: {
                                            kind: 'fixed',
                                            options: [...source.options, { value: '', label: '' }],
                                        },
                                    })
                                }
                            >
                                {__('Add option', 'iarf-network')}
                            </Button>
                        </div>
                    )}
                    <p className="text-xs leading-relaxed text-gray-600">
                        {__(
                            'This choice list also validates profile edits. Unchanged historical answers are preserved.',
                            'iarf-network',
                        )}
                    </p>
                </>
            )}
            <div className="grid gap-4 sm:grid-cols-2">
                <label className="block space-y-2 text-sm font-medium">
                    {__('Control style', 'iarf-network')}
                    <select
                        aria-label={__('Profile control style', 'iarf-network')}
                        className={selectClass}
                        value={presentation.widget}
                        onChange={(event) =>
                            onChange({
                                ...policy,
                                presentation: {
                                    ...presentation,
                                    widget: event.target.value as NonNullable<
                                        ProfilePolicy['presentation']
                                    >['widget'],
                                },
                            })
                        }
                    >
                        <option value="auto">{__('Automatic', 'iarf-network')}</option>
                        {hasChoices && (
                            <>
                                <option value="select">{__('Dropdown', 'iarf-network')}</option>
                                <option value="tiles">
                                    {__('Selection tiles', 'iarf-network')}
                                </option>
                                {kind !== 'multi_choice' && (
                                    <option value="searchable_select">
                                        {__('Searchable dropdown', 'iarf-network')}
                                    </option>
                                )}
                                {kind === 'multi_choice' && (
                                    <>
                                        <option value="checkboxes">
                                            {__('Checkbox list', 'iarf-network')}
                                        </option>
                                        <option value="chips">
                                            {__('Compact choices', 'iarf-network')}
                                        </option>
                                    </>
                                )}
                            </>
                        )}
                    </select>
                </label>
                <label className="block space-y-2 text-sm font-medium">
                    {__('Field width', 'iarf-network')}
                    <select
                        aria-label={__('Profile field width', 'iarf-network')}
                        className={selectClass}
                        value={presentation.width}
                        onChange={(event) =>
                            onChange({
                                ...policy,
                                presentation: {
                                    ...presentation,
                                    width: event.target.value as 'full' | 'half',
                                },
                            })
                        }
                    >
                        <option value="full">{__('Full width', 'iarf-network')}</option>
                        <option value="half">{__('Half width on desktop', 'iarf-network')}</option>
                    </select>
                </label>
            </div>
        </fieldset>
    );
}
