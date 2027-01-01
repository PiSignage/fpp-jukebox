const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
const source = fs.readFileSync(path.join(__dirname, '../../js/category-admin.js'), 'utf8');

function node(tag = 'div') {
    let value = '';
    return {
        tag, children: [], listeners: {}, dataset: {}, style: {
            setProperty(key, value) { this[key] = value; },
            removeProperty(key) { delete this[key]; }
        }, attributes: {},
        checked: false, hidden: false, disabled: false, textContent: '',
        get value() { return value; },
        set value(next) { value = next; },
        appendChild(child) {
            this.children.push(child);
            if (tag === 'select' && this.children.length === 1) this.value = child.value;
        },
        append(...children) { children.forEach(child => this.appendChild(child)); },
        replaceChildren(...children) { this.children = []; if (tag === 'select') this.value = ''; this.append(...children); },
        addEventListener(event, callback) { this.listeners[event] = callback; },
        setAttribute(name, val) { this.attributes[name] = val; },
        click() { if (!this.disabled) this.listeners.click?.(); },
        change() { this.listeners.change?.(); },
        focus() {}, blur() { this.change(); },
    };
}

function harness(initial = {enabled:false,showCounts:false,items:[],assignments:[]}) {
    const ids = ['jukeboxCategorySettings', 'jukeboxCategoriesEnabled', 'jukeboxCategoryCounts', 'jukeboxCategoryOptions',
        'jukeboxCategoryList', 'jukeboxCategoryMessage', 'jukeboxNewCategory', 'jukeboxCategoryBulk',
        'jukeboxBulkCategory', 'jukeboxBulkAdd', 'jukeboxBulkRemove', 'jukeboxCategorySelectedCount',
        'jukeboxAddCategory', 'jukeboxCategorySelectAll', 'jukeboxCategorySelectNone'];
    const els = Object.fromEntries(ids.map(id => [id, node(id === 'jukeboxBulkCategory' ? 'select' : 'div')]));
    const display = {alignment:'left',style:'rounded',colourMode:'theme',
        background:'#222222',text:'#ffffff',activeBackground:'#ffffff',activeText:'#000000',
        sticky:false,remember:true,resetAfterSeconds:60};
    for (const [key,val] of Object.entries({...display, ...initial.display})) {
        const control = node();
        if (typeof val === 'boolean') control.checked = val;
        else control.value = String(val);
        els['categoryDisplay-'+key] = control;
    }
    for (const key of ['mostPopular','trendingToday','recentlyAdded','notPlayedToday']) {
        els['categoryAutomatic-'+key] = node();
        els['categoryAutomatic-'+key].checked = initial.automatic?.[key] ?? false;
    }
    els.themePreviewCategoryTabs = node();
    els.categoryCustomColours = node();
    const hidden = els.jukeboxCategorySettings;
    hidden.value = JSON.stringify(initial);
    els.jukeboxCategoriesEnabled.checked = initial.enabled;
    els.jukeboxCategoryCounts.checked = initial.showCounts;
    hidden.form = node('form');
    const rows = ['A & 100%.fseq', 'Video.mp4'].map(name => {
        const fields = Object.fromEntries(['input[name="sequence[]"]', '.jukebox-category-assignment',
            '.jukebox-category-select-song', '.jukebox-category-song-options', '.jukebox-category-summary']
            .map(selector => [selector, node()]));
        fields['input[name="sequence[]"]'].value = name;
        return { querySelector: selector => fields[selector] };
    });
    const document = {
        getElementById: id => els[id],
        querySelectorAll: () => rows,
        createElement: node,
        createTextNode: text => ({textContent: text}),
        addEventListener: (name, callback) => { if (name === 'DOMContentLoaded') callback(); },
    };
    const ctx = vm.createContext({ document, window: { confirm: () => true }, crypto: webcrypto });
    vm.runInContext(source, ctx);
    function add(name) {
        els.jukeboxNewCategory.value = name;
        els.jukeboxAddCategory.click();
    }
    return { els, rows, add, read: () => JSON.parse(hidden.value) };
}

