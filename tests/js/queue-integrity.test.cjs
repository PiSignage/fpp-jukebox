const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createBrowserHarness } = require('../support/browser-harness.cjs');

const status = (playlist, extra = {}) => ({
    success: true, available: true, enabled: true, scheduled: true,
    playing: true, statusName: 'playing', playlist, lockoutRemaining: 0, ...extra,
});

test('a selection arriving during the idle queue gap starts the waiting head, not itself', async () => {
    const browser = await createBrowserHarness();
    browser.run('queueEnabled = true; jukeboxWasAvailable = true; jukeboxConnected = true;');
    browser.expect('status', status(null, { playing: false }));
    browser.expect('play', { success: true, queued: true, startQueue: true, sequence: 'Song C', title: 'Song C', position: 3 }, { method: 'POST' });
    browser.expect('config', { success: true, config: { queueEnabled: true } });
    browser.expect('queue/next', { success: true, queued: true, sequence: 'Song A', title: 'Song A' }, { method: 'POST' });
    browser.expect('status', status('Song A.fseq'));
    await browser.run('playSequence({ id: "Song C", title: "Song C" })');
    await browser.settle();
    assert.equal(browser.run('currentSequence.id'), 'Song A');
    assert.equal(browser.run('playbackStarted'), true);
    browser.assertConsumed();
});

test('a tablet that has not detected another guest song does not show its queued selection as playing', async () => {
    const browser = await createBrowserHarness();
    browser.run('queueEnabled = true; jukeboxWasAvailable = true; jukeboxConnected = true;');
    browser.expect('status', status('Song A.fseq'));
    browser.expect('play', { success: true, queued: true, startQueue: false, sequence: 'Song B', title: 'Song B', position: 1 }, { method: 'POST' });
    await browser.run('playSequence({ id: "Song B", title: "Song B" })');
    assert.equal(browser.run('currentSequence'), null);
    assert.equal(browser.run('playbackStarted'), false);
    browser.assertConsumed();
});

test('a queued selection leaves already playing guest state untouched', async () => {
    const browser = await createBrowserHarness();
    browser.run('queueEnabled = true; jukeboxWasAvailable = true; jukeboxConnected = true; currentSequence = { id: "Song A" }; playbackStarted = true;');
    browser.expect('play', { success: true, queued: true, startQueue: false, sequence: 'Song B', title: 'Song B', position: 1 }, { method: 'POST' });
    await browser.run('playSequence({ id: "Song B", title: "Song B" })');
    assert.equal(browser.run('currentSequence.id'), 'Song A');
    assert.equal(browser.run('playbackStarted'), true);
    browser.assertConsumed();
});

test('full enabled queue disables song buttons during idle and frees them when a slot opens', async () => {
    const classes = new Set();
    const song = { disabled: false, classList: {
        add: name => classes.add(name), remove: name => classes.delete(name)
    } };
    const browser = await createBrowserHarness({ songButtons: [song] });
    browser.run('queueEnabled = true; jukeboxWasAvailable = true; jukeboxConnected = true; currentSequence = null;');
    browser.run('updateQueueAvailability(true)');
    assert.equal(song.disabled, true);
    assert.equal(classes.has('queue-full'), true);
    browser.run('updateQueueAvailability(false)');
    assert.equal(song.disabled, false);
    assert.equal(classes.has('queue-full'), false);
    browser.assertConsumed();
});

test('disabled queue does not block song buttons because of retained waiting entries', async () => {
    const classes = new Set(['queue-full']);
    const song = { disabled: true, classList: {
        add: name => classes.add(name), remove: name => classes.delete(name)
    } };
    const browser = await createBrowserHarness({ songButtons: [song] });
    browser.run('queueEnabled = false; jukeboxWasAvailable = true; jukeboxConnected = true;');
    browser.run('updateQueueAvailability(true)');
    assert.equal(song.disabled, false);
    assert.equal(classes.has('queue-full'), false);
    browser.assertConsumed();
});
