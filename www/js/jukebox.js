const API_BASE = '/api/plugin/fpp-jukebox';
let artworkTheme = { cardBackground: '#222222', text: '#ffffff' };

function musicArtwork() {
    const { cardBackground, text } = artworkTheme;
    const svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100">' +
        '<rect width="100" height="100" fill="' + cardBackground + '"/>' +
        '<g fill="none" stroke="' + text + '" stroke-opacity=".65" stroke-width="4" stroke-linecap="round" stroke-linejoin="round">' +
        '<path d="M40 65V30l32-7v35M40 40l32-7"/><ellipse cx="32" cy="65" rx="8" ry="6"/><ellipse cx="64" cy="58" rx="8" ry="6"/></g></svg>';
    return 'data:image/svg+xml,' + encodeURIComponent(svg);
}

function setSongArtwork(image, source) {
    image.onerror = function () { handleArtworkError(image); };
    image.src = source || musicArtwork();
    image.style.display = 'block';
}

let sharedStatusRequest = null;
let playbackRevision = 0;
let queueRequestRevision = 0;
let queueAppliedRevision = 0;
let lockoutSeconds = 30;

let statusTimer = null;
let playbackStatusCheckRunning = false;
let sharedPlaybackTimer = null;
let sharedPlaybackCheckInProgress = false;
let availabilityTimer = null;
const AVAILABILITY_INTERVAL = 30000;
const RECONNECT_INTERVAL = 5000;

let availabilityCheckRunning = false;
let queueTimer = null;
let lockoutRemaining = 0;
let sharedLockoutTimer = null;
let sharedLockoutCheckRunning = false;
let jukeboxWasAvailable = null;
let queueClearedWhileUnavailable = false;
let queueClearInProgress = false;
let queueMessageTimer = null;

let currentSequence = null;
let currentPlaylist = null;

let playbackStarted = false;
let lockoutActive = false;

let playbackStartTime = null;
const PLAYBACK_START_TIMEOUT = 10000;
let playingFromQueue = false;
let selectionRequestRunning = false;
let queueRetryTimer = null;
const QUEUE_RETRY_DELAY = 5000;

let statusFailureCount = 0;
const MAX_STATUS_FAILURES = 3;
// Backend connection monitoring
let connectionFailureCount = 0;
const MAX_CONNECTION_FAILURES = 3;
let jukeboxConnected = true;
let queueEnabled = false;
let isQueueFull = false;
let attractDefaultTitle = 'Jukebox';
let attractDefaultMessage = 'Touch Anywhere to Choose a Song';

let qrUrl = '';

// QR Modal inactivity settings
let qrModalTimeout = 60; // Seconds
let qrModalInactivityTimer = null;

// Selection screen inactivity
const SELECTION_SCROLL_TIMEOUT = 60 * 1000;
let selectionScrollTimer = null;
let categoryInactivityTimer = null;

const SELECTION_ATTRACT_TIMEOUT = 120 * 1000;
let selectionAttractTimer = null;
let selectionAutoScrolling = false;

let clockFormat = '24';
let showSongProgress = false;

let popularBadgeTimer = null;
const POPULAR_BADGE_REFRESH_INTERVAL = 30000;

let attractSelectionLockedUntil = 0;

let songStatusOptions = { highlightPlaying: true, highlightQueued: true, showQueuePositions: true };
let songStatusQueue = [];
let showMostPopular = true;
// The split layout uses the same song rows as the list layout.
let songLayout = 'grid';
let splitLayout = false;
let splitNowPlayingKey = null;
let songCatalogue = [];
// Categories only change which catalogue entries are visible, never playback.
const ALL_SONGS_CATEGORY = 'all-songs';
let categorySettings = { enabled: false, showCounts: false, items: [] };
let activeCategory = ALL_SONGS_CATEGORY;
let catalogueRevision = 0;
let catalogueLoading = false;
let catalogueReady = false;
let popularRefreshRevision = 0;
const CATEGORY_AUTO_IDS = ['auto-most-popular', 'auto-trending-today', 'auto-recently-added', 'auto-not-played-today'];

function automaticCategoriesEnabled() {
    return categorySettings.enabled === true &&
        Object.values(categorySettings.automatic || {}).some(value => value === true);
}
const SPLIT_QUEUE_ROWS = 3;

function popularBadgeMarkup(isPopular) {
    return showMostPopular && isPopular === true ? `<span class="jukebox-popular-badge"><span class="jukebox-popular-icon">★</span><span>Most Popular</span></span>` : '';
}

function updateSongStatusIndicators() {
    const positions = new Map();
    if (queueEnabled && songStatusOptions.highlightQueued) {
        songStatusQueue.forEach((item, index) => {
            if (typeof item.sequence !== 'string') return;
            if (!positions.has(item.sequence)) positions.set(item.sequence, []);
            positions.get(item.sequence).push(index + 1);
        });
    }
    document.querySelectorAll('#sequenceGrid .jukebox-sequence').forEach(button => {
        const id = button.dataset.sequenceId;
        const playing = songStatusOptions.highlightPlaying && playbackStarted &&
            currentSequence !== null && String(currentSequence.id) === id;
        const queued = positions.get(id) || [];
        button.classList.toggle('song-is-playing', playing);
        button.classList.toggle('song-is-queued', queued.length > 0);
        const label = button.querySelector('.jukebox-song-status');
        if (!label) return;
        const labels = [];
        if (playing) labels.push('Now Playing');
        if (queued.length) {
            labels.push('Queued' + (queued.length > 1 ? ' ×' + queued.length : '') +
                (songStatusOptions.showQueuePositions ? ' · ' + queued.join(', ') : ''));
        }
        if (songLayout === 'list' && showMostPopular && button.dataset.mostPopular === 'true') {
            labels.push('★ Most Popular');
        }
        const text = labels.join(songLayout === 'list' ? ' - ' : ' | ');
        if (label.textContent !== text) label.textContent = text;
        label.hidden = !text;
    });
}

let uiHideClock = false;
let uiHideAttractScreen = false;

// Initialise
document.addEventListener(
    'DOMContentLoaded',
    initialise
);

async function getJukeboxStatus() {
    // Reuse an existing status request.
    if (sharedStatusRequest) {
        return sharedStatusRequest;
    }

    const request = (async () => {
        const response = await fetch(
            API_BASE + '/status',
            {
                cache: 'no-store',
                signal: AbortSignal.timeout(5000)
            }
        );

        if (!response.ok) {
            throw new Error(
                `Status API returned HTTP ${response.status}`
            );
        }

        const data = await response.json();

        if (!data.success || typeof data.playing !== 'boolean') {
            throw new Error(
                data.message || 'Invalid status response.'
            );
        }

        // A local playback command may have completed since this poll began.
        // Never apply a status snapshot from before that command.
        if (sharedStatusRequest !== request) {
            return getJukeboxStatus();
        }
        syncQueueSetting(data);

        if (data.advanceRequired === true) {
            await processAdvanceQueue(data);
        }

        // The extra POST may have overlapped a newer local playback command.
        if (sharedStatusRequest !== request) {
            return getJukeboxStatus();
        }
        return data;

    })();
    sharedStatusRequest = request;

    try {
        return await request;
    } finally {
        if (sharedStatusRequest === request) {
            sharedStatusRequest = null;
        }
    }
}

/**
 * Reuse the shared status poll; no additional interval. The POST is only
 * a hint to the server, which rechecks timing, queue and the playback lock.
 * A failed or busy handoff never turns a valid status into a playback error.
 */
async function processAdvanceQueue(status) {
    try {
        const response = await fetch(API_BASE + '/queue/advance', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            cache: 'no-store',
            signal: AbortSignal.timeout(5000)
        });
        if (!response.ok) {
            return;
        }
        const result = await response.json();
        if (!result.success) {
            return;
        }

        status.advanceState = result.advanceState;
        if (result.advanceState === 'started') {
            status.pendingInsertion = false;
            status.advancePlayback = {
                id: result.sequence,
                title: result.title || result.sequence,
                artwork: result.artwork || null
            };
            refreshMostPopularBadge();
            loadQueue();
        } else if (result.advanceState === 'pending') {
            status.pendingInsertion = true;
        } else if (result.advanceState === 'fallback') {
            status.pendingInsertion = false;
            // If the previous song already finished while the journal was
            // pending, promptly wake ordinary queue progression.
            if (currentSequence === null && !selectionRequestRunning &&
                status.available === true && status.queueEnabled === true &&
                (!status.playing || status.backgroundPlaying === true)) {
                scheduleQueueRetry(0);
            }
        }
    } catch (error) {
        console.warn('Unable to process advance queue:', error);
        // Maintain the existing monitor and retry on a future status poll.
    }
}

async function initialise() {
    try {
        const enabled = await loadConfiguration();

        if (!enabled) {
            showDisabledScreen();
        } else {
            await loadSequences();
            showSelectionScreen();
        }

        // Keep these monitors alive when the jukebox reopens later.
        startSharedPlaybackMonitor();
        startSharedLockoutMonitor();

        // Start availability and connection monitoring.
        startAvailabilityMonitor();
        // Start monitoring the Most Popular badge
        startPopularBadgeMonitor();

        initialiseQueueModal();
    } catch (error) {
        console.error(
            'Jukebox initialisation failed:',
            error
        );

        showError(
            'Unable to load the jukebox.'
        );
    }
}

// Configuration
async function loadConfiguration() {
    const response = await fetch(
        API_BASE + '/config',
        {
            cache: 'no-store'
        }
    );

    const data = await response.json();

    if (!data.success) {
        throw new Error(
            'Unable to load configuration.'
        );
    }

    lockoutSeconds =
        parseInt(
            data.config.lockoutSeconds,
            10
        ) || 30;

    queueEnabled =
        data.config.queueEnabled === true;

    qrUrl =
        data.config.qrcode.url || '';

    const title = document.getElementById(
        'jukeboxTitle'
    );

    if (title) {
        title.textContent =
            data.config.title ||
            'Jukebox';
    }

    qrcode(data);
    attractScreenData(data);

    clockFormat =
        data.config.clockFormat === '12'
            ? '12'
            : '24';
    showSongProgress =
        data.config.showSongProgress === true;
    uiHideClock =
        data.config.ui.hideClock === true;
    uiHideAttractScreen =
        data.config.ui.hideAttractScreen === true;
    updateJukeboxClock();
    songStatusOptions = {
        highlightPlaying: data.config.ui.highlightPlaying !== false,
        highlightQueued: data.config.ui.highlightQueued !== false,
        showQueuePositions: data.config.ui.showQueuePositions !== false
    };
    showMostPopular = data.config.ui.showMostPopular !== false;
    categorySettings = data.config.categories || { enabled: false, showCounts: false, items: [] };
    splitLayout = data.config.ui.layout === 'split';
    songLayout = splitLayout || data.config.ui.layout === 'list' ? 'list' : 'grid';
    applyJukeboxTheme(data.config.theme);
    document.getElementById('sequenceGrid')?.classList.toggle(
        'jukebox-list', songLayout === 'list'
    );
    document.getElementById('selectionScreen')?.classList.toggle(
        'jukebox-split', splitLayout
    );

    // If click is not hidden
    if (!uiHideClock) {
        setInterval(
            updateJukeboxClock,
            1000
        );
    } else {
        const clock =
            document.getElementById(
                'jukeboxClock'
            );

        clock.classList.add('d-none');
    }

    return data.config.enabled !== false;
}

