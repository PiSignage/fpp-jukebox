const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createBrowserHarness } = require('../support/browser-harness.cjs');

function element(...initial) {
    const classes = new Set(initial);
    return {
        classList: {
            add: name => classes.add(name), remove: name => classes.delete(name),
            contains: name => classes.has(name),
            toggle: (name, force) => force ? classes.add(name) : classes.delete(name),
        },
        style: {}, textContent: '', innerHTML: '', children: [],
        setAttribute() {}, addEventListener() {}, scrollTo() {},
        replaceChildren() { this.children = []; },
        appendChild(child) { this.children.push(child); },
    };
}

function screen() {
    const elements = Object.fromEntries([
        'selectionScreen', 'playingScreen', 'disabledScreen', 'lockoutScreen',
        'selectionNowPlaying', 'selectionNowPlayingTitle', 'selectionNowPlayingArtwork',
        'playingLockout', 'playingLockoutCountdown', 'selectionQueue', 'selectionQueueList',
        'selectionQueueCount', 'selectionQueueFull', 'queueModal', 'connectionLostOverlay',
    ].map(id => [id, element()]));
    elements.selectionScreen.classList.add('active');
    elements.connectionLostOverlay.classList.add('d-none');
    elements.selectionQueue.classList.add('d-none');
    elements.queueItemTemplate = { content: { cloneNode() {
        const cells = {};
        return { querySelector(selector) { return cells[selector] ??= element(); } };
    } } };
    return elements;
}

const songs = ['A', 'B', 'C'].map(id => ({ id, title: 'Song ' + id }));
const queued = id => ({ sequence: id, title: 'Song ' + id, artwork: '' });
const status = (id, extra = {}) => ({
    success: true, available: true, enabled: true, scheduled: true,
    playing: !!id, statusName: id ? 'playing' : 'idle',
    playlist: id ? id + '.fseq' : null, backgroundPlaying: false,
    lockoutRemaining: 0, ...extra,
});

// One deterministic simulated server; independent clients use the complete
// production touchscreen script. PHP concurrency tests cover real API locks.
function sharedServer() {
    const state = { current: null, queue: [], enabled: true, available: true,
        remaining: 0, starts: [], nextRequests: 0 };
    const reply = (body, status = 200) => ({ body, status });
    const start = id => { state.current = id; state.starts.push(id); };
    function transport(req) {
        const endpoint = req.url.replace('/api/plugin/fpp-jukebox/', '');
        switch (endpoint) {
            case 'status': return reply(status(state.current, { available: state.available,
                scheduled: state.available, queueEnabled: state.enabled, lockoutRemaining: state.remaining }));
            case 'config': return reply({ success: true, config: { queueEnabled: state.enabled } });
            case 'sequences': return reply({ success: true, sequences: songs });
            case 'queue': return reply({ success: true, queue: state.queue,
                queueLength: state.queue.length, queueLimit: 3 });
            case 'play': {
                const id = JSON.parse(req.body).sequence;
                if (state.enabled && state.current) {
                    state.queue.push(queued(id));
                    return reply({ success: true, queued: true, ...queued(id), position: state.queue.length });
                }
                if (!state.enabled && state.remaining) return reply({ success: false, message: 'Please wait' }, 400);
                start(id);
                state.remaining = 30;
                return reply({ success: true, ...queued(id) });
            }
            case 'queue/next':
                state.nextRequests++;
                if (!state.available) return reply({ success: true, available: false, queued: false });
                if (state.current || !state.queue.length || !state.enabled) return reply({ success: true, queued: false });
                const next = state.queue.shift();
                start(next.sequence);
                return reply({ success: true, queued: true, ...next });
            case 'queue/clear':
                if (!state.available) state.queue = [];
                return reply({ success: true, cleared: !state.available, available: state.available });
            default: throw new Error('Unexpected shared server request: ' + req.method + ' ' + endpoint);
        }
    }
    return { state, transport };
}

