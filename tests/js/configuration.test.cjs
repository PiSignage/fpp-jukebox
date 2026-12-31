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

test('installer uses the bundled defaults as the single source of truth', () => {
    const installer = fs.readFileSync(path.join(root, 'scripts/fpp_install.sh'), 'utf8');
    assert.ok(installer.includes('--example "$PLUGIN_DIR/config/fpp-jukebox.json.example"'));
    assert.ok(installer.includes('scripts/storage.py'));
    assert.ok(!installer.includes("<<'JSONEOF'"), 'installer must not duplicate the defaults');
});
