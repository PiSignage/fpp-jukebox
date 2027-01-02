const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createBrowserHarness } = require('../support/browser-harness.cjs');
const { categoryNameError, setAssignment, removeCategoryAssignments } = require('../../js/category-admin.js');

const categories = {
    enabled: true, showCounts: true,
    items: [
        { id: 'cat-christmas', name: 'Christmas' },
        { id: 'cat-family', name: 'Family < favourites' },
        { id: 'cat-empty', name: 'Empty' },
    ],
};
const songs = [
    { id: 'A', title: 'A', categoryIds: ['cat-christmas', 'cat-family'], mostPopular: true },
    { id: 'B', title: 'B', categoryIds: ['cat-family'] },
    { id: 'C', title: 'Uncategorised' },
];

function element() {
    const classes = new Set();
    const attributes = {};
    let content = '';
    return {
        children: [], dataset: {}, style: {
            setProperty(key, value) { this[key] = value; }, removeProperty(key) { delete this[key]; }
        }, listeners: {}, classes, attributes,
        classList: {
            contains: name => classes.has(name),
            add: name => classes.add(name),
            remove: name => classes.delete(name),
            toggle(name, force) { if (force) classes.add(name); else classes.delete(name); },
        },
        setAttribute(name, value) { attributes[name] = value; },
        addEventListener(name, fn) { this.listeners[name] = fn; },
        appendChild(child) {
            if (child.parentElement) child.parentElement.children = child.parentElement.children.filter(el => el !== child);
            this.children.push(child);
            child.parentElement = this;
        },
        replaceChildren(...children) { this.children = children; },
        querySelectorAll(selector) { return selector === 'button' || selector === '.jukebox-sequence' ? this.children : []; },
        querySelector(selector) { return selector === '.jukebox-song-status' ? this.status : null; },
        status: { hidden: true, textContent: '' },
        get innerHTML() { return content; },
        set innerHTML(value) { content = value; this.children = []; },
        textContent: '',
        scrollTo(opts) { this.scrollTop = opts.top; },
    };
}

async function setup(settings = categories, catalogue = songs) {
    const elements = { jukeboxCategoryTabs: element(), sequenceGrid: element() };
    const browser = await createBrowserHarness({ elements });
    // Expose only the DOM operations the production renderer uses.
    browser.run('document.createElement = () => ({})');
    const make = element;
    // Inject factory through a host-owned object already visible to the VM.
    elements.sequenceGrid.make = make;
    browser.run(`document.createElement = () => document.getElementById('sequenceGrid').make();
        document.querySelectorAll = selector => ['#sequenceGrid .jukebox-sequence', '.jukebox-sequence'].includes(selector)
            ? document.getElementById('sequenceGrid').children
            : selector === '.jukebox-screen'
                ? ['selectionScreen','playingScreen','lockoutScreen','loadingScreen','disabledScreen'].map(id => document.getElementById(id)).filter(Boolean)
                : [];
        categorySettings = ${JSON.stringify(settings)};
        renderSequences(${JSON.stringify(catalogue)});`);
    return { browser, tabs: elements.jukeboxCategoryTabs, grid: elements.sequenceGrid, elements };
}
const visible = grid => grid.children.map(button => button.dataset.sequenceId);
const tabIds = tabs => tabs.children.map(button => button.dataset.categoryId);

test('All Songs includes uncategorised songs; only populated categories receive ordered tabs and counts', async () => {
    const { browser, grid, tabs } = await setup();
    assert.equal(tabs.hidden, false);
    assert.deepEqual(tabIds(tabs), ['all-songs', 'cat-christmas', 'cat-family']);
    assert.deepEqual(tabs.children.map(tab => tab.children[0].textContent), ['3', '1', '2']);
    assert.equal(tabs.children[2].textContent, 'Family < favourites');
    assert.deepEqual(visible(grid), ['A', 'B', 'C']);
    assert.equal(tabs.children[0].attributes['aria-pressed'], 'true');
    browser.assertConsumed();
});

