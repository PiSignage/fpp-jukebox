// Category editor state is submitted atomically with the normal settings form.
(function () {
    'use strict';

    function categoryNameError(name, items, exceptId = null) {
        if (!name || [...name].length > 60 || /[\u0000-\u001f\u007f-\u009f]/u.test(name)) {
            return 'Enter a category name of up to 60 characters.';
        }
        const normalized = name.toLowerCase();
        if (normalized === 'all songs' || items.some(item =>
            item.id !== exceptId && item.name.toLowerCase() === normalized)) {
            return 'Category names must be unique. All Songs is reserved.';
        }
        return '';
    }

    function setAssignment(assignments, sequence, categoryId, assigned) {
        const ids = new Set(assignments.get(sequence) || []);
        if (assigned) ids.add(categoryId);
        else ids.delete(categoryId);
        if (ids.size) assignments.set(sequence, [...ids]);
        else assignments.delete(sequence);
    }

    function removeCategoryAssignments(assignments, categoryId) {
        for (const sequence of assignments.keys()) {
            setAssignment(assignments, sequence, categoryId, false);
        }
    }

    function initialiseCategoryEditor() {
        const byId = id => document.getElementById(id);
        const hidden = byId('jukeboxCategorySettings');
        if (!hidden) return;
        const state = JSON.parse(hidden.value);
        const displayDefaults = {
            alignment: 'left', style: 'rounded', colourMode: 'theme',
            background: '#222222', text: '#ffffff', activeBackground: '#ffffff', activeText: '#000000',
            sticky: false, remember: true, resetAfterSeconds: 60
        };
        const automaticLabels = {
            mostPopular: 'Most Popular', trendingToday: 'Trending Today',
            recentlyAdded: 'Recently Added', notPlayedToday: 'Not Played Today'
        };
        const automaticDefaults = Object.fromEntries(Object.keys(automaticLabels).map(key => [key, false]));
        state.display = { ...displayDefaults, ...state.display };
        state.automatic = { ...automaticDefaults, ...state.automatic };
        const assignments = new Map(state.assignments.map(item => [item.sequence, item.categoryIds]));
        const enabled = byId('jukeboxCategoriesEnabled');
        const counts = byId('jukeboxCategoryCounts');
        const settingsOptions = byId('jukeboxCategoryOptions');
        const list = byId('jukeboxCategoryList');
        const message = byId('jukeboxCategoryMessage');
        const newName = byId('jukeboxNewCategory');
        const bulk = byId('jukeboxCategoryBulk');
        const bulkCategory = byId('jukeboxBulkCategory');
        const bulkAdd = byId('jukeboxBulkAdd');
        const bulkRemove = byId('jukeboxBulkRemove');
        const rows = () => [...document.querySelectorAll('#jukeboxSequenceList .jukebox-sequence-row')];
        const filename = row => row.querySelector('input[name="sequence[]"]').value;
        const selectedRows = () => rows().filter(row => row.querySelector('.jukebox-category-select-song').checked);

        function readOptions(group, defaults) {
            for (const [key, fallback] of Object.entries(defaults)) {
                const control = byId('category' + (group === 'display' ? 'Display-' : 'Automatic-') + key);
                if (!control) continue;
                state[group][key] = typeof fallback === 'boolean' ? control.checked
                    : typeof fallback === 'number' ? Number(control.value) : control.value;
            }
        }

        function renderCategoryPreview() {
            const preview = byId('themePreviewCategoryTabs');
            const custom = state.display.colourMode === 'custom';
            const colourGroup = byId('categoryCustomColours');
            if (colourGroup) colourGroup.hidden = !custom;
            if (!preview) return;
            preview.hidden = !enabled.checked;
            preview.dataset.alignment = state.display.alignment;
            preview.dataset.style = state.display.style;
            const colourVariables = { background: '--category-background', text: '--category-text',
                activeBackground: '--category-active-background', activeText: '--category-active-text' };
            for (const [key, variable] of Object.entries(colourVariables)) {
                if (custom) preview.style.setProperty(variable, state.display[key]);
                else preview.style.removeProperty(variable);
            }
            preview.replaceChildren();
            const names = state.items.slice(0, 3).map(item => item.name);
            for (const [key, label] of Object.entries(automaticLabels)) {
                if (!state.automatic[key]) continue;
                let name = label;
                for (let suffix = 1; state.items.some(item => item.name.toLowerCase() === name.toLowerCase()); suffix++) {
                    name = label + (suffix === 1 ? ' (Auto)' : ' (Auto ' + suffix + ')');
                }
                names.push(name);
            }
            if (!names.length) names.push('Christmas', 'Family');
            ['All Songs', ...names].forEach((name, index) => {
                const tab = document.createElement('span');
                tab.className = 'jukebox-category-tab';
                tab.dataset.previewSelected = String(index === 0);
                tab.textContent = name;
                if (counts.checked) {
                    const count = document.createElement('span');
                    count.className = 'jukebox-category-count';
                    count.textContent = String(index === 0 ? 4 : index % 2 === 0 ? 1 : 2);
                    tab.appendChild(count);
                }
                preview.appendChild(tab);
            });
        }

        function saveState() {
            readOptions('display', displayDefaults);
            readOptions('automatic', automaticDefaults);
            hidden.value = JSON.stringify({
                enabled: enabled.checked, showCounts: counts.checked, items: state.items,
                assignments: [...assignments].map(([sequence, categoryIds]) => ({ sequence, categoryIds })),
                display: state.display, automatic: state.automatic
            });
            renderCategoryPreview();
        }

        function showMessage(text = '') {
            message.textContent = text;
            message.hidden = !text;
        }

        function button(label, classes, action, title = label) {
            const el = document.createElement('button');
            el.type = 'button';
            el.className = 'btn btn-sm ' + classes;
            el.textContent = label;
            el.setAttribute('aria-label', title);
            el.addEventListener('click', action);
            return el;
        }

        function updateBulk() {
            const count = selectedRows().length;
            byId('jukeboxCategorySelectedCount').textContent = count + ' selected';
            bulkAdd.disabled = bulkRemove.disabled = !enabled.checked || count === 0 || !bulkCategory.value;
        }

        function updateCategoryVisibility() {
            settingsOptions.hidden = !enabled.checked;
            const showAssignments = enabled.checked && state.items.length > 0;
            bulk.hidden = !showAssignments;
            for (const row of rows()) {
                row.querySelector('.jukebox-category-assignment').hidden = !showAssignments;
                if (!showAssignments) row.querySelector('.jukebox-category-select-song').checked = false;
            }
            updateBulk();
        }

        function renderSongAssignments() {
            const previous = bulkCategory.value;
            bulkCategory.replaceChildren();
            for (const item of state.items) {
                const option = document.createElement('option');
                option.value = item.id;
                option.textContent = item.name;
                bulkCategory.appendChild(option);
            }
            if (state.items.some(item => item.id === previous)) bulkCategory.value = previous;

            for (const row of rows()) {
                const sequence = filename(row);
                const options = row.querySelector('.jukebox-category-song-options');
                const summary = row.querySelector('.jukebox-category-summary');
                options.replaceChildren();
                const updateSummary = () => {
                    const ids = assignments.get(sequence) || [];
                    summary.textContent = ids.length
                        ? 'Categories (' + ids.length + '): ' + state.items.filter(item => ids.includes(item.id)).map(item => item.name).join(', ')
                        : 'Categories (0)';
                };
                for (const item of state.items) {
                    const label = document.createElement('label');
                    label.className = 'form-check-label jukebox-category-check';
                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.className = 'form-check-input';
                    checkbox.checked = (assignments.get(sequence) || []).includes(item.id);
                    checkbox.addEventListener('change', () => {
                        setAssignment(assignments, sequence, item.id, checkbox.checked);
                        updateSummary();
                        saveState();
                    });
                    const name = document.createElement('span');
                    name.textContent = item.name;
                    label.append(checkbox, name);
                    options.appendChild(label);
                }
                updateSummary();
            }
            updateCategoryVisibility();
        }

        function renderCategories() {
            list.replaceChildren();
            state.items.forEach((item, index) => {
                const row = document.createElement('div');
                row.className = 'd-flex flex-wrap align-items-center gap-2 mb-2';
                const input = document.createElement('input');
                input.type = 'text';
                input.className = 'form-control';
                input.style.maxWidth = '300px';
                input.value = item.name;
                input.maxLength = 60;
                input.setAttribute('aria-label', 'Category name: ' + item.name);
                input.addEventListener('change', () => {
                    const name = input.value.trim();
                    const error = categoryNameError(name, state.items, item.id);
                    showMessage(error);
                    if (error) {
                        input.value = item.name;
                        return;
                    }
                    item.name = name;
                    input.value = name;
                    input.setAttribute('aria-label', 'Category name: ' + name);
                    renderSongAssignments();
                    saveState();
                });
                input.addEventListener('keydown', event => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        input.blur();
                    }
                });
                function move(offset) {
                    const target = index + offset;
                    if (target < 0 || target >= state.items.length) return;
                    [state.items[index], state.items[target]] = [state.items[target], state.items[index]];
                    renderCategories();
                    renderSongAssignments();
                    saveState();
                }
                const up = button('↑', 'btn-outline-secondary', () => move(-1), 'Move ' + item.name + ' up');
                up.disabled = index === 0;
                const down = button('↓', 'btn-outline-secondary', () => move(1), 'Move ' + item.name + ' down');
                down.disabled = index === state.items.length - 1;
                const remove = button('Remove', 'btn-outline-danger', () => {
                    if (!window.confirm('Remove "' + item.name + '" and its song assignments? Songs will not be deleted.')) return;
                    state.items.splice(index, 1);
                    removeCategoryAssignments(assignments, item.id);
                    renderCategories();
                    renderSongAssignments();
                    showMessage();
                    saveState();
                }, 'Remove ' + item.name);
                row.append(input, up, down, remove);
                list.appendChild(row);
            });
        }

        function addCategory() {
            const name = newName.value.trim();
            const error = state.items.length >= 40 ? 'A maximum of 40 categories is supported.'
                : categoryNameError(name, state.items);
            showMessage(error);
            if (error) { newName.focus(); return; }
            // getRandomValues works on ordinary HTTP FPP installations.
            let id;
            do {
                id = 'cat-' + Array.from(crypto.getRandomValues(new Uint32Array(4)), n => n.toString(16).padStart(8, '0')).join('');
            } while (state.items.some(item => item.id === id));
            state.items.push({ id, name });
            newName.value = '';
            renderCategories();
            renderSongAssignments();
            saveState();
            newName.focus();
        }

        function bulkAssign(assigned) {
            if (!state.items.some(item => item.id === bulkCategory.value)) return;
            for (const row of selectedRows()) {
                setAssignment(assignments, filename(row), bulkCategory.value, assigned);
            }
            renderSongAssignments();
            saveState();
        }

        byId('jukeboxAddCategory').addEventListener('click', addCategory);
        newName.addEventListener('keydown', event => {
            if (event.key === 'Enter') { event.preventDefault(); addCategory(); }
        });
        enabled.addEventListener('change', () => {
            updateCategoryVisibility();
            saveState();
        });
        counts.addEventListener('change', saveState);
        for (const [group, defaults] of [['Display', displayDefaults], ['Automatic', automaticDefaults]]) {
            for (const key of Object.keys(defaults)) {
                const control = byId('category' + group + '-' + key);
                control?.addEventListener('change', saveState);
                if (group === 'Display' && /^(background|text|activeBackground|activeText)$/.test(key)) {
                    control?.addEventListener('input', saveState);
                }
            }
        }
        bulkCategory.addEventListener('change', updateBulk);
        bulkAdd.addEventListener('click', () => bulkAssign(true));
        bulkRemove.addEventListener('click', () => bulkAssign(false));
        for (const [id, checked] of [['jukeboxCategorySelectAll', true], ['jukeboxCategorySelectNone', false]]) {
            byId(id).addEventListener('click', () => {
                for (const row of rows()) row.querySelector('.jukebox-category-select-song').checked = checked;
                updateBulk();
            });
        }
        for (const row of rows()) row.querySelector('.jukebox-category-select-song').addEventListener('change', updateBulk);
        hidden.form.addEventListener('submit', saveState);
        renderCategories();
        renderSongAssignments();
        saveState();
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { categoryNameError, setAssignment, removeCategoryAssignments };
    } else {
        document.addEventListener('DOMContentLoaded', initialiseCategoryEditor);
    }
})();
