'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const dotenv = require('dotenv');
const Redis = require('ioredis');

const serverPath = path.join(__dirname, '..', 'server.js');
const server = fs.readFileSync(serverPath, 'utf8');

test('dotenv keeps existing, empty, and unset values isolated with quiet config', () => {
    const temporaryDirectory = fs.mkdtempSync(path.join(os.tmpdir(), 'iarf-dotenv-'));
    const envPath = path.join(temporaryDirectory, '.env');
    fs.writeFileSync(
        envPath,
        'SOCKET_TEST_EXISTING=from-file\nSOCKET_TEST_EMPTY=\nSOCKET_TEST_UNSET=from-file\n',
    );
    const isolatedEnvironment = {
        SOCKET_TEST_EXISTING: 'from-process',
        SOCKET_TEST_EMPTY: '',
    };
    const originalProcessValue = process.env.SOCKET_TEST_UNSET;
    const messages = [];
    const originalConsoleError = console.error;

    try {
        console.error = (...args) => messages.push(args.join(' '));
        const result = dotenv.config({
            path: envPath,
            processEnv: isolatedEnvironment,
            quiet: true,
        });

        assert.equal(result.error, undefined);
        assert.equal(isolatedEnvironment.SOCKET_TEST_EXISTING, 'from-process');
        assert.equal(isolatedEnvironment.SOCKET_TEST_EMPTY, '');
        assert.equal(isolatedEnvironment.SOCKET_TEST_UNSET, 'from-file');
        assert.equal(process.env.SOCKET_TEST_UNSET, originalProcessValue);
        assert.deepEqual(messages, []);
    } finally {
        console.error = originalConsoleError;
        fs.rmSync(temporaryDirectory, { recursive: true, force: true });
    }
});

test('ioredis 6 accepts the legacy RESP2 options without opening a socket', () => {
    const client = new Redis('redis://user:pass@127.0.0.1:63999', {
        lazyConnect: true,
        protocol: 2,
        replyMapping: 'legacy',
    });

    try {
        assert.equal(client.status, 'wait');
        assert.equal(client.connector.stream, undefined);
        assert.equal(client.options.lazyConnect, true);
        assert.equal(client.options.protocol, 2);
        assert.equal(client.options.replyMapping, 'legacy');
    } finally {
        client.disconnect();
    }
});

test('both real socket server Redis clients use the legacy reply contract', () => {
    const redisFactoryStart = server.indexOf('function redisClient()');
    const redisFactoryEnd = server.indexOf('\n}\n\nconst redisSub', redisFactoryStart);
    assert.notEqual(redisFactoryStart, -1);
    assert.notEqual(redisFactoryEnd, -1);

    const redisFactory = server.slice(redisFactoryStart, redisFactoryEnd);
    assert.match(redisFactory, /enableAutoPipelining:\s*true/);
    assert.match(redisFactory, /maxRetriesPerRequest:\s*2/);
    assert.match(redisFactory, /protocol:\s*2/);
    assert.match(redisFactory, /replyMapping:\s*['"]legacy['"]/);
    assert.equal((server.match(/const redis(?:Sub|Cache) = redisClient\(\);/g) || []).length, 2);
});
