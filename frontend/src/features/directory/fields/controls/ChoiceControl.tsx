import { SelectField } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { groupChoices, type PlacedChoice } from '../choiceGroups';
import ChoiceTiles from './ChoiceTiles';
import SearchableChoice from './SearchableChoice';
import SearchableChoices from './SearchableChoices';
import { choiceControlFor, type FieldControlProps } from './controlTypes';

export default function ChoiceControl(props: FieldControlProps) {
    const { field, value, onChange, input, choices, unavailable } = props;
    const kind = choiceControlFor(field, choices.length);
    if (kind === 'searchable')
        return field.value_kind === 'multi_choice' ? (
            <SearchableChoices {...props} />
        ) : (
            <SearchableChoice {...props} />
        );
    if (kind === 'tiles') return <ChoiceTiles {...props} />;
    const text = typeof value === 'string' || typeof value === 'number' ? String(value) : '';
    // A dropdown has no room for descriptions; group titles become option groups.
    const option = (choice: PlacedChoice) => (
        <option
            key={choice.value}
            value={choice.value}
            disabled={unavailable.includes(choice.value)}
        >
            {choice.label}
        </option>
    );
    return (
        <SelectField
            {...input}
            fieldSize="lg"
            value={text}
            onChange={(event) => onChange(event.target.value)}
        >
            <option value="">{__('Choose an option', 'iarf-network')}</option>
            {groupChoices(choices, field.presentation?.choice_groups).map((block) =>
                block.title ? (
                    <optgroup key={block.choices[0].value} label={block.title}>
                        {block.choices.map(option)}
                    </optgroup>
                ) : (
                    block.choices.map(option)
                ),
            )}
        </SelectField>
    );
}
