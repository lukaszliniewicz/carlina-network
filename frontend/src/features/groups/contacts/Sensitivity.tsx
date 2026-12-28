import { useId } from 'react';
import type { ContactLevel } from '@/api';
import { joinClasses } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { FieldError, LockMark, SegmentedRadios, hintClass } from './contactUi';
import { isKeptLevel } from './levels';
import type { LevelChoice } from './levels';
import { useLevels } from './useLevels';

/** One segmented choice of level, the sentence on who sees it, and why some choices are closed. */
export function SensitivityControl({
    legend,
    choices,
    value,
    onChange,
    description,
    hint,
    error,
}: {
    legend: string;
    choices: LevelChoice[];
    value: number | null;
    onChange: (value: number | null) => void;
    description: string;
    hint?: string;
    error?: string;
}) {
    const descriptionId = useId();
    return (
        <div>
            <SegmentedRadios
                legend={legend}
                options={choices.map((choice) => ({
                    value: choice.id,
                    label: choice.name,
                    disabled: choice.disabled,
                }))}
                value={value}
                onChange={onChange}
                describedBy={descriptionId}
            />
            <p id={descriptionId} className="mt-1.5 text-sm text-gray-600" aria-live="polite">
                {description}
            </p>
            {hint && <p className={hintClass}>{hint}</p>}
            <FieldError message={error} />
        </div>
    );
}

/** A level's name in small muted text, with the lock where the level is kept from agents. */
export function LevelMark({ level, large = false }: { level: ContactLevel; large?: boolean }) {
    const { ranked } = useLevels();
    return (
        <span
            className={joinClasses(
                'inline-flex shrink-0 items-center gap-1 font-normal text-gray-500',
                large ? 'text-sm' : 'text-xs',
            )}
        >
            <span className="sr-only">{__('Sensitivity:', 'iarf-network')} </span>
            <span>{level.name}</span>
            {isKeptLevel(level.rank, ranked) && (
                <LockMark label={__('Kept from agents and connected apps', 'iarf-network')} />
            )}
        </span>
    );
}
