import { HEIC_ACCEPT } from './heic';
import type { MediaLibraryItem } from '@/api';
import type { ActivityAttachment } from '@/types';

const settings = window.IARF_Settings || {};

export const ACTIVITY_ATTACHMENT_ACCEPT = settings.activity_upload_accept
    ? `${settings.activity_upload_accept},${HEIC_ACCEPT}`
    : `image/*,${HEIC_ACCEPT},video/*,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip`;

export const ACTIVITY_ATTACHMENT_MAX_MB = Number(settings.activity_upload_max_mb) || 100;

const renderedText = (value: string | { rendered?: string } | undefined): string =>
    typeof value === 'string' ? value : value?.rendered || '';

export const mediaItemToActivityAttachment = (item: MediaLibraryItem): ActivityAttachment => {
    const type = item.mime_type || item.mime || item.type || '';
    const isDiagram = item.iarf_media_kind === 'diagram' || type === 'image/svg+xml';
    const originalUrl =
        item.iarf_viewer_url ||
        item.iarf_network_file_url ||
        item.original_url ||
        item.source_url ||
        item.url ||
        '';
    const cardUrl =
        item.selectedUrl ||
        item.media_details?.sizes?.card?.source_url ||
        item.media_details?.sizes?.large?.source_url ||
        item.card_url ||
        item.source_url ||
        originalUrl;
    const width = Number(item.media_details?.width || item.width) || 0;
    const height = Number(item.media_details?.height || item.height) || 0;
    const caption = renderedText(item.caption)
        .replace(/<[^>]*>/g, '')
        .trim();
    const filename = item.filename || item.media_details?.file?.split(/[\\/]/).pop();

    return {
        url: cardUrl,
        original_url: originalUrl,
        card_url: cardUrl,
        viewer_url: originalUrl,
        download_url: item.iarf_download_url || item.download_url || originalUrl,
        media_kind: isDiagram ? 'diagram' : type.startsWith('image/') ? 'photo' : 'file',
        type,
        filename,
        name:
            (!type.startsWith('image/') && !type.startsWith('video/') ? filename : '') ||
            renderedText(item.title) ||
            filename ||
            item.slug ||
            (isDiagram ? 'Diagram' : 'File'),
        alt_text: item.alt_text || '',
        caption,
        thumbnail:
            item.media_details?.sizes?.medium?.source_url || item.thumbnail || cardUrl || null,
        attachment_id: Number(item.id || item.attachment_id) || 0,
        width,
        height,
        aspect_ratio: width > 0 && height > 0 ? width / height : null,
    };
};
