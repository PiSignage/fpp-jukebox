const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createBrowserHarness } = require('../support/browser-harness.cjs');

const status = (playlist, extra = {}) => ({
    success: true, available: true, enabled: true, scheduled: true,
    playing: true, playlist, lockoutRemaining: 0, ...extra,
});

async function detect(config, playback, sequences = []) {
    const browser = await createBrowserHarness();
    browser.expect('status', playback);
    browser.expect('config', { success: true, config });
    browser.expect('sequences', { success: true, sequences });
    const result = await browser.run('detectInitialPlayback()');
    browser.assertConsumed();
    return result;
}

const backgrounds = [
    ['sequence', 'Background Animation', 'Background Animation.FSEQ'],
    ['playlist', 'Evening Playlist', 'Evening Playlist'],
    ['video', 'Background Video.mp4', 'Generated media'],
    ['video', 'Background Video.mp4', null],
];

for (const [backgroundType, backgroundSequence, playlist] of backgrounds) {
    test(`recognises server-confirmed ${backgroundType} background (${playlist})`, async () => {
        const result = await detect(
            { backgroundType, backgroundSequence },
            status(playlist, { backgroundPlaying: true }),
            [{ id: playlist, title: 'Configured guest item' }]
        );
        assert.equal(result.type, 'background');
        assert.equal(result.sequence, null);
    });
}

test('a server-confirmed non-background video can be restored as a guest selection', async () => {
    const result = await detect(
        { backgroundType: 'video', backgroundSequence: 'Guest Video.mp4' },
        status('Guest Video.mp4', { backgroundPlaying: false }),
        [{ id: 'Guest Video.mp4', title: 'Guest video' }]
    );
    assert.equal(result.type, 'jukebox');
    assert.equal(result.sequence.id, 'Guest Video.mp4');
});

test('no configured background and idle player remain idle', async () => {
    const result = await detect(
        { backgroundType: 'playlist', backgroundSequence: '' },
        status(null, { backgroundPlaying: false, playing: false })
    );
    assert.equal(result.type, 'idle');
});

for (const [backgroundType, backgroundSequence, playlist] of backgrounds.slice(0, 2)) {
    test(`retains legacy ${backgroundType} detection when status flag is missing`, async () => {
        const result = await detect({ backgroundType, backgroundSequence }, status(playlist));
        assert.equal(result.type, 'background');
    });
}

test('a resumed background cannot be mistaken for the selected song starting', async () => {
    const browser = await createBrowserHarness();
    browser.run('currentSequence = { id: "Guest Video.mp4", title: "Guest" }; currentPlaylist = "Old background"; playbackStarted = false; playbackStartTime = Date.now();');
    browser.expect('status', status('New background', { backgroundPlaying: true }));
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('playbackStarted'), false);
    assert.equal(browser.run('currentSequence.id'), 'Guest Video.mp4');
    browser.expect('status', status('Guest Video.mp4', { backgroundPlaying: false }));
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('playbackStarted'), true);
    browser.assertConsumed();
});

test('server-confirmed background resumption advances queue even if playlist label did not change', async () => {
    const browser = await createBrowserHarness();
    browser.run('queueEnabled = true; currentSequence = { id: "First Video.mp4", title: "First" }; currentPlaylist = "Generated media"; playbackStarted = true;');
    browser.expect('status', status('Generated media', { backgroundPlaying: true }));
    browser.expect('config', { success: true, config: { queueEnabled: true } });
    browser.expect('queue/next', { success: true, queued: true, sequence: 'Second Video.mp4', title: 'Second' }, { method: 'POST' });
    await browser.run('checkPlaybackStatus()');
    assert.equal(browser.run('currentSequence.id'), 'Second Video.mp4');
    assert.equal(browser.run('playbackStarted'), false);
    browser.assertConsumed();
});
