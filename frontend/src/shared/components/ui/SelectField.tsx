import type { SelectHTMLAttributes } from 'react';
import Icon from '../Icon';
import type { IarfTextFieldSize } from './TextField';
import { joinClasses } from './classNames';

interface SelectFieldProps extends SelectHTMLAttributes<HTMLSelectElement> {
    fieldSize?: IarfTextFieldSize;
}

/** A drop-down that looks like a TextField, with an arrow. */
export default function SelectField({
    fieldSize = 'md',
    className,
    multiple,
    ...selectProps
}: SelectFieldProps) {
    return (
        <div className={joinClasses('iarf-ui-field-shell', `iarf-ui-field-shell--${fieldSize}`)}>
            <select
                multiple={multiple}
                className={joinClasses('iarf-ui-field', `iarf-ui-field--${fieldSize}`, className)}
                {...selectProps}
            />
            {!multiple && <Icon name="chevron-down" className="iarf-ui-field-chevron" />}
        </div>
    );
}
