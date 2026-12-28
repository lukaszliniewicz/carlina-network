import { useLayoutEffect, useRef, useState } from 'react';
import axios from 'axios';
import {
    cancelResourceUpload,
    completeResourceUpload,
    inspectResourceUpload,
    prepareResourceUpload,
    resourceRequestKey,
} from '../../utils/courseResourcesApi';
import { transferResourceUpload } from '../../utils/resourceUploadTransfer';
import type { CourseResource, ResourceUpload } from '../../utils/courseResources';
import { syllabusPairFrom, type SyllabusRevisionPair } from './plan/syllabusToken';
import { getApiErrorCode } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';

interface Options {
    courseId: number;
    syllabusId: number | null;
    revision: number;
    sourceLanguage: string;
    onSaved: (resource: CourseResource) => void;
    onRemoved?: (id: number) => void;
    onRevision: (revision: number, syllabusRevision?: SyllabusRevisionPair) => void;
}
interface Recovery {
    operation_id: string;
    complete_key: string;
    completion_revision?: number;
}

// Phases that still wait for the prepare request: only cancel can clear them, so a new
// attempt waits until the server has removed them.
const UNFINISHED_PREPARE = ['intent_saved', 'creating', 'resource_saved', 'allocating'];

/** A refusal: the server answered with a 4xx status. A failure without an answer is not one. */
const isRefusal = (problem: unknown): boolean => {
    if (!axios.isAxiosError(problem) || !problem.response) return false;
    const { status } = problem.response;
    return status >= 400 && status < 500;
};

/** The course revision a refusal reports as current, or 0 when the course did not move. */
const currentRevisionOf = (problem: unknown): number => {
    if (getApiErrorCode(problem) !== 'course_revision_conflict' || !axios.isAxiosError(problem))
        return 0;
    const data = problem.response?.data?.data as { current_revision?: unknown } | undefined;
    return Number(data?.current_revision) || 0;
};