async function tablet(server, { offline = () => false, dom = screen() } = {}) {
    const button = element();
    const browser = await createBrowserHarness({ elements: dom, songButtons: [button],
        transport: req => {
            if (offline()) throw new Error('Network disconnected');
            return server.transport(req);
        } });
    browser.run('jukeboxWasAvailable = true; startSharedPlaybackMonitor();');
    await browser.run('syncSharedLockout()');
    await browser.settle();
    return { browser, dom, button };
}

async function discover(tablet) {
    tablet.browser.clock.advance(2000);
    await tablet.browser.settle();
}

const nowPlaying = t => t.browser.run('currentSequence?.id ?? null');
const active = (t, id) => t.dom[id].classList.contains('active');

test('two tablets adopt a remote selection and advance the same FIFO head only once', async () => {
    const server = sharedServer();
    const a = await tablet(server);
    const b = await tablet(server);
    await a.browser.run('playSequence({id:"A",title:"Song A"})');
    await a.browser.settle();
    await discover(b);
    assert.equal(nowPlaying(a), 'A');
    assert.equal(nowPlaying(b), 'A');
    assert.equal(b.dom.selectionNowPlayingTitle.textContent, 'Song A');

    await b.browser.run('playSequence({id:"B",title:"Song B"})');
    await b.browser.run('playSequence({id:"C",title:"Song C"})');
    assert.deepEqual(server.state.queue.map(x => x.sequence), ['B', 'C']);

    // Both clients see the old song finish before either queue-next response.
    server.state.current = null;
    server.state.remaining = 0;
    await Promise.all([a.browser.run('checkPlaybackStatus()'), b.browser.run('checkPlaybackStatus()')]);
    await a.browser.settle();
    await b.browser.settle();
    assert.deepEqual(server.state.starts, ['A', 'B']);
    assert.deepEqual(server.state.queue.map(x => x.sequence), ['C']);
    assert.equal(nowPlaying(a), 'B');
    assert.equal(nowPlaying(b), 'B');
    assert.equal(server.state.nextRequests, 2);
    a.browser.assertConsumed();
    b.browser.assertConsumed();
});

test('page refresh restores active content, server lockout and ongoing monitoring', async () => {
    const server = sharedServer();
    server.state.current = 'B';
    server.state.remaining = 17;
    const fresh = await tablet(server);
    assert.equal(nowPlaying(fresh), 'B');
    assert.equal(fresh.browser.run('playbackStarted'), true);
    assert.equal(fresh.browser.run('lockoutRemaining'), 17);
    assert.equal(fresh.dom.selectionNowPlayingTitle.textContent, 'Song B');
    assert.notEqual(fresh.browser.run('statusTimer'), null);
    assert.deepEqual(server.state.starts, []);
});

test('shared lockout expires on both tablets without interrupting active playback', async () => {
    const server = sharedServer();
    server.state.enabled = false;
    const a = await tablet(server);
    const b = await tablet(server);
    await a.browser.run('playSequence({id:"A",title:"Song A"})');
    await a.browser.settle();
    await discover(b);
    assert.equal(b.browser.run('lockoutRemaining'), 30);
    await b.browser.run('playSequence({id:"B",title:"Song B"})');
    assert.deepEqual(server.state.starts, ['A']);
    server.state.remaining = 0;
    await Promise.all([a.browser.run('syncSharedLockout()'), b.browser.run('syncSharedLockout()')]);
    assert.equal(active(a, 'selectionScreen'), true);
    assert.equal(active(b, 'selectionScreen'), true);
    assert.equal(nowPlaying(a), 'A');
    assert.equal(nowPlaying(b), 'A');
});

