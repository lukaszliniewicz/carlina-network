import { textExcerpt } from './unitSummary';
import UnitTexts, { type MovedText } from './UnitTexts';
import Zone from './Zone';
import { Controller } from 'react-hook-form';
import RichTextEditor from '@/shared/components/RichTextEditor';
import SessionContributorSelector from '../components/SessionContributorSelector';
import SessionCoverEditor from '../components/SessionCoverEditor';
import { PlanSessionRecording } from './PlanSessionRecording';
import { PlanSessionMaterials } from './PlanSessionMaterials';
import type { CourseWizardView } from '../courseWizardView';
import type { PlanSessionFrame } from './planSessionFrame';
import type { OutlineUnitView } from './PlanOutline';
import { __ } from '@/shared/i18n/wordpress';

export function PlanSessionZones({
    wizard,
    frame,
    unit,
    movedText,
    onTextMoved,
}: {
    wizard: CourseWizardView;
    frame: PlanSessionFrame;
    unit: OutlineUnitView;
    movedText: MovedText | null;
    onTextMoved: (moved: MovedText) => void;
}) {
    const {
        queryClient,
        acceptCourseRevision,
        courseRevision,
        headerLayout,
        headerImageFit,
        coverPreviewAspectRatio,
        basicContributors,
        id,
        control,
        registerSyllabus,
        setSyllabusValue,
        workspaceDirty,
        course,
        unitNoun,
    } = wizard;
    const {
        index,
        fieldKey,
        syllabusItem,
        zoneOpen,
        toggleZone,
        unitId,
        unitTextEntries,
        strayTexts,
        moreSummary,
    } = frame;
    return (
        <div className="space-y-3">
            <Zone
                id={`zone-${fieldKey}-description`}
                title={__('Short description', 'iarf-network')}
                summary={
                    textExcerpt(String(syllabusItem.description || '')) ||
                    __('none yet', 'iarf-network')
                }
                open={zoneOpen('description')}
                onToggle={() => toggleZone('description')}
            >
                <div>
                    <div className="prose max-w-none min-h-[300px]">
                        <Controller
                            name={`items.${index}.description`}
                            control={control}
                            render={({ field }) => (
                                <RichTextEditor
                                    pictures={false}
                                    value={field.value}
                                    onChange={field.onChange}
                                    ariaLabel={__('Session Description', 'iarf-network')}
                                />
                            )}
                        />
                    </div>
                </div>
            </Zone>
            <PlanSessionRecording wizard={wizard} frame={frame} unit={unit} />
            {course?.structure && (
                <Zone
                    id={`zone-${fieldKey}-texts`}
                    title={__('Texts', 'iarf-network')}
                    summary={
                        unitTextEntries.length
                            ? `${unitTextEntries.length} ${unitTextEntries.length === 1 ? 'text' : 'texts'}`
                            : __('none yet', 'iarf-network')
                    }
                    open={zoneOpen('texts')}
                    onToggle={() => toggleZone('texts')}
                >
                    <UnitTexts
                        course={course}
                        unitId={unitId || null}
                        revision={courseRevision}
                        texts={unitTextEntries}
                        strayTexts={strayTexts}
                        planDirty={workspaceDirty}
                        unitNoun={unitNoun.one}
                        movedText={movedText}
                        onMoved={onTextMoved}
                        onRevision={(revision) => {
                            acceptCourseRevision(revision, course.id);
                            return queryClient.invalidateQueries({
                                queryKey: ['lms-course', id],
                            });
                        }}
                    />
                </Zone>
            )}
            <PlanSessionMaterials wizard={wizard} frame={frame} unit={unit} />
            <Zone
                id={`zone-${fieldKey}-more`}
                title={__('Cover and instructors', 'iarf-network')}
                summary={moreSummary}
                open={zoneOpen('more')}
                onToggle={() => toggleZone('more')}
            >
                <SessionCoverEditor
                    imageFit={headerImageFit || 'contain'}
                    headerLayout={headerLayout || 'immersive'}
                    previewAspectRatio={coverPreviewAspectRatio}
                    value={syllabusItem}
                    onChange={(cover) => {
                        setSyllabusValue(
                            `items.${index}.image_attachment_id`,
                            cover.image_attachment_id,
                            { shouldDirty: true },
                        );
                        setSyllabusValue(`items.${index}.image_url`, cover.image_url, {
                            shouldDirty: true,
                        });
                        setSyllabusValue(`items.${index}.image_position`, cover.image_position, {
                            shouldDirty: true,
                        });
                        setSyllabusValue(`items.${index}.image_fit`, cover.image_fit, {
                            shouldDirty: true,
                        });
                        setSyllabusValue(`items.${index}.header_layout`, cover.header_layout, {
                            shouldDirty: true,
                        });
                    }}
                />
                <SessionContributorSelector
                    name={`items.${index}.contributors`}
                    roster={basicContributors}
                    assigned={syllabusItem?.contributors || []}
                    register={registerSyllabus}
                    setValue={setSyllabusValue}
                />
            </Zone>
        </div>
    );
}
