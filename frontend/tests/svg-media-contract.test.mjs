import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relative) => fs.readFileSync(path.join(root, relative), 'utf8');

test('media mapper preserves diagram identity and canonical viewer/download URLs', () => {
    const source = read('src/shared/utils/activityAttachments.ts');
    assert.match(source, /item\.iarf_media_kind === 'diagram'/);
    assert.match(source, /item\.iarf_viewer_url/);
    assert.match(source, /item\.iarf_download_url/);
    assert.match(source, /aspect_ratio/);
});

test('rich text images retain stable attachment and diagram metadata', () => {
    const source = read('src/shared/components/RichTextEditor.tsx');
    const extensions = read('src/shared/editor/richTextExtensions.ts');
    assert.match(extensions, /data-iarf-attachment-id/);
    assert.match(extensions, /data-iarf-media-kind/);
    assert.match(extensions, /data-iarf-viewer-url/);
    assert.match(extensions, /data-iarf-download-url/);
    assert.match(source, /returnObject/);
});

test('feed uses a non-cropping diagram card separate from photo collage', () => {
    const content = read('src/features/activity/components/ActivityAttachments.tsx');
    const gallery = read('src/features/activity/components/DiagramGallery.tsx');
    assert.match(content, /<DiagramGallery/);
    assert.match(content, /media_kind === 'diagram'/);
    assert.match(gallery, /object-contain/);
    assert.doesNotMatch(gallery, /object-cover/);
    assert.match(gallery, /Open diagram viewer/);
});

test('viewer offers diagram-scale zoom, anchored wheel zoom, pan, fit, actual pixels, and canvas modes', () => {
    const source = read('src/shared/components/Lightbox.tsx');
    assert.match(source, /const maxScale = isDiagram \? 16 : 6/);
    assert.match(source, /relativeX -\s*\(relativeX - current\.position\.x\)/);
    assert.match(source, /clampPosition/);
    assert.match(source, /handleTouchMove/);
    assert.match(source, /showActualPixels/);
    assert.match(source, /CanvasMode = 'grid' \| 'white' \| 'dark'/);
    assert.match(source, /useModalDialog\(onClose\)/);
    assert.match(source, /Scroll or pinch to zoom/);
});

test('media library identifies sanitized SVG diagrams and previews them without cropping', () => {
    const source = read('src/shared/components/MediaLibraryModal.tsx');
    assert.match(source, /mime_type === 'image\/svg\+xml'/);
    assert.match(source, /Sanitized SVG diagram/);
    assert.match(source, /object-contain/);
    assert.match(source, /const previewUrl = diagram/);
    assert.match(
        source,
        /item\.iarf_viewer_url \|\| item\.iarf_network_file_url \|\| item\.source_url/,
    );
    assert.match(source, /if \(isDiagram\(item\)\) return getCanonicalDiagramUrl\(item\)/);
    assert.match(source, /selectedSize: isDiagram\(s\) \? 'full' : insertSize/);
    assert.match(source, /!isDiagram\(editingItem\)/);
    assert.match(source, /\.svg/);
});

test('Photo posting mode accepts SVG diagrams as primary visual media', () => {
    const source = read('src/shared/components/PostUpdateModal.tsx');
    assert.match(source, /Post a Photo or Diagram/);
    assert.match(source, /Choose photos or diagrams/);
    const intake = read('src/shared/components/usePostMediaIntake.ts');
    assert.match(intake, /filter\(isPicture\)/);
    assert.match(read('src/shared/media/pictureFiles.ts'), /\.\(\?:heic\|heif\|svg\)/);
    assert.match(intake, /item\.iarf_media_kind === 'diagram'/);
    assert.match(
        intake,
        /item\.iarf_viewer_url \|\| item\.iarf_network_file_url \|\| item\.source_url/,
    );
    assert.match(intake, /selectedSize: isDiagram \? 'full' : insertSize/);
});