test('tab click filters only visible songs in grid, list and split layouts without contacting FPP', async () => {
    for (const layout of ['grid', 'list', 'split']) {
        const { browser, tabs, grid } = await setup();
        browser.run(`songLayout = '${layout === 'grid' ? 'grid' : 'list'}'; splitLayout = ${layout === 'split'};`);
        tabs.children[1].listeners.click();
        assert.deepEqual(visible(grid), ['A']);
        assert.equal(tabs.children[1].attributes['aria-pressed'], 'true');
        tabs.children[2].listeners.click();
        assert.deepEqual(visible(grid), ['A', 'B']);
        assert.equal(browser.run('songCatalogue.length'), 3);
        tabs.children[0].listeners.click();
        assert.deepEqual(visible(grid), ['A', 'B', 'C']);
        browser.assertConsumed();
    }
});

test('disabled categories or no assigned eligible songs leave original catalogue and no empty tabs', async () => {
    for (const settings of [{ ...categories, enabled: false }, { ...categories, items: [{id:'cat-empty', name:'Empty'}] }]) {
        const { browser, grid, tabs } = await setup(settings);
        assert.equal(tabs.hidden, true);
        assert.deepEqual(visible(grid), ['A', 'B', 'C']);
        assert.equal(grid.classes.has('jukebox-categories-active'), false);
        browser.assertConsumed();
    }
});

test('disabling counts and refreshing renamed or removed categories preserves a valid selection', async () => {
    const { browser, tabs, grid } = await setup({ ...categories, showCounts: false });
    assert.equal(tabs.children[0].children.length, 0);
    tabs.children[2].listeners.click();
    browser.run(`categorySettings.items[1].name = 'Film'; renderSequences(songCatalogue)`);
    assert.equal(tabs.children[2].textContent, 'Film');
    assert.deepEqual(visible(grid), ['A', 'B']);
    browser.run(`categorySettings.items = [categorySettings.items[0]]; renderSequences(songCatalogue)`);
    assert.equal(browser.run('activeCategory'), 'all-songs');
    assert.deepEqual(visible(grid), ['A', 'B', 'C']);
    browser.assertConsumed();
});

test('returning to a category restores current playing and queued indicators from full state', async () => {
    const { browser, tabs, grid } = await setup();
    browser.run(`songLayout = 'list'; queueEnabled = true; playbackStarted = true;
        currentSequence = songCatalogue[0]; songStatusQueue = [{ sequence: 'B' }]`);
    tabs.children[1].listeners.click();
    assert.equal(grid.children[0].status.textContent, 'Now Playing - ★ Most Popular');
    tabs.children[2].listeners.click();
    assert.equal(grid.children[1].status.textContent, 'Queued · 1');
    assert.equal(grid.children[0].classes.has('song-is-playing'), true);
    assert.equal(browser.run('songStatusQueue.length'), 1);
    browser.assertConsumed();
});

test('popularity refresh updates songs outside the current category', async () => {
    const { browser, tabs, grid } = await setup();
    browser.run("songLayout = 'list'");
    tabs.children[1].listeners.click();
    browser.expect('sequences', { success: true, sequences: [{id: 'B', mostPopular: true}] });
    await browser.run('refreshMostPopularBadge()');
    assert.equal(grid.children[0].dataset.mostPopular, 'false');
    tabs.children[2].listeners.click();
    assert.equal(grid.children[1].dataset.mostPopular, 'true');
    browser.assertConsumed();
});

test('admin category names are unique, and membership changes keep unrelated assignments', () => {
    assert.ok(categoryNameError('Christmas', categories.items));
    assert.ok(categoryNameError('all songs', categories.items));
    assert.ok(categoryNameError('x'.repeat(61), categories.items));
    assert.equal(categoryNameError('Christmas', categories.items, 'cat-christmas'), '');
    assert.equal(categoryNameError('Film', categories.items), '');
    const map = new Map([['A & 100%.fseq', ['cat-christmas']], ['B', ['cat-family']]]);
    setAssignment(map, 'A & 100%.fseq', 'cat-family', true);
    setAssignment(map, 'A & 100%.fseq', 'cat-family', true);
    assert.deepEqual(map.get('A & 100%.fseq'), ['cat-christmas', 'cat-family']);
    removeCategoryAssignments(map, 'cat-family');
    assert.deepEqual([...map], [['A & 100%.fseq', ['cat-christmas']]]);
});