// Load sequences
async function loadSequences() {
    const revision = ++catalogueRevision;
    catalogueLoading = true;
    catalogueReady = false;
    const grid =
        document.getElementById(
            'sequenceGrid'
        );

    if (grid) {
        renderTemplate(
            grid,
            'loadingSongsTemplate'
        );
    }
    const tabs = document.getElementById('jukeboxCategoryTabs');
    if (tabs) tabs.hidden = true;

    try {
        const response = await fetch(
            API_BASE + '/sequences',
            {
                cache: 'no-store'
            }
        );

        const data = await response.json();

        if (!data.success) {
            throw new Error(
                'Unable to load sequences.'
            );
        }

        if (revision !== catalogueRevision) return;
        categorySettings = data.categories || { enabled: false, showCounts: false, items: [] };
        catalogueLoading = false;
        renderSequences(data.sequences);
        startPopularBadgeMonitor();
    } catch (error) {
        if (revision !== catalogueRevision) return;
        catalogueLoading = false;
        console.error(
            'Unable to load sequences:',
            error
        );

        if (grid) {
            renderTemplate(
                grid,
                'songsErrorTemplate'
            );
        }
    }
}

// Only categories with selectable songs are shown. All Songs always includes
// uncategorised songs and maintains the original display order.
function availableCategoryTabs() {
    if (categorySettings.enabled !== true || !Array.isArray(categorySettings.items)) return [];
    const counts = new Map();
    for (const song of songCatalogue) {
        if (!Array.isArray(song.categoryIds)) continue;
        for (const id of new Set(song.categoryIds)) counts.set(id, (counts.get(id) || 0) + 1);
    }
    const categories = categorySettings.items.filter(item =>
        item && typeof item.id === 'string' && typeof item.name === 'string'
        && item.id !== ALL_SONGS_CATEGORY && counts.has(item.id)
    ).map(item => ({ id: item.id, name: item.name, count: counts.get(item.id) }));
    return categories.length ? [
        { id: ALL_SONGS_CATEGORY, name: 'All Songs', count: songCatalogue.length },
        ...categories
    ] : [];
}

function songsInActiveCategory() {
    return activeCategory === ALL_SONGS_CATEGORY ? songCatalogue : songCatalogue.filter(
        song => Array.isArray(song.categoryIds) && song.categoryIds.includes(activeCategory)
    );
}

function applyCategoryDisplay(tabs, visible) {
    const display = categorySettings.display || {};
    tabs.dataset.alignment = display.alignment === 'centre' ? 'centre' : 'left';
    tabs.dataset.style = ['rounded', 'pill', 'underline'].includes(display.style) ? display.style : 'rounded';
    const variables = { background: '--category-background', text: '--category-text',
        activeBackground: '--category-active-background', activeText: '--category-active-text' };
    for (const [key, variable] of Object.entries(variables)) {
        if (display.colourMode === 'custom' && /^#[0-9a-f]{6}$/i.test(display[key] || '')) {
            tabs.style.setProperty?.(variable, display[key]);
        } else {
            tabs.style.removeProperty?.(variable);
        }
    }
    const sticky = visible && display.sticky === true;
    document.getElementById('selectionScreen')?.classList.toggle('jukebox-sticky-categories', sticky);
    const parent = document.getElementById(sticky && !splitLayout ? 'selectionStatus' : 'selectionHeader');
    if (parent && tabs.parentElement !== parent) parent.appendChild(tabs);
}

function renderCategoryTabs(preserveScroll = false) {
    const categories = availableCategoryTabs();
    const previous = activeCategory;
    if (!categories.some(item => item.id === activeCategory)) activeCategory = ALL_SONGS_CATEGORY;
    const tabs = document.getElementById('jukeboxCategoryTabs');
    if (!tabs) return;
    tabs.hidden = categories.length === 0;
    applyCategoryDisplay(tabs, categories.length > 0);
    document.getElementById('sequenceGrid')?.classList.toggle('jukebox-categories-active', categories.length > 0);
    const scroll = tabs.scrollLeft;
    const focusedId = document.activeElement?.dataset?.categoryId;
    tabs.replaceChildren();
    for (const category of categories) {
        const button = document.createElement('button');
        button.className = 'jukebox-category-tab';
        button.type = 'button';
        button.dataset.categoryId = category.id;
        button.setAttribute('aria-pressed', String(category.id === activeCategory));
        button.textContent = category.name;
        if (categorySettings.showCounts === true) {
            const count = document.createElement('span');
            count.className = 'jukebox-category-count';
            count.textContent = String(category.count);
            button.appendChild(count);
        }
        button.addEventListener('click', () => selectCategory(category.id));
        tabs.appendChild(button);
        if (category.id === focusedId) button.focus?.({ preventScroll: true });
    }
    tabs.scrollLeft = previous !== activeCategory || (!preserveScroll && activeCategory === ALL_SONGS_CATEGORY) ? 0 : scroll;
}

function selectCategory(id, programmatic = false) {
    if (id === activeCategory || (!programmatic && Date.now() < attractSelectionLockedUntil)) return;
    if (id !== ALL_SONGS_CATEGORY && !availableCategoryTabs().some(item => item.id === id)) return;
    activeCategory = id;
    const tabs = document.getElementById('jukeboxCategoryTabs');
    if (tabs) {
        for (const button of tabs.querySelectorAll('button')) {
            button.setAttribute('aria-pressed', String(button.dataset.categoryId === id));
        }
        if (id === ALL_SONGS_CATEGORY) tabs.scrollLeft = 0;
    }
    renderVisibleSequences();
    // Sticky navigation may be used deep in a long list. Start the newly
    // filtered list at the top, without changing playback or queue state.
    const grid = document.getElementById('sequenceGrid');
    const screen = document.getElementById('selectionScreen');
    if (splitLayout && grid) {
        grid.scrollTop = 0;
        if (screen && screen.scrollHeight > screen.clientHeight) screen.scrollTop = 0;
    } else if (screen) {
        screen.scrollTop = 0;
    }
}

function renderSequences(sequences) {
    catalogueRevision++;
    catalogueReady = true;
    songCatalogue = Array.isArray(sequences) ? sequences : [];
    renderCategoryTabs();
    renderVisibleSequences();
}

// Render the visible subset without replacing the complete song catalogue.
function renderVisibleSequences() {
    const sequences = songsInActiveCategory();
    const container =
        document.getElementById(
            'sequenceGrid'
        );

    if (!container) {
        return;
    }

    container.innerHTML = '';
    if (sequences.length === 0) {
        renderTemplate(
            container,
            'noSequencesTemplate'
        );

        return;
    }

    sequences.forEach(
        function (sequence) {
            const button =
                document.createElement(
                    'button'
                );

            button.type = 'button';

            button.className =
                'jukebox-sequence';

            button.dataset.sequenceId = sequence.id;
            button.dataset.mostPopular = String(sequence.mostPopular === true);

            // Artwork
            if (sequence.artwork) {
                const artworkImage = new Image();

                artworkImage.onload = function () {
                    button.style.backgroundImage =
                        `url("${sequence.artwork}")`;
                };

                artworkImage.onerror = function () {
                    button.style.backgroundImage =
                        `url("${musicArtwork()}")`;
                };

                artworkImage.src =
                    sequence.artwork;
            } else {
                button.style.backgroundImage =
                    `url("${musicArtwork()}")`;
            }

            // Card content
            button.innerHTML = `
                ${songLayout === 'grid' ? popularBadgeMarkup(sequence.mostPopular) : ''}

                <div class="jukebox-sequence-overlay">
                    <div class="jukebox-sequence-title">
                        ${escapeHtml(sequence.title)}
                        <span class="jukebox-song-status" hidden></span>
                    </div>
                </div>
            `;

            // Selection
            button.addEventListener(
                'click',
                function () {
                    if (Date.now() < attractSelectionLockedUntil) {
                        return;
                    }

                    playSequence(
                        sequence
                    );
                }
            );

            container.appendChild(
                button
            );
        }
    );
    updateSongStatusIndicators();
    // Newly rendered cards must immediately respect connection and queue state.
    updateQueueAvailability(isQueueFull);
}

// Discard status requests issued before a newly accepted playback command.
function invalidatePlaybackStatus() {
    playbackRevision++;
    sharedStatusRequest = null;
}

// Play sequence
async function playSequence(sequence) {
    // A rapid second tap on this tablet must not overwrite the local
    // pending selection or issue another playback request.
    if (selectionRequestRunning) {
        return;
    }
    selectionRequestRunning = true;
    try {
        await submitPlaySequence(sequence);
    } finally {
        selectionRequestRunning = false;
    }
}

