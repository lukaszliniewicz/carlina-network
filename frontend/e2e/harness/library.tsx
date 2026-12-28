import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import '@free-library/src/index.css';
import ItemLocalizationPanel from '@free-library/src/components/form/ItemLocalizationPanel';
import VideoPlayer from '@free-library/src/components/item-view/VideoPlayer';
import { SettingsProvider } from '@free-library/src/contexts/SettingsContext';

declare global {
  interface Window {
    __youtubePlayerConfigs: Array<{ videoId: string; playerVars: Record<string, unknown> }>;
    __youtubePlayerEvents: string[];
    YT: any;
  }
}

window.__youtubePlayerConfigs = [];
window.__youtubePlayerEvents = [];

class FakeYouTubePlayer {
  private iframe: HTMLIFrameElement;
  private currentTime = 42;

  constructor(container: HTMLElement, config: any) {
    window.__youtubePlayerConfigs.push({ videoId: config.videoId, playerVars: { ...config.playerVars } });
    this.iframe = document.createElement('iframe');
    this.iframe.title = `Fake YouTube ${config.videoId}`;
    this.iframe.dataset.videoId = config.videoId;
    container.appendChild(this.iframe);
    window.setTimeout(() => config.events?.onReady?.({ target: this }), 0);
  }

  getCurrentTime() { return this.currentTime; }
  seekTo(value: number) { this.currentTime = value; window.__youtubePlayerEvents.push(`seek:${value}`); }
  unloadModule(value: string) { window.__youtubePlayerEvents.push(`unload:${value}`); }
  getIframe() { return this.iframe; }
  destroy() { this.iframe.remove(); window.__youtubePlayerEvents.push('destroy'); }
}

window.YT = { Player: FakeYouTubePlayer };
apiFetch.use(apiFetch.createRootURLMiddleware(`${window.location.origin}/wp-json/free-library/v1/`));
apiFetch.use((options: any, next: any) => {
  const path = String(options.path || '').replace(/^\/+/, '');
  if (path === 'items/91?context=edit') {
    return Promise.resolve({
      id: 91,
      title: 'Congress keynote: Freedom of conscience',
      description: '<p>A recorded lecture from the 2026 IARF Congress.</p>',
      source_language: 'en',
      source_hash: 'c'.repeat(64),
      content_revision: 4,
      capabilities: { approve_localizations: true },
    });
  }
  if (path === 'languages') {
    return Promise.resolve([
      { language_code: 'en', english_name: 'English', native_name: 'English' },
      { language_code: 'pl', english_name: 'Polish', native_name: 'Polski' },
      { language_code: 'de', english_name: 'German', native_name: 'Deutsch' },
    ]);
  }
  if (path === 'items/91/localizations?context=edit') {
    return Promise.resolve({
      source_hash: 'c'.repeat(64),
      content_revision: 4,
      localizations: [{
        id: 910,
        language_code: 'pl',
        title: 'Wykład kongresowy: Wolność sumienia',
        description: '<p>Polskie tłumaczenie opisu nagrania.</p>',
        workflow_status: 'draft',
        source_hash: 'c'.repeat(64),
        content_revision: 2,
      }],
    });
  }
  return next(options);
});

const settings: any = {
  rest_url: `${window.location.origin}/wp-json/free-library/v1/`,
  rest_nonce: 'local-e2e-nonce',
  is_logged_in: true,
  user_id: 7,
  access_visibility: 'public',
  library_page_url: '/library/',
  login_url: '/wp-login.php',
  gdrive_only_uploads: '',
  gdrive_enabled: true,
  youtube_enabled: true,
  video_stream_provider: 'youtube',
  video_archive_provider: 'local',
  is_editor_or_admin: true,
  features: { localization: true, localization_ready: true, variant_player: true },
};

