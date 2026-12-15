const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createBrowserHarness } = require('../support/browser-harness.cjs');

function element(active = false) {
    const classes = new Set(active ? ['active'] : []);
    return {
        classList: { add: name => classes.add(name), remove: name => classes.delete(name),
            contains: name => classes.has(name) },
        style: {}, textContent: '', addEventListener() {}, setAttribute() {}, scrollTo() {},
    };
}

async function tablet() {
    const elements = {
        selectionScreen: element(true), disabledScreen: element(), playingScreen: element(),
        lockoutScreen: element(), disabledTitle: element(), disabledMessage: element(), disabledFooter: element(),
    };
    const browser = await createBrowserHarness({ elements });
    browser.run('queueEnabled = true; jukeboxWasAvailable = true; currentSequence = { id: "A", title: "Song A" }; currentPlaylist = "A.fseq"; playbackStarted = true;');
    return { browser, elements };
}

function status(available, playing = false, playlist = null) {
    return { success: true, available, enabled: true, scheduled: available, playing, playlist, lockoutRemaining: 0 };
}

test('scheduled queue advances inside its window and monitors the next song', async () => {
    const { browser, elements } = await tablet();
    browser.expect('status', status(true, true, 'Background'));
    browser.expect('config', { success: true, config: { queueEnabled: true } });
    browser.expect('queue/next', { success: true, queued: true, sequence: 'B', title: 'Song B' }, { method: 'POST' });
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('currentSequence.id'), 'B');
    browser.expect('status', status(true, true, 'B.fseq'));
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('playbackStarted'), true);
    assert.equal(elements.selectionScreen.classList.contains('active'), true);
    browser.assertConsumed();
});

test('song starting from idle is recognised so a scheduled queue can advance', async () => {
    const { browser } = await tablet();
    browser.run('currentPlaylist = null; playbackStarted = false; playbackStartTime = Date.now()');
    browser.expect('status', status(true, true, 'A.fseq'));
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('playbackStarted'), true);
    browser.expect('status', status(true, false));
    browser.expect('config', { success: true, config: { queueEnabled: true } });
    browser.expect('queue/next', { success: true, queued: true, sequence: 'B', title: 'Song B' }, { method: 'POST' });
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('currentSequence.id'), 'B');
    browser.assertConsumed();
});

test('finishing after closing clears waiting songs and immediately displays closed screen', async () => {
    const { browser, elements } = await tablet();
    browser.expect('status', status(false, true, 'Background'));
    browser.expect('queue/clear', { success: true, cleared: true, available: false }, { method: 'POST' });
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('currentSequence'), null);
    assert.equal(elements.disabledScreen.classList.contains('active'), true);
    assert.equal(elements.disabledTitle.textContent, 'Jukebox Closed');
    assert.equal(elements.selectionScreen.classList.contains('active'), false);
    assert.deepEqual(JSON.parse(browser.requests.at(-1).body), { onlyIfUnavailable: true });
    browser.assertConsumed();
});

test('closing between completion poll and queue next uses authoritative server response', async () => {
    const { browser, elements } = await tablet();
    browser.expect('status', status(true, false));
    browser.expect('config', { success: true, config: { queueEnabled: true } });
    browser.expect('queue/next', { success: true, queued: false, available: false, enabled: true, scheduled: false }, { method: 'POST' });
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('currentSequence'), null);
    assert.equal(elements.disabledScreen.classList.contains('active'), true);
    browser.assertConsumed();
});

