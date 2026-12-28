import assert from 'node:assert/strict';
import test from 'node:test';
import { canStartDriveAdoption } from '../src/features/lms/pages/CourseWizard/driveAdoptionPolicy.ts';

test('Drive adoption is allowed only when both editor forms are clean', () => {
    assert.equal(canStartDriveAdoption(false, false), true);
    assert.equal(canStartDriveAdoption(true, false), false);
    assert.equal(canStartDriveAdoption(false, true), false);
    assert.equal(canStartDriveAdoption(true, true), false);
});
