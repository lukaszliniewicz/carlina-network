import { useId, useState } from 'react';
import { SelectField, TextAreaField, TextField } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { accountRuleSentence } from '@/features/directory/registration/registrationMessages';
import type { FieldControlProps } from './controlTypes';

export default function ScalarControl({
    field,
    value,
    onChange,
    input,
    preview,
}: FieldControlProps) {
    const [showPassword, setShowPassword] = useState(false);
    const hintId = useId();
    const text = typeof value === 'string' || typeof value === 'number' ? String(value) : '';
    if (field.value_kind === 'textarea')
        return (
            <TextAreaField
                {...input}
                fieldSize="lg"
                value={text}
                rows={5}
                minLength={field.constraints.min_length}
                maxLength={field.constraints.max_length}
                onChange={(event) => onChange(event.target.value)}
            />
        );
    if (field.value_kind === 'boolean')
        return (
            <SelectField
                {...input}
                fieldSize="lg"
                value={value === true ? 'true' : value === false ? 'false' : ''}
                onChange={(event) => onChange(event.target.value === 'true')}
            >
                <option value="" disabled>
                    {__('Choose an option', 'iarf-network')}
                </option>
                <option value="true">{__('Yes', 'iarf-network')}</option>
                <option value="false">{__('No', 'iarf-network')}</option>
            </SelectField>
        );
    const password = field.value_kind === 'password';
    const passwordPreview = preview && password;
    // A rule for an account field stands beside it; the length rule is checked when the form is sent, in the app's sentence.
    const rule =
        field.kind === 'account'
            ? accountRuleSentence(field.key, field.constraints.min_length ?? 6)
            : null;
    const url = field.value_kind === 'url' || field.constraints.format === 'url';
    const type = password
        ? showPassword
            ? 'text'
            : 'password'
        : field.value_kind === 'phone'
          ? 'tel'
          : field.constraints.format === 'email'
            ? 'email'
            : ['email', 'date', 'number'].includes(field.value_kind)
              ? field.value_kind
              : 'text';
    const autocomplete =
        field.kind === 'account'
            ? field.key === 'username'
                ? 'username'
                : field.key === 'email'
                  ? 'email'
                  : password
                    ? 'new-password'
                    : undefined
            : field.value_kind === 'email' || field.constraints.format === 'email'
              ? 'email'
              : field.value_kind === 'phone'
                ? 'tel'
                : undefined;
    return (
        <div className="space-y-2">
            <TextField
                {...input}
                fieldSize="lg"
                type={type}
                inputMode={url ? 'url' : undefined}
                autoComplete={autocomplete}
                disabled={input.disabled || passwordPreview}
                value={
                    passwordPreview ? '' : field.value_kind === 'date' ? text.slice(0, 10) : text
                }
                placeholder={
                    passwordPreview
                        ? __('Password input appears on registration', 'iarf-network')
                        : undefined
                }
                aria-describedby={rule ? hintId : undefined}
                minLength={password ? undefined : field.constraints.min_length}
                maxLength={field.constraints.max_length}
                min={field.constraints.min_number}
                max={field.constraints.max_number}
                step={field.value_kind === 'number' ? 'any' : undefined}
                onChange={(event) => onChange(event.target.value)}
            />
            {rule && (
                <p id={hintId} className="text-sm text-gray-600">
                    {rule}
                </p>
            )}
            {password && !preview && (
                <button
                    type="button"
                    disabled={input.disabled}
                    aria-controls={input.id}
                    aria-pressed={showPassword}
                    onClick={() => setShowPassword((current) => !current)}
                    className="rounded text-sm font-semibold text-primary underline underline-offset-4 focus:outline-2 focus:outline-primary"
                >
                    {showPassword
                        ? __('Hide password', 'iarf-network')
                        : __('Show password', 'iarf-network')}
                </button>
            )}
        </div>
    );
}
