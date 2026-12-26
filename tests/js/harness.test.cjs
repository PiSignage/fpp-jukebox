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


// Exercise the production indicator renderer using isolated song button doubles.
async function indicatorHarness() {
    const browser = await createBrowserHarness();
    browser.run(`
        let indicatorButtons = ['A', 'B', 'C'].map(id => {
            const classes = new Set();
            const label = { textContent: '', hidden: true };
            return {
                dataset: { sequenceId: id }, classes, label,
                classList: { toggle(name, enabled) {
                    if (enabled) classes.add(name); else classes.delete(name);
                } },
                querySelector(selector) {
                    return selector === '.jukebox-song-status' ? label : null;
                }
            };
        });
        const originalQuery = document.querySelectorAll;
        document.querySelectorAll = selector => selector === '#sequenceGrid .jukebox-sequence'
            ? indicatorButtons : originalQuery(selector);
    `);
    return browser;
}

function indicator(browser, index) {
    return JSON.parse(browser.run(`JSON.stringify({
        playing: indicatorButtons[${index}].classes.has('song-is-playing'),
        queued: indicatorButtons[${index}].classes.has('song-is-queued'),
        text: indicatorButtons[${index}].label.textContent,
        hidden: indicatorButtons[${index}].label.hidden
    })`));
}

test('song indicators distinguish confirmed playback from pending playback', async () => {
    const browser = await indicatorHarness();
    browser.run('currentSequence = {id:"A"}; playbackStarted = false; updateSongStatusIndicators()');
    assert.equal(indicator(browser, 0).hidden, true);
    browser.run('playbackStarted = true; updateSelectionNowPlaying()');
    assert.deepEqual(indicator(browser, 0), {playing:true, queued:false, text:'Now Playing', hidden:false});
    assert.equal(indicator(browser, 1).hidden, true);
    browser.run('currentSequence = null; updateSelectionNowPlaying()');
    assert.equal(indicator(browser, 0).hidden, true);
    browser.assertConsumed();
});

test('queue indicators show duplicate positions and simultaneous playback', async () => {
    const browser = await indicatorHarness();
    browser.run('queueEnabled = true; currentSequence = {id:"A"}; playbackStarted = true; songStatusQueue = [{sequence:"A"},{sequence:"B"},{sequence:"A"}]; updateSongStatusIndicators()');
    assert.deepEqual(indicator(browser, 0), {playing:true, queued:true, text:'Now Playing | Queued ×2 · 1, 3', hidden:false});
    assert.equal(indicator(browser, 1).text, 'Queued · 2');
    browser.run('songStatusQueue.shift(); updateSongStatusIndicators()');
    assert.equal(indicator(browser, 1).text, 'Queued · 1');
    assert.equal(indicator(browser, 0).text, 'Now Playing | Queued · 2');
    browser.run('hideQueue()');
    assert.equal(indicator(browser, 1).hidden, true);
    assert.equal(indicator(browser, 0).text, 'Now Playing');
    browser.assertConsumed();
});

test('song indicator settings independently hide playback, queue and positions', async () => {
    const browser = await indicatorHarness();
    browser.run('queueEnabled = true; currentSequence = {id:"A"}; playbackStarted = true; songStatusQueue = [{sequence:"A"},{sequence:"A"}]; songStatusOptions.showQueuePositions = false; updateSongStatusIndicators()');
    assert.equal(indicator(browser, 0).text, 'Now Playing | Queued ×2');
    browser.run('songStatusOptions.highlightPlaying = false; updateSongStatusIndicators()');
    assert.equal(indicator(browser, 0).text, 'Queued ×2');
    browser.run('songStatusOptions.highlightQueued = false; updateSongStatusIndicators()');
    assert.deepEqual(indicator(browser, 0), {playing:false, queued:false, text:'', hidden:true});
    browser.run('songStatusOptions.highlightQueued = true; queueEnabled = false; updateSongStatusIndicators()');
    assert.equal(indicator(browser, 0).hidden, true);
    browser.assertConsumed();
});


test('popular badge markup defaults on and respects the independent setting', async () => {
    const browser = await createBrowserHarness();
    assert.match(browser.run('popularBadgeMarkup(true)'), /Most Popular/);
    assert.equal(browser.run('popularBadgeMarkup(false)'), '');
    browser.run('showMostPopular = false');
    assert.equal(browser.run('popularBadgeMarkup(true)'), '');
    await browser.run('refreshMostPopularBadge()');
    browser.run('startPopularBadgeMonitor()');
    browser.assertConsumed();
});


test('list status combines popularity and queue without changing grid labels', async () => {
    const browser = await indicatorHarness();
    browser.run('songLayout = "list"; indicatorButtons[0].dataset.mostPopular = "true"; queueEnabled = true; songStatusQueue = [{sequence:"A"}]; updateSongStatusIndicators()');
    assert.equal(indicator(browser, 0).text, 'Queued · 1 - ★ Most Popular');
    browser.run('songStatusOptions.showQueuePositions = false; updateSongStatusIndicators()');
    assert.equal(indicator(browser, 0).text, 'Queued - ★ Most Popular');
    browser.run('songStatusQueue = []; updateSongStatusIndicators()');
    assert.equal(indicator(browser, 0).text, '★ Most Popular');
    browser.run('showMostPopular = false; updateSongStatusIndicators()');
    assert.equal(indicator(browser, 0).hidden, true);
    browser.assertConsumed();
});


test('missing artwork uses a theme-aware SVG music icon', async () => {
    const browser = await createBrowserHarness();
    browser.run("artworkTheme = {cardBackground:'#39264a', text:'#ffffff'}");
    const uri = browser.run('musicArtwork()');
    assert.ok(uri.startsWith('data:image/svg+xml,'));
    const svg = decodeURIComponent(uri.split(',')[1]);
    assert.match(svg, /fill="#39264a"/);
    assert.match(svg, /stroke="#ffffff"/);
    assert.match(svg, /<ellipse/);
    browser.assertConsumed();
});

test('song artwork preserves configured images and falls back without an error loop', async () => {
    const browser = await createBrowserHarness();
    browser.run("let artworkTest = {style:{}}; setSongArtwork(artworkTest, '/song.jpg')");
    assert.equal(browser.run('artworkTest.src'), '/song.jpg');
    browser.run('artworkTest.onerror()');
    assert.equal(browser.run('artworkTest.src'), browser.run('musicArtwork()'));
    assert.equal(browser.run('artworkTest.onerror'), null);
    browser.run('setSongArtwork(artworkTest, null)');
    assert.equal(browser.run('artworkTest.src'), browser.run('musicArtwork()'));
    browser.run("setSongArtwork(artworkTest, '/next.jpg')");
    assert.equal(browser.run('artworkTest.src'), '/next.jpg');
    assert.equal(browser.run('typeof artworkTest.onerror'), 'function');
    browser.assertConsumed();
});
