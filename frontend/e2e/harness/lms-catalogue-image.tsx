import React, { useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { BrowserRouter } from 'react-router';
import CoverPositionDialog from '../../src/features/lms/components/CoverPositionDialog';
import CourseCatalogueImageDialog from '../../src/features/lms/components/CourseCatalogueImageDialog';
import { useCourseQuickEdit } from '../../src/features/lms/components/useCourseQuickEdit';
import {
    resolveCatalogueCardImage,
    hasCustomCatalogueImage,
} from '../../src/features/lms/utils/catalogueImage';
import { coverObjectPosition } from '../../src/shared/media/coverPosition';
import type { Course } from '../../src/types';
import '../../src/index.css';

const PORTRAIT = `data:image/svg+xml;utf8,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="800" height="1200"><rect width="800" height="1200" fill="#246fbd"/></svg>`)}`;
const LANDSCAPE = `data:image/svg+xml;utf8,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900"><rect width="1600" height="900" fill="#0e7a5f"/></svg>`)}`;

const customCourse = {
    id: 11,
    title: 'Custom card course',
    image_url: PORTRAIT,
    image_position: { x: 20, y: 80 },
    catalogue_image_url: LANDSCAPE,
    catalogue_image_attachment_id: 991,
    catalogue_image_thumbnail_path: '/thumbs/card.jpg',
    catalogue_image_position: { x: 90, y: 10 },
} as Course;

const fallbackCourse = {
    id: 12,
    title: 'Fallback card course',
    image_url: PORTRAIT,
    image_position: { x: 20, y: 80 },
    catalogue_image_position: { x: 5, y: 95 },
} as Course;

const legacyCourse = {
    id: 13,
    title: 'Legacy course',
    image_url: PORTRAIT,
    image_position: { x: 20, y: 80 },
} as Course;

// Realistic backend fallback projection: the effective catalogue URL carries
// the cover image (with the cover attachment id) plus uses_cover and an
// independent stored card crop.
const fallbackProjection = {
    id: 42,
    title: 'Fallback projection course',
    image_url: PORTRAIT,
    image_position: { x: 20, y: 80 },
    catalogue_image_url: PORTRAIT,
    catalogue_image_uses_cover: true,
    catalogue_image_attachment_id: 901,
    catalogue_image_thumbnail_path: '',
    catalogue_image_srcset: '',
    catalogue_image_position: { x: 5, y: 95 },
    content_revision: 7,
    capabilities: { can_manage_course: true },
} as unknown as Course;

const customProjection = {
    id: 42,
    title: 'Custom projection course',
    image_url: PORTRAIT,
    image_position: { x: 20, y: 80 },
    catalogue_image_url: LANDSCAPE,
    catalogue_image_uses_cover: false,
    catalogue_image_attachment_id: 991,
    catalogue_image_thumbnail_path: '/thumbs/card.jpg',
    catalogue_image_srcset: '',
    catalogue_image_position: { x: 90, y: 10 },
    content_revision: 7,
    capabilities: { can_manage_course: true },
} as unknown as Course;

function CatalogueDialogProbe({ course, buttonLabel }: { course: Course; buttonLabel: string }) {
    const [open, setOpen] = useState(false);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const { save, canPublish } = useCourseQuickEdit(course);
    return (
        <div style={{ margin: '8px 0' }}>
            <button
                ref={triggerRef}
                onClick={(event) => {
                    triggerRef.current = event.currentTarget;
                    setOpen(true);
                }}
            >
                {buttonLabel}
            </button>
            {open && (
                <CourseCatalogueImageDialog
                    course={course}
                    canPublish={canPublish}
                    onSaveCourse={save}
                    onClose={() => {
                        setOpen(false);
                        const trigger = triggerRef.current;
                        window.setTimeout(() => trigger?.focus(), 0);
                    }}
                />
            )}
        </div>
    );
}

