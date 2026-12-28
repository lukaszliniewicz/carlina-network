import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import LocalizedMediaPlayer from '../../src/features/lms/components/LocalizedMediaPlayer';
import type { Course, CourseMediaTrack, CourseSyllabusItem } from '../../src/types';
import { sessionRecordingTracks } from '../../src/features/lms/utils/recordingPlan';
import '../../src/index.css';

const fake = { position: 0, playing: false, readyDelay: 0, configs: [] as unknown[] };
Object.assign(window, { mediaFake: fake });
class FakeYouTubePlayer {
  private iframe: HTMLIFrameElement;
  constructor(container: HTMLElement, config: any) {
    // v3 passes an existing iframe; v2 passed a host and playerVars.
    if (container instanceof HTMLIFrameElement) {
      const url = new URL(container.src);
      config.videoId = url.pathname.split('/').pop();
      config.playerVars = Object.fromEntries(url.searchParams);
      for (const key of ['cc_load_policy', 'start']) {
        if (config.playerVars[key] !== undefined) config.playerVars[key] = Number(config.playerVars[key]);
      }
    }
    fake.configs.push(config.playerVars);
    fake.position = Number(config.playerVars?.start || 0);
    this.iframe = container instanceof HTMLIFrameElement ? container : document.createElement('iframe');
    this.iframe.title = `YouTube ${config.videoId}`;
    if (container !== this.iframe) container.appendChild(this.iframe);
    setTimeout(() => config.events?.onReady?.({ target: this }), fake.readyDelay);
  }
  addEventListener() {}
  removeEventListener() {}
  getOption() { return []; }
  getVolume() { return 100; }
  getPlaybackRate() { return 1; }
  isMuted() { return false; }
  getCurrentTime() { return fake.position; }
  getPlayerState() { return fake.playing ? 1 : 2; }
  getDuration() { return 16; }
  getVideoLoadedFraction() { return 1; }
  getIframe() { return this.iframe; }
  seekTo(value: number) { fake.position = value; }
  playVideo() { fake.playing = true; }
  pauseVideo() { fake.playing = false; }
  stopVideo() { fake.playing = false; }
  destroy() { this.iframe.remove(); }
  setVolume() {} setPlaybackRate() {} setLoop() {} mute() {} unMute() {}
}
Object.assign(window, { YT: { loaded: 1, Player: FakeYouTubePlayer, PlayerState: { UNSTARTED: -1, ENDED: 0, PLAYING: 1, PAUSED: 2, BUFFERING: 3, CUED: 5 } } });

const params = new URLSearchParams(location.search);
const initialDelay = Number(params.get('ytDelay') ?? '0');
if (Number.isFinite(initialDelay) && initialDelay > 0) fake.readyDelay = initialDelay;
const capMode = params.get('cap') ?? 'default';

function Harness() {
  const [id, setId] = useState(121);
  const [version, setVersion] = useState(100);
  const [capVersion, setCapVersion] = useState(0);
  const [capsHidden, setCapsHidden] = useState(capMode === 'none');
  const tracks: CourseMediaTrack[] = ['en', 'de', 'fr'].map((language, index) => ({
    id: index + 1, role: index === 0 ? 'main' : 'dub', dub_mode: index === 0 ? undefined : 'separate_video',
    language, timeline_group: language === 'fr' ? 'recut' : 'same', readiness_status: 'ready', is_default: index === 0,
    sources: [
      { id: index * 10 + 1, provider: 'youtube', provider_ref: index === 0 ? 'ENGLISH0001' : 'GERMAN00001', is_default: true, readiness_status: 'ready' },
      { id: index * 10 + 2, provider: 'google_drive', source_url: `/fixtures/audio-${language}.webm`, library_version_id: version + index, readiness_status: 'ready' },
    ],
  }));
  if (params.get('defaultDub') === 'hu') {
    tracks.unshift({
      id: 50, role: 'dub', dub_mode: 'separate_video', language: 'hu',
      timeline_group: 'same', readiness_status: 'ready', is_default: true,
      sources: [
        { id: 501, provider: 'youtube', provider_ref: 'HUNGARY0001', is_default: true, readiness_status: 'ready' },
        { id: 502, provider: 'google_drive', source_url: '/fixtures/audio-hu.webm', readiness_status: 'ready' },
      ],
    });
    tracks[1].is_default = false;
  }
  const subtitleTracks: CourseMediaTrack[] = [];
  if (!capsHidden) {
    for (const [index, language] of ['en', 'de', 'fr'].entries()) {
      if (capMode === 'ytonly') {
        subtitleTracks.push({
          id: index + 10, role: 'subtitle' as const, language,
          timeline_group: language === 'fr' ? 'recut' : 'same', readiness_status: 'ready',
          sources: [{ id: index + 80, provider: 'youtube', provider_ref: `CAPTION${language.toUpperCase()}11`, readiness_status: 'ready' }],
        });
      } else if (capMode === 'multi' && language === 'en') {
        subtitleTracks.push({
          id: index + 10, role: 'subtitle' as const, language,
          timeline_group: 'same', readiness_status: 'ready',
          sources: [
            { id: 81, provider: 'youtube', provider_ref: 'ENGLISH0001', readiness_status: 'ready' },
            { id: 82, provider: 'library', source_url: '/fixtures/en-a.vtt', library_version_id: 200 + capVersion, readiness_status: 'ready' },
            { id: 83, provider: 'library', source_url: '/fixtures/en-b.vtt', library_version_id: 300 + capVersion, is_default: true, readiness_status: 'ready' },
          ],
        });
      } else {
        subtitleTracks.push({
          id: index + 10, role: 'subtitle' as const, language,
          timeline_group: language === 'fr' ? 'recut' : 'same', readiness_status: 'ready',
          sources: [{ id: index + 80, provider: 'library', source_url: `/fixtures/${language}.vtt`, library_version_id: index + 200 + capVersion * 1000, readiness_status: 'ready' }],
        });
      }
    }
  }
  tracks.push(...subtitleTracks);
  if (params.get('records') === 'working') {
    tracks.forEach(track => { track.language_code = track.language; delete track.language; });
  } else if (params.get('records') === 'published') {
    tracks.forEach(track => { delete track.id; });
  }
  const session: CourseSyllabusItem = { id, title: 'Media delivery', media_tracks: tracks };
  const course: Course = {
    id: 1, slug: 'media-delivery', title: 'Media delivery', description: '',
    type: 'live', status: 'published', instructor_id: 0, media_tracks: [], syllabus: [session],
  };
  return <main style={{ maxWidth: 850, margin: '20px auto' }}>
    <button onClick={() => setId(value => value + 1)}>Next recording</button>
    <button onClick={() => setVersion(value => value + 1)}>Replace video version</button>
    <button onClick={() => setCapVersion(value => value + 1)}>Replace caption version</button>
    <button onClick={() => setCapsHidden(value => !value)}>{capsHidden ? 'Restore captions' : 'Remove captions'}</button>
    <LocalizedMediaPlayer entity={{ id, source_language: 'en', media_tracks: sessionRecordingTracks(course, session) }} pageLanguage={new URLSearchParams(location.search).get('lang') || 'de'} />
  </main>;
}
createRoot(document.getElementById('root')!).render(<Harness />);
