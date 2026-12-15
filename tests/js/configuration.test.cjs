const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '../..');
const example = () => JSON.parse(fs.readFileSync(path.join(root, 'config/fpp-jukebox.json.example'), 'utf8'));

test('installer example has valid JSON and the expected configuration shape', () => {
    const config = example();
    assert.equal(config.title, 'Jukebox');
    assert.equal(config.enabled, true);
    assert.equal(config.scheduleEnabled, false);
    assert.equal(config.queueEnabled, false);
    assert.ok(Array.isArray(config.schedules));
    assert.deepEqual(config.schedules, [{ start: '18:00', end: '20:00' }]);
    assert.deepEqual(config.sequences, []);
    for (const key of ['qrcode', 'theme', 'ui']) {
        assert.ok(config[key] && typeof config[key] === 'object' && !Array.isArray(config[key]), key);
    }
    assert.equal(config.qrcode.enabled, false);
    assert.equal(config.theme.preset, 'default');
    assert.equal(config.ui.hideClock, false);
    assert.equal(config.ui.hideAttractScreen, false);
});

test('installer fallback is valid JSON and exactly matches the example', () => {
    const installer = fs.readFileSync(path.join(root, 'scripts/fpp_install.sh'), 'utf8');
    // Only read the heredoc; never execute the installer.
    const match = installer.match(/cat > "\$CONFIG" <<'JSONEOF'\r?\n([\s\S]*?)\r?\nJSONEOF/);
    assert.ok(match, 'Configuration fallback not found');
    assert.deepEqual(JSON.parse(match[1]), example());
});
