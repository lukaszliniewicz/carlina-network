import assert from 'node:assert/strict';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';

let resume;

before(async () => {
    const compiled = await build({
        entryPoints: [
            fileURLToPath(new URL('../src/shared/push/pushAlertsResume.ts', import.meta.url)),
        ],
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
    });
    const module = { exports: {} };
    new Function('module', 'exports', compiled.outputFiles[0].text)(module, module.exports);
    resume = module.exports;
});

class MemoryStorage {
    constructor() {
        this.map = new Map();
    }
    get length() {
        return this.map.size;
    }
    getItem(key) {
        return this.map.has(key) ? this.map.get(key) : null;
    }
    setItem(key, value) {
        this.map.set(key, String(value));
    }
    removeItem(key) {
        this.map.delete(key);
    }
}

const MEMBER = 7;
const OTHER = 8;
const KEY = 'iarf-network-push-resume-user';

/** A browser where alerts were on for MEMBER when they signed out. */
function remembered() {
    const storage = new MemoryStorage();
    resume.rememberBrowserAlerts(MEMBER, storage);
    return storage;
}

/** A registration whose outcome is `outcome()`: a value, or a thrown error. */
function registration(outcome) {
    const calls = { count: 0 };
    calls.register = async () => {
        calls.count += 1;
        return outcome();
    };
    return calls;
}

const registered = () => ({ deviceId: 'device-one' });
const nothingDone = () => null;
const refusedByServer = () => {
    throw Object.assign(new Error('Forbidden'), { response: { status: 403 } });
};
const refusedUnconfirmed = () => {
    throw Object.assign(new Error('Not confirmed'), { refused: true });
};
const noAnswer = () => {
    throw new Error('Network Error');
};

const signedInAsMember = { userId: MEMBER, eligible: true, permission: 'granted' };

test('remembering alerts keeps only the member id, and nobody signed in keeps nothing', () => {
    const storage = new MemoryStorage();
    resume.rememberBrowserAlerts(0, storage);
    assert.equal(storage.length, 0);
    resume.rememberBrowserAlerts(MEMBER, storage);
    assert.equal(storage.getItem(KEY), String(MEMBER));
    assert.equal(storage.length, 1);
});

test('the member who signs in again gets alerts back once, and the mark goes', async () => {
    const storage = remembered();
    const reg = registration(registered);
    const outcome = await resume.createPushResume(reg.register)(signedInAsMember, storage);
    assert.equal(outcome, 'registered');
    assert.equal(reg.count, 1);
    assert.equal(storage.getItem(KEY), null);
});

test('a refusal from the server drops the mark, and nothing is tried again', async () => {
    const storage = remembered();
    const reg = registration(refusedByServer);
    assert.equal(await resume.createPushResume(reg.register)(signedInAsMember, storage), 'refused');
    assert.equal(storage.getItem(KEY), null);
});

test('a server that answers without confirming the registration also drops the mark', async () => {
    const storage = remembered();
    const reg = registration(refusedUnconfirmed);
    assert.equal(await resume.createPushResume(reg.register)(signedInAsMember, storage), 'refused');
    assert.equal(storage.getItem(KEY), null);
});

test('no answer from the server keeps the mark for a later page load', async () => {
    const storage = remembered();
    const reg = registration(noAnswer);
    assert.equal(
        await resume.createPushResume(reg.register)(signedInAsMember, storage),
        'unfinished',
    );
    assert.equal(storage.getItem(KEY), String(MEMBER));
});

test('a registration the browser could not finish keeps the mark', async () => {
    const storage = remembered();
    const reg = registration(nothingDone);
    assert.equal(
        await resume.createPushResume(reg.register)(signedInAsMember, storage),
        'unfinished',
    );
    assert.equal(storage.getItem(KEY), String(MEMBER));
});

test('another member signing in drops the mark and registers nothing', async () => {
    const storage = remembered();
    const reg = registration(registered);
    const outcome = await resume.createPushResume(reg.register)(
        { ...signedInAsMember, userId: OTHER },
        storage,
    );
    assert.equal(outcome, 'dropped');
    assert.equal(reg.count, 0);
    assert.equal(storage.getItem(KEY), null);
});

test('notifications no longer granted drop the mark and register nothing', async () => {
    for (const permission of ['default', 'denied']) {
        const storage = remembered();
        const reg = registration(registered);
        const outcome = await resume.createPushResume(reg.register)(
            { ...signedInAsMember, permission },
            storage,
        );
        assert.equal(outcome, 'dropped', permission);
        assert.equal(reg.count, 0, permission);
        assert.equal(storage.getItem(KEY), null, permission);
    }
});

test('a member whose account cannot use alerts keeps the mark until it can', async () => {
    const storage = remembered();
    const reg = registration(registered);
    const outcome = await resume.createPushResume(reg.register)(
        { ...signedInAsMember, eligible: false },
        storage,
    );
    assert.equal(outcome, 'waiting');
    assert.equal(reg.count, 0);
    assert.equal(storage.getItem(KEY), String(MEMBER));
});

test('nobody signed in keeps the mark', async () => {
    const storage = remembered();
    const reg = registration(registered);
    assert.equal(
        await resume.createPushResume(reg.register)({ ...signedInAsMember, userId: 0 }, storage),
        'waiting',
    );
    assert.equal(reg.count, 0);
    assert.equal(storage.getItem(KEY), String(MEMBER));
});

test('without a mark nothing is registered', async () => {
    const reg = registration(registered);
    assert.equal(
        await resume.createPushResume(reg.register)(signedInAsMember, new MemoryStorage()),
        'none',
    );
    assert.equal(reg.count, 0);
});

test('a page load tries at most once', async () => {
    const storage = remembered();
    const reg = registration(noAnswer);
    const again = resume.createPushResume(reg.register);
    assert.equal(await again(signedInAsMember, storage), 'unfinished');
    assert.equal(await again(signedInAsMember, storage), 'repeat');
    assert.equal(reg.count, 1);
    assert.equal(storage.getItem(KEY), String(MEMBER));
});

test('removing alerts by hand ends the resume for good', async () => {
    const storage = remembered();
    resume.forgetBrowserAlerts(storage);
    const reg = registration(registered);
    assert.equal(await resume.createPushResume(reg.register)(signedInAsMember, storage), 'none');
    assert.equal(reg.count, 0);
});

test('storage that cannot be read is treated as no mark', async () => {
    const broken = {
        getItem() {
            throw new Error('Storage is blocked.');
        },
        setItem() {},
        removeItem() {},
    };
    const reg = registration(registered);
    assert.equal(await resume.createPushResume(reg.register)(signedInAsMember, broken), 'none');
    assert.equal(reg.count, 0);
});
