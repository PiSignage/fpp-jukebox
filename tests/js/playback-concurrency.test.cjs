const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createBrowserHarness } = require('../support/browser-harness.cjs');

async function tablet() {
    const browser = await createBrowserHarness();
    browser.run('queueEnabled = true; jukeboxWasAvailable = true; jukeboxConnected = true; currentSequence = { id: "Song A" }; playbackStarted = true;');
    return browser;
}

test('rapid double tap while queueing sends only one request and preserves Now Playing', async () => {
    const browser = await tablet();
    browser.expect('play', { success: true, queued: true, startQueue: false, title: 'Song B', position: 1 }, { method: 'POST' });
    await browser.run('Promise.all([playSequence({ id: "Song B" }), playSequence({ id: "Song B" })])');
    assert.equal(browser.requests.filter(request => request.url.endsWith('/play')).length, 1);
    assert.equal(browser.run('currentSequence.id'), 'Song A');
    assert.equal(browser.run('selectionRequestRunning'), false);
    browser.assertConsumed();
});

test('rapid selection of a different song cannot replace a pending local request', async () => {
    const browser = await tablet();
    browser.expect('play', { success: true, queued: true, startQueue: false, title: 'Song B', position: 1 }, { method: 'POST' });
    await browser.run('Promise.all([playSequence({ id: "Song B" }), playSequence({ id: "Song C" })])');
    const sent = browser.requests.filter(request => request.url.endsWith('/play'));
    assert.equal(sent.length, 1);
    assert.equal(JSON.parse(sent[0].body).sequence, 'Song B');
    assert.equal(browser.run('currentSequence.id'), 'Song A');
    browser.assertConsumed();
});

test('a busy response releases local selection guard so the visitor can try again', async () => {
    const browser = await tablet();
    browser.expect('play', { success: false, message: 'Jukebox busy' }, { method: 'POST', status: 503 });
    await browser.run('playSequence({ id: "Song B" })');
    assert.equal(browser.run('selectionRequestRunning'), false);
    assert.equal(browser.run('currentSequence.id'), 'Song A');
    browser.expect('play', { success: true, queued: true, startQueue: false, title: 'Song B', position: 1 }, { method: 'POST' });
    await browser.run('playSequence({ id: "Song B" })');
    assert.equal(browser.run('selectionRequestRunning'), false);
    assert.equal(browser.requests.filter(request => request.url.endsWith('/play')).length, 2);
    browser.assertConsumed();
});