async function submitPlaySequence(sequence) {
    if (jukeboxWasAvailable === false) {
        showError('The jukebox is currently unavailable.');
        return;
    }

    // Prevent selections while disconnected.
    if (!jukeboxConnected) {
        showError(
            'The jukebox connection has been lost. Please wait.'
        );

        return;
    }

    /*
     * If there is no current sequence, the lockout
     * prevents a new selection.
     *
     * If something is already playing, however,
     * we are allowed to send the selection to the
     * API so it can be queued.
     */
    // if (
    //     lockoutActive &&
    //     currentSequence === null
    // ) {
    //     return;
    // }
    if (
        lockoutActive &&
        !queueEnabled
    ) {
        showError(
            'Please wait ' + lockoutRemaining +
            ' seconds before selecting another song.'
        );

        return;
    }

    // Remember whether something was already playing.
    const alreadyPlaying =
        currentSequence !== null &&
        playbackStarted;

    /*
     * Only clear the playback monitor when
     * starting a completely new sequence.
     *
     * If something is already playing, we MUST
     * keep statusTimer running so we can detect
     * when the current song finishes.
     */
    if (!alreadyPlaying) {
        clearInterval(
            statusTimer
        );
    }

    /*
     * Only set currentSequence immediately when
     * nothing is currently playing.
     *
     * If something is playing, the selected sequence
     * may only be going into the queue.
     */
    if (!alreadyPlaying) {
        // Remember what FPP is playing before
        // the jukebox sequence starts.

        try {
            const statusResponse =
                await fetch(
                    API_BASE + '/status',
                    {
                        cache: 'no-store'
                    }
                );

            const statusData = await statusResponse.json();

            if (statusData.success) {
                currentPlaylist = statusData.playlist || null;
                console.log(
                    'Playlist before jukebox:',
                    currentPlaylist
                );
            }
        } catch (error) {
            console.warn(
                'Unable to get current playlist:',
                error
            );

            currentPlaylist = null;
        }

        currentSequence = sequence;
        playbackStarted = false;
    }

    try {
        const response =
            await fetch(
                API_BASE + '/play',
                {
                    method: 'POST',
                    headers: {
                        'Content-Type':
                            'application/json'
                    },
                    body: JSON.stringify({
                        sequence: sequence.id
                    }),
                    cache: 'no-store'
                }
            );

        const data = await response.json();

        // FPP rejected the request.
        if (!data.success) {
            throw new Error(
                data.message ||
                'Unable to start sequence.'
            );
        }

        // Update the Most Popular badge immediately
        refreshMostPopularBadge();

        // Sequence was added to the queue.
        if (data.queued) {
            console.log(
                'Sequence added to queue:',
                data.title
            );

            showQueueAddedMessage(
                data.title,
                data.position
            );

            // Refresh the queue immediately.
            loadQueue();

            if (data.startQueue === true) {
                // FPP is idle/background and older selections are waiting.
                // Request the head, never play this newly queued item first.
                clearInterval(statusTimer);
                currentSequence = null;
                playbackStarted = false;
                playbackStartTime = null;
                await handlePlaybackFinished();
                return;
            }

            if (!alreadyPlaying) {
                // The server queued this on behalf of another tablet.
                // Do not leave the unplayed selection in Now Playing state.
                currentSequence = null;
                playbackStarted = false;
                playbackStartTime = null;
                updateSelectionNowPlaying();
            }

            /*
             * Keep the existing Now Playing
             * sequence exactly as it is.
             *
             * Most importantly, statusTimer is
             * still running because another song
             * is currently playing.
             */
            return;
        }

        invalidatePlaybackStatus();

        // This was a new sequnce that fpp
        // actually stated
        currentSequence = sequence;

        playbackStarted = false;

        playbackStartTime = Date.now();

        playingFromQueue = false;

        // Immediately show Now Playing.
        showPlayingScreen(
            sequence
        );

        // Start the lockout as soon as playback starts
        // Synchronise the lockout started by the server.
        await syncSharedLockout();

        // The sequence has been accepted by FPP.
        // Now monitor playback.
        monitorPlayback();
    } catch (error) {
        console.error(
            'Unable to play sequence:',
            error
        );

        /*
        * If this was a queue attempt while another
        * sequence is playing, leave the current
        * Now Playing state completely untouched.
        */
        if (alreadyPlaying) {
            showError(
                error.message ||
                'Unable to add song to queue.'
            );
            return;
        }

        /*
         * Only clear currentSequence if this
         * was a new playback attempt.
         *
         * Don't destroy the existing Now Playing
         * sequence because a queue request failed.
         */
        if (!alreadyPlaying) {
            currentSequence = null;
            playbackStarted = false;
        }

        showSelectionScreen();

        showError(
            error.message ||
            'Unable to start sequence.'
        );
    }
}

// Monitor FPP playback
function monitorPlayback() {
    clearInterval(
        statusTimer
    );

    // Check immediately.
    checkPlaybackStatus();

    // Then continue checking every second.
    statusTimer =
        setInterval(
            checkPlaybackStatus,
            1000
        );
}

// Use the reported content filename rather than a change of playlist label.
function jukeboxPlaybackFilename(status) {
    const filename = status.contentFilename ?? status.playlist;
    return typeof filename === 'string' ? filename.split('/').pop() : '';
}

function jukeboxPlaybackMatchesSelection(status, selection) {
    if (!status.playing || status.backgroundPlaying === true || !selection?.id) {
        return false;
    }

    const filename = jukeboxPlaybackFilename(status);
    const normalise = value => value.replace(/\.fseq$/i, '');
    return filename !== '' &&
        normalise(filename) === normalise(String(selection.id));
}

// Check playback status
async function checkPlaybackStatus() {
    // Prevent overlapping API requests.
    if (playbackStatusCheckRunning) {
        return;
    }

    // Nothing to monitor.
    if (currentSequence === null) {
        clearInterval(statusTimer);
        return;
    }

    playbackStatusCheckRunning = true;
    const revision = playbackRevision;

    try {
        const data = await getJukeboxStatus();

        // A newer local selection owns the monitor now.
        if (revision !== playbackRevision) {
            return;
        }

        // Status request succeeded
        statusFailureCount = 0;

        console.log(
            'Jukebox playback status:',
            data.playing,
            'Playlist:',
            data.playlist
        );

        // FPP is not playing
        if (!data.playing) {
            if (playbackStarted) {
                clearInterval(
                    statusTimer
                );
                await handlePlaybackFinished(data);
                return;
            }
        }

        // We are waiting for the jukebox song to take over.
        if (!playbackStarted) {
            // A different playlist is not sufficient evidence that the
            // requested guest selection actually started.
            if (
                jukeboxPlaybackMatchesSelection(data, currentSequence) &&
                (!data.statusName || data.statusName === 'playing')
            ) {
                console.log(
                    'Jukebox sequence has taken over:',
                    data.playlist
                );

                currentPlaylist = data.playlist;

                playbackStarted = true;

                playbackStartTime = null;

                updateSelectionNowPlaying();
                updateSongProgress(data);

                return;
            }

            /*
            * FPP accepted the play request, but the
            * selected sequence never took over.
            */
            if (
                !playbackStarted &&
                playbackStartTime !== null &&
                Date.now() - playbackStartTime >
                PLAYBACK_START_TIMEOUT
            ) {
                clearInterval(statusTimer);

                playbackStartTime = null;
                playbackStarted = false;

                console.error(
                    'Jukebox sequence failed to start:',
                    currentSequence
                        ? currentSequence.title
                        : 'Unknown'
                );

                /*
                * If this sequence came from the queue,
                * skip it and attempt to start the next
                * queued sequence.
                */
                if (playingFromQueue) {
                    console.log(
                        'Queued sequence failed. Trying next queued sequence.'
                    );

                    /*
                    * Keep currentPlaylist unchanged.
                    *
                    * It should still represent the
                    * background sequence and is needed
                    * to detect the next queued song
                    * taking over.
                    */
                    currentSequence = null;

                    await handlePlaybackFinished(data);

                    return;
                }

                /*
                * A song selected directly by the guest
                * failed to start.
                */
                currentSequence = null;
                playingFromQueue = false;

                showPlaybackError();

                return;
            }

            // Still playing the Background Sequence.
            // Do NOT mark the jukebox song as playing.
            return;
        }

        /*
         * ---------------------------------------------------------------
         * Jukebox song is playing.
         * ---------------------------------------------------------------
         *
         * If FPP changes playlist, the jukebox song
         * has finished and the Background Sequence
         * or another playlist has taken over.
         */
        if (
            !jukeboxPlaybackMatchesSelection(data, currentSequence)
        ) {
            // FPP has already started the journalled queued item. Adopt the
            // confirmed song without issuing a second playback command.
            if (data.available !== false && data.advancePlayback &&
                jukeboxPlaybackMatchesSelection(data, data.advancePlayback) &&
                (!data.statusName || data.statusName === 'playing')) {
                currentSequence = data.advancePlayback;
                currentPlaylist = data.playlist;
                playbackStarted = true;
                playbackStartTime = null;
                playingFromQueue = true;
                showSelectionScreen();
                updateSongProgress(data);
                return;
            }

            console.log(
                'Jukebox sequence finished.'
            );

            console.log(
                'Previous playlist:',
                currentPlaylist
            );

            console.log(
                'New playlist:',
                data.playlist
            );

            clearInterval(
                statusTimer
            );

            await handlePlaybackFinished(data);

            return;
        }

        // Our jukebox song is still playing.
        updateSelectionNowPlaying();
        updateSongProgress(data);
    } catch (error) {
        statusFailureCount++;

        console.warn(
            `Playback status check failed (${statusFailureCount}/${MAX_STATUS_FAILURES}):`,
            error
        );

        /*
        * A single failed request should not
        * interrupt playback monitoring.
        */
        if (
            statusFailureCount <
            MAX_STATUS_FAILURES
        ) {
            return;
        }

        /*
        * Playback status is temporarily unavailable.
        *
        * Do not clear the current sequence or
        * playback state because FPP may still
        * be playing normally.
        *
        * Keep monitoring so playback can recover
        * automatically when the connection returns.
        */
        console.warn(
            'Playback monitoring temporarily unavailable. Retrying...'
        );

        // Reset the failure counter.
        statusFailureCount = 0;

        // IMPORTANT:
        // Keep statusTimer running.
        // Keep currentSequence unchanged.
        // Keep playbackStarted unchanged.
        // Keep currentPlaylist unchanged.
        //
        // FPP may still be playing normally.
    } finally {
        playbackStatusCheckRunning = false;
    }
}

// Retry only temporary status failures, not a permanently rejected file.
function scheduleQueueRetry(delay = QUEUE_RETRY_DELAY) {
    clearTimeout(queueRetryTimer);
    queueRetryTimer = setTimeout(async function () {
        queueRetryTimer = null;
        if (currentSequence !== null || jukeboxWasAvailable === false) {
            return;
        }
        await handlePlaybackFinished();
    }, delay);
}