test('admin editor adds, renames, reorders and removes definitions while keeping filename identity', () => {
    const { els, rows, add, read } = harness();
    assert.equal(els.jukeboxCategoryBulk.hidden, true);
    els.jukeboxCategoriesEnabled.checked = true;
    els.jukeboxCategoriesEnabled.change();
    add('Christmas');
    add('Disney');
    const [christmas, disney] = read().items;
    add(' CHRISTMAS ');
    assert.equal(read().items.length, 2);
    assert.ok(els.jukeboxCategoryMessage.textContent);
    const checkboxes = rows[0].querySelector('.jukebox-category-song-options').children;
    checkboxes[0].children[0].checked = true;
    checkboxes[0].children[0].change();
    checkboxes[1].children[0].checked = true;
    checkboxes[1].children[0].change();
    assert.deepEqual(read().assignments, [{sequence:'A & 100%.fseq',categoryIds:[christmas.id, disney.id]}]);

    const first = els.jukeboxCategoryList.children[0];
    first.children[0].value = 'Festive';
    first.children[0].change();
    assert.equal(read().items[0].name, 'Festive');
    first.children[2].click();
    assert.deepEqual(read().items.map(item=>item.id), [disney.id, christmas.id]);
    assert.deepEqual(read().assignments[0].categoryIds, [christmas.id, disney.id]);

    // Bulk add to the second song without affecting the first.
    rows[1].querySelector('.jukebox-category-select-song').checked = true;
    rows[1].querySelector('.jukebox-category-select-song').change();
    els.jukeboxBulkCategory.value = disney.id;
    els.jukeboxBulkCategory.change();
    els.jukeboxBulkAdd.click();
    assert.deepEqual(read().assignments[1], {sequence:'Video.mp4',categoryIds:[disney.id]});
    els.jukeboxBulkRemove.click();
    assert.equal(read().assignments.length, 1);

    // Deleting a category removes only its memberships.
    els.jukeboxCategoryList.children[0].children[3].click();
    assert.deepEqual(read().items.map(item=>item.id), [christmas.id]);
    assert.deepEqual(read().assignments[0].categoryIds, [christmas.id]);
    els.jukeboxCategoriesEnabled.checked = true;
    els.jukeboxCategoriesEnabled.change();
    els.jukeboxCategoryCounts.checked = true;
    els.jukeboxCategoryCounts.change();
    assert.equal(read().enabled, true);
    assert.equal(read().showCounts, true);
    els.jukeboxCategoriesEnabled.checked = false;
    els.jukeboxCategoriesEnabled.change();
    assert.equal(read().enabled, false);
    assert.equal(read().assignments.length, 1);
});

test('bulk select all and clear selection work without altering enabled song settings', () => {
    const { els, rows, add, read } = harness();
    els.jukeboxCategoriesEnabled.checked = true;
    els.jukeboxCategoriesEnabled.change();
    add('Christmas');
    els.jukeboxCategorySelectAll.click();
    assert.equal(els.jukeboxCategorySelectedCount.textContent, '2 selected');
    els.jukeboxBulkAdd.click();
    assert.deepEqual(read().assignments.map(item=>item.sequence), ['A & 100%.fseq', 'Video.mp4']);
    els.jukeboxCategorySelectNone.click();
    assert.equal(els.jukeboxCategorySelectedCount.textContent, '0 selected');
    assert.equal(els.jukeboxBulkAdd.disabled, true);
    assert.ok(rows.every(row => !row.querySelector('.jukebox-category-select-song').checked));
});

test('custom appearance and automatic options are persisted and update the live theme preview', () => {
    const { els, add, read } = harness();
    els.jukeboxCategoriesEnabled.checked = true;
    els.jukeboxCategoriesEnabled.change();
    add('Christmas');
    const preview = els.themePreviewCategoryTabs;
    assert.equal(preview.hidden, false);
    assert.deepEqual(preview.children.map(tab=>tab.textContent), ['All Songs','Christmas']);
    els['categoryDisplay-alignment'].value = 'centre';
    els['categoryDisplay-alignment'].change();
    els['categoryDisplay-style'].value = 'pill';
    els['categoryDisplay-style'].change();
    els['categoryDisplay-colourMode'].value = 'custom';
    els['categoryDisplay-colourMode'].change();
    els['categoryDisplay-background'].value = '#123456';
    els['categoryDisplay-background'].listeners.input();
    els['categoryDisplay-sticky'].checked = true;
    els['categoryDisplay-sticky'].change();
    els['categoryDisplay-remember'].checked = false;
    els['categoryDisplay-remember'].change();
    els['categoryDisplay-resetAfterSeconds'].value = '0';
    els['categoryDisplay-resetAfterSeconds'].change();
    els['categoryAutomatic-mostPopular'].checked = true;
    els['categoryAutomatic-mostPopular'].change();
    els.jukeboxCategoryCounts.checked = true;
    els.jukeboxCategoryCounts.change();
    assert.equal(preview.dataset.alignment, 'centre');
    assert.equal(preview.dataset.style, 'pill');
    assert.equal(preview.style['--category-background'], '#123456');
    assert.equal(els.categoryCustomColours.hidden, false);
    assert.deepEqual(preview.children.map(tab=>tab.textContent), ['All Songs','Christmas','Most Popular']);
    assert.equal(preview.children[0].children[0].textContent, '4');
    assert.equal(read().display.sticky, true);
    assert.equal(read().display.remember, false);
    assert.equal(read().display.resetAfterSeconds, 0);
    assert.equal(read().automatic.mostPopular, true);
    els['categoryDisplay-colourMode'].value = 'theme';
    els['categoryDisplay-colourMode'].change();
    assert.equal(preview.style['--category-background'], undefined);
    assert.equal(els.categoryCustomColours.hidden, true);
    els.jukeboxCategoriesEnabled.checked = false;
    els.jukeboxCategoriesEnabled.change();
    assert.equal(preview.hidden, true);
    assert.equal(read().automatic.mostPopular, true);
});

