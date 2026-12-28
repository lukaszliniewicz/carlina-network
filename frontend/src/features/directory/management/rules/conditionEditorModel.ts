import type { CompiledField, FieldCondition } from '../../fields/schema';
export const inputClass =
    'min-w-0 w-full rounded-lg border border-gray-300 bg-white px-2.5 py-2 text-sm';
export const firstCondition = (source: CompiledField): FieldCondition =>
    source.value_kind === 'multi_choice'
        ? { item_id: source.id, op: 'contains', value: source.choices[0]?.value || '' }
        : {
              item_id: source.id,
              op: 'eq',
              value:
                  source.value_kind === 'boolean'
                      ? true
                      : source.value_kind === 'number'
                        ? 0
                        : source.choices[0]?.value || '',
          };
