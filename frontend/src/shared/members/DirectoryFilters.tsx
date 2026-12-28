import { __ } from '@/shared/i18n/wordpress';
import { localiseCountryOptions } from '@/shared/i18n/countryNames';
import { languageOptions } from '@/shared/i18n/languageNames';
import ChosenFilters, { type ChosenFilter } from './ChosenFilters';
import FilterMenu from './FilterMenu';
import type { DirectoryAnswers, DirectorySchema, FilterOption } from './directoryModels';
import './filterMenu.css';

type Field = DirectorySchema['filters'][number];

/** Countries and languages are stored in English and read in the member's own language. */
const optionsOf = ({ url_alias, options }: Field): FilterOption[] => {
    if (url_alias === 'country') return localiseCountryOptions(options);
    return url_alias === 'languages' ? languageOptions(options) : options;
};

interface Props {
    schema: DirectorySchema;
    filters: DirectoryAnswers;
    memberType: string;
    onFilter: (field: Field, answers: string[]) => void;
    onMemberType: (slug: string) => void;
    onClear: () => void;
}

/** A menu for each filter the directory offers, and below them the answers chosen so far. */
export default function DirectoryFilters({
    schema,
    filters,
    memberType,
    onFilter,
    onMemberType,
    onClear,
}: Props) {
    const types = schema.member_types.map(({ slug, label }) => ({ value: slug, label }));
    const fields = schema.filters.map((field) => ({ field, options: optionsOf(field) }));
    const chosen: ChosenFilter[] = fields.flatMap(({ field, options }) =>
        (filters[field.field_key] ?? []).map((answer) => ({
            key: `${field.field_key}:${answer}`,
            // An answer from an old link that nobody gives any more keeps its own words.
            label: options.find(({ value }) => value === answer)?.label ?? answer,
            remove: () =>
                onFilter(
                    field,
                    filters[field.field_key].filter((one) => one !== answer),
                ),
        })),
    );
    const type = types.find(({ value }) => value === memberType);
    if (type)
        chosen.push({ key: 'member_type', label: type.label, remove: () => onMemberType('') });

    return (
        <section className="directory-filters" aria-label={__('Filter directory', 'iarf-network')}>
            <div className="directory-filters__menus">
                {fields
                    .filter(
                        ({ field, options }) =>
                            options.length > 0 || filters[field.field_key]?.length,
                    )
                    .map(({ field, options }) => (
                        <FilterMenu
                            key={field.field_key}
                            label={field.label}
                            options={options}
                            chosen={filters[field.field_key] ?? []}
                            onChange={(answers) => onFilter(field, answers)}
                        />
                    ))}
                {types.length > 0 && (
                    <FilterMenu
                        single
                        label={__('Member type', 'iarf-network')}
                        options={types}
                        chosen={memberType ? [memberType] : []}
                        onChange={([slug = '']) => onMemberType(slug)}
                    />
                )}
            </div>
            <ChosenFilters chosen={chosen} onClear={onClear} />
        </section>
    );
}