// Playback finished
async function handlePlaybackFinished(status) {
    clearTimeout(queueRetryTimer);
    queueRetryTimer = null;
    let retryQueue = false;
    console.log(
        'Jukebox sequence finished.'
    );

    playbackStarted = false;
    playbackStartTime = null;
    updateSongProgress(null);

    if (status?.available === false) {
        await finishUnavailablePlayback(status);
        return;
    }

    // If queueing is enabled, try to start
    // the next queued sequence.
    try {
        const configResponse =
            await fetch(
                API_BASE + '/config',
                {
                    cache: 'no-store'
                }
            );

        const configData =
            await configResponse.json();

        if (
            configData.success &&
            configData.config.queueEnabled
        ) {
            const response =
                await fetch(
                    API_BASE + '/queue/next',
                    {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json'
                        },
                        cache: 'no-store'
                    }
                );

            retryQueue = response.status === 503;
            const data = await response.json();
            // A pending advance insertion can temporarily return idle or
            // background. The ordinary command is guarded by the server;
            // retain a retry in case reconciliation releases it for fallback.
            retryQueue = retryQueue || data.pendingInsertion === true;

            // The window may have ended while this request was in flight.
            if (data.success && data.available === false) {
                await finishUnavailablePlayback(data, true);
                return;
            }

            // A queued sequence was started
            if (
                data.success &&
                data.queued
            ) {
                console.log(
                    'Started queued sequence:',
                    data.title
                );

                invalidatePlaybackStatus();

                // Update Most Popular badge
                refreshMostPopularBadge();

                // Keep the current sequence object
                // representing the newly started item.
                currentSequence = {
                    id: data.sequence,
                    title: data.title,
                    artwork: data.artwork,
                };

                // We have not yet seen FPP report
                // that the new sequence is playing.
                playbackStarted = false;

                /*
                * Start the same timeout used when a
                * guest manually selects a sequence.
                */
                playbackStartTime = Date.now();

                playingFromQueue = true;

                showSelectionScreen();

                // Start monitoring the new sequence
                monitorPlayback();

                return;
            }
        }
    } catch (error) {
        console.error(
            'Unable to start next queued sequence:',
            error
        );
    }

    /*
     * Another table may already have removed the next
     * item from the shared queue and started it.
     *
     * An empty queue does not mean FPP is idle. Check
     * the actual FPP playback before hiding Now Playing.
     */
    try {
        let playbackState =
            await detectInitialPlayback();

        if (playbackState.availability?.available === false &&
            playbackState.type !== 'jukebox') {
            await finishUnavailablePlayback(playbackState.availability);
            return;
        }

        if (playbackState.type === 'idle') {
            // The other table may still be starting the next song.
            await new Promise(resolve => setTimeout(resolve, 1000));

            playbackState = await detectInitialPlayback();
        }

        if (playbackState.availability?.available === false &&
            playbackState.type !== 'jukebox') {
            await finishUnavailablePlayback(playbackState.availability);
            return;
        }

        if (playbackState.type === 'jukebox') {
            console.log(
                'Another table has already started:',
                playbackState.sequence.title
            );

            currentSequence =
                playbackState.sequence;

            currentPlaylist =
                playbackState.playlist;

            playbackStarted = true;
            playbackStartTime = null;
            playingFromQueue = false;

            // Keep the selection screen's Now Playing panel
            // in sync with the song started by the other table.
            showSelectionScreen();

            // Continue monitoring the shared FPP playback.
            monitorPlayback();

            return;
        }
    } catch (error) {
        console.error(
            'Unable to recover current jukebox playback:',
            error
        );
    }

    /*
     * No queued sequence was started.
     *
     * We are no longer processing a song
     * that came from the queue.
     */
    playingFromQueue = false;

    // The backend preserved the queue on an unavailable FPP status.
    // Retry after the recovery check, unless another guest item took over.
    if (retryQueue) {
        currentSequence = null;
        scheduleQueueRetry();
    }

    // Lockout is still active
    if (lockoutRemaining > 0) {
        showLockoutScreen(
            lockoutRemaining
        );
        return;
    }

    // Lockout has already expired.
    // Return directly to the selection screen
    await finishLockout(status);
}

async function finishUnavailablePlayback(status, queueAlreadyCleared = false) {
    clearTimeout(queueRetryTimer);
    queueRetryTimer = null;
    clearInterval(statusTimer);
    currentSequence = null;
    currentPlaylist = null;
    playbackStarted = false;
    playbackStartTime = null;
    playingFromQueue = false;
    jukeboxWasAvailable = false;

    updateSongProgress(null);
    updateDisabledScreen(status);
    showDisabledScreen();

    if (queueAlreadyCleared) {
        queueClearedWhileUnavailable = true;
    } else if (!queueClearedWhileUnavailable) {
        await clearQueueOnUnavailable();
    }
}

// Get the shared lockout from the FPP server.
async function syncSharedLockout() {
    if (sharedLockoutCheckRunning) {
        return;
    }

    sharedLockoutCheckRunning = true;

    try {
        const data = await getJukeboxStatus();

        const remaining = Math.max(
            0,
            Number(data.lockoutRemaining) || 0
        );

        // The server is authoritative.
        lockoutRemaining = remaining;
        lockoutActive = remaining > 0;

        if (lockoutActive) {
            updatePlayingLockout(remaining);

        } else {
            const playingScreen = document.getElementById(
                'playingScreen'
            );

            const lockoutScreen = document.getElementById(
                'lockoutScreen'
            );

            const playingScreenVisible =
                playingScreen?.classList.contains('active') === true;

            const lockoutScreenVisible =
                lockoutScreen?.classList.contains('active') === true;

            // Return to selection when the lockout has expired.
            if (
                playingScreenVisible ||
                lockoutScreenVisible
            ) {
                console.log(
                    'Shared lockout expired. Returning to selection.'
                );

                await finishLockout(data);
            }
        }

        return remaining;

    } catch (error) {
        console.warn(
            'Unable to synchronise shared lockout:',
            error
        );

        // Do not clear the existing lockout on failure.
        return null;

    } finally {
        sharedLockoutCheckRunning = false;
    }
}

// Keep both tablets synchronised.
function startSharedLockoutMonitor() {
    clearInterval(sharedLockoutTimer);

    // Check immediately.
    syncSharedLockout();

    // Refresh from the server every second.
    sharedLockoutTimer = setInterval(
        syncSharedLockout,
        1000
    );
}

// Finish lockout
async function finishLockout(status) {
    lockoutActive = false;

    if (!playbackStarted && playbackStartTime === null) {
        currentSequence = null;
    }

    if (status?.available === false) {
        jukeboxWasAvailable = false;
        updateDisabledScreen(status);
        handleJukeboxUnavailable();
        return;
    }

    if (jukeboxWasAvailable === false) {
        handleJukeboxUnavailable();
        return;
    }

    /*
     * Refresh the sequence list in case the
     * administrator has changed something.
     */
    try {
        await loadSequences();
    } catch (error) {
        console.error(
            'Unable to refresh sequences:',
            error
        );
    }

    showSelectionScreen();
}

// Screens
function showSelectionScreen() {
    if (jukeboxWasAvailable === false && currentSequence === null) {
        showDisabledScreen();
        return;
    }
    updateSelectionNowPlaying();

    showScreen(
        'selectionScreen'
    );

    clearInterval(
        queueTimer
    );
    queueTimer = null;

    if (queueEnabled) {
        loadQueue();
        queueTimer =
            setInterval(
                loadQueue,
                1000
            );
    } else {
        hideQueue();
    }

    resetSelectionInactivityTimer();
}

function showLoadingScreen() {
    showScreen(
        'loadingScreen'
    );
}

function showPlayingScreen(sequence) {
    // Hide attract screen if visible.
    const attractScreen =
        document.getElementById(
            'attractScreen'
        );

    if (attractScreen) {
        attractScreen.classList.remove(
            'is-open'
        );

        attractScreen.setAttribute(
            'aria-hidden',
            'true'
        );
    }

    // Show playing screen.
    showScreen(
        'playingScreen'
    );

    // Title
    const title =
        document.getElementById(
            'playingTitle'
        );

    if (title) {
        title.textContent = sequence.title;
    }

    // Artwork
    const artwork =
        document.getElementById(
            'playingArtwork'
        );

    if (artwork) {
        setSongArtwork(artwork, sequence.artwork);
    }

    clearTimeout(selectionScrollTimer);
    clearTimeout(selectionAttractTimer);

    selectionAutoScrolling = false;
}


function showLockoutScreen(seconds) {
    showScreen(
        'lockoutScreen'
    );

    updateCountdown(
        seconds
    );
}

function showScreen(id) {
    const returningToSelection = id === 'selectionScreen' &&
        !document.getElementById('selectionScreen')?.classList.contains('active');
    document
        .querySelectorAll(
            '.jukebox-screen'
        )
        .forEach(
            function (screen) {
                screen.classList.remove(
                    'active'
                );
            }
        );

    if (id !== 'selectionScreen') {
        clearTimeout(categoryInactivityTimer);
        clearInterval(queueTimer);
        closeQueueModal();
    }

    const screen =
        document.getElementById(
            id
        );

    if (screen) {
        screen.classList.add(
            'active'
        );

        // Move the clock into the active screen
        moveJukeboxClock(screen);
    }
    if (returningToSelection && categorySettings.display?.remember === false) {
        selectCategory(ALL_SONGS_CATEGORY, true);
    }
}

// Countdown
function updateCountdown(seconds) {
    const element =
        document.getElementById(
            'lockoutCountdown'
        );

    if (element) {
        element.textContent =
            Math.max(
                0,
                seconds
            );
    }
}

// Error
function showError(message) {
    const element =
        document.getElementById(
            'jukeboxError'
        );

    if (!element) {
        return;
    }

    element.textContent = message;

    element.classList.remove(
        'd-none'
    );

    setTimeout(
        function () {
            element.classList.add(
                'd-none'
            );
        },
        5000
    );
}

// Escape HTML
function escapeHtml(value) {
    const div =
        document.createElement(
            'div'
        );

    div.textContent = value ?? '';

    return div.innerHTML;
}

function updatePlayingLockout(seconds) {
    const container =
        document.getElementById(
            'playingLockout'
        );

    const countdown =
        document.getElementById(
            'playingLockoutCountdown'
        );

    if (!container || !countdown) {
        return;
    }

    const newValue =
        Math.max(
            0,
            seconds
        );

    // Update the number
    countdown.textContent = newValue;

    countdown.classList.remove(
        'animate'
    );

    void countdown.offsetWidth;

    countdown.classList.add(
        'animate'
    );

    container.style.display =
        'block';
}

function updateSelectionNowPlaying() {
    updateSongStatusIndicators();
    const container =
        document.getElementById(
            'selectionNowPlaying'
        );

    const artwork =
        document.getElementById(
            'selectionNowPlayingArtwork'
        );

    const title =
        document.getElementById(
            'selectionNowPlayingTitle'
        );

    if (
        !container ||
        !artwork ||
        !title
    ) {
        return;
    }

    // Nothing currently playing.
    if (
        currentSequence === null ||
        !playbackStarted
    ) {
        // The split layout keeps its Now Playing area in view.
        container.style.display =
            splitLayout ? 'flex' : 'none';
        if (splitLayout && splitNowPlayingKey === null) {
            updateSplitNowPlaying({ playing: false });
        }

        return;
    }

    // Show current sequence.
    splitNowPlayingKey = null;
    title.textContent = currentSequence.title;

    setSongArtwork(artwork, currentSequence.artwork);

    container.classList.remove('is-idle');
    container.style.display = 'flex';
}