test('switching categories respects full queue and disconnected state immediately', async () => {
    const { browser, tabs, grid } = await setup();
    browser.run('queueEnabled = true; isQueueFull = true');
    tabs.children[1].listeners.click();
    assert.equal(grid.children[0].disabled, true);
    browser.run('isQueueFull = false; jukeboxConnected = false');
    tabs.children[2].listeners.click();
    assert.ok(grid.children.every(button => button.disabled));
    browser.run('jukeboxConnected = true');
    tabs.children[0].listeners.click();
    assert.ok(grid.children.every(button => !button.disabled));
    browser.assertConsumed();
});

test('60-second selection inactivity resets the selected tab without touching queue state', async () => {
    const { browser, tabs, grid } = await setup();
    tabs.children[2].listeners.click();
    browser.run(`uiHideAttractScreen = true;
        document.getElementById('sequenceGrid').selection = {
            classList: { contains: name => name === 'active' },
            scrollTo: () => {}
        };
        const originalGet = document.getElementById;
        document.getElementById = id => id === 'selectionScreen'
            ? originalGet('sequenceGrid').selection : originalGet(id);
        resetSelectionInactivityTimer();`);
    browser.clock.advance(60000);
    assert.equal(browser.run('activeCategory'), 'all-songs');
    assert.deepEqual(visible(grid), ['A', 'B', 'C']);
    browser.assertConsumed();
});

test('category alignment, style, theme colours and sticky placement follow saved options', async () => {
    const { browser, tabs, elements } = await setup();
    elements.selectionHeader = element();
    elements.selectionStatus = element();
    elements.selectionScreen = element();
    browser.run(`categorySettings.display = {
        alignment: 'centre', style: 'pill', colourMode: 'custom', background: '#123456',
        text: '#eeeeee', activeBackground: '#567890', activeText: '#ffffff', sticky: true
    }; renderCategoryTabs()`);
    assert.equal(tabs.dataset.alignment, 'centre');
    assert.equal(tabs.dataset.style, 'pill');
    assert.equal(tabs.style['--category-background'], '#123456');
    assert.equal(tabs.style['--category-active-background'], '#567890');
    assert.equal(tabs.parentElement, elements.selectionStatus);
    assert.ok(elements.selectionScreen.classes.has('jukebox-sticky-categories'));
    browser.run(`splitLayout = true; renderCategoryTabs()`);
    assert.equal(tabs.parentElement, elements.selectionHeader);
    browser.run(`splitLayout = false; categorySettings.display = {style:'underline',colourMode:'theme'}; renderCategoryTabs()`);
    assert.equal(tabs.dataset.style, 'underline');
    assert.equal(tabs.dataset.alignment, 'left');
    assert.equal(tabs.style['--category-background'], undefined);
    assert.equal(tabs.parentElement, elements.selectionHeader);
    assert.equal(elements.selectionScreen.classes.has('jukebox-sticky-categories'), false);
    browser.assertConsumed();
});

test('category inactivity is independently configurable or disabled', async () => {
    for (const seconds of [0,30,120,300]) {
        const { browser, tabs, elements } = await setup({ ...categories, display:{resetAfterSeconds:seconds} });
        elements.selectionScreen = element();
        elements.selectionScreen.classList.add('active');
        tabs.children[2].listeners.click();
        browser.run('uiHideAttractScreen = true; resetSelectionInactivityTimer()');
        const before = seconds === 0 ? 600000 : seconds*1000 - 1;
        browser.clock.advance(before);
        assert.equal(browser.run('activeCategory'), 'cat-family');
        if (seconds !== 0) {
            browser.clock.advance(1);
            assert.equal(browser.run('activeCategory'), 'all-songs');
        }
        browser.assertConsumed();
    }
});

test('remember setting controls return from another screen, not an already active selection screen', async () => {
    for (const remember of [true,false]) {
        const { browser, tabs, elements } = await setup({ ...categories, display:{remember} });
        elements.selectionScreen = element();
        elements.selectionScreen.classList.add('active');
        elements.playingScreen = element();
        tabs.children[2].listeners.click();
        browser.run("showScreen('selectionScreen')");
        assert.equal(browser.run('activeCategory'), 'cat-family');
        browser.run("showScreen('playingScreen'); showScreen('selectionScreen')");
        assert.equal(browser.run('activeCategory'), remember ? 'cat-family' : 'all-songs');
        browser.assertConsumed();
    }
});

