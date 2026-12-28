import Icon from '@/shared/components/Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';

export interface ChosenFilter {
    key: string;
    label: string;
    remove: () => void;
}

/** What the list is narrowed to, each with a way to take it off again. */
export default function ChosenFilters({
    chosen,
    onClear,
}: {
    chosen: ChosenFilter[];
    onClear: () => void;
}) {
    if (chosen.length === 0) return null;
    return (
        <ul className="chosen-filters" aria-label={__('Active filters', 'iarf-network')}>
            {chosen.map(({ key, label, remove }) => (
                <li key={key}>
                    <button
                        type="button"
                        aria-label={sprintf(
                            /* translators: %s: an active directory filter, such as "Poland". */
                            __('Remove %s', 'iarf-network'),
                            label,
                        )}
                        onClick={remove}
                    >
                        {label}
                        <Icon name="times" />
                    </button>
                </li>
            ))}
            {chosen.length > 1 && (
                <li>
                    <button type="button" className="chosen-filters__clear" onClick={onClear}>
                        {__('Clear All', 'iarf-network')}
                    </button>
                </li>
            )}
        </ul>
    );
}