// Between guest songs, the split layout names the background song if it is in
// the jukebox. Anything else, such as an idle light sequence, invites a choice.
function updateSplitNowPlaying(status) {
    if (
        !splitLayout ||
        !status ||
        typeof status.playing !== 'boolean' ||
        selectionRequestRunning ||
        (currentSequence !== null && playbackStarted)
    ) {
        return;
    }

    const container = document.getElementById('selectionNowPlaying');
    const artwork = document.getElementById('selectionNowPlayingArtwork');
    const title = document.getElementById('selectionNowPlayingTitle');

    if (!container || !artwork || !title) {
        return;
    }

    const filename = status.playing && status.backgroundPlaying === true &&
        typeof status.currentFilename === 'string'
        ? status.currentFilename
        : '';
    const name = filename.replace(/\.fseq$/i, '');
    const exact = name && songCatalogue.find(item => item.id === filename);
    const matches = !exact && name ? songCatalogue.filter(
        item => String(item.id).replace(/\.fseq$/i, '') === name
    ) : [];
    const song = exact || (matches.length === 1 ? matches[0] : null);
    const text = song ? song.title : 'Pick a song to play';

    container.classList.toggle('is-idle', !song);
    container.style.display = 'flex';

    // Distinct songs may share a title. Track identity and artwork, not
    // just the visible text, while avoiding an image reload on every poll.
    const key = JSON.stringify([song?.id || '', song?.artwork || '', text]);
    if (splitNowPlayingKey !== key) {
        splitNowPlayingKey = key;
        title.textContent = text;
        setSongArtwork(artwork, song?.artwork);
    }

    if (showSongProgress && song && status.statusName === 'playing') {
        renderSongProgress(status);
    } else {
        document.getElementById('selectionSongProgress')?.classList.add('d-none');
    }
}

// The split layout lists the next few songs without opening the queue window.
function updateSplitQueue(queue, queueFull) {
    const container = document.getElementById('splitQueue');
    const list = document.getElementById('splitQueueList');
    const note = document.getElementById('splitQueueNote');

    if (!container || !list || !note) {
        return;
    }

    container.classList.toggle('d-none', !splitLayout || !queueEnabled);
    if (!splitLayout || !queueEnabled) {
        return;
    }
    list.replaceChildren(
        ...queue.slice(0, SPLIT_QUEUE_ROWS).map(function (item) {
            const row = document.createElement('li');
            row.textContent = item.title;
            return row;
        })
    );

    const hidden = queue.length - SPLIT_QUEUE_ROWS;
    if (queue.length === 0) {
        note.textContent = 'No requests yet. The next pick is yours.';
    } else if (queueFull) {
        note.textContent = 'Queue full. Please wait for the next song to start.';
    } else {
        note.textContent = hidden > 0 ? `and ${hidden} more` : '';
    }
}

function showDisabledScreen() {
    const title =
        document.getElementById(
            'disabledJukeboxTitle'
        );

    if (title) {
        title.textContent =
            document.getElementById(
                'jukeboxTitle'
            )?.textContent ||
            'Jukebox';
    }

    // Stop selection inactivity timers.
    clearTimeout(selectionScrollTimer);
    clearTimeout(selectionAttractTimer);

    selectionAutoScrolling = false;

    // Hide attract screen if visible.
    const attractScreen =
        document.getElementById(
            'attractScreen'
        );

    if (attractScreen) {
        attractScreen.classList.remove(
            'is-open'
        );

        attractScreen.setAttribute(
            'aria-hidden',
            'true'
        );
    }

    showScreen(
        'disabledScreen'
    );
}

function showConnectionLostOverlay() {
    const overlay = document.getElementById(
        'connectionLostOverlay'
    );

    if (overlay) {
        overlay.classList.remove('d-none');
    }
}

function hideConnectionLostOverlay() {
    const overlay = document.getElementById(
        'connectionLostOverlay'
    );

    if (overlay) {
        overlay.classList.add('d-none');
    }
}

function jukeboxConnectionSuccess() {
    connectionFailureCount = 0;

    if (!jukeboxConnected) {
        jukeboxConnected = true;

        updateQueueAvailability(isQueueFull);
        hideConnectionLostOverlay();

        console.log(
            'Jukebox connection restored.'
        );
    }
}

function jukeboxConnectionFailure() {
    connectionFailureCount++;

    if (
        connectionFailureCount >= MAX_CONNECTION_FAILURES &&
        jukeboxConnected
    ) {
        jukeboxConnected = false;

        updateQueueAvailability(isQueueFull);
        showConnectionLostOverlay();

        console.warn(
            'Jukebox connection lost.'
        );
    }
}

// Availability Monitor
function startAvailabilityMonitor() {
    clearInterval(availabilityTimer);
    clearTimeout(availabilityTimer);

    availabilityTimer = null;

    // Start monitoring immediately.
    scheduleAvailabilityCheck(0);
}

function scheduleAvailabilityCheck(delay) {
    clearTimeout(availabilityTimer);

    availabilityTimer = setTimeout(
        async function () {
            if (availabilityCheckRunning) {
                scheduleAvailabilityCheck(1000);
                return;
            }

            availabilityCheckRunning = true;

            try {
                await checkAvailability();
            } finally {
                availabilityCheckRunning = false;

                // Check more frequently when disconnected.
                const nextInterval = jukeboxConnected
                    ? AVAILABILITY_INTERVAL
                    : RECONNECT_INTERVAL;

                scheduleAvailabilityCheck(nextInterval);
            }
        },
        delay
    );
}

async function checkAvailability() {
    try {
        const data = await getJukeboxStatus();

        // Valid response received.
        jukeboxConnectionSuccess();

        console.log(
            'Jukebox availability:',
            data.available
        );

        // Remember availability before asynchronous queue work.
        jukeboxWasAvailable = data.available;

        if (data.available === false) {
            // Also handle a tablet that first connects after closing; retry a
            // failed clear on subsequent polls without stopping active media.
            updateDisabledScreen(data);
            handleJukeboxUnavailable();
            updateQueueAvailability(isQueueFull);
            if (!queueClearedWhileUnavailable) {
                await clearQueueOnUnavailable();
            }
            return;
        }

        queueClearedWhileUnavailable = false;
        await handleJukeboxAvailable();
        updateQueueAvailability(isQueueFull);
    } catch (error) {
        jukeboxConnectionFailure();

        console.error(
            'Availability check error:',
            error
        );
    }
}

function handleJukeboxUnavailable() {
    // Don't interrupt a sequence that is already playing.
    if (currentSequence !== null) {
        return;
    }

    // Don't repeatedly redraw the disabled screen.
    const disabledScreen =
        document.getElementById(
            'disabledScreen'
        );

    if (
        disabledScreen &&
        disabledScreen.classList.contains('active')
    ) {
        return;
    }

    // Stop any timers assciated with
    // the selection/playback screen
    clearInterval(
        statusTimer
    );

    showDisabledScreen();
}

async function handleJukeboxAvailable() {
    /*
     * If we're already showing the selection screen,
     * there is nothing to do.
     */
    const selectionScreen =
        document.getElementById(
            'selectionScreen'
        );

    if (
        selectionScreen &&
        selectionScreen.classList.contains('active')
    ) {
        return;
    }

    /*
     * Don't change screens while something is playing
     * or while the lockout is active.
     */
    if (currentSequence !== null) {
        return;
    }

    try {
        await loadSequences();
    } catch (error) {
        console.error(
            'Unable to refresh sequences:',
            error
        );

        return;
    }

    showSelectionScreen();
}

/* ==========================================================================
   Load Queue
   ========================================================================== */
// Queue settings are shared by all tablets, not fixed at page load.
function syncQueueSetting(status) {
    if (typeof status.queueEnabled !== 'boolean' ||
        queueEnabled === status.queueEnabled) {
        return;
    }

    queueEnabled = status.queueEnabled;
    queueAppliedRevision = ++queueRequestRevision;
    clearInterval(queueTimer);
    queueTimer = null;
    hideQueue();
    updateQueueAvailability(false);

    if (!queueEnabled) {
        closeQueueModal();
    } else if (document.getElementById('selectionScreen')?.classList.contains('active')) {
        loadQueue();
        queueTimer = setInterval(loadQueue, 1000);
    }
}

async function loadQueue() {
    if (!queueEnabled) {
        return;
    }

    const queueContainer =
        document.getElementById(
            'selectionQueue'
        );

    const queueList =
        document.getElementById(
            'selectionQueueList'
        );

    const queueCount =
        document.getElementById(
            'selectionQueueCount'
        );

    const queueFullMessage =
        document.getElementById(
            'selectionQueueFull'
        );

    if (
        !queueContainer ||
        !queueList ||
        !queueCount
    ) {
        return;
    }

    const revision = ++queueRequestRevision;
    try {

        const response =
            await fetch(
                API_BASE + '/queue',
                {
                    cache: 'no-store'
                }
            );

        if (!response.ok) {
            return;
        }

        const data =
            await response.json();

        if (!data.success || !queueEnabled || revision < queueAppliedRevision) {
            return;
        }

        queueAppliedRevision = revision;

        const queue =
            data.queue || [];

        songStatusQueue = Array.isArray(queue) ? queue : [];
        updateSongStatusIndicators();

        const queueLength =
            data.queueLength || 0;

        const queueLimit =
            data.queueLimit || 0;

        const queueFull =
            queueLength >= queueLimit;

        isQueueFull =
            queueLimit > 0 &&
            queueFull;

        updateAttractScreenMessage();

        if (queueFullMessage) {
            queueFullMessage.classList.toggle(
                'd-none',
                !queueFull
            );
        }

        // Update count.
        queueCount.textContent =
            `${queueLength} / ${queueLimit}`;

        updateQueueAvailability(
            queueFull
        );

        updateSplitQueue(songStatusQueue, isQueueFull);

        // Nothing queued.
        if (queueLength === 0) {
            queueContainer.classList.add(
                'd-none'
            );

            queueList.innerHTML = '';
            return;
        }

        // Show queue.
        queueContainer.classList.remove(
            'd-none'
        );

        queueList.replaceChildren();

        const template =
            document.getElementById(
                'queueItemTemplate'
            );

        data.queue.forEach(
            function (item, index) {
                const row =
                    template.content.cloneNode(
                        true
                    );

                const position =
                    row.querySelector(
                        '.selection-queue-position'
                    );

                const title =
                    row.querySelector(
                        '.selection-queue-title'
                    );

                position.textContent = index + 1;
                title.textContent = item.title;

                queueList.appendChild(row);
            }
        );

    } catch (error) {
        console.error(
            'Unable to load jukebox queue:',
            error
        );
    }
}

