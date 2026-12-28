import { useState } from 'react';
import type { MemberProfile, MemberProfileVisibility, XProfileField } from '@/api';
import FieldVisibility from './FieldVisibility';

/** The levels a member has picked in the editor, saved together with the form. */
export function useFieldVisibility(member: MemberProfile, isOwnProfile: boolean) {
    const [picked, setPicked] = useState<MemberProfileVisibility>({});
    const fields = (member.xprofile_groups ?? []).flatMap((group) => group.fields);
    const changes: MemberProfileVisibility = Object.fromEntries(
        fields.flatMap((field) => {
            const level = picked[field.field_key ?? ''];
            return level && level !== field.visibility?.level ? [[field.field_key, level]] : [];
        }),
    );

    const controlFor = (field: XProfileField, disabled: boolean) => {
        const { visibility, field_key: key } = field;
        if (!visibility || !key) return undefined;
        return (
            <FieldVisibility
                fieldName={field.name}
                visibility={visibility}
                level={picked[key] ?? visibility.level}
                onChange={(level) => setPicked((current) => ({ ...current, [key]: level }))}
                isOwnProfile={isOwnProfile}
                disabled={disabled}
            />
        );
    };

    return { changes, controlFor };
}
