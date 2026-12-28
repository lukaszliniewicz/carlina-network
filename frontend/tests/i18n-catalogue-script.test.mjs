import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { translationScript } from '../../scripts/i18n.mjs';

// A handle's catalogue file (languages/iarf-network-<locale>-<handle>.js) must do
// exactly what core's inline copy did: hand the messages to wp.i18n under the domain.
test('the catalogue script hands the messages to wp.i18n under its domain', () => {
    const jed = JSON.stringify({
        'translation-revision-date': '2026-12-07',
        domain: 'messages',
        locale_data: {
            messages: {
                '': { domain: 'messages', lang: 'de_DE_formal' },
                'Search IARF': ['IARF durchsuchen'],
                '</script> stays text': ['</script> bleibt Text'],
            },
        },
    });
    const calls = [];
    const sandbox = {
        wp: { i18n: { setLocaleData: (data, domain) => calls.push({ data, domain }) } },
    };
    const script = translationScript('iarf-network', jed);
    vm.runInNewContext(script, sandbox);
    assert.equal(calls.length, 1);
    assert.equal(calls[0].domain, 'iarf-network');
    assert.equal(calls[0].data[''].domain, 'iarf-network');
    // Arrays from the sandbox belong to another realm: compare their contents.
    assert.deepEqual([...calls[0].data['Search IARF']], ['IARF durchsuchen']);
    assert.deepEqual([...calls[0].data['</script> stays text']], ['</script> bleibt Text']);
    assert.doesNotMatch(script, /<\/script/i, 'written as WP-CLI writes catalogues');
});
