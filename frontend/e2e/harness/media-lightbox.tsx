import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import '../../src/index.css';
import Lightbox, { type LightboxMedia } from '../../src/shared/components/Lightbox';

// WordPress supplies this singleton in production; this fixture stays English.
Object.assign(window, {
    wp: {
        i18n: {
            __: (text: string) => text,
            _x: (text: string) => text,
            _n: (single: string, plural: string, count: number) => (count === 1 ? single : plural),
            _nx: (single: string, plural: string, count: number) =>
                count === 1 ? single : plural,
            sprintf: (format: string, ...args: unknown[]) => {
                let next = 0;
                return format.replace(/%(?:(\d+)\$)?([%sdf])/g, (_match, position, type) => {
                    if (type === '%') return '%';
                    const value = args[position ? Number(position) - 1 : next++];
                    if (type === 'd') return String(Math.trunc(Number(value)) || 0);
                    if (type === 'f') return String(Number(value) || 0);
                    return String(value ?? '');
                });
            },
        },
    },
});

const VIDEO_URL = 'data:video/webm;base64,GkXfo59ChoEBQveBAULygQRC84EIQoKEd2VibUKHgQJChYECGFOAZwEAAAAAAAJOEU2bdLpNu4tTq4QVSalmU6yBoU27i1OrhBZUrmtTrIHYTbuMU6uEElTDZ1OsggElTbuMU6uEHFO7a1OsggI47AEAAAAAAABZAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAVSalmsirXsYMPQkBNgI1MYXZmNjIuMTIuMTAyV0GNTGF2ZjYyLjEyLjEwMkSJiEBpAAAAAAAAFlSua8iuAQAAAAAAAD/XgQFzxYgNkBP4KTao15yBACK1nIN1bmSIgQCGhVZfVlA5g4EBI+ODhAJiWgDgkLCBoLqBWpqBAlW5gQESVMNnQIBzc6BjwIBnyJpFo4dFTkNPREVSRIeNTGF2ZjYyLjEyLjEwMnNz2mPAi2PFiA2QE/gpNqjXZ8ilRaOHRU5DT0RFUkSHmExhdmM2Mi4yOC4xMDIgbGlidnB4LXZwOWfIoUWjiERVUkFUSU9ORIeTMDA6MDA6MDAuMjAwMDAwMDAwAB9DtnVAh+eBAKOmgQAAgIJJg0IACfAFlgA4JBwYSgAAMGAAAGc///9WRWTu4z4ZPgCjlYEAKACGAECSnABQAAADIAAAWfmG4KOVgQBQAIYAQJKcAE7gAAMgAABZ+Ybgo5WBAHgAhgBAkpwAUAAAAyAAAFn5huCjlYEAoACGAECSnABNQAADIAAAWfmG4BxTu2uRu4+zgQC3iveBAfGCAavwgQM=';

const MEDIA: LightboxMedia[] = [
  {
    url: VIDEO_URL,
    download_url: VIDEO_URL,
    type: 'video/webm',
    name: 'Working group update.webm',
  },
  {
    url: 'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" width="640" height="360"%3E%3Crect width="640" height="360" fill="%230f172a"/%3E%3Ctext x="320" y="190" text-anchor="middle" fill="white" font-size="28"%3EImage attachment%3C/text%3E%3C/svg%3E',
    type: 'image/svg+xml',
    name: 'Image attachment',
  },
];

function MediaLightboxHarness() {
  const [open, setOpen] = useState(true);

  return (
    <main className="iarf-network min-h-screen bg-slate-100 p-8">
      <button type="button" onClick={() => setOpen(true)}>Open media</button>
      {open && <Lightbox images={MEDIA} onClose={() => setOpen(false)} />}
    </main>
  );
}

createRoot(document.getElementById('root')!).render(<MediaLightboxHarness />);
