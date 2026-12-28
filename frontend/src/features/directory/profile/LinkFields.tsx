import { useEffect, useRef, useState, type ReactNode } from 'react';
import Icon from '@/shared/components/Icon';
import IconButton from '@/shared/components/ui/IconButton';
import { __, sprintf } from '@/shared/i18n/wordpress';
import type { FieldValue } from '../fields/schema';
import type { EditableProfileField } from './compileProfileField';
import LinkIcon from './LinkIcon';

interface LinkFieldsProps {
    fields: EditableProfileField[];
    values: Record<string, FieldValue>;
    disabled: boolean;
    onClear: (field: EditableProfileField) => void;
    /** Draws one field, with the button that takes the link away beside its box. */
    renderField: (field: EditableProfileField, action?: ReactNode) => ReactNode;
}

/** A row for each link in use, and a button for each one that could be added. */
export default function LinkFields({
    fields,
    values,
    disabled,
    onClear,
    renderField,
}: LinkFieldsProps) {
    const [open, setOpen] = useState(() =>
        fields.filter((field) => values[field.field_key] !== '').map((field) => field.field_key),
    );
    const rowsRef = useRef<HTMLDivElement>(null);
    const [added, setAdded] = useState<string>();
    const isOpen = (field: EditableProfileField) =>
        field.is_required || open.includes(field.field_key);
    const unused = fields.filter((field) => !isOpen(field));

    useEffect(() => {
        if (added)
            rowsRef.current?.querySelector<HTMLElement>(`[data-link="${added}"] input`)?.focus();
    }, [added]);

    return (
        <div className="link-fields">
            <div ref={rowsRef} className="link-fields__rows">
                {fields.filter(isOpen).map((field) => (
                    <div key={field.field_key} data-link={field.field_key}>
                        {renderField(
                            field,
                            !field.is_required && (
                                <IconButton
                                    icon="times"
                                    variant="default"
                                    className="link-fields__remove"
                                    disabled={disabled}
                                    aria-label={sprintf(
                                        /* translators: %s: the name of a link such as LinkedIn or Website. */
                                        __('Remove %s', 'iarf-network'),
                                        field.name,
                                    )}
                                    onClick={() => {
                                        onClear(field);
                                        setAdded(undefined);
                                        setOpen(open.filter((key) => key !== field.field_key));
                                    }}
                                />
                            ),
                        )}
                    </div>
                ))}
            </div>
            {unused.length > 0 && (
                <div className="link-fields__add">
                    <p>{__('Add a link', 'iarf-network')}</p>
                    <ul>
                        {unused.map((field) => (
                            <li key={field.field_key}>
                                <button
                                    type="button"
                                    disabled={disabled}
                                    onClick={() => {
                                        setOpen([...open, field.field_key]);
                                        setAdded(field.field_key);
                                    }}
                                >
                                    <Icon name="plus" className="size-3.5" />
                                    <LinkIcon role={field.semantic_role!} />
                                    {field.name}
                                </button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
