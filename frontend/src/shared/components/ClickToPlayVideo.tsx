import { useState } from 'react';
import { playableVideoSrc } from '@/shared/utils/activityVideo';
import Icon from './Icon';

interface ClickToPlayVideoProps {
    /** The address the video was embedded with, on YouTube or Vimeo. */
    embedUrl: string;
    /** The video's name: the caption on the field and the title of the player. */
    title: string;
    /** What the play button says in full to a screen reader. */
    playLabel: string;
    className?: string;
    /** Called on the press instead of showing the player here, for a page that mounts its own player. */
    onPress?: () => void;
}

/**
 * A video as a dark field with a play button. The player is created by the press, so the page asks
 * nothing of the video's host before it. The field and the player share one box, so nothing moves.
 */
export default function ClickToPlayVideo({
    embedUrl,
    title,
    playLabel,
    className = '',
    onPress,
}: ClickToPlayVideoProps) {
    const [playing, setPlaying] = useState(false);
    const src = playableVideoSrc(embedUrl);
    if (!src) return null;

    return (
        <div className={`relative aspect-video w-full overflow-hidden bg-black ${className}`}>
            {playing ? (
                <iframe
                    src={src}
                    title={title}
                    allow="autoplay; encrypted-media; picture-in-picture; fullscreen"
                    allowFullScreen
                    referrerPolicy="strict-origin-when-cross-origin"
                    className="absolute inset-0 h-full w-full border-0"
                />
            ) : (
                <button
                    type="button"
                    aria-label={playLabel}
                    onClick={() => (onPress ? onPress() : setPlaying(true))}
                    className="group absolute inset-0 flex h-full w-full flex-col items-center justify-center gap-3 px-4 text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-white"
                >
                    <span className="flex h-14 w-14 items-center justify-center rounded-full bg-white/90 text-gray-900 transition-transform group-hover:scale-105">
                        <Icon name="play" />
                    </span>
                    <span className="max-w-full truncate text-sm font-semibold">{title}</span>
                </button>
            )}
        </div>
    );
}