const youtubeItem: any = {
  id: 88,
  title: 'Localized YouTube recording',
  description: '',
  media_type: 'video',
  permalink: '/library/localized-youtube-recording/',
  is_recommendation: false,
  access_level: 'public',
  source_language: 'en',
  resolved_language: 'pl',
  versions: [],
  media_tracks: [
    {
      id: 201,
      role: 'main', language: 'en', timeline_group: 'original', readiness_status: 'ready', is_default: true,
      sources: [{ source_type: 'youtube', source_value: 'ENGLISH0001', readiness_status: 'ready' }],
    },
    {
      id: 202,
      role: 'dub', language: 'pl', label: 'Polski', timeline_group: 'original', readiness_status: 'ready',
      sources: [{ source_type: 'youtube', source_value: 'POLISH00001', readiness_status: 'ready' }],
    },
    { id: 203, role: 'subtitle', language: 'en', timeline_group: 'original', readiness_status: 'ready', url: '/fixtures/original-en.vtt' },
    { id: 204, role: 'subtitle', language: 'pl', timeline_group: 'original', readiness_status: 'ready', url: '/fixtures/original-pl.vtt' },
  ],
};

const localItem: any = {
  id: 89,
  title: 'Localized local recording',
  description: '',
  media_type: 'video',
  permalink: '/library/localized-local-recording/',
  is_recommendation: false,
  access_level: 'public',
  source_language: 'en',
  resolved_language: 'pl',
  versions: [],
  media_tracks: [
    { id: 301, role: 'main', language: 'en', timeline_group: 'original', readiness_status: 'ready', is_default: true, sources: [{ source_type: 'url', url: '/fixtures/library-en.mp4' }] },
    { id: 302, role: 'dub', language: 'pl', label: 'Polski', timeline_group: 'original', readiness_status: 'ready', sources: [{ source_type: 'url', url: '/fixtures/library-pl.mp4' }] },
    { id: 303, role: 'subtitle', language: 'en', timeline_group: 'original', readiness_status: 'ready', url: '/fixtures/original-en.vtt' },
    { id: 304, role: 'subtitle', language: 'pl', timeline_group: 'original', readiness_status: 'ready', url: '/fixtures/original-pl.vtt' },
  ],
};

const emptyItem: any = {
  id: 90,
  title: 'Document without video',
  description: '',
  media_type: 'document',
  permalink: '/library/document-without-video/',
  is_recommendation: false,
  access_level: 'public',
  youtube_id: 'undefined',
  versions: [{ id: 901, version_role: 'translated_document', source_type: 'url', file_type: 'application/pdf', url: '/fixtures/document.pdf' }],
};

function Harness() {
  const [mediaOpened, setMediaOpened] = useState(false);

  return (
    <SettingsProvider settings={settings}>
      <main className="free-library-app-scope min-h-screen bg-slate-100 p-6">
        <section className="mb-10 rounded-xl bg-white p-5" data-testid="library-localization-editor">
          <h1 className="mb-4 text-xl font-bold">Library translation workspace</h1>
          <ItemLocalizationPanel itemId={91} onOpenMedia={() => setMediaOpened(true)} />
          {mediaOpened && (
            <div className="rounded-lg border border-indigo-200 bg-indigo-50 p-4 font-bold text-indigo-900" data-testid="library-media-opened">
              Content step opened for subtitles, translated files, or a voiceover video.
            </div>
          )}
        </section>
        <section className="mb-10 rounded-xl bg-white p-5" data-testid="library-youtube-player">
          <h1 className="mb-4 text-xl font-bold">Library YouTube variant player</h1>
          <VideoPlayer item={youtubeItem} contentLanguage="pl" />
        </section>
        <section className="mb-10 rounded-xl bg-white p-5" data-testid="library-local-player">
          <h1 className="mb-4 text-xl font-bold">Library local variant player</h1>
          <VideoPlayer item={localItem} contentLanguage="pl" />
        </section>
        <section className="rounded-xl bg-white p-5" data-testid="library-empty-player">
          <h1>Invalid legacy provider values</h1>
          <VideoPlayer item={emptyItem} contentLanguage="pl" />
        </section>
      </main>
    </SettingsProvider>
  );
}

createRoot(document.getElementById('root')!).render(<Harness />);
