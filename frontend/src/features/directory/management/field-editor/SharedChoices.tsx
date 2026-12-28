import { Button } from '@/shared/components/ui';
import type { FieldSectionProps } from './fieldDraft';
import { __, sprintf } from '@/shared/i18n/wordpress';

interface Props extends FieldSectionProps {
    values: string[];
    isNew: boolean;
    editable: boolean;
}

/** A field that takes its answers from a shared list has too many to show one by one. */
export default function SharedChoices({ draft, change, values, isNew, editable }: Props) {
    const present = new Set(draft.choices.map(({ value }) => value));
    const missing = isNew ? [] : values.filter((value) => !present.has(value));
    return (
        <div className="rounded-lg bg-gray-50 p-4 text-sm text-gray-700">
            <p>
                {sprintf(
                    __(
                        'Members choose from the shared list below, which has %s answers. It grows with updates of this plugin.',
                        'iarf-network',
                    ),
                    values.length,
                )}
            </p>
            {missing.length > 0 && (
                <div className="mt-3 flex flex-wrap items-center gap-3">
                    <p>
                        {missing.length === 1
                            ? sprintf(
                                  __('This field does not offer %s yet.', 'iarf-network'),
                                  missing[0],
                              )
                            : sprintf(
                                  __('This field does not offer %s of them yet.', 'iarf-network'),
                                  missing.length,
                              )}
                    </p>
                    <Button
                        type="button"
                        variant="soft"
                        disabled={!editable}
                        onClick={() =>
                            change(({ choices }) => ({
                                choices: [
                                    ...choices,
                                    ...missing.map((value, index) => ({
                                        id: 0,
                                        value,
                                        order: choices.length + index + 1,
                                        localId: `shared-${value}`,
                                    })),
                                ],
                            }))
                        }
                    >
                        {missing.length === 1
                            ? __('Add it', 'iarf-network')
                            : __('Add them', 'iarf-network')}
                    </Button>
                </div>
            )}
        </div>
    );
}
