import { useState } from 'react';
import RichTextEditor from '@/shared/components/RichTextEditor';
import SafeHtml from '@/shared/components/SafeHtml';
import Button from '@/shared/components/ui/Button';
import './resourceAuthoring.css';
import { __ } from '@/shared/i18n/wordpress';

/** Keep formatted instructions intact; mount the editor only while editing. */
export default function ResourceInstructionsEditor({
    value,
    onChange,
    disabled = false,
}: {
    value: string;
    onChange: (value: string) => void;
    disabled?: boolean;
}) {
    const [editing, setEditing] = useState(false);
    return (
        <div className="lms-resource-instructions">
            <div className="lms-resource-inline-heading">
                <span>{__('Instructions (optional)', 'iarf-network')}</span>
                <Button
                    variant="ghost"
                    size="sm"
                    disabled={disabled}
                    aria-expanded={editing && !disabled}
                    onClick={() => setEditing(!editing)}
                >
                    {editing
                        ? __('Done editing', 'iarf-network')
                        : value
                          ? __('Edit instructions', 'iarf-network')
                          : __('Add instructions', 'iarf-network')}
                </Button>
            </div>
            {editing && !disabled ? (
                <RichTextEditor
                    pictures={false}
                    value={value}
                    onChange={onChange}
                    placeholder={__('Reading instructions', 'iarf-network')}
                    minHeightClass="min-h-[100px]"
                />
            ) : value ? (
                <SafeHtml
                    as="div"
                    html={value}
                    className="prose prose-sm max-w-none text-gray-600"
                />
            ) : null}
        </div>
    );
}
