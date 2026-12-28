import Icon from '@/shared/components/Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';
import type { FieldControlProps } from './controlTypes';
import SearchableChoice from './SearchableChoice';
import './searchableChoices.css';

/** Several answers from a long list: each one chosen is a label, and a search box adds more. */
export default function SearchableChoices(props: FieldControlProps) {
    const { value, onChange, input, choices, unavailable } = props;
    const selected = Array.isArray(value) ? value : [];
    const labelOf = (item: string) =>
        choices.find((choice) => choice.value === item)?.label ?? item;

    return (
        <div className="space-y-2.5">
            {selected.length > 0 && (
                <ul className="searchable-choices">
                    {selected.map((item) => (
                        <li key={item}>
                            {labelOf(item)}
                            <button
                                type="button"
                                disabled={input.disabled}
                                aria-label={sprintf(
                                    /* translators: %s: one of the chosen answers, such as a language. */
                                    __('Remove %s', 'iarf-network'),
                                    labelOf(item),
                                )}
                                onClick={() => onChange(selected.filter((one) => one !== item))}
                            >
                                <Icon name="times" className="size-3.5" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <SearchableChoice
                {...props}
                input={{ ...input, required: input.required && selected.length === 0 }}
                value=""
                choices={choices.filter(
                    ({ value: item }) => !selected.includes(item) && !unavailable.includes(item),
                )}
                placeholder={
                    selected.length > 0
                        ? __('Add another', 'iarf-network')
                        : __('Search and select', 'iarf-network')
                }
                onChange={(item) => {
                    if (typeof item === 'string' && item !== '') onChange([...selected, item]);
                }}
            />
        </div>
    );
}
