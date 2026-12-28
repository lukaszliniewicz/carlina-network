import { __ } from '@/shared/i18n/wordpress';
import ClickToPlayVideo from '@/shared/components/ClickToPlayVideo';
import { videoEmbedUrl } from '@/shared/utils/activityVideo';

interface YouTubePlayerProps {
    videoId: string;
}

/** A YouTube video in a post. Nothing is loaded from YouTube until its play button is pressed. */
export default function YouTubePlayer({ videoId }: YouTubePlayerProps) {
    const embedUrl =
        videoEmbedUrl(`https://www.youtube.com/watch?v=${encodeURIComponent(videoId)}`) ?? '';
    return (
        <ClickToPlayVideo
            embedUrl={embedUrl}
            title={
                /* translators: The name of an embedded YouTube video, read aloud by screen readers. */
                __('YouTube video', 'iarf-network')
            }
            playLabel={
                /* translators: The label of the button that starts an embedded YouTube video in the feed. */
                __('Play YouTube video', 'iarf-network')
            }
            className="my-3 rounded-xl"
        />
    );
}
