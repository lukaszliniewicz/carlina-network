import fs from 'node:fs';

const root = new URL('../../src/features/lms/pages/CourseView/', import.meta.url);

/** The course page's own files; the texts' folder has its contracts in lms-course-texts. */
export const courseViewFiles = ['', 'header/', 'tabs/'].flatMap((folder) =>
    fs
        .readdirSync(new URL(folder || '.', root))
        .filter((name) => /\.tsx?$/.test(name))
        .map((name) => `${folder}${name}`),
);

export const readCourseView = (file) => fs.readFileSync(new URL(file, root), 'utf8');

/** The whole page as one text: for what no part of it may hold, or only one of them. */
export const courseViewSource = () => courseViewFiles.map(readCourseView).join('\n');