test('disconnected tablet preserves current playback and adopts the new song on recovery', async () => {
    const server = sharedServer();
    server.state.current = 'A';
    let offline = false;
    const a = await tablet(server, { offline: () => offline });
    offline = true;
    for (let i = 0; i < 3; i++) {
        await a.browser.run('checkAvailability()');
        await a.browser.run('checkPlaybackStatus()');
    }
    assert.equal(a.browser.run('jukeboxConnected'), false);
    assert.equal(nowPlaying(a), 'A');
    assert.equal(a.button.disabled, true);
    assert.equal(a.dom.connectionLostOverlay.classList.contains('d-none'), false);
    server.state.current = 'B';
    offline = false;
    await a.browser.run('checkAvailability()');
    await a.browser.run('checkPlaybackStatus()');
    await a.browser.settle();
    assert.equal(a.browser.run('jukeboxConnected'), true);
    assert.equal(nowPlaying(a), 'B');
    assert.equal(a.dom.connectionLostOverlay.classList.contains('d-none'), true);
    assert.deepEqual(server.state.starts, []);
});

test('admin queue removal, disable and re-enable update both live tablets', async () => {
    const server = sharedServer();
    const a = await tablet(server);
    const b = await tablet(server);
    server.state.queue = ['A', 'B', 'C'].map(queued);
    await Promise.all([a.browser.run('loadQueue()'), b.browser.run('loadQueue()')]);
    for (const t of [a, b]) {
        assert.equal(t.dom.selectionQueueCount.textContent, '3 / 3');
        assert.equal(t.button.disabled, true);
    }
    server.state.queue.shift();
    await Promise.all([a.browser.run('loadQueue()'), b.browser.run('loadQueue()')]);
    for (const t of [a, b]) {
        assert.equal(t.dom.selectionQueueCount.textContent, '2 / 3');
        assert.equal(t.button.disabled, false);
        t.browser.run('openQueueModal()');
    }
    server.state.enabled = false;
    server.state.queue = [];
    await Promise.all([a.browser.run('syncSharedLockout()'), b.browser.run('syncSharedLockout()')]);
    for (const t of [a, b]) {
        assert.equal(t.browser.run('queueEnabled'), false);
        assert.equal(t.dom.selectionQueue.classList.contains('d-none'), true);
        assert.equal(t.dom.queueModal.classList.contains('is-open'), false);
        assert.equal(t.button.disabled, false);
    }
    server.state.enabled = true;
    await Promise.all([a.browser.run('syncSharedLockout()'), b.browser.run('syncSharedLockout()')]);
    await Promise.all([a.browser.settle(), b.browser.settle()]);
    for (const t of [a, b]) {
        assert.equal(t.browser.run('queueEnabled'), true);
        assert.notEqual(t.browser.run('queueTimer'), null);
        assert.equal(t.dom.selectionQueueCount.textContent, '0 / 3');
    }
});

test('both tablets close after the active guest song finishes and reopen with the schedule', async () => {
    const server = sharedServer();
    server.state.current = 'A';
    server.state.queue = [queued('B')];
    const a = await tablet(server);
    const b = await tablet(server);
    server.state.available = false;
    await Promise.all([a.browser.run('checkAvailability()'), b.browser.run('checkAvailability()')]);
    assert.equal(nowPlaying(a), 'A');
    assert.equal(nowPlaying(b), 'A');
    assert.deepEqual(server.state.queue, []);
    server.state.current = null;
    await Promise.all([a.browser.run('checkPlaybackStatus()'), b.browser.run('checkPlaybackStatus()')]);
    for (const t of [a, b]) assert.equal(active(t, 'disabledScreen'), true);
    server.state.available = true;
    await Promise.all([a.browser.run('checkAvailability()'), b.browser.run('checkAvailability()')]);
    for (const t of [a, b]) assert.equal(active(t, 'selectionScreen'), true);
    assert.deepEqual(server.state.starts, []);
});

function deferred() {
    let resolve;
    const promise = new Promise(r => { resolve = r; });
    return { promise, resolve };
}

test('an older queue response cannot overwrite a newer admin removal', async () => {
    const dom = screen();
    const browser = await createBrowserHarness({ elements: dom });
    browser.run('queueEnabled = true;');
    const delayed = deferred();
    browser.expect('queue', { success: true, queue: [queued('A')], queueLength: 1, queueLimit: 3 }, { waitFor: delayed.promise });
    const first = browser.run('loadQueue()');
    browser.expect('queue', { success: true, queue: [], queueLength: 0, queueLimit: 3 });
    await browser.run('loadQueue()');
    delayed.resolve();
    await first;
    assert.equal(dom.selectionQueueCount.textContent, '0 / 3');
    assert.equal(dom.selectionQueue.classList.contains('d-none'), true);
    browser.assertConsumed();
});

