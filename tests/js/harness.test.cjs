const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createBrowserHarness } = require('../support/browser-harness.cjs');

test('loads the complete touchscreen script with scripted bootstrap responses', async () => {
    const browser = await createBrowserHarness();
    assert.equal(browser.run('typeof handlePlaybackFinished'), 'function');
    assert.equal(browser.run('currentSequence'), null);
    assert.equal(browser.requests.length, 3);
    assert.equal(typeof browser.listeners.get('DOMContentLoaded'), 'function');
    browser.assertConsumed();
});

test('each browser context has independent playback state', async () => {
    const first = await createBrowserHarness();
    const second = await createBrowserHarness();
    first.run('currentSequence = { id: "Smoke-Test" }');
    assert.equal(first.run('currentSequence.id'), 'Smoke-Test');
    assert.equal(second.run('currentSequence'), null);
    first.assertConsumed();
    second.assertConsumed();
});

test('concurrent status requests share a single simulated HTTP request', async () => {
    const browser = await createBrowserHarness();
    browser.expect('status', { success: true, playing: true, playlist: 'Smoke-Test.fseq' });
    const result = await browser.run('Promise.all([getJukeboxStatus(), getJukeboxStatus()])');
    assert.equal(result[0].playlist, 'Smoke-Test.fseq');
    assert.equal(result[1].playlist, 'Smoke-Test.fseq');
    assert.equal(browser.requests.length, 4);
    browser.assertConsumed();
});

test('status failure is surfaced and a following request can recover', async () => {
    const browser = await createBrowserHarness();
    browser.expect('status', {}, { status: 503 });
    await assert.rejects(browser.run('getJukeboxStatus()'), /503/);
    browser.expect('status', { success: true, playing: false });
    assert.equal((await browser.run('getJukeboxStatus()')).success, true);
    browser.assertConsumed();
});

test('timers and Date.now use the same deterministic test clock', async () => {
    const browser = await createBrowserHarness();
    const start = browser.run('Date.now()');
    browser.run('let ticks = 0; let timer = setInterval(() => ticks++, 1000)');
    browser.clock.advance(2500);
    assert.equal(browser.run('ticks'), 2);
    assert.equal(browser.run('Date.now()'), start + 2500);
    browser.run('clearInterval(timer)');
    browser.clock.advance(1000);
    assert.equal(browser.run('ticks'), 2);
    browser.assertConsumed();
});