function Harness() {
    const [canManage, setCanManage] = useState(true);
    const [dialogOpen, setDialogOpen] = useState(false);
    const [conflictMode, setConflictMode] = useState(false);
    const [saved, setSaved] = useState<string[]>([]);
    const [dialogKey, setDialogKey] = useState(0);
    const custom = resolveCatalogueCardImage(customCourse);
    const fallback = resolveCatalogueCardImage(fallbackCourse);
    const legacy = resolveCatalogueCardImage(legacyCourse);

    return (
        <main style={{ maxWidth: 900, margin: '20px auto', padding: 16 }}>
            <h1>Catalogue image harness</h1>
            <label style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                <input
                    type="checkbox"
                    checked={canManage}
                    onChange={(event) => setCanManage(event.target.checked)}
                />
                Can manage course
            </label>
            <section aria-label="card previews">
                <figure style={{ margin: '16px 0' }}>
                    <img
                        data-testid="card-custom"
                        src={custom.url}
                        style={{ objectPosition: coverObjectPosition(custom.position) }}
                        alt={custom.alt}
                    />
                    <figcaption>
                        custom:{custom.url === LANDSCAPE ? 'dedicated' : 'wrong'} crop:
                        {custom.position.x},{custom.position.y} customFlag:
                        {String(hasCustomCatalogueImage(customCourse))}
                    </figcaption>
                </figure>
                <figure style={{ margin: '16px 0' }}>
                    <img
                        data-testid="card-fallback"
                        src={fallback.url}
                        style={{ objectPosition: coverObjectPosition(fallback.position) }}
                        alt={fallback.alt}
                    />
                    <figcaption>
                        fallback:{fallback.url === PORTRAIT ? 'page-cover' : 'wrong'} crop:
                        {fallback.position.x},{fallback.position.y}
                    </figcaption>
                </figure>
                <figure style={{ margin: '16px 0' }}>
                    <img
                        data-testid="card-legacy"
                        src={legacy.url}
                        style={{ objectPosition: coverObjectPosition(legacy.position) }}
                        alt={legacy.alt}
                    />
                    <figcaption>
                        legacy:{legacy.url === PORTRAIT ? 'page-cover' : 'wrong'} crop:
                        {legacy.position.x},{legacy.position.y}
                    </figcaption>
                </figure>
            </section>
            {canManage && (
                <div style={{ display: 'flex', gap: 8 }}>
                    <button
                        onClick={() => {
                            setConflictMode(false);
                            setDialogKey((key) => key + 1);
                            setDialogOpen(true);
                        }}
                    >
                        Reposition cover
                    </button>
                    <button
                        onClick={() => {
                            setConflictMode(false);
                            setDialogKey((key) => key + 1);
                            setDialogOpen(true);
                        }}
                    >
                        Card image
                    </button>
                    <button
                        onClick={() => {
                            setConflictMode(true);
                            setDialogKey((key) => key + 1);
                            setDialogOpen(true);
                        }}
                    >
                        Card image conflict
                    </button>
                </div>
            )}
            <ul aria-label="saved positions">
                {saved.map((entry) => (
                    <li key={entry}>{entry}</li>
                ))}
            </ul>
            <section aria-label="catalogue dialog probes">
                <CatalogueDialogProbe
                    course={fallbackProjection}
                    buttonLabel="Open fallback catalogue editor"
                />
                <CatalogueDialogProbe
                    course={customProjection}
                    buttonLabel="Open custom catalogue editor"
                />
            </section>
            {dialogOpen && (
                <CoverPositionDialog
                    key={dialogKey}
                    imageUrl={PORTRAIT}
                    initialPosition={{ x: 5, y: 95 }}
                    surface="card"
                    saveLabel="Save to draft"
                    saveDescription="Saves to the working draft only."
                    onSave={(position) => {
                        if (conflictMode) {
                            const failure = Object.assign(new Error('Conflict'), {
                                response: { status: 409 },
                            });
                            throw failure;
                        }
                        setSaved((entries) => [...entries, `${position.x},${position.y}`]);
                    }}
                    onClose={() => setDialogOpen(false)}
                />
            )}
        </main>
    );
}

createRoot(document.getElementById('root')!).render(
    <QueryClientProvider client={new QueryClient()}>
        <BrowserRouter>
            <Harness />
        </BrowserRouter>
    </QueryClientProvider>,
);