/* ==========================================================================
   Queue Availability
   ========================================================================== */
function updateQueueAvailability(queueFull) {
    const buttons =
        document.querySelectorAll(
            '.jukebox-sequence'
        );

    // Connection lost: disable all song selections.
    if (!jukeboxConnected || jukeboxWasAvailable === false) {
        buttons.forEach(function (button) {
            button.disabled = true;
            button.classList.add('queue-full');
        });

        return;
    }

    // If the queue isn't full, selections
    // are always allowed.

    if (!queueEnabled || !queueFull) {
        buttons.forEach(
            function (button) {
                button.disabled = false;

                button.classList.remove(
                    'queue-full'
                );
            }
        );

        return
    }

    // Queue is full, including the brief idle interval between songs.

    buttons.forEach(
        function (button) {
            button.disabled = true;
            button.classList.add('queue-full');
        }
    );
}

// Queue Added Message
function showQueueAddedMessage(
    title,
    position
) {
    const message =
        document.getElementById(
            'jukeboxQueueMessage'
        );

    if (!message) {
        return;
    }

    message.innerHTML = `
        <div class="queue-message-title">
            Added to the queue
        </div>

        <div class="queue-message-song">
            ${escapeHtml(title)}
        </div>

        <div class="queue-message-position">
            You're number
            <strong>${position}</strong>
            in the queue
        </div>
    `;

    message.classList.remove(
        'd-none'
    );

    clearInterval(
        queueMessageTimer
    );

    // Automatically hide the message.
    queueMessageTimer =
        setTimeout(
            function () {
                message.classList.add(
                    'd-none'
                );
            },
            3000
        );
}

async function clearQueueOnUnavailable() {
    if (queueClearInProgress || queueClearedWhileUnavailable) {
        return;
    }

    queueClearInProgress = true;
    try {
        const response = await fetch(
            API_BASE + '/queue/clear',
            {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ onlyIfUnavailable: true }),
                cache: 'no-store'
            }
        );

        const data = await response.json();
        if (!response.ok || !data.success) {
            console.warn('Unable to clear queue when jukebox became unavailable.');
            return;
        }

        // FPP may have reopened since the original availability check.
        if (data.cleared === false) {
            return;
        }

        if (jukeboxWasAvailable === false) {
            queueClearedWhileUnavailable = true;
        }
        // Refresh touchscreen queue display.
        loadQueue();
    } catch (error) {
        console.error('Unable to clear queue:', error);
    } finally {
        queueClearInProgress = false;
    }
}

function showPlaybackError() {
    const message =
        document.getElementById(
            'jukeboxError'
        );

    showSelectionScreen();

    if (!message) {
        return;
    }

    message.textContent =
        'Sorry, this song could not be started. Please choose another song.';

    message.classList.remove(
        'd-none'
    );

    setTimeout(
        function () {
            message.classList.add(
                'd-none'
            );
        },
        5000
    );
}

async function detectInitialPlayback() {
    try {
        const [
            statusResponse,
            configResponse,
            sequencesResponse
        ] = await Promise.all([
            fetch(
                API_BASE + '/status',
                {
                    cache: 'no-store'
                }
            ),

            fetch(
                API_BASE + '/config',
                {
                    cache: 'no-store'
                }
            ),

            fetch(
                API_BASE + '/sequences',
                {
                    cache: 'no-store'
                }
            )
        ]);

        if (
            !statusResponse.ok ||
            !configResponse.ok ||
            !sequencesResponse.ok
        ) {
            throw new Error(
                'Unable to retrieve initial playback state.'
            );
        }

        const statusData =
            await statusResponse.json();

        const configData =
            await configResponse.json();

        const sequencesData =
            await sequencesResponse.json();

        if (
            !statusData.success ||
            typeof statusData.playing !== 'boolean' ||
            !configData.success ||
            !sequencesData.success
        ) {
            throw new Error(
                'Invalid initial playback response.'
            );
        }

        // Use the same background classification as the server's queue
        // logic, including standalone video playback. Older APIs may not
        // supply the flag, so retain their sequence/playlist comparison.
        const currentPlaylist = statusData.playlist;
        const currentFilename = jukeboxPlaybackFilename(statusData);
        const backgroundType = configData.config.backgroundType || 'sequence';
        const backgroundItem = configData.config.backgroundSequence || '';

        let backgroundPlaying = statusData.backgroundPlaying === true;
        if (
            typeof statusData.backgroundPlaying !== 'boolean' &&
            statusData.playing &&
            typeof currentPlaylist === 'string' &&
            backgroundItem
        ) {
            if (backgroundType === 'playlist' || backgroundType === 'video') {
                backgroundPlaying = currentPlaylist === backgroundItem;
            } else if (backgroundType === 'sequence') {
                backgroundPlaying =
                    currentPlaylist.replace(/\.fseq$/i, '') ===
                    backgroundItem.replace(/\.fseq$/i, '');
            }
        }

        if (statusData.playing && backgroundPlaying) {
            console.log('Initial playback: background', currentPlaylist);

            return {
                type: 'background',
                availability: statusData,
                playlist: currentPlaylist || null,
                sequence: null
            };
        }

        // Nothing is currently playing.
        if (!statusData.playing || (!currentPlaylist && !currentFilename)) {
            console.log('Initial playback: idle');

            return {
                type: 'idle',
                availability: statusData,
                playlist: null,
                sequence: null
            };
        }

        /*
         * From this point on we are checking
         * jukebox sequences.
         *
         * Normalise the current FPP item so
         * filename.fseq and filename match.
         */
        const normalisedCurrentPlaylist =
            currentFilename.replace(
                /\.fseq$/i,
                ''
            );

        /*
         * See whether the currently playing
         * sequence belongs to the jukebox.
         */
        const sequence =
            (
                sequencesData.sequences ||
                []
            ).find(
                function (item) {

                    const sequenceId =
                        (
                            item.id || ''
                        ).replace(
                            /\.fseq$/i,
                            ''
                        );

                    return (
                        sequenceId ===
                        normalisedCurrentPlaylist
                    );
                }
            );

        if (sequence) {
            console.log(
                'Initial playback: jukebox',
                sequence.title
            );

            return {
                type: 'jukebox',
                availability: statusData,
                playlist: statusData.playlist,
                sequence: sequence
            };
        }

        /*
         * FPP is playing something, but it
         * isn't the configured background or
         * one of our jukebox sequences.
         */
        console.log(
            'Initial playback: other',
            statusData.playlist
        );

        return {
            type: 'other',
            availability: statusData,
            playlist: statusData.playlist,
            sequence: null
        };

    } catch (error) {
        console.error(
            'Unable to detect initial playback:',
            error
        );

        return {
            type: 'unknown',
            playlist: null,
            sequence: null
        };
    }
}

async function restoreInitialPlayback() {
    const state = await detectInitialPlayback();
    updateSplitNowPlaying(state.availability);

    /*
     * For now we only need to recover when
     * a jukebox sequence is already playing.
     */
    if (
        state.type !== 'jukebox' ||
        !state.sequence ||
        selectionRequestRunning ||
        currentSequence !== null
    ) {
        return;
    }

    console.log(
        'Restoring jukebox playback:',
        state.sequence.title
    );

    // Restore our local playback state.
    currentSequence = state.sequence;

    currentPlaylist = state.playlist;

    playbackStarted = true;

    playbackStartTime = null;

    /*
     * We cannot reliably know whether the
     * current song originally came from the
     * queue after a browser reload.
     *
     * This does not matter while the song is
     * playing because handlePlaybackFinished()
     * will still check the queue when it ends.
     */
    playingFromQueue = false;

    /*
     * Show the normal selection screen.
     *
     * Guests can continue browsing/selecting
     * songs while the restored song plays.
     */
    showSelectionScreen();

    /*
     * Update any "Now Playing" indication
     * already used by the selection screen.
     */
    updateSelectionNowPlaying();

    /*
    * Restore any lockout that was active
    * before the page was refreshed.
    */
    await syncSharedLockout();

    /*
     * Start watching for the current sequence
     * to finish.
     */
    monitorPlayback();
}

// Monitor playback started by another tablet.
function startSharedPlaybackMonitor() {
    clearInterval(sharedPlaybackTimer);

    sharedPlaybackTimer = setInterval(
        async function () {
            // Don't interfere with playback already
            // being monitored on this tablet.
            if (
                jukeboxWasAvailable === false ||
                currentSequence !== null ||
                selectionRequestRunning ||
                sharedPlaybackCheckInProgress
            ) {
                return;
            }

            sharedPlaybackCheckInProgress = true;
            const revision = playbackRevision;

            try {
                const state = await detectInitialPlayback();

                if (revision === playbackRevision && state.type !== 'jukebox') {
                    updateSplitNowPlaying(state.availability);
                }

                // Another tablet has started a jukebox song.
                if (
                    revision === playbackRevision &&
                    currentSequence === null &&
                    !selectionRequestRunning &&
                    jukeboxWasAvailable !== false &&
                    state.availability?.available !== false &&
                    state.type === 'jukebox' &&
                    state.sequence
                ) {
                    console.log(
                        'Detected playback started by another tablet:',
                        state.sequence.title
                    );

                    currentSequence = state.sequence;
                    currentPlaylist = state.playlist;

                    playbackStarted = true;
                    playbackStartTime = null;
                    playingFromQueue = false;

                    // Restore any existing lockout.
                    await syncSharedLockout();

                    // Show the shared Now Playing information.
                    showSelectionScreen();
                    updateSelectionNowPlaying();

                    // Start normal playback monitoring.
                    monitorPlayback();
                }
            } catch (error) {
                console.error(
                    'Shared playback check failed:',
                    error
                );
            } finally {
                sharedPlaybackCheckInProgress = false;
            }
        },
        2000
    );
}

restoreInitialPlayback();

function hideQueue() {
    songStatusQueue = [];
    updateSongStatusIndicators();
    isQueueFull = false;
    updateAttractScreenMessage();
    updateSplitQueue([], false);

    const queueContainer =
        document.getElementById(
            'selectionQueue'
        );

    const queueList =
        document.getElementById(
            'selectionQueueList'
        );

    const queueFullMessage =
        document.getElementById(
            'selectionQueueFull'
        );

    if (queueContainer) {
        queueContainer.classList.add(
            'd-none'
        );
    }

    if (queueList) {
        queueList.innerHTML = '';
    }

    if (queueFullMessage) {
        queueFullMessage.classList.add(
            'd-none'
        );
    }
}