/** Owns the upload operation; temporary transport URLs remain in memory only. */
export function useResourceUploadOperation({
    courseId,
    syllabusId,
    revision,
    sourceLanguage,
    onSaved,
    onRemoved,
    onRevision,
}: Options) {
    const [upload, setUpload] = useState<ResourceUpload | null>(null);
    const [percent, setPercent] = useState(0);
    const uploadRef = useRef<ResourceUpload | null>(null);
    // The prepare request of the attempt in progress. A refused attempt forgets it, so the next
    // one carries what is entered then under a new key; an unchanged retry keeps its key.
    const intentRef = useRef<{ key: string; fields: string } | null>(null);
    const completionRef = useRef({ key: resourceRequestKey(), revision: 0 });
    const latestRevisionRef = useRef(revision);
    useLayoutEffect(() => {
        latestRevisionRef.current = Math.max(latestRevisionRef.current, revision);
    }, [revision]);
    const cacheKey = `lms-resource-upload:${window.IARF_Settings?.user_id || 0}:${courseId}:${syllabusId}`;
    const recovery = (): Recovery | null => {
        try {
            const raw = sessionStorage.getItem(cacheKey);
            const saved = raw ? (JSON.parse(raw) as Recovery) : null;
            return saved &&
                /^[a-f0-9]{64}$/.test(saved.operation_id) &&
                typeof saved.complete_key === 'string'
                ? saved
                : null;
        } catch {
            return null;
        }
    };
    const retain = (result: ResourceUpload) => {
        uploadRef.current = result;
        setUpload(result);
        if (result.content_revision) {
            latestRevisionRef.current = Math.max(
                latestRevisionRef.current,
                result.content_revision,
            );
            onRevision(result.content_revision, syllabusPairFrom(result));
        }
        if (result.resource) onSaved(result.resource);
        if (result.operation_id && !['completed', 'canceled'].includes(result.phase)) {
            sessionStorage.setItem(
                cacheKey,
                JSON.stringify({
                    operation_id: result.operation_id,
                    complete_key: completionRef.current.key,
                    completion_revision: completionRef.current.revision || undefined,
                }),
            );
        } else sessionStorage.removeItem(cacheKey);
        return result;
    };
    const retainFailure = (problem: unknown) => {
        if (!axios.isAxiosError(problem)) return;
        const data = problem.response?.data?.data as
            { operation_id?: string; phase?: string } | undefined;
        if (data?.operation_id && /^[a-f0-9]{64}$/.test(data.operation_id))
            retain({
                ...uploadRef.current,
                operation_id: data.operation_id,
                phase: data.phase || 'reconciliation_required',
            });
    };
    const acceptCurrentRevision = (current: number) => {
        latestRevisionRef.current = Math.max(latestRevisionRef.current, current);
        onRevision(current);
    };
    const inspectUpload = async () => {
        const saved = recovery();
        const id = uploadRef.current?.operation_id || saved?.operation_id;
        if (!id)
            throw new Error(__('There is no retained upload for this location.', 'iarf-network'));
        if (saved)
            completionRef.current = {
                key: saved.complete_key,
                revision: saved.completion_revision || 0,
            };
        return retain(await inspectResourceUpload(courseId, id));
    };
    const prepare = async (file: File, digest: string, title: string, description: string) => {
        const request = {
            title: title.trim() || file.name.replace(/\.(pdf|epub)$/i, ''),
            description,
            syllabus_id: syllabusId,
            expected_revision: latestRevisionRef.current,
            file_name: file.name,
            file_type: /\.epub$/i.test(file.name) ? 'application/epub+zip' : 'application/pdf',
            file_size: file.size,
            expected_sha256: digest,
            language: sourceLanguage,
        };
        const fields = JSON.stringify(request);
        const key =
            intentRef.current?.fields === fields ? intentRef.current.key : resourceRequestKey();
        intentRef.current = { key, fields };
        try {
            return await prepareResourceUpload(courseId, { ...request, idempotency_key: key });
        } catch (problem) {
            // A refusal kept nothing on the server, so the next attempt is a new request. Any other
            // failure may have left the intent there, so an unchanged retry sends the same key and
            // the server answers with that intent rather than creating a second one.
            if (isRefusal(problem)) intentRef.current = null;
            const current = currentRevisionOf(problem);
            if (current) acceptCurrentRevision(current);
            retainFailure(problem);
            throw problem;
        }
    };
    const saveUpload = async (file: File, title: string, description: string) => {
        if (!/\.(pdf|epub)$/i.test(file.name) || file.size < 1 || file.size > 104857600)
            throw new Error(__('Choose a PDF or EPUB of up to 100 MB.', 'iarf-network'));
        const prior = uploadRef.current || (recovery() ? await inspectUpload() : null);
        if (prior && UNFINISHED_PREPARE.includes(prior.phase))
            throw new Error(
                __('Cancel the unfinished upload before adding the file again.', 'iarf-network'),
            );
        const originalBytes = await file.arrayBuffer();
        const hash = await crypto.subtle.digest('SHA-256', originalBytes);
        const digest = Array.from(new Uint8Array(hash), (byte) =>
            byte.toString(16).padStart(2, '0'),
        ).join('');
        if (prior?.expected_sha256 && prior.expected_sha256 !== digest)
            throw new Error(
                __(
                    'Select the original file to resume this upload; its contents have changed.',
                    'iarf-network',
                ),
            );
        const ticket = retain(prior || (await prepare(file, digest, title, description)));
        if (ticket.phase === 'completed') return ticket;
        if (ticket.phase === 'uploading')
            await transferResourceUpload(file, ticket, setPercent, Boolean(prior));
        else if (
            ticket.phase !== 'finalizing' &&
            !(
                ticket.phase === 'reconciliation_required' &&
                completionRef.current.revision > 0 &&
                ticket.library_version_id
            )
        )
            throw new Error(
                __('This upload needs inspection before it can continue.', 'iarf-network'),
            );
        if (!completionRef.current.revision)
            completionRef.current.revision = latestRevisionRef.current;
        retain(ticket);
        const complete = () =>
            completeResourceUpload(
                courseId,
                ticket.operation_id,
                completionRef.current.revision,
                completionRef.current.key,
            );
        try {
            return retain(await complete());
        } catch (problem) {
            const current = currentRevisionOf(problem);
            if (!current) throw problem;
            // The completion is refused before anything changes, so the same key completes it
            // against the revision the course has now.
            completionRef.current.revision = current;
            acceptCurrentRevision(current);
            return retain(await complete());
        }
    };
    const cancelUpload = async () => {
        const ticket = uploadRef.current || (await inspectUpload());
        const cancel = () =>
            cancelResourceUpload(
                courseId,
                ticket.operation_id,
                latestRevisionRef.current,
                resourceRequestKey(),
            );
        let answer: ResourceUpload;
        try {
            answer = await cancel();
        } catch (problem) {
            const current = currentRevisionOf(problem);
            if (!current) throw problem;
            acceptCurrentRevision(current);
            answer = await cancel();
        }
        const result = retain(answer);
        if (ticket.resource_id) onRemoved?.(ticket.resource_id);
        return result;
    };
    const resetUpload = () => {
        uploadRef.current = null;
        setUpload(null);
        intentRef.current = null;
        completionRef.current = { key: resourceRequestKey(), revision: 0 };
        setPercent(0);
        sessionStorage.removeItem(cacheKey);
    };
    return {
        upload,
        percent,
        hasRetainedUpload: Boolean(recovery()),
        saveUpload,
        inspectUpload,
        cancelUpload,
        resetUpload,
        retainFailure,
    };
}
