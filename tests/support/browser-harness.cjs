const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');

const source = fs.readFileSync(path.join(__dirname, '../../www/js/jukebox.js'), 'utf8');
const prefix = '/api/plugin/fpp-jukebox';

function createFakeClock(start = Date.parse('2026-12-15T18:00:00Z')) {
    let now = start;
    let nextId = 1;
    const timers = new Map();

    class TestDate extends Date {
        constructor(...args) {
            super(...(args.length ? args : [now]));
        }
        static now() { return now; }
    }

    function schedule(fn, delay, interval, args) {
        const id = nextId++;
        const wait = Math.max(interval ? 1 : 0, Number(delay) || 0);
        timers.set(id, { fn, at: now + wait, interval: interval ? wait : 0, args });
        return id;
    }

    function advance(ms) {
        assert.ok(Number.isFinite(ms) && ms >= 0, 'Clock can only advance');
        const target = now + ms;
        let executions = 0;
        for (;;) {
            const due = [...timers.entries()]
                .filter(([, timer]) => timer.at <= target)
                .sort((a, b) => a[1].at - b[1].at || a[0] - b[0])[0];
            if (!due) break;
            if (++executions > 10000) throw new Error('Fake timer limit exceeded');
            const [id, timer] = due;
            now = timer.at;
            if (timer.interval) timer.at += timer.interval;
            else timers.delete(id);
            timer.fn(...timer.args);
        }
        now = target;
    }

    return {
        advance, Date: TestDate,
        setTimeout: (fn, delay, ...args) => schedule(fn, delay, false, args),
        setInterval: (fn, delay, ...args) => schedule(fn, delay, true, args),
        clearTimeout: id => timers.delete(id),
        clearInterval: id => timers.delete(id),
    };
}

async function createBrowserHarness({ elements = {}, start, songButtons = [], transport } = {}) {
    const clock = createFakeClock(start);
    const requests = [];
    const responses = [];
    const unexpected = [];
    const logs = [];
    const listeners = new Map();

    function expect(endpoint, body, { method = 'GET', status = 200, waitFor } = {}) {
        responses.push({ url: prefix + '/' + endpoint, method, body, status, waitFor });
    }

    // The current production script calls restoreInitialPlayback at load.
    // Give it a real scripted idle bootstrap response; do not remove code.
    if (!transport) {
        expect('status', { success: true, playing: false, playlist: null, available: true });
        expect('config', { success: true, config: { enabled: true, backgroundSequence: '' } });
        expect('sequences', { success: true, sequences: [] });
    }

    const document = {
        getElementById: id => elements[id] ?? null,
        querySelectorAll: selector => selector === '.jukebox-screen'
            ? ['selectionScreen', 'playingScreen', 'disabledScreen', 'lockoutScreen', 'loadingScreen']
                .map(id => elements[id]).filter(Boolean)
            : selector === '.jukebox-sequence' ? songButtons : [],
        addEventListener: (event, fn) => listeners.set(event, fn),
    };

    const context = vm.createContext({
        document,
        AbortSignal,
        Date: clock.Date,
        setTimeout: clock.setTimeout,
        setInterval: clock.setInterval,
        clearTimeout: clock.clearTimeout,
        clearInterval: clock.clearInterval,
        console: Object.fromEntries(['log', 'warn', 'error'].map(level =>
            [level, (...args) => logs.push({ level, args })])),
        async fetch(url, options = {}) {
            const actual = { url, method: options.method ?? 'GET', body: options.body };
            requests.push(actual);
            if (transport && responses.length === 0) {
                const result = await transport(actual);
                const status = result.status ?? 200;
                return { ok: status >= 200 && status < 300, status,
                    json: async () => structuredClone(result.body) };
            }
            const expected = responses.shift();
            if (!expected || actual.url !== expected.url || actual.method !== expected.method) {
                unexpected.push({ expected, actual });
                throw new Error('Unexpected test fetch: ' + actual.method + ' ' + url);
            }
            if (expected.waitFor) await expected.waitFor;
            return {
                ok: expected.status >= 200 && expected.status < 300,
                status: expected.status,
                json: async () => structuredClone(expected.body),
            };
        },
    });

    // Full production script in a fresh context; no real browser or network.
    vm.runInContext(source, context, { filename: 'www/js/jukebox.js' });
    const settle = () => new Promise(resolve => setImmediate(resolve));
    await settle();

    return {
        expect, requests, logs, clock, listeners, settle,
        run: expression => vm.runInContext(expression, context),
        assertConsumed() {
            assert.deepEqual(unexpected, [], 'Unexpected API requests');
            assert.equal(responses.length, 0, 'Unconsumed mock responses');
        },
    };
}

module.exports = { createBrowserHarness };
