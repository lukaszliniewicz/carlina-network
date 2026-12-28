import { readdirSync, readFileSync } from 'node:fs';

const components = new URL(
    '../../src/features/lms/pages/CourseWizard/components/',
    import.meta.url,
);

/** The translation workspace's own source: its shell and the parts it is made of. */
export const translationWorkspaceSource = () =>
    [
        'TranslationWorkspace.tsx',
        ...readdirSync(new URL('translationWorkspace/', components))
            .sort()
            .map((file) => `translationWorkspace/${file}`),
    ]
        .map((file) => readFileSync(new URL(file, components), 'utf8'))
        .join('\n');