test('closing while playing preserves playback, retries a busy clear and reopens later', async () => {
    const { browser, elements } = await tablet();
    browser.expect('status', status(false, true, 'A.fseq'));
    browser.expect('queue/clear', { success: false, message: 'busy' }, { method: 'POST', status: 400 });
    await browser.run('checkAvailability()');
    assert.equal(browser.run('currentSequence.id'), 'A');
    assert.equal(browser.run('playbackStarted'), true);
    assert.equal(elements.selectionScreen.classList.contains('active'), true);

    browser.expect('status', status(false, true, 'A.fseq'));
    browser.expect('queue/clear', { success: true, cleared: true, available: false }, { method: 'POST' });
    await browser.run('checkAvailability()');

    browser.expect('status', status(false, false));
    await browser.run('checkPlaybackStatus()');
    assert.equal(elements.disabledScreen.classList.contains('active'), true);

    browser.expect('status', status(true, false));
    browser.expect('sequences', { success: true, sequences: [] });
    await browser.run('checkAvailability()');
    await browser.settle();
    assert.equal(elements.selectionScreen.classList.contains('active'), true);
    assert.equal(elements.disabledScreen.classList.contains('active'), false);
    browser.assertConsumed();
});

test('first closed availability observation also discards an old queue', async () => {
    const { browser, elements } = await tablet();
    browser.run('jukeboxWasAvailable = null; currentSequence = null; playbackStarted = false');
    browser.expect('status', status(false));
    browser.expect('queue/clear', { success: true, cleared: true, available: false }, { method: 'POST' });
    await browser.run('checkAvailability()');
    assert.equal(elements.disabledScreen.classList.contains('active'), true);
    browser.assertConsumed();
});

test('shared lockout expiry cannot reopen a closed selection screen', async () => {
    const { browser, elements } = await tablet();
    browser.run('currentSequence = null; playbackStarted = false; showLockoutScreen(1)');
    browser.expect('status', status(false));
    await browser.run('syncSharedLockout()');
    assert.equal(elements.disabledScreen.classList.contains('active'), true);
    assert.equal(elements.selectionScreen.classList.contains('active'), false);
    browser.assertConsumed();
});

test('empty queue returns to selection after confirming idle without recovery error', async () => {
    const { browser, elements } = await tablet();
    browser.expect('status', status(true, false));
    browser.expect('config', { success: true, config: { queueEnabled: true } });
    browser.expect('queue/next', { success: true, queued: false }, { method: 'POST' });
    for (let i = 0; i < 2; i++) {
        browser.expect('status', status(true, false));
        browser.expect('config', { success: true, config: { queueEnabled: true } });
        browser.expect('sequences', { success: true, sequences: [] });
    }
    browser.expect('sequences', { success: true, sequences: [] });
    const finished = browser.run('checkPlaybackStatus()');
    await browser.settle();
    browser.clock.advance(1000);
    await finished;
    assert.equal(browser.run('currentSequence'), null);
    assert.equal(elements.selectionScreen.classList.contains('active'), true);
    assert.equal(browser.logs.filter(log => log.level === 'error').length, 0);
    browser.assertConsumed();
});

test('a closed tablet rejects local selection without contacting the play API', async () => {
    const { browser } = await tablet();
    browser.run('jukeboxWasAvailable = false');
    await browser.run('playSequence({ id: "B", title: "Song B" })');
    browser.assertConsumed();
    assert.equal(browser.requests.filter(request => request.url.endsWith('/play')).length, 0);
});

test('a busy next request followed by a closed status does not return to selection', async () => {
    const { browser, elements } = await tablet();
    browser.expect('status', status(true, false));
    browser.expect('config', { success: true, config: { queueEnabled: true } });
    browser.expect('queue/next', { success: false, message: 'busy' }, { method: 'POST', status: 400 });
    browser.expect('status', status(false, false));
    browser.expect('config', { success: true, config: { queueEnabled: true } });
    browser.expect('sequences', { success: true, sequences: [] });
    browser.expect('queue/clear', { success: true, cleared: true }, { method: 'POST' });
    await browser.run('checkPlaybackStatus()');
    assert.equal(elements.disabledScreen.classList.contains('active'), true);
    assert.equal(browser.run('currentSequence'), null);
    browser.assertConsumed();
});
