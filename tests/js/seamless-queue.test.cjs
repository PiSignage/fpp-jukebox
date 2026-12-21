const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createBrowserHarness } = require('../support/browser-harness.cjs');

const status = (playlist, extra = {}) => ({
    success: true, available: true, enabled: true, scheduled: true,
    queueEnabled: true, playing: true, statusName: 'playing',
    playlist, contentFilename: playlist, lockoutRemaining: 0,
    backgroundPlaying: false, ...extra,
});
const advance = (advanceState, extra = {}) => ({ success: true, advanceState, ...extra });

async function activeTablet() {
    const browser = await createBrowserHarness();
    browser.run('queueEnabled = true; jukeboxWasAvailable = true; ' +
        'currentSequence = {id: "Song A", title: "Song A"}; ' +
        'currentPlaylist = "Song A.fseq"; playbackStarted = true;');
    return browser;
}

test('ordinary status poll makes no extra advance request', async () => {
    const browser = await activeTablet();
    browser.expect('status', status('Song A.fseq', { advanceRequired: false }));
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('currentSequence.id'), 'Song A');
    browser.assertConsumed();
});

test('shared status poll submits exactly one advance request for concurrent monitors', async () => {
    const browser = await activeTablet();
    let release;
    const waitFor = new Promise(resolve => { release = resolve; });
    browser.expect('status', status('Song A.fseq', { advanceRequired: true }), { waitFor });
    browser.expect('queue/advance', advance('pending', { accepted: true }), { method: 'POST' });
    const first = browser.run('getJukeboxStatus()');
    const second = browser.run('getJukeboxStatus()');
    release();
    const results = await Promise.all([first, second]);
    assert.equal(results[0].pendingInsertion, true);
    assert.equal(results[1].pendingInsertion, true);
    assert.equal(browser.requests.filter(r => r.url.endsWith('/queue/advance')).length, 1);
    assert.equal(browser.run('currentSequence.id'), 'Song A');
    browser.assertConsumed();
});

test('a confirmed handoff updates Now Playing without an immediate playback command', async () => {
    const browser = await activeTablet();
    browser.expect('status', status('Song B.fseq', { advanceRequired: true, pendingInsertion: true }));
    browser.expect('queue/advance', advance('started', {
        sequence: 'Song B', title: 'New Song', artwork: '/api/file/images/b.png',
    }), { method: 'POST' });
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('currentSequence.id'), 'Song B');
    assert.equal(browser.run('currentSequence.title'), 'New Song');
    assert.equal(browser.run('currentSequence.artwork'), '/api/file/images/b.png');
    assert.equal(browser.run('playbackStarted'), true);
    assert.equal(browser.requests.filter(r => r.url.endsWith('/queue/next')).length, 0);
    browser.assertConsumed();
});

test('accepted advance does not change the current song until FPP starts it', async () => {
    const browser = await activeTablet();
    browser.expect('status', status('Song A.fseq', { advanceRequired: true }));
    browser.expect('queue/advance', advance('pending', { accepted: true }), { method: 'POST' });
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('currentSequence.id'), 'Song A');
    assert.equal(browser.run('playbackStarted'), true);
    browser.assertConsumed();
});

test('a busy advance request does not count as a playback status failure', async () => {
    const browser = await activeTablet();
    browser.expect('status', status('Song A.fseq', { advanceRequired: true }));
    browser.expect('queue/advance', { success: false, message: 'busy' }, { method: 'POST', status: 503 });
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('statusFailureCount'), 0);
    assert.equal(browser.run('currentSequence.id'), 'Song A');
    browser.expect('status', status('Song A.fseq', { advanceRequired: true, pendingInsertion: true }));
    browser.expect('queue/advance', advance('pending'), { method: 'POST' });
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('playbackStarted'), true);
    browser.assertConsumed();
});

test('pending handoff is reconciled through the shared status poll even when disabled', async () => {
    const browser = await createBrowserHarness();
    browser.run('jukeboxWasAvailable = false;');
    browser.expect('status', status('Song B.fseq', {
        available: false, enabled: false, queueEnabled: false, advanceRequired: true, pendingInsertion: true,
    }));
    browser.expect('queue/advance', advance('started', { sequence: 'Song B' }), { method: 'POST' });
    await browser.run('syncSharedLockout()');
    assert.equal(browser.run('currentSequence'), null);
    assert.equal(browser.run('jukeboxWasAvailable'), false);
    browser.assertConsumed();
});