function updateDisabledScreen(status) {
    const title =
        document.getElementById(
            'disabledTitle'
        );

    const message =
        document.getElementById(
            'disabledMessage'
        );

    const footer =
        document.getElementById(
            'disabledFooter'
        );

    if (
        !title ||
        !message ||
        !footer
    ) {
        return;
    }

    // Jukebox has been manually disabled.
    if (status.enabled === false) {
        title.textContent =
            'Jukebox Unavailable';

        message.textContent =
            'Song selection is currently unavailable.';

        footer.textContent =
            'Please check back later.';

        return;
    }

    // Jukebox is enabled but outside
    // its scheduled operating hours.
    if (status.scheduled === false) {
        title.textContent =
            'Jukebox Closed';

        message.textContent =
            'Song selection is not available at the moment.';

        footer.textContent =
            'Please check back later.';

        return;
    }

    // Fallback unavailable state.
    title.textContent =
        'Jukebox Unavailable';

    message.textContent =
        'Song selection is currently unavailable.';

    footer.textContent =
        'Please check back later.';
}

function handleArtworkError(image) {
    if (!image) {
        return;
    }

    // Prevent an infinite error loop if
    // generated fallback is also unavailable.
    image.onerror = null;

    image.src = musicArtwork();
}

function renderTemplate(
    container,
    templateId
) {
    const template =
        document.getElementById(
            templateId
        );

    if (
        !container ||
        !template
    ) {
        return;
    }

    container.replaceChildren(
        template.content.cloneNode(true)
    );
}

function qrcode(data) {
    const qrButtonContainer =
        document.getElementById(
            'qrButtonContainer'
        );

    const qrButtonText =
        document.getElementById(
            'qrButtonText'
        );

    const qrModalTitle =
        document.getElementById(
            'qrModalTitle'
        );

    const qrModalMessage =
        document.getElementById(
            'qrModalMessage'
        );

    if (
        data.config.qrcode.enabled === true &&
        data.config.qrcode.url
    ) {
        qrButtonText.textContent =
            data.config.qrcode.buttonText ||
            'Support Our Charity';

        qrButtonContainer.classList.remove(
            'd-none'
        );

        if (qrModalTitle) {
            qrModalTitle.textContent =
                data.config.qrcode.title ||
                'Support Our Charity';
        }

        if (qrModalMessage) {
            qrModalMessage.textContent =
                data.config.qrcode.message ||
                'Scan the QR code with your phone to visit our page.'
        }
    } else {
        qrButtonContainer.classList.add(
            'd-none'
        );
    }

    const qrButton =
        document.getElementById(
            'qrButton'
        );

    const qrModalClose =
        document.getElementById(
            'qrModalClose'
        );

    const qrModalBackdrop =
        document.querySelector(
            '.jukebox-qr-modal-backdrop'
        );

    if (qrButton) {
        qrButton.addEventListener(
            'click',
            openQrModal
        );
    }

    if (qrModalClose) {
        qrModalClose.addEventListener(
            'click',
            closeQrModal
        );
    }

    if (qrModalBackdrop) {
        qrModalBackdrop.addEventListener(
            'click',
            closeQrModal
        );
    }

    const qrModalDialog =
        document.querySelector(
            '.jukebox-qr-modal-dialog'
        );

    if (qrModalDialog) {
        qrModalDialog.addEventListener(
            'pointerdown',
            resetQrModalInactivityTimer
        );

        qrModalDialog.addEventListener(
            'keydown',
            resetQrModalInactivityTimer
        );
    }
}

function openQrModal() {
    const modal =
        document.getElementById(
            'qrModal'
        );

    const qrCode =
        document.getElementById(
            'qrCode'
        );

    if (
        !modal ||
        !qrCode ||
        !qrUrl
    ) {
        return;
    }

    // Clear any previously generated QR code.
    qrCode.replaceChildren();

    // Generate QR code.
    new QRCode(
        qrCode,
        {
            text: qrUrl,
            width: 250,
            height: 250,
            correctLevel:
                QRCode.CorrectLevel.H
        }
    );

    // Show modal
    modal.classList.add(
        'is-open'
    );

    modal.setAttribute(
        'aria-hidden',
        'false'
    );

    // Pause category reset while the visitor is using the donation modal.
    clearTimeout(categoryInactivityTimer);
    // Start inactivity countdown.
    startQrModalInactivityTimer();
}

function closeQrModal() {
    // Stop inactivity countdown.
    clearTimeout(qrModalInactivityTimer);
    qrModalInactivityTimer = null;

    const modal =
        document.getElementById(
            'qrModal'
        );

    if (!modal) {
        return;
    }

    const wasOpen = modal.classList.contains('is-open');
    modal.classList.remove(
        'is-open'
    );

    modal.setAttribute(
        'aria-hidden',
        'true'
    );
    if (wasOpen) resetCategoryInactivityTimer();
}

function startQrModalInactivityTimer() {
    clearTimeout(qrModalInactivityTimer);

    qrModalInactivityTimer = setTimeout(
        function () {

            closeQrModal();

        },
        qrModalTimeout * 1000
    );
}


function resetQrModalInactivityTimer() {
    const modal =
        document.getElementById('qrModal');

    if (
        !modal ||
        !modal.classList.contains('is-open')
    ) {
        return;
    }

    startQrModalInactivityTimer();
}

function resetCategoryInactivityTimer() {
    clearTimeout(categoryInactivityTimer);
    const screen = document.getElementById('selectionScreen');
    const qrModal = document.getElementById('qrModal');
    const queueModal = document.getElementById('queueModal');
    const modalOpen = () => qrModal?.classList.contains('is-open') || queueModal?.classList.contains('is-open');
    const configuredReset = categorySettings.display?.resetAfterSeconds;
    const seconds = [0, 30, 60, 120, 300, 600].includes(configuredReset) ? configuredReset : 60;
    if (categorySettings.enabled !== true || seconds === 0 || !screen?.classList.contains('active') || modalOpen()) return;
    categoryInactivityTimer = setTimeout(() => {
        if (activeCategory !== ALL_SONGS_CATEGORY && screen.classList.contains('active') && !modalOpen()) {
            selectionAutoScrolling = true;
            selectCategory(ALL_SONGS_CATEGORY, true);
        }
    }, seconds * 1000);
}

function resetSelectionInactivityTimer() {
    clearTimeout(selectionScrollTimer);
    clearTimeout(selectionAttractTimer);
    resetCategoryInactivityTimer();

    const selectionScreen =
        document.getElementById(
            'selectionScreen'
        );

    const qrModal =
        document.getElementById(
            'qrModal'
        );

    if (
        !selectionScreen ||
        !selectionScreen.classList.contains('active') ||
        qrModal?.classList.contains('is-open')
    ) {
        return;
    }

    // Scroll back to top after 60 seconds.
    selectionScrollTimer = setTimeout(
        function () {
            selectionAutoScrolling = true;

            // Only the song list scrolls in the split layout.
            const list = splitLayout ? document.getElementById('sequenceGrid') : null;
            const scroller = list && list.scrollHeight > list.clientHeight ? list : selectionScreen;

            scroller.scrollTo({
                top: 0,
                behavior: 'smooth'
            });
        },
        SELECTION_SCROLL_TIMEOUT
    );

    if (!uiHideAttractScreen) {
        /*
         * Attract screen after 120 seconds.
         * We'll add showAttractScreen() next.
         */
        selectionAttractTimer = setTimeout(
            function () {
                showAttractScreen();
            },
            SELECTION_ATTRACT_TIMEOUT
        );
    }
}

const selectionScreen =
    document.getElementById(
        'selectionScreen'
    );

if (selectionScreen) {
    selectionScreen.addEventListener(
        'pointerdown',
        function () {
            selectionAutoScrolling = false;
            resetSelectionInactivityTimer();
        }
    );

    selectionScreen.addEventListener(
        'scroll',
        function () {
            if (selectionAutoScrolling) {
                return;
            }

            resetSelectionInactivityTimer();
        },
        // Capture includes the split layout's song list, as scroll does not bubble.
        { passive: true, capture: true }
    );

    for (const event of ['keydown', 'wheel']) {
        selectionScreen.addEventListener(event, function () {
            selectionAutoScrolling = false;
            resetSelectionInactivityTimer();
        }, { passive: event === 'wheel' });
    }
}

function showAttractScreen() {
    const attractScreen =
        document.getElementById(
            'attractScreen'
        );

    const selectionScreen =
        document.getElementById(
            'selectionScreen'
        );

    const qrModal =
        document.getElementById(
            'qrModal'
        );

    if (
        !attractScreen ||
        !selectionScreen?.classList.contains('active') ||
        qrModal?.classList.contains('is-open')
    ) {
        return;
    }

    clearTimeout(selectionScrollTimer);
    clearTimeout(selectionAttractTimer);

    updateAttractScreenMessage();

    attractScreen.classList.add(
        'is-open'
    );

    attractScreen.setAttribute(
        'aria-hidden',
        'false'
    );
}

function hideAttractScreen() {
    const attractScreen =
        document.getElementById(
            'attractScreen'
        );

    if (!attractScreen) {
        return;
    }

    attractSelectionLockedUntil = Date.now() + 500;

    attractScreen.classList.remove(
        'is-open'
    );

    attractScreen.setAttribute(
        'aria-hidden',
        'true'
    );

    selectionAutoScrolling = false;

    resetSelectionInactivityTimer();
}

const attractScreen =
    document.getElementById(
        'attractScreen'
    );

if (attractScreen) {
    attractScreen.addEventListener(
        'pointerdown',
        hideAttractScreen
    );
}

function attractScreenData(data) {
    const attractJukeboxTitle =
        document.getElementById(
            'attractJukeboxTitle'
        );

    const attractMessage =
        document.getElementById(
            'attractMessage'
        );

    if (attractJukeboxTitle) {
        attractJukeboxTitle.textContent =
            data.config.title || 'Jukebox';
        attractDefaultTitle =
            data.config.title || 'Jukebox';
    }

    if (attractMessage) {
        attractMessage.textContent =
            data.config.contentType === 'video'
                ? 'Touch Anywhere to Choose a Video'
                : 'Touch Anywhere to Choose a Song';
    }

    updateAttractScreenMessage();
}

function updateAttractScreenMessage() {

    const title =
        document.getElementById('attractJukeboxTitle');

    const message =
        document.getElementById('attractMessage');

    if (title) {
        title.textContent = isQueueFull
            ? 'The Jukebox Is Playing!'
            : attractDefaultTitle;
    }

    if (message) {
        message.textContent = isQueueFull
            ? 'The song queue is currently full. Please check back shortly.'
            : attractDefaultMessage;
    }
}

