import { preflightSessionDelivery } from '@/api';
import { __, sprintf } from '@/shared/i18n/wordpress';

export interface SessionUploadCheck {
    courseId: number;
    revision: number;
    syllabusId: number;
    file: File;
    role: 'main' | 'dub' | 'subtitle';
    language: string;
    timelineGroup: string;
    dubMode?: 'alternate_audio' | 'separate_video';
}

/**
 * The session delivery preflight before a session's recording, dub or subtitle is stored:
 * the server checks the name, type, size, language and timing, and refuses here rather than
 * after the bytes have travelled. Throws an Error that names what to change.
 */
export async function assertSessionUploadReady(check: SessionUploadCheck): Promise<void> {
    const { file } = check;
    const mime =
        file.type ||
        (/\.vtt$/i.test(file.name)
            ? 'text/vtt'
            : /\.srt$/i.test(file.name)
              ? 'application/x-subrip'
              : 'application/octet-stream');
    const result = await preflightSessionDelivery(check.courseId, {
        expected_revision: check.revision,
        syllabus_id: check.syllabusId,
        files: [
            {
                key: 'selected-file',
                file_name: file.name,
                file_type: mime,
                file_size: file.size,
                role: check.role,
                language: check.language,
                timeline_group: check.timelineGroup,
                ...(check.role === 'dub' && check.dubMode ? { dub_mode: check.dubMode } : {}),
            },
        ],
    });
    if (result.ready_to_upload) return;
    const blocker = result.blockers.find((entry) => entry.stage === 'upload') || result.blockers[0];
    if (blocker?.suggested_file_name)
        throw new Error(
            sprintf(
                /* translators: %s: the file name the reviewer suggests. */
                __('Rename this file to %s before uploading.', 'iarf-network'),
                blocker.suggested_file_name,
            ),
        );
    if (blocker?.code === 'target_language_not_declared')
        throw new Error(
            __('Add this language to the course before uploading its media.', 'iarf-network'),
        );
    throw new Error(
        __(
            'This file does not meet the session upload requirements. Check its format and size.',
            'iarf-network',
        ),
    );
}