test('fallback wakes normal queue progression when no song is monitored', async () => {
    const browser = await createBrowserHarness();
    browser.run('queueEnabled = true; jukeboxWasAvailable = true;');
    browser.expect('status', status('Background', { backgroundPlaying: true, advanceRequired: true, pendingInsertion: true }));
    browser.expect('queue/advance', advance('fallback'), { method: 'POST' });
    await browser.run('getJukeboxStatus()');
    assert.notEqual(browser.run('queueRetryTimer'), null);
    browser.expect('config', { success: true, config: { queueEnabled: true } });
    browser.expect('queue/next', { success: true, queued: true, sequence: 'Song B', title: 'Song B' }, { method: 'POST' });
    browser.expect('status', status('Song B.fseq', { advanceRequired: false }));
    browser.clock.advance(0);
    await browser.settle();
    assert.equal(browser.run('currentSequence.id'), 'Song B');
    assert.equal(browser.run('playbackStarted'), true);
    browser.assertConsumed();
});

test('fallback does not wake queue progression when jukebox is unavailable', async () => {
    const browser = await createBrowserHarness();
    browser.run('queueEnabled = true; jukeboxWasAvailable = false;');
    browser.expect('status', status('Background', {
        available: false, backgroundPlaying: true, advanceRequired: true, pendingInsertion: true,
    }));
    browser.expect('queue/advance', advance('fallback'), { method: 'POST' });
    await browser.run('getJukeboxStatus()');
    assert.equal(browser.run('queueRetryTimer'), null);
    browser.assertConsumed();
});

test('ordinary queue-next pending response schedules recovery rather than dropping the queue', async () => {
    const browser = await activeTablet();
    browser.expect('config', { success: true, config: { queueEnabled: true } });
    browser.expect('queue/next', {
        success: true, queued: false, pendingInsertion: true, alreadyPlaying: true,
    }, { method: 'POST' });
    browser.expect('status', status('Background', { backgroundPlaying: true }));
    browser.expect('config', { success: true, config: { queueEnabled: true, backgroundType: 'playlist', backgroundSequence: 'Background' } });
    browser.expect('sequences', { success: true, sequences: [] });
    browser.expect('sequences', { success: true, sequences: [] });
    await browser.run('handlePlaybackFinished()');
    assert.equal(browser.run('currentSequence'), null);
    assert.notEqual(browser.run('queueRetryTimer'), null);
    browser.assertConsumed();
});

test('two tablets converge on the same confirmed song without starting another selection', async () => {
    const first = await activeTablet();
    const second = await activeTablet();

    first.expect('status', status('Song A.fseq', { advanceRequired: true }));
    first.expect('queue/advance', advance('pending', { accepted: true }), { method: 'POST' });
    second.expect('status', status('Song A.fseq', { advanceRequired: true, pendingInsertion: true }));
    second.expect('queue/advance', { success: false, message: 'busy' }, { method: 'POST', status: 503 });
    await Promise.all([first.run('checkPlaybackStatus()'), second.run('checkPlaybackStatus()')]);
    assert.equal(first.run('currentSequence.id'), 'Song A');
    assert.equal(second.run('currentSequence.id'), 'Song A');

    first.expect('status', status('Song B.fseq', { advanceRequired: true, pendingInsertion: true }));
    first.expect('queue/advance', advance('started', { sequence: 'Song B', title: 'B' }), { method: 'POST' });
    await first.run('checkPlaybackStatus()');

    // The second tablet polls after the first reconciles. Its normal
    // recovery path must recognise FPP is already playing B, not start C.
    second.expect('status', status('Song B.fseq', { advanceRequired: false }));
    second.expect('config', { success: true, config: { queueEnabled: true } });
    second.expect('queue/next', { success: true, queued: false, alreadyPlaying: true }, { method: 'POST' });
    second.expect('status', status('Song B.fseq'));
    second.expect('config', { success: true, config: { queueEnabled: true } });
    second.expect('sequences', { success: true, sequences: [{ id: 'Song B', title: 'B' }] });
    await second.run('checkPlaybackStatus()');
    await second.settle();
    assert.equal(first.run('currentSequence.id'), 'Song B');
    assert.equal(second.run('currentSequence.id'), 'Song B');
    assert.equal(second.run('playbackStarted'), true);
    assert.equal(first.requests.filter(r => r.url.endsWith('/queue/next')).length, 0);
    first.assertConsumed();
    second.assertConsumed();
});
