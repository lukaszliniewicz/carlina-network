import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

test('the current registration write contract does not assume that Signal is an enabled BuddyPress option', () => {
    const register = read('src/features/directory/pages/Register.tsx');
    const registrationPreset = read('../tests/fixtures/iarf-registration-composition.json');

    assert.doesNotMatch(register, /const appsList = \[[^\]]*Signal/);
    assert.match(registrationPreset, /"id": "apps"[\s\S]*?"field_key": "iarf\.apps"/);
});
