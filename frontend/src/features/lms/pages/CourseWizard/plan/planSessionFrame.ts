import { normalizeYouTubeTitle, youtubeDescriptionDefault } from '../components/youtubeMetadata';
import { editorMediaTrack, readyEditorSource } from '../courseEditorMedia';
import type { CourseWizardView } from '../courseWizardView';
import type { OutlineUnitView } from './PlanOutline';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

export function planSessionFrame({
    wizard,
    unit,
}: {
    wizard: CourseWizardView;
    unit: OutlineUnitView;
}) {
    const {
        syllabusItems,
        fields,
        expandedSessions,
        openZones,
        setOpenZones,
        youtubeMetadataDrafts,
        recordingAnnouncementDrafts,
        mediaTracks,
        course,
    } = wizard;
    const field = fields[unit.index];
    const index = unit.index;
    const fieldKey = field.fieldId;
    const isExpanded = expandedSessions[unit.key];
    const syllabusItem = syllabusItems[index] || field;
    const recording = editorMediaTrack(mediaTracks, 'syllabus', syllabusItem.id);
    const recordingSource = recording && readyEditorSource(recording);
    const isRepeated = Boolean(syllabusItem?.is_repeated);
    const attachments = syllabusItem.attachments ?? [];
    const youtubeMetadataKey = `syllabus:${fieldKey}`;
    const youtubeMetadataDefaults = {
        title: normalizeYouTubeTitle(syllabusItem?.title || '', course?.title || ''),
        description: youtubeDescriptionDefault(
            syllabusItem?.description || course?.description || '',
        ),
    };
    const youtubeMetadata = youtubeMetadataDrafts[youtubeMetadataKey] || youtubeMetadataDefaults;
    const announceRecording = recordingAnnouncementDrafts[fieldKey] ?? true;
    const zoneOpen = (zone: string) => Boolean(openZones[`${unit.key}:${zone}`]);
    const toggleZone = (zone: string) =>
        setOpenZones((current) => ({
            ...current,
            [`${unit.key}:${zone}`]: !current[`${unit.key}:${zone}`],
        }));
    const unitId = Number(syllabusItem.id || 0);
    const unitTextEntries = unitId
        ? (course?.structure?.pages ?? []).filter((page) => page.syllabus_id === unitId)
        : [];
    // Texts whose session was deleted: kept by the server until somebody places or deletes them.
    const strayTexts = course?.structure?.detached_pages ?? [];
    const ownPlan = syllabusItem.recording_plan;
    const recordingSummary = [
        isRepeated
            ? __('per time slot', 'iarf-network')
            : recording
              ? recordingSource
                  ? __('ready', 'iarf-network')
                  : __('processing', 'iarf-network')
              : __('none yet', 'iarf-network'),
        ownPlan === 'planned'
            ? __('planned', 'iarf-network')
            : ownPlan === 'not_planned'
              ? __('not planned', 'iarf-network')
              : '',
    ]
        .filter(Boolean)
        .join(' · ');
    const contributorCount = (syllabusItem.contributors ?? []).length;
    const moreSummary =
        [
            syllabusItem.image_url || syllabusItem.image_attachment_id ? 'cover' : '',
            contributorCount
                ? sprintf(
                      _n('%d instructor', '%d instructors', contributorCount, 'iarf-network'),
                      contributorCount,
                  )
                : '',
        ]
            .filter(Boolean)
            .join(' · ') || __('course defaults', 'iarf-network');

    const titleNotice =
        wizard.untitledNotice?.key === unit.key && !String(syllabusItem.title || '').trim()
            ? wizard.untitledNotice.message
            : null;
    return {
        field,
        index,
        fieldKey,
        isExpanded,
        titleNotice,
        syllabusItem,
        recording,
        recordingSource,
        isRepeated,
        attachments,
        youtubeMetadataKey,
        youtubeMetadataDefaults,
        youtubeMetadata,
        announceRecording,
        zoneOpen,
        toggleZone,
        unitId,
        unitTextEntries,
        strayTexts,
        ownPlan,
        recordingSummary,
        contributorCount,
        moreSummary,
    };
}

export type PlanSessionFrame = ReturnType<typeof planSessionFrame>;
