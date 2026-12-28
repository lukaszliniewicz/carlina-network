import fs from 'node:fs';

const root = new URL('../../src/features/lms/pages/CourseWizard/', import.meta.url);

/** The wizard's own files, its plan folder included. */
export const courseWizardFiles = ['', 'plan/'].flatMap((folder) =>
    fs
        .readdirSync(new URL(folder || '.', root))
        .filter((name) => /\.tsx?$/.test(name))
        .map((name) => `${folder}${name}`),
);

export const readCourseWizard = (file) => fs.readFileSync(new URL(file, root), 'utf8');

/** The whole wizard as one text: for what no part of it may hold, or only one of them. */
export const courseWizardSource = () => courseWizardFiles.map(readCourseWizard).join('\n');
