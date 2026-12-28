import type { TextareaHTMLAttributes } from 'react';
import type { IarfTextFieldSize } from './TextField';
import { joinClasses } from './classNames';

interface TextAreaFieldProps extends TextareaHTMLAttributes<HTMLTextAreaElement> {
    fieldSize?: IarfTextFieldSize;
}

/** A text area that looks like a TextField. */
export default function TextAreaField({
    fieldSize = 'md',
    className,
    ...textAreaProps
}: TextAreaFieldProps) {
    return (
        <textarea
            className={joinClasses('iarf-ui-field', `iarf-ui-field--${fieldSize}`, className)}
            {...textAreaProps}
        />
    );
}
