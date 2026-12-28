import assert from 'node:assert/strict';
import test from 'node:test';
import {
    ALLOWED_LICENCES,
    detectLicenceFamily,
    licencesFor,
    textFamilyOf,
} from './third-party-licences.mjs';

test('a licence on the allow list is named as it is, and an AND names each part', () => {
    assert.deepEqual(licencesFor('MIT', 'pkg 1.0.0'), ['MIT']);
    assert.deepEqual(licencesFor('Apache-2.0 AND MIT', 'pkg 1.0.0'), ['Apache-2.0', 'MIT']);
});

test('an OR is used under its first allowed alternative, whichever side it is on', () => {
    assert.deepEqual(licencesFor('(GPL-2.0-only OR MIT)', 'pkg 1.0.0'), ['MIT']);
    assert.deepEqual(licencesFor('(MIT OR GPL-3.0-or-later)', 'pkg 1.0.0'), ['MIT']);
});

test('a licence that is not allowed, alone or inside an AND, stops the packaging', () => {
    assert.throws(
        () => licencesFor('EPL-2.0', 'elkjs 1.0.0'),
        /elkjs 1\.0\.0 is under "EPL-2\.0", which is not an allowed licence/,
    );
    assert.throws(
        () => licencesFor('(MIT AND EPL-2.0)', 'pkg 1.0.0'),
        /pkg 1\.0\.0 is under "\(MIT AND EPL-2\.0\)"/,
    );
});

test('an exception and a broken expression stop the packaging', () => {
    assert.throws(
        () => licencesFor('GPL-2.0-or-later WITH Classpath-exception-2.0', 'pkg 1.0.0'),
        /Licence exceptions are not supported/,
    );
    assert.throws(() => licencesFor('MIT AND', 'pkg 1.0.0'), /Cannot read the licence expression/);
    assert.throws(() => licencesFor('(MIT', 'pkg 1.0.0'), /Cannot read the licence expression/);
});

test('every allowed licence says in one line why it fits with GPL 3 or later', () => {
    for (const [licence, reason] of ALLOWED_LICENCES) {
        assert.ok(reason.length > 20, `${licence} needs a reason`);
        assert.doesNotMatch(reason, /\n/, `${licence} reason must be one line`);
    }
});

test('a licence file is recognised by its wording, wrapped lines included', () => {
    const bsd2 = [
        'Redistribution and use in source and binary forms, with or without',
        'modification, are permitted provided that the following conditions are',
        'met:',
    ].join('\n');
    const bsd3 = `${bsd2}\n\n* Neither the name of the copyright holder nor the names of its\n  contributors may be used to endorse or promote products derived from this software.\n`;
    assert.equal(detectLicenceFamily(bsd2), 'BSD-2-Clause');
    assert.equal(detectLicenceFamily(bsd3), 'BSD-3-Clause');
    assert.equal(
        detectLicenceFamily(
            'GNU GENERAL PUBLIC LICENSE\n                       Version 3, 29 June 2007',
        ),
        'GPL-3.0',
    );
    assert.equal(
        detectLicenceFamily('GNU LESSER GENERAL PUBLIC LICENSE\nVersion 2.1, February 1999'),
        'LGPL-2.1',
    );
    assert.equal(detectLicenceFamily('Something the check does not know'), null);
});

test('a GPL-or-later licence is found in the text of its family', () => {
    assert.equal(textFamilyOf('GPL-2.0-or-later'), 'GPL-2.0');
    assert.equal(textFamilyOf('GPL-3.0-or-later'), 'GPL-3.0');
    assert.equal(textFamilyOf('MIT'), 'MIT');
});