/* Jukebox Clock */
function updateJukeboxClock() {
    const clock =
        document.getElementById(
            'jukeboxClock'
        );

    if (!clock) {
        return;
    }

    const now = new Date();

    clock.textContent =
        now.toLocaleTimeString(
            'en-GB',
            {
                hour: '2-digit',
                minute: '2-digit',
                hour12: clockFormat === '12',
                hourCycle: clockFormat === '12'
                    ? 'h12'
                    : 'h23'
            }
        ).replace(
            /\b(am|pm)\b/gi,
            match => match.toUpperCase()
        );
}

function applyJukeboxTheme(theme) {
    const presets = {
        default: {
            background: '#111111',
            cardBackground: '#222222',
            text: '#ffffff',
            accent: '#ffffff',
            accentText: '#000000',
            playingBorder: '#ffffff',
            queuedBorder: '#b0b0b0'
        },

        christmas: {
            background: '#10251a',
            cardBackground: '#214331',
            text: '#ffffff',
            accent: '#e53935',
            accentText: '#ffffff',
            playingBorder: '#ff7774',
            queuedBorder: '#f5d078'
        },

        halloween: {
            background: '#160d20',
            cardBackground: '#2d193d',
            text: '#ffffff',
            accent: '#ff7518',
            accentText: '#000000',
            playingBorder: '#ff9b50',
            queuedBorder: '#d8b4fe'
        },

        ocean: {
            background: '#0b192c',
            cardBackground: '#193653',
            text: '#ffffff',
            accent: '#38bdf8',
            accentText: '#000000',
            playingBorder: '#38bdf8',
            queuedBorder: '#a5d8ff'
        },

        purple: {
            background: '#1e1429',
            cardBackground: '#39264a',
            text: '#ffffff',
            accent: '#c084fc',
            accentText: '#000000',
            playingBorder: '#c084fc',
            queuedBorder: '#f0abfc'
        },

        lights: {
            background: '#0f1f1d',
            cardBackground: '#234640',
            text: '#f6f1e4',
            accent: '#ffbe3d',
            accentText: '#0f1f1d',
            playingBorder: '#ffbe3d',
            queuedBorder: '#a9c2ba'
        }
    };

    const defaultTheme = presets.default;

    const selectedPreset = theme?.preset || 'default';

    let colours;

    if (selectedPreset === 'custom') {
        colours = {
            ...defaultTheme,
            ...theme
        };
    } else {
        colours = presets[selectedPreset] || defaultTheme;
    }

    artworkTheme = {
        cardBackground: /^#[0-9a-fA-F]{6}$/.test(colours.cardBackground) ? colours.cardBackground : defaultTheme.cardBackground,
        text: /^#[0-9a-fA-F]{6}$/.test(colours.text) ? colours.text : defaultTheme.text
    };

    const cssVariables = {
        background: '--jukebox-background',
        cardBackground: '--jukebox-card-background',
        text: '--jukebox-text',
        accent: '--jukebox-accent',
        accentText: '--jukebox-accent-text',
        playingBorder: '--jukebox-playing-border',
        queuedBorder: '--jukebox-queued-border'
    };

    const root = document.documentElement;

    // Festive Lights draws song progress as a string of bulbs.
    root.classList.toggle('jukebox-lights', selectedPreset === 'lights');

    Object.entries(cssVariables).forEach(([key, variable]) => {
        const value = colours[key];
        if (
            typeof value === 'string' &&
            /^#[0-9a-fA-F]{6}$/.test(value)
        ) {
            root.style.setProperty(variable, value);
        }
    });
}

// Refresh only the derived memberships. A manual tab remains selected
// unless it is removed on the next full catalogue load.
function refreshAutomaticMemberships(data) {
    if (!catalogueReady || !automaticCategoriesEnabled() || !Array.isArray(data.categories?.items) ||
        !Array.isArray(categorySettings.items)) return false;
    const beforeTabs = JSON.stringify(availableCategoryTabs());
    const beforeVisible = JSON.stringify(songsInActiveCategory().map(song => song.id));
    const previous = activeCategory;
    const incoming = new Map(data.sequences.map(song => [song.id, song]));
    const autoItems = data.categories.items.filter(item => CATEGORY_AUTO_IDS.includes(item.id));
    const autoIds = autoItems.map(item => item.id);
    categorySettings.items = categorySettings.items.filter(item => !CATEGORY_AUTO_IDS.includes(item.id)).concat(autoItems);
    for (const song of songCatalogue) {
        const manual = (song.categoryIds || []).filter(id => !CATEGORY_AUTO_IDS.includes(id));
        const fresh = incoming.get(song.id)?.categoryIds;
        const automatic = Array.isArray(fresh) ? fresh.filter(id => autoIds.includes(id)) : [];
        song.categoryIds = manual.concat(automatic);
    }
    if (beforeTabs !== JSON.stringify(availableCategoryTabs())) renderCategoryTabs(true);
    if (previous !== activeCategory || beforeVisible !== JSON.stringify(songsInActiveCategory().map(song => song.id))) {
        renderVisibleSequences();
        return true;
    }
    return false;
}

// Reuse the existing Most Popular refresh for automatic categories, even
// when the owner hides the independent Most Popular badge.
async function refreshMostPopularBadge() {
    if ((!showMostPopular && !automaticCategoriesEnabled()) || catalogueLoading) return;
    const revision = ++popularRefreshRevision;
    const catalogue = catalogueRevision;
    const container = document.getElementById(
        'sequenceGrid'
    );

    if (!container) {
        return;
    }

    try {
        const response = await fetch(
            API_BASE + '/sequences',
            {
                cache: 'no-store'
            }
        );

        if (!response.ok) {
            return;
        }

        const data = await response.json();

        if (!data.success || !Array.isArray(data.sequences)) {
            return;
        }

        if (revision !== popularRefreshRevision || catalogue !== catalogueRevision || catalogueLoading) return;

        // Find the current most popular sequence
        const mostPopular = data.sequences.find(
            sequence => sequence.mostPopular === true
        );

        // Keep hidden catalogue entries current so switching tabs cannot
        // restore a stale Most Popular badge.
        for (const song of songCatalogue) {
            song.mostPopular = Boolean(mostPopular && song.id === mostPopular.id);
        }

        const rebuilt = refreshAutomaticMemberships(data);
        if (!showMostPopular || rebuilt) return;

        // Find the existing song buttons
        const buttons = container.querySelectorAll(
            '.jukebox-sequence'
        );

        buttons.forEach(function (button) {

            const badge = button.querySelector(
                '.jukebox-popular-badge'
            );

            const isMostPopular =
                mostPopular &&
                button.dataset.sequenceId === String(mostPopular.id);

            button.dataset.mostPopular = String(Boolean(isMostPopular));
            if (songLayout === 'list') return;

            // Remove badge if no longer most popular
            if (!isMostPopular) {
                if (badge) {
                    badge.remove();
                }

                return;
            }

            // Already has the correct badge
            if (badge) {
                return;
            }

            // Add the new badge
            const newBadge = document.createElement('span');

            newBadge.className = 'jukebox-popular-badge';

            newBadge.innerHTML = `
                <span class="jukebox-popular-icon">★</span>
                <span>Most Popular</span>
            `;

            button.prepend(newBadge);
        });
        if (songLayout === 'list') updateSongStatusIndicators();

    } catch (error) {
        console.warn(
            'Unable to refresh Most Popular badge:',
            error
        );
    }
}

function startPopularBadgeMonitor() {
    clearInterval(popularBadgeTimer);
    if (!showMostPopular && !automaticCategoriesEnabled()) return;

    popularBadgeTimer = setInterval(
        refreshMostPopularBadge,
        POPULAR_BADGE_REFRESH_INTERVAL
    );
}

function moveJukeboxClock(screen) {
    const clock = document.getElementById("jukeboxClock");

    if (!clock || !screen) {
        return;
    }

    // Move the existing clock into the active screen
    if (clock.parentElement !== screen) {
        screen.prepend(clock);
    }
}

function openQueueModal() {
    const modal = document.getElementById('queueModal');

    if (!modal) {
        return;
    }

    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    clearTimeout(categoryInactivityTimer);
}

function closeQueueModal() {
    const modal = document.getElementById('queueModal');

    if (!modal) {
        return;
    }

    const wasOpen = modal.classList.contains('is-open');
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
    if (wasOpen) resetCategoryInactivityTimer();
}

function initialiseQueueModal() {
    const modal = document.getElementById('queueModal');
    const openButton = document.getElementById('queueViewButton');
    const closeButton = document.getElementById('queueModalClose');
    const backdrop = modal?.querySelector('.jukebox-queue-modal-backdrop');

    if (!modal || !openButton || !closeButton || !backdrop) {
        return;
    }

    openButton.addEventListener('click', openQueueModal);

    closeButton.addEventListener('click', closeQueueModal);

    backdrop.addEventListener('click', closeQueueModal);
}

function updateSongProgress(status) {
    const container = document.getElementById('selectionSongProgress');

    if (!container) {
        return;
    }

    const enabled = showSongProgress;

    if (
        !enabled ||
        !playbackStarted ||
        !currentSequence ||
        !status ||
        !status.playing ||
        status.statusName !== 'playing' ||
        status.playlist !== currentPlaylist
    ) {
        container.classList.add('d-none');
        return;
    }

    renderSongProgress(status);
}

function renderSongProgress(status) {
    const container = document.getElementById('selectionSongProgress');
    const elapsedElement = document.getElementById('selectionSongElapsed');
    const durationElement = document.getElementById('selectionSongDuration');
    const progressBar = document.getElementById('selectionSongProgressBar');

    if (!container || !elapsedElement || !durationElement || !progressBar) {
        return;
    }

    const elapsed = Number(status.milliseconds_elapsed) / 1000;
    const remaining = Number(status.seconds_remaining);
    const duration = elapsed + remaining;

    if (!Number.isFinite(elapsed) ||
        !Number.isFinite(remaining) ||
        duration <= 0) {
        container.classList.add('d-none');
        return;
    }

    const formatTime = (seconds) => {
        const total = Math.max(0, Math.floor(seconds));
        const minutes = Math.floor(total / 60);
        const secs = total % 60;

        return `${String(minutes).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
    };

    elapsedElement.textContent = formatTime(elapsed);
    durationElement.textContent = formatTime(duration);

    const percentage = Math.min(100, Math.max(0, (elapsed / duration) * 100));

    progressBar.style.width = `${percentage}%`;
    container.classList.remove('d-none');
}