test('disabling categories hides all controls and preserves saved categories, colours and memberships', () => {
    const initial = {
        enabled: false, showCounts: true,
        items: [{id:'cat-christmas', name:'Christmas'}],
        assignments: [{sequence:'A & 100%.fseq', categoryIds:['cat-christmas']}],
        display: {colourMode:'custom', background:'#123456', sticky:true},
        automatic: {mostPopular:true, notPlayedToday:true}
    };
    const { els, rows, read } = harness(initial);
    const options = els.jukeboxCategoryOptions;
    const bulk = els.jukeboxCategoryBulk;
    const preview = els.themePreviewCategoryTabs;
    const assignmentsAreHidden = () => rows.every(row => row.querySelector('.jukebox-category-assignment').hidden);
    const assignmentsAreVisible = () => rows.every(row => !row.querySelector('.jukebox-category-assignment').hidden);
    const saved = read();

    // Loading a disabled configuration with existing categories must not expose any controls.
    assert.equal(options.hidden, true);
    assert.equal(bulk.hidden, true);
    assert.equal(preview.hidden, true);
    assert.ok(assignmentsAreHidden());
    assert.deepEqual(saved.assignments, initial.assignments);

    els.jukeboxCategoriesEnabled.checked = true;
    els.jukeboxCategoriesEnabled.change();
    assert.equal(options.hidden, false);
    assert.equal(bulk.hidden, false);
    assert.equal(preview.hidden, false);
    assert.equal(els.categoryCustomColours.hidden, false);
    assert.ok(assignmentsAreVisible());
    const label = rows[0].querySelector('.jukebox-category-song-options').children[0];
    assert.ok(label.className.includes('jukebox-category-check'));
    assert.equal(label.children[0].checked, true);
    els.jukeboxCategorySelectAll.click();
    assert.equal(els.jukeboxBulkAdd.disabled, false);

    els.jukeboxCategoriesEnabled.checked = false;
    els.jukeboxCategoriesEnabled.change();
    assert.equal(options.hidden, true);
    assert.equal(bulk.hidden, true);
    assert.equal(preview.hidden, true);
    assert.ok(assignmentsAreHidden());
    assert.equal(els.jukeboxBulkAdd.disabled, true);
    assert.ok(rows.every(row => !row.querySelector('.jukebox-category-select-song').checked));
    els.jukeboxCategorySettings.form.listeners.submit();
    assert.deepEqual(read(), saved);

    // Re-open after saving disabled settings, then enable: everything should reappear intact.
    const reopened = harness(read());
    assert.equal(reopened.els.jukeboxCategoryOptions.hidden, true);
    reopened.els.jukeboxCategoriesEnabled.checked = true;
    reopened.els.jukeboxCategoriesEnabled.change();
    assert.equal(reopened.els.jukeboxCategoryOptions.hidden, false);
    assert.equal(reopened.els.categoryCustomColours.hidden, false);
    assert.equal(reopened.els.jukeboxCategoryBulk.hidden, false);
    assert.equal(reopened.rows[0].querySelector('.jukebox-category-song-options').children[0].children[0].checked, true);
    assert.deepEqual(reopened.read(), {...saved, enabled:true});
});