const autoId = 'auto-not-played-today';
const automaticSettings = {
    ...categories,
    automatic: { notPlayedToday: true },
    items: [...categories.items, { id:autoId,name:'Not Played Today' }],
};
const automaticSongs = [
    { ...songs[0], categoryIds:[...songs[0].categoryIds, autoId] },
    { ...songs[1], categoryIds:[...songs[1].categoryIds, autoId] },
    songs[2],
];

test('automatic categories refresh while badge is hidden; active filter updates without changing queue', async () => {
    const { browser, tabs, grid } = await setup(automaticSettings, automaticSongs);
    browser.run("showMostPopular = false; queueEnabled = true; songStatusQueue = [{sequence:'B'}]");
    tabs.children[3].listeners.click();
    assert.deepEqual(visible(grid), ['A','B']);
    browser.expect('sequences', {success:true,categories:automaticSettings,sequences:[
        songs[0], automaticSongs[1], songs[2]
    ]});
    await browser.run('refreshMostPopularBadge()');
    assert.deepEqual(visible(grid), ['B']);
    assert.equal(grid.children[0].status.textContent, 'Queued · 1');
    assert.equal(tabs.children[3].children[0].textContent, '1');
    assert.equal(browser.run('activeCategory'), autoId);
    browser.expect('sequences', {success:true,categories:automaticSettings,sequences:songs});
    await browser.run('refreshMostPopularBadge()');
    assert.equal(browser.run('activeCategory'), 'all-songs');
    assert.deepEqual(visible(grid), ['A','B','C']);
    assert.ok(!tabIds(tabs).includes(autoId));
    assert.equal(browser.run('songStatusQueue.length'), 1);
    browser.assertConsumed();
});

test('automatic refresh retains a manual selection and does not rebuild unchanged cards', async () => {
    const { browser, tabs, grid } = await setup(automaticSettings, automaticSongs);
    browser.run('showMostPopular = false');
    tabs.children[2].listeners.click();
    const cards = [...grid.children];
    browser.expect('sequences', {success:true,categories:automaticSettings,sequences:[
        songs[0], automaticSongs[1], {...songs[2], categoryIds:[autoId]}
    ]});
    await browser.run('refreshMostPopularBadge()');
    assert.equal(browser.run('activeCategory'), 'cat-family');
    assert.deepEqual(grid.children, cards);
    assert.deepEqual(visible(grid), ['A','B']);
    browser.assertConsumed();
});

test('automatic monitor runs despite hidden badge and rejects a stale response after catalogue reload', async () => {
    const { browser, tabs, grid } = await setup(automaticSettings, automaticSongs);
    browser.run('showMostPopular = false; startPopularBadgeMonitor()');
    assert.notEqual(browser.run('popularBadgeTimer'), null);
    let resolve;
    const gate = new Promise(r => { resolve = r; });
    browser.expect('sequences', {success:true,categories:automaticSettings,sequences:songs}, {waitFor:gate});
    const pending = browser.run('refreshMostPopularBadge()');
    browser.run('renderSequences(songCatalogue)');
    resolve();
    await pending;
    assert.ok(tabIds(tabs).includes(autoId));
    assert.deepEqual(visible(grid), ['A','B','C']);
    browser.assertConsumed();
});

test('queue modal pauses category inactivity; closing rearms from that interaction', async () => {
    const { browser, tabs, elements } = await setup({ ...categories, display:{resetAfterSeconds:30} });
    elements.selectionScreen = element();
    elements.selectionScreen.classList.add('active');
    elements.queueModal = element();
    tabs.children[2].listeners.click();
    browser.run('resetCategoryInactivityTimer()');
    browser.clock.advance(20000);
    browser.run('openQueueModal()');
    browser.clock.advance(40000);
    assert.equal(browser.run('activeCategory'), 'cat-family');
    browser.run('closeQueueModal()');
    browser.clock.advance(29999);
    assert.equal(browser.run('activeCategory'), 'cat-family');
    browser.clock.advance(1);
    assert.equal(browser.run('activeCategory'), 'all-songs');
    browser.assertConsumed();
});
