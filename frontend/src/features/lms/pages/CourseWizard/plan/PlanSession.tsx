import type { ReactNode } from 'react';
import type { OutlineUnitView } from './PlanOutline';
import type { CourseWizardView } from '../courseWizardView';
import { PlanSessionFields } from './PlanSessionFields';
import { PlanSessionZones } from './PlanSessionZones';
import { planSessionFrame } from './planSessionFrame';
import type { MovedText } from './UnitTexts';

export default function PlanSession({
    wizard,
    unit,
    header,
    movedText,
    onTextMoved,
}: {
    wizard: CourseWizardView;
    unit: OutlineUnitView;
    header: ReactNode;
    movedText: MovedText | null;
    onTextMoved: (moved: MovedText) => void;
}) {
    const frame = planSessionFrame({ wizard, unit });
    const { isExpanded, fieldKey, index } = frame;
    const { registerSyllabus } = wizard;
    return (
        <>
            {header}
            {isExpanded && (
                <div id={`session-${fieldKey}`} className="p-4 sm:p-6 space-y-6 animate-fade-in">
                    <input type="hidden" {...registerSyllabus(`items.${index}.id`)} />
                    <PlanSessionFields wizard={wizard} frame={frame} unit={unit} />
                    <PlanSessionZones
                        wizard={wizard}
                        frame={frame}
                        unit={unit}
                        movedText={movedText}
                        onTextMoved={onTextMoved}
                    />
                </div>
            )}
        </>
    );
}
