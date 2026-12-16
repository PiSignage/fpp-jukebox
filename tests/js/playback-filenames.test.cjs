const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createBrowserHarness } = require('../support/browser-harness.cjs');

for (const id of ['Amazing Grace.fseq', 'A+B%20C.fseq', "Étoile d'hiver.fseq", 'Christmas Video.mp4']) {
    test(`touchscreen sends the literal content ID: ${id}`, async () => {
        const browser = await createBrowserHarness();
        browser.run('jukeboxConnected = true; jukeboxWasAvailable = true; queueEnabled = true; currentSequence = { id: "A" }; playbackStarted = true;');
        browser.expect('play', { success: true, queued: true, sequence: id, title: 'Guest selection', position: 1 }, { method: 'POST' });
        await browser.run(`playSequence(${JSON.stringify({ id, title: 'Guest selection' })})`);
        await browser.settle();
        assert.deepEqual(JSON.parse(browser.requests.at(-1).body), { sequence: id });
        assert.equal(browser.run('currentSequence.id'), 'A');
        browser.assertConsumed();
    });
}
