import type { ReactNode } from 'react';
import type { MemberProfileFields, XProfileField, XProfileGroup } from '@/api';
import SchemaField from '../fields/SchemaField';
import type { FieldValue } from '../fields/schema';
import {
    compileProfileField,
    isEditable,
    savedChoices,
    type EditableProfileField,
} from './compileProfileField';
import LinkFields from './LinkFields';
import { isLinkRole } from './linkServices';
import ReadOnlyField from './ReadOnlyField';

interface EditorGroupProps {
    group: XProfileGroup;
    /** The answers as they were when the editor opened, and as they are now. */
    baseline: Record<string, FieldValue>;
    values: Record<string, FieldValue>;
    patch: MemberProfileFields;
    errors: Record<string, string>;
    disabled: boolean;
    asideFor: (field: XProfileField) => ReactNode;
    onChange: (key: string, value: Exclude<FieldValue, boolean>) => void;
}

export default function EditorGroup({
    group,
    baseline,
    values,
    patch,
    errors,
    disabled,
    asideFor,
    onChange,
}: EditorGroupProps) {
    const links = group.fields
        .filter(isEditable)
        .filter((field) => isLinkRole(field.semantic_role));

    const renderField = (field: EditableProfileField, action?: ReactNode) => {
        const key = field.field_key;
        return (
            <SchemaField
                key={key}
                field={compileProfileField(field)}
                value={values[key]}
                savedChoices={savedChoices(baseline[key])}
                namePrefix="profile"
                disabled={disabled}
                aside={asideFor(field)}
                action={action}
                validateRequired={key in patch && field.is_required}
                error={errors[key] ?? errors[String(field.id)]}
                onChange={(value) => {
                    if (typeof value !== 'boolean') onChange(key, value);
                }}
            />
        );
    };

    return (
        <section aria-labelledby={`edit-group-${group.id}`} className="profile-editor__group">
            <h3 id={`edit-group-${group.id}`}>{group.name}</h3>
            {group.fields.map((field) => {
                if (!isEditable(field))
                    return <ReadOnlyField key={field.id} field={field} aside={asideFor(field)} />;
                if (!isLinkRole(field.semantic_role)) return renderField(field);
                // All links stand together, where the first of them is.
                return field === links[0] ? (
                    <LinkFields
                        key="links"
                        fields={links}
                        values={values}
                        disabled={disabled}
                        onClear={({ field_key }) => onChange(field_key, '')}
                        renderField={renderField}
                    />
                ) : null;
            })}
        </section>
    );
}
