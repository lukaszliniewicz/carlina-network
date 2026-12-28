import { Button, TextField } from '@/shared/components/ui';
import type { ProfilePolicy } from '../../fields/catalogue';
import type { FieldSectionProps } from './fieldDraft';
import { __, sprintf } from '@/shared/i18n/wordpress';

export interface EditableChoice {
    id: number;
    value: string;
    order: number;
    localId: string;
}

export default function NativeChoiceOptions({
    draft: { choices, policy },
    change,
    editable: canEditNative,
}: FieldSectionProps & { editable: boolean }) {
    const setChoices = (next: EditableChoice[]) => change(() => ({ choices: next }));
    const setPolicy = (next: (current: ProfilePolicy) => Partial<ProfilePolicy>) =>
        change((draft) => ({ policy: { ...draft.policy, ...next(draft.policy) } }));
    const retired = new Set(policy.retired_choices);
    const moveChoice = (index: number, direction: number) => {
        const next = [...choices];
        const other = index + direction;
        if (other < 0 || other >= next.length) return;
        [next[index], next[other]] = [next[other], next[index]];
        setChoices(next.map((choice, position) => ({ ...choice, order: position + 1 })));
    };
    return (
        <fieldset className="rounded-lg border border-gray-200 p-4 space-y-3">
            <legend className="px-1 text-sm font-semibold">{__('Choices', 'iarf-network')}</legend>
            <p className="text-xs text-gray-600">
                {__(
                    'Retire a choice to stop new selections while preserving existing profiles. Existing choice text is retained.',
                    'iarf-network',
                )}
            </p>
            {choices.map((choice, index) => (
                <div key={choice.localId} className="flex flex-wrap items-center gap-2">
                    <TextField
                        aria-label={sprintf(__('Choice %1$s', 'iarf-network'), index + 1)}
                        className="min-w-0"
                        shellClassName="flex-1 min-w-32"
                        value={choice.value}
                        required
                        maxLength={200}
                        disabled={choice.id > 0 || !canEditNative}
                        onChange={(e) => {
                            const value = e.target.value;
                            setChoices(
                                choices.map((current) =>
                                    current.localId === choice.localId
                                        ? { ...current, value }
                                        : current,
                                ),
                            );
                            setPolicy((current) => ({
                                choice_labels: current.choice_labels
                                    ?.map((entry) =>
                                        entry.value === choice.value ? { ...entry, value } : entry,
                                    )
                                    .filter((entry) => entry.value !== ''),
                            }));
                        }}
                    />
                    <label className="min-w-0 flex-1 space-y-1 text-xs text-gray-600">
                        {__('Display label', 'iarf-network')}
                        <TextField
                            aria-label={sprintf(
                                __('Display label for choice %1$s', 'iarf-network'),
                                index + 1,
                            )}
                            value={
                                policy.choice_labels?.find((entry) => entry.value === choice.value)
                                    ?.label ?? choice.value
                            }
                            disabled={!choice.value}
                            maxLength={200}
                            onChange={(event) =>
                                setPolicy((current) => ({
                                    choice_labels: (current.choice_labels ?? [])
                                        .filter((entry) => entry.value !== choice.value)
                                        .concat({ value: choice.value, label: event.target.value }),
                                }))
                            }
                        />
                    </label>
                    <Button
                        type="button"
                        variant="soft"
                        disabled={index === 0 || !canEditNative}
                        onClick={() => moveChoice(index, -1)}
                        aria-label={sprintf(__('Move choice %1$s up', 'iarf-network'), index + 1)}
                    >
                        ↑
                    </Button>
                    <Button
                        type="button"
                        variant="soft"
                        disabled={index === choices.length - 1 || !canEditNative}
                        onClick={() => moveChoice(index, 1)}
                        aria-label={sprintf(__('Move choice %1$s down', 'iarf-network'), index + 1)}
                    >
                        ↓
                    </Button>
                    {choice.id > 0 ? (
                        <label className="inline-flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={retired.has(choice.value)}
                                onChange={(e) =>
                                    setPolicy(() => ({
                                        retired_choices: e.target.checked
                                            ? [...policy.retired_choices, choice.value]
                                            : policy.retired_choices.filter(
                                                  (value) => value !== choice.value,
                                              ),
                                    }))
                                }
                            />
                            {__('Retired', 'iarf-network')}
                        </label>
                    ) : (
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => {
                                setChoices(
                                    choices.filter((current) => current.localId !== choice.localId),
                                );
                                setPolicy((current) => ({
                                    choice_labels: current.choice_labels?.filter(
                                        (entry) => entry.value !== choice.value,
                                    ),
                                }));
                            }}
                        >
                            {__('Remove', 'iarf-network')}
                        </Button>
                    )}
                </div>
            ))}
            <Button
                type="button"
                variant="soft"
                disabled={choices.length >= 1000 || !canEditNative}
                onClick={() =>
                    setChoices([
                        ...choices,
                        {
                            id: 0,
                            value: '',
                            order: choices.length + 1,
                            localId: crypto.randomUUID(),
                        },
                    ])
                }
            >
                {__('Add choice', 'iarf-network')}
            </Button>
        </fieldset>
    );
}
