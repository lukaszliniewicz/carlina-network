import { useState } from 'react';
import { __ } from '@/shared/i18n/wordpress';
import Icon from '@/shared/components/Icon';
import Lightbox from '@/shared/components/Lightbox';
import type { ActivityAttachment } from '@/types';
import { mediaIdentity } from '../utils/mediaIdentity';
import DiagramGallery from './DiagramGallery';
import PhotoCollage from './PhotoCollage';

type OpenLightbox = (pictures: ActivityAttachment[], index: number) => void;

interface PictureGroup {
    kind: 'diagram' | 'photo';
    items: ActivityAttachment[];
}

const kindOf = (picture: ActivityAttachment): PictureGroup['kind'] =>
    picture.media_kind === 'diagram' || picture.type === 'image/svg+xml' ? 'diagram' : 'photo';

/** Pictures in their order: neighbouring photos make a collage, diagrams are shown whole. */
export function PictureGroups({
    pictures,
    openLightbox,
}: {
    pictures: ActivityAttachment[];
    openLightbox: OpenLightbox;
}) {
    const groups: PictureGroup[] = [];
    for (const picture of pictures) {
        const last = groups.at(-1);
        if (last?.kind === kindOf(picture)) last.items.push(picture);
        else groups.push({ kind: kindOf(picture), items: [picture] });
    }
    return groups.map((group) => {
        const key = `${group.kind}:${group.items.map(mediaIdentity).join('|')}`;
        return group.kind === 'diagram' ? (
            <DiagramGallery
                key={key}
                diagrams={group.items}
                onOpenViewer={(index) => openLightbox(group.items, index)}
            />
        ) : (
            <PhotoCollage
                key={key}
                images={group.items}
                onOpenLightbox={(index) => openLightbox(group.items, index)}
            />
        );
    });
}

interface Props {
    attachments?: ActivityAttachment[];
    /** A post in the feed shares one viewer with its text. Without it, the files open one of their own. */
    openLightbox?: OpenLightbox;
    className?: string;
}

/** The photos, videos and files sent with a post or a reply. */
export default function ActivityAttachments({
    attachments,
    openLightbox,
    className = 'mt-3',
}: Props) {
    const [viewer, setViewer] = useState<{ pictures: ActivityAttachment[]; index: number } | null>(
        null,
    );
    const list = (attachments ?? []).filter((attachment) => Boolean(attachment?.type));
    if (list.length === 0) return null;
    const pictures = list.filter(({ type }) => type.startsWith('image'));
    const videos = list.filter(({ type }) => type.startsWith('video'));
    const files = list.filter(({ type }) => !/^(?:image|video)/.test(type));
    return (
        <div className={`${className} space-y-3`}>
            <PictureGroups
                pictures={pictures}
                openLightbox={
                    openLightbox ?? ((chosen, index) => setViewer({ pictures: chosen, index }))
                }
            />
            {videos.map((vid) => (
                <div
                    key={mediaIdentity(vid)}
                    className="aspect-video bg-black rounded-xl overflow-hidden shadow-sm"
                >
                    <video
                        src={vid.url}
                        controls
                        playsInline
                        className="w-full h-full"
                        poster={vid.thumbnail || ''}
                    />
                </div>
            ))}

            {files.length > 0 && (
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    {files.map((file) => (
                        <a
                            key={mediaIdentity(file)}
                            href={file.url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="flex items-center gap-3 p-3 bg-white border border-gray-200 rounded-lg hover:border-primary hover:shadow-sm transition-all group"
                        >
                            <div className="w-10 h-10 rounded bg-gray-100 flex items-center justify-center text-gray-500 group-hover:text-primary transition-colors">
                                <Icon
                                    name={file.type.includes('pdf') ? 'file-pdf' : 'file-lines'}
                                    className="text-xl"
                                />
                            </div>
                            <div className="flex-1 min-w-0">
                                <div className="text-sm font-bold text-gray-800 truncate group-hover:text-primary">
                                    {file.name}
                                </div>
                                <div className="text-xs text-gray-500 uppercase">
                                    {__('Download', 'iarf-network')}
                                </div>
                            </div>
                            <Icon
                                name="download"
                                className="text-gray-300 group-hover:text-primary"
                            />
                        </a>
                    ))}
                </div>
            )}
            {viewer && (
                <Lightbox
                    images={viewer.pictures}
                    initialIndex={viewer.index}
                    onClose={() => setViewer(null)}
                />
            )}
        </div>
    );
}
