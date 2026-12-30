const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createBrowserHarness } = require('../support/browser-harness.cjs');

function element(extra = {}) {
    const classes = new Set();
    return {
        style: {}, textContent: '', children: [], classes,
        classList: {
            add: name => classes.add(name),
            remove: name => classes.delete(name),
            contains: name => classes.has(name),
            toggle(name, force = !classes.has(name)) {
                if (force) classes.add(name); else classes.delete(name);
                return force;
            },
        },
        replaceChildren(...children) { this.children = children; },
        ...extra,
    };
}

async function splitHarness() {
    const ids = ['selectionNowPlaying', 'selectionNowPlayingArtwork', 'selectionNowPlayingTitle',
        'selectionSongProgress', 'selectionSongElapsed', 'selectionSongDuration',
        'selectionSongProgressBar', 'splitQueue', 'splitQueueList', 'splitQueueNote'];
    const elements = Object.fromEntries(ids.map(id => [id, element()]));
    const browser = await createBrowserHarness({ elements });
    browser.run(`
        document.createElement = () => ({ textContent: '' });
        splitLayout = true;
        showSongProgress = true;
        queueEnabled = true;
        songCatalogue = [{ id: 'Song_A', title: 'Song A!', artwork: '/a.jpg' }];
    `);
    return { browser, elements };
}

const playing = (currentFilename, extra = {}) => JSON.stringify({
    success: true, playing: true, statusName: 'playing', playlist: 'Main Show',
    backgroundPlaying: true, currentFilename,
    milliseconds_elapsed: 10000, seconds_remaining: 30, ...extra,
});

test('split layout shows the background song with its configured title, artwork and progress', async () => {
    const { browser, elements } = await splitHarness();
    browser.run(`updateSplitNowPlaying(${playing('Song_A.fseq')})`);
    assert.equal(elements.selectionNowPlaying.style.display, 'flex');
    assert.equal(elements.selectionNowPlaying.classes.has('is-idle'), false);
    assert.equal(elements.selectionNowPlayingTitle.textContent, 'Song A!');
    assert.equal(elements.selectionNowPlayingArtwork.src, '/a.jpg');
    assert.equal(elements.selectionSongElapsed.textContent, '00:10');
    assert.equal(elements.selectionSongDuration.textContent, '00:40');
    assert.equal(elements.selectionSongProgressBar.style.width, '25%');
    browser.assertConsumed();
});

test('split layout invites a choice when the player is idle or the background is not a jukebox song', async () => {
    const idle = '{ "playing": false, "statusName": "idle", "currentFilename": "" }';
    for (const status of [playing('twinkle.fseq'), playing(''), idle]) {
        const { browser, elements } = await splitHarness();
        browser.run(`updateSplitNowPlaying(${playing('Song_A.fseq')})`);
        browser.run(`updateSplitNowPlaying(${status})`);
        assert.equal(elements.selectionNowPlayingTitle.textContent, 'Pick a song to play');
        assert.equal(elements.selectionNowPlaying.classes.has('is-idle'), true);
        assert.equal(elements.selectionSongProgress.classes.has('d-none'), true);
        browser.assertConsumed();
    }
});

test('background status never replaces a guest song, a missing status or another layout', async () => {
    const { browser, elements } = await splitHarness();
    elements.selectionNowPlayingTitle.textContent = 'Guest song';
    browser.run('currentSequence = { id: "Guest" }; playbackStarted = true');
    browser.run(`updateSplitNowPlaying(${playing('Song_A.fseq')})`);
    assert.equal(elements.selectionNowPlayingTitle.textContent, 'Guest song');
    browser.run('currentSequence = null; playbackStarted = false; updateSplitNowPlaying(undefined)');
    assert.equal(elements.selectionNowPlayingTitle.textContent, 'Guest song');
    browser.run(`splitLayout = false; updateSplitNowPlaying(${playing('Song_A.fseq')})`);
    assert.equal(elements.selectionNowPlayingTitle.textContent, 'Guest song');
    browser.assertConsumed();
});

test('only the split layout keeps Now Playing visible between guest songs', async () => {
    const { browser, elements } = await splitHarness();
    browser.run('updateSelectionNowPlaying()');
    assert.equal(elements.selectionNowPlaying.style.display, 'flex');
    browser.run('splitLayout = false; updateSelectionNowPlaying()');
    assert.equal(elements.selectionNowPlaying.style.display, 'none');
    browser.assertConsumed();
});

test('split queue lists three songs, then counts the rest and reports a full queue', async () => {
    const { browser, elements } = await splitHarness();
    const titles = () => elements.splitQueueList.children.map(row => row.textContent);
    const queue = 'const waiting = ["A", "B", "C", "D", "E"].map(title => ({ title }));';
    browser.run(queue + ' updateSplitQueue([], false)');
    assert.deepEqual(titles(), []);
    assert.match(elements.splitQueueNote.textContent, /No requests yet/);
    browser.run('updateSplitQueue(waiting.slice(0, 2), false)');
    assert.deepEqual(titles(), ['A', 'B']);
    assert.equal(elements.splitQueueNote.textContent, '');
    browser.run('updateSplitQueue(waiting, false)');
    assert.deepEqual(titles(), ['A', 'B', 'C']);
    assert.equal(elements.splitQueueNote.textContent, 'and 2 more');
    browser.run('updateSplitQueue(waiting, true)');
    assert.match(elements.splitQueueNote.textContent, /Queue full/);
    browser.run('queueEnabled = false; updateSplitQueue([], false)');
    assert.equal(elements.splitQueue.classes.has('d-none'), true);
    browser.assertConsumed();
});

test('progress bulbs belong to the Festive Lights preset and are removed with it', async () => {
    const browser = await createBrowserHarness();
    browser.run(`
        const rootClasses = new Set();
        const rootStyle = {};
        document.documentElement = {
            classList: { toggle: (name, on) => on ? rootClasses.add(name) : rootClasses.delete(name) },
            style: { setProperty: (name, value) => { rootStyle[name] = value; } },
        };
        applyJukeboxTheme({ preset: 'lights' });
    `);
    assert.equal(browser.run('rootClasses.has("jukebox-lights")'), true);
    assert.equal(browser.run('rootStyle["--jukebox-accent"]'), '#ffbe3d');
    browser.run("applyJukeboxTheme({ preset: 'default' })");
    assert.equal(browser.run('rootClasses.has("jukebox-lights")'), false);
    assert.equal(browser.run('rootStyle["--jukebox-accent"]'), '#ffffff');
    browser.assertConsumed();
});

test('same-title background songs update artwork and media files never match a sequence stem', async () => {
    const { browser, elements } = await splitHarness();
    browser.run(`songCatalogue = [{id:'First', title:'Shared title', artwork:'/first.jpg'},
        {id:'Second', title:'Shared title', artwork:'/second.jpg'}]`);
    browser.run(`updateSplitNowPlaying(${playing('First.fseq')})`);
    assert.equal(elements.selectionNowPlayingArtwork.src, '/first.jpg');
    browser.run(`updateSplitNowPlaying(${playing('Second.fseq')})`);
    assert.equal(elements.selectionNowPlayingArtwork.src, '/second.jpg');
    browser.run(`updateSplitNowPlaying(${playing('First.mp3')})`);
    assert.equal(elements.selectionNowPlayingTitle.textContent, 'Pick a song to play');
    browser.run(`updateSplitNowPlaying(${playing('First.fseq', {backgroundPlaying:false})})`);
    assert.equal(elements.selectionNowPlayingTitle.textContent, 'Pick a song to play');
    browser.assertConsumed();
});
