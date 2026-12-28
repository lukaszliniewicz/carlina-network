import ReactPlayer from 'react-player';
import type { PlayerEntry } from 'react-player/players';
import YouTubeVideo from 'youtube-video-element/react';

// Mount this adapter synchronously: its custom element starts loading as soon
// as src is assigned. Suspense can otherwise delay the config/event handlers
// until after YouTube has already read the initial locale and caption options.
ReactPlayer.addCustomPlayer?.({
    key: 'youtube',
    name: 'YouTube',
    canPlay: (src) => /^https:\/\/www\.youtube(?:-nocookie)?\.com\/watch\?v=/.test(src),
    // ReactPlayer translates width/height into CSS before forwarding props;
    // the provider's narrower numeric dimension types do not describe that path.
    player: YouTubeVideo as PlayerEntry['player'],
});

export default ReactPlayer;
