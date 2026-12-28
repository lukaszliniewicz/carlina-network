import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { courseWizardSource } from './helpers/course-wizard-source.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

test('the hour-before reminder is a course setting under the 24-hour one', () => {
    const wizard = courseWizardSource();
    const schema = read('src/features/lms/pages/CourseWizard/courseWizardTypes.ts');
    assert.match(schema, /hour_before_reminder: z\.boolean\(\)\.optional\(\)/);
    assert.match(wizard, /hour_before_reminder: course\.hour_before_reminder == 1/);
    // It sits below Enable 24h Session Reminders and only counts with it.
    const day = wizard.indexOf("registerBasic('enable_reminders')");
    const hour = wizard.indexOf("registerBasic('hour_before_reminder')");
    assert(day > 0 && hour > day, 'the hour-before switch follows the 24-hour one');
    assert.match(wizard.slice(hour, hour + 200), /disabled=\{!remindersOn\}/);
    assert.match(wizard, /Also remind them an hour before/);
});

test('no site-wide hour-before switch remains in the E-Learning settings', () => {
    const settings = read('src/features/lms/pages/CourseCatalog/CatalogueSettingsPanel.tsx');
    const api = read('src/api/lms.ts');
    assert.doesNotMatch(settings, /ReminderSettingsPanel|hour_before/);
    assert.doesNotMatch(api, /hour_before_reminders_enabled/);
    assert.match(api, /hour_before_reminder\?: boolean;/);
});
