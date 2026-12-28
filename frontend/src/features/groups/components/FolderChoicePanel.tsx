import React, { useState } from 'react';
import { __ } from '@/shared/i18n/wordpress';
import {
    folderChoiceValues,
    initialFolderChoice,
    type ChangePolicy,
    type FolderChoiceValue,
} from '../utils/documentAccess';

export type FolderChoice = FolderChoiceValue;

function choiceLabel(value: FolderChoiceValue): string {
    switch (value) {
        case 'admins':
            return __('Admins only', 'iarf-network');
        case 'members_own':
            return __('Members, their own files', 'iarf-network');
        case 'all_members':
            return __('All members', 'iarf-network');
        case 'inherit':
            return __('Follow the folder above', 'iarf-network');
    }
}

interface FolderChoicePanelProps {
    /** The folder's own choice, or null where it has none. */
    policy: ChangePolicy | null | undefined;
    /** The choice that applies to the folder's items now. */
    effective: ChangePolicy;
    /** A subfolder can follow the folder above; one of the group's own folders cannot. */
    canFollow: boolean;
    saving: boolean;
    onSave: (choice: FolderChoice) => void;
    onClose: () => void;
}

/** A group administrator's choice of who may change the items in one folder. */
export default function FolderChoicePanel({
    policy,
    effective,
    canFollow,
    saving,
    onSave,
    onClose,
}: FolderChoicePanelProps) {
    const [choice, setChoice] = useState<FolderChoice>(() =>
        initialFolderChoice(policy, canFollow, effective),
    );
    const values = folderChoiceValues(canFollow);

    return (
        <div className="mb-4 rounded-lg border border-gray-200 bg-white p-4 text-sm shadow-sm">
            <fieldset>
                <legend className="font-bold text-gray-800">
                    {__('Who can change', 'iarf-network')}
                </legend>
                <div className="mt-2 space-y-2">
                    {values.map((value) => (
                        <label key={value} className="flex items-center gap-2 cursor-pointer">
                            <input
                                type="radio"
                                name="folder-choice"
                                value={value}
                                checked={choice === value}
                                onChange={() => setChoice(value)}
                                className="text-primary focus:ring-primary"
                            />
                            <span className="text-gray-700">{choiceLabel(value)}</span>
                        </label>
                    ))}
                </div>
                <p className="mt-2 text-xs text-gray-500">
                    {__('Subfolders follow the nearest folder with a choice.', 'iarf-network')}
                </p>
            </fieldset>
            <div className="mt-3 flex justify-end gap-2">
                <button
                    type="button"
                    onClick={onClose}
                    className="min-h-9 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-bold text-gray-600 hover:bg-gray-50"
                >
                    {__('Cancel', 'iarf-network')}
                </button>
                <button
                    type="button"
                    disabled={saving}
                    onClick={() => onSave(choice)}
                    className="min-h-9 rounded-lg bg-primary px-3 py-1.5 text-xs font-bold text-white hover:opacity-90 disabled:opacity-60"
                >
                    {__('Save', 'iarf-network')}
                </button>
            </div>
        </div>
    );
}