test('a delayed queue response cannot reopen a queue hidden by an admin disable', async () => {
    const dom = screen();
    const browser = await createBrowserHarness({ elements: dom });
    browser.run('queueEnabled = true;');
    const delayed = deferred();
    browser.expect('queue', { success: true, queue: [queued('A')], queueLength: 1, queueLimit: 3 }, { waitFor: delayed.promise });
    const first = browser.run('loadQueue()');
    browser.expect('status', status(null, { queueEnabled: false }));
    await browser.run('syncSharedLockout()');
    delayed.resolve();
    await first;
    assert.equal(dom.selectionQueue.classList.contains('d-none'), true);
    assert.equal(browser.run('queueEnabled'), false);
    browser.assertConsumed();
});

test('an invalidated pre-command status is not reused after a new start', async () => {
    const browser = await createBrowserHarness();
    const delayed = deferred();
    browser.expect('status', status('A'), { waitFor: delayed.promise });
    const old = browser.run('getJukeboxStatus()');
    browser.run('invalidatePlaybackStatus()');
    const fresh = deferred();
    browser.expect('status', status('B'), { waitFor: fresh.promise });
    const newer = browser.run('getJukeboxStatus()');
    delayed.resolve();
    fresh.resolve();
    assert.equal((await old).playlist, 'B.fseq');
    assert.equal((await newer).playlist, 'B.fseq');
    browser.assertConsumed();
});

test('a remote playback detection cannot replace a selection that begins while detection is pending', async () => {
    const browser = await createBrowserHarness();
    const delayed = deferred();
    browser.expect('status', status('A'), { waitFor: delayed.promise });
    browser.expect('config', { success: true, config: {} });
    browser.expect('sequences', { success: true, sequences: songs });
    browser.run('startSharedPlaybackMonitor()');
    browser.clock.advance(2000);
    await browser.settle();
    browser.run('selectionRequestRunning = true');
    delayed.resolve();
    await browser.settle();
    assert.equal(browser.run('currentSequence'), null);
    assert.equal(browser.run('sharedPlaybackCheckInProgress'), false);
    browser.assertConsumed();
});

test('temporary status failure preserves the remote shared lockout until a successful poll', async () => {
    const browser = await createBrowserHarness();
    browser.expect('status', status('A', { lockoutRemaining: 12 }));
    await browser.run('syncSharedLockout()');
    browser.expect('status', { success: false }, { status: 503 });
    await browser.run('syncSharedLockout()');
    assert.equal(browser.run('lockoutRemaining'), 12);
    assert.equal(browser.run('lockoutActive'), true);
    browser.expect('status', status('A', { lockoutRemaining: 0 }));
    await browser.run('syncSharedLockout()');
    assert.equal(browser.run('lockoutRemaining'), 0);
    assert.equal(browser.run('lockoutActive'), false);
    browser.assertConsumed();
});

test('slow queue responses still render if a newer poll has not returned yet', async () => {
    const dom = screen();
    const browser = await createBrowserHarness({ elements: dom });
    browser.run('queueEnabled = true;');
    const first = deferred();
    const second = deferred();
    browser.expect('queue', { success: true, queue: [queued('A')], queueLength: 1, queueLimit: 3 }, { waitFor: first.promise });
    const older = browser.run('loadQueue()');
    browser.expect('queue', { success: true, queue: [], queueLength: 0, queueLimit: 3 }, { waitFor: second.promise });
    const newer = browser.run('loadQueue()');
    first.resolve();
    await older;
    assert.equal(dom.selectionQueueCount.textContent, '1 / 3');
    second.resolve();
    await newer;
    assert.equal(dom.selectionQueueCount.textContent, '0 / 3');
    browser.assertConsumed();
});
