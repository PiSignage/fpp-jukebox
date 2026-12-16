const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createBrowserHarness } = require('../support/browser-harness.cjs');

const status = (playlist, extra = {}) => ({
    success: true, available: true, enabled: true, scheduled: true,
    playing: true, statusName: 'playing', playlist, lockoutRemaining: 0, ...extra,
});

async function tablet(started = true) {
    const browser = await createBrowserHarness();
    browser.run(`queueEnabled = true; jukeboxWasAvailable = true;
        currentSequence = { id: "Song A", title: "Song A" };
        currentPlaylist = "Song A.fseq"; playbackStarted = ${started};
        playbackStartTime = ${started ? 'null' : 'Date.now()'};`);
    return browser;
}

test('temporary FPP status failures do not finish an active song or advance queue', async () => {
    const browser = await tablet();
    for (let i = 0; i < 4; i++) {
        browser.expect('status', { success: false, message: 'FPP unavailable' }, { status: 503 });
        await browser.run('checkPlaybackStatus()');
        assert.equal(browser.run('currentSequence.id'), 'Song A');
        assert.equal(browser.run('playbackStarted'), true);
    }
    browser.expect('status', status('Song A.fseq'));
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('statusFailureCount'), 0);
    assert.equal(browser.requests.filter(r => r.url.endsWith('/queue/next')).length, 0);
    browser.assertConsumed();
});

test('invalid successful status is not mistaken for idle playback', async () => {
    const browser = await tablet();
    browser.expect('status', { success: true });
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('currentSequence.id'), 'Song A');
    assert.equal(browser.run('playbackStarted'), true);
    assert.equal(browser.run('statusFailureCount'), 1);
    browser.assertConsumed();
});

test('a different guest filename does not confirm requested playback', async () => {
    const browser = await tablet(false);
    browser.expect('status', status('Wrong Song.fseq'));
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('playbackStarted'), false);
    browser.expect('status', status('Song A.fseq'));
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('playbackStarted'), true);
    browser.assertConsumed();
});

test('a repeated selection can be confirmed even when playlist name has not changed', async () => {
    const browser = await tablet(false);
    browser.expect('status', status('Song A.fseq'));
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('playbackStarted'), true);
    browser.assertConsumed();
});

test('video playback is detected using actual media filename, not generic playlist label', async () => {
    const browser = await tablet(false);
    browser.run('currentSequence = { id: "Video A.mp4" }; currentPlaylist = "Generated media";');
    browser.expect('status', status('Generated media', { contentFilename: 'Video B.mp4' }));
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('playbackStarted'), false);
    browser.expect('status', status('Generated media', { contentFilename: 'Video A.mp4' }));
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('playbackStarted'), true);
    browser.assertConsumed();
});

test('video recovery identifies the guest file when the playlist label differs', async () => {
    const browser = await createBrowserHarness();
    browser.expect('status', status('Generated media', { contentFilename: 'Video A.mp4', backgroundPlaying: false }));
    browser.expect('config', { success: true, config: { contentType: 'video' } });
    browser.expect('sequences', { success: true, sequences: [{ id: 'Video A.mp4', title: 'Video' }] });
    const state = await browser.run('detectInitialPlayback()');
    assert.equal(state.type, 'jukebox');
    assert.equal(state.sequence.id, 'Video A.mp4');
    browser.assertConsumed();
});

async function nextFailure(httpCode) {
    const browser = await tablet();
    browser.expect('config', { success: true, config: { queueEnabled: true } });
    browser.expect('queue/next', { success: false, message: 'Unable to start' }, { method: 'POST', status: httpCode });
    browser.expect('status', status('Background.fseq', { backgroundPlaying: true }));
    browser.expect('config', { success: true, config: { queueEnabled: true, backgroundSequence: 'Background' } });
    browser.expect('sequences', { success: true, sequences: [] });
    browser.expect('sequences', { success: true, sequences: [] });
    await browser.run('handlePlaybackFinished()');
    browser.assertConsumed();
    return browser;
}

test('temporarily unavailable queue request is retried after five seconds', async () => {
    const browser = await nextFailure(503);
    assert.equal(browser.run('currentSequence'), null);
    assert.notEqual(browser.run('queueRetryTimer'), null);
    browser.expect('config', { success: true, config: { queueEnabled: true } });
    browser.expect('queue/next', { success: true, queued: true, sequence: 'Song B', title: 'Song B' }, { method: 'POST' });
    browser.expect('status', status('Song B.fseq'));
    browser.clock.advance(5000);
    await browser.settle();
    assert.equal(browser.run('currentSequence.id'), 'Song B');
    assert.equal(browser.run('playbackStarted'), true);
    assert.equal(browser.run('queueRetryTimer'), null);
    browser.assertConsumed();
});

test('permanent queue failure does not schedule repeated playback attempts', async () => {
    const browser = await nextFailure(400);
    assert.equal(browser.run('queueRetryTimer'), null);
    browser.clock.advance(5000);
    await browser.settle();
    browser.assertConsumed();
});

test('pending temporary retry does not interrupt another guest selection', async () => {
    const browser = await nextFailure(503);
    browser.run('currentSequence = { id: "New Song" }; playbackStarted = true;');
    browser.clock.advance(5000);
    await browser.settle();
    assert.equal(browser.run('currentSequence.id'), 'New Song');
    browser.assertConsumed();
});

test('pending temporary retry does not restart a closed jukebox', async () => {
    const browser = await nextFailure(503);
    browser.run('jukeboxWasAvailable = false;');
    browser.clock.advance(5000);
    await browser.settle();
    assert.equal(browser.run('currentSequence'), null);
    browser.assertConsumed();
});
