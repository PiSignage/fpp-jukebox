<?php

function getEndpointsfppJukebox()
{
    return array(
        array(
            'method' => 'GET',
            'endpoint' => 'sequences',
            'callback' => 'jukeboxGetSequences'
        ),
        array(
            'method' => 'GET',
            'endpoint' => 'fpp-sequences',
            'callback' => 'jukeboxGetFppSequences'
        ),
        array(
            'method' => 'GET',
            'endpoint' => 'fpp-playlists',
            'callback' => 'jukeboxGetFppPlaylists'
        ),
        array(
            'method' => 'GET',
            'endpoint' => 'fpp-videos',
            'callback' => 'jukeboxGetFppVideos'
        ),
        array(
            'method' => 'GET',
            'endpoint' => 'artwork',
            'callback' => 'jukeboxGetArtwork'
        ),
        array(
            'method' => 'GET',
            'endpoint' => 'status',
            'callback' => 'jukeboxGetStatus'
        ),
        array(
            'method' => 'POST',
            'endpoint' => 'play',
            'callback' => 'jukeboxPlay'
        ),
        array(
            'method' => 'GET',
            'endpoint' => 'config',
            'callback' => 'jukeboxGetConfig'
        ),
        array(
            'method' => 'GET',
            'endpoint' => 'statistics',
            'callback' => 'jukeboxGetStatistics'
        ),
        array(
            'method' => 'GET',
            'endpoint' => 'statistics/activity',
            'callback' => 'jukeboxGetStatisticsActivity'
        ),
        array(
            'method' => 'POST',
            'endpoint' => 'statistics/reset',
            'callback' => 'jukeboxResetStatistics'
        ),
        array(
            'method' => 'GET',
            'endpoint' => 'queue',
            'callback' => 'jukeboxGetQueue'
        ),
        array(
            'method' => 'POST',
            'endpoint' => 'queue/next',
            'callback' => 'jukeboxPlayNextQueued'
        ),
        array(
            'method' => 'POST',
            'endpoint' => 'queue/advance',
            'callback' => 'jukeboxProcessAdvanceQueue'
        ),
        array(
            'method' => 'POST',
            'endpoint' => 'queue/remove',
            'callback' => 'jukeboxRemoveQueueItem'
        ),
        array(
            'method' => 'POST',
            'endpoint' => 'queue/clear',
            'callback' => 'jukeboxClearQueueApi'
        )
    );
}


/*
 * --------------------------------------------------------------------------
 * Default configuration
 * --------------------------------------------------------------------------
 */

require_once __DIR__ . '/config/config.php';

function jukeboxLoadConfig()
{
    return jukeboxReadConfig(jukeboxConfigFile());
}


// Get enabled sequences for guest interface
function jukeboxGetSequences()
{
    $config = jukeboxLoadConfig();
    $statsAvailable = true;
    try {
        $stats = jukeboxLoadStats();
    } catch (Throwable $error) {
        jukeboxLog('Statistics operation failed (statistics).');
        $stats = ['sequences' => []];
        $statsAvailable = false;
    }

    $sequences = array();
    $categorySettings = $config['categories'];
    $categoryAssignments = array_column($categorySettings['assignments'], 'categoryIds', 'sequence');

    // Minimum plays required for Most Popular badge
    $minimumPlays = 5;

    // Background sequence is controlled by FPP
    // It should not appear in the guest jukebox
    $backgroundSequence =
        $config['backgroundSequence'] ?? '';

    foreach ($config['sequences'] as $sequence) {

        if (empty($sequence['enabled'])) {
            continue;
        }

        /*
         * Skip the FPP-controlled background sequence.
         */

        if (
            $backgroundSequence !== '' &&
            $sequence['sequence'] === $backgroundSequence
        ) {
            continue;
        }

        $artwork = null;

        if (!empty($sequence['artwork'])) {
            $artwork = jukeboxMediaUrl($sequence['artwork']);
        }

        // Get play count from existing statistics
        $playCount = (int)(
            $stats['sequences'][$sequence['sequence']] ?? 0
        );

        $sequences[] = array(
            'id' => $sequence['sequence'],
            'title' => $sequence['title'],
            'artwork' => $artwork,
            'order' => (int)$sequence['order'],
            'mostPopular' => false,
            'playCount' => $playCount,
            'categoryIds' => $categoryAssignments[$sequence['sequence']] ?? []
        );
    }

    // Preserve existing display ordering
    usort(
        $sequences,
        function ($a, $b) {
            return $a['order'] <=> $b['order'];
        }
    );

    /*
     * Find the most popular eligible song.
     *
     * Only one song can receive the badge.
     * If play counts are tied, the first song
     * in display order wins.
     */
    $mostPopularIndex = null;
    $highestPlays = $minimumPlays - 1;

    foreach ($sequences as $index => $sequence) {
        if ($sequence['playCount'] > $highestPlays) {
            $highestPlays = $sequence['playCount'];
            $mostPopularIndex = $index;
        }
    }

    // Mark the most popular song
    if ($mostPopularIndex !== null) {
        $sequences[$mostPopularIndex]['mostPopular'] = true;
    }

    $categoryItems = jukeboxApplyAutomaticCategories(
        $sequences, $config, $statsAvailable ? $stats : null, time()
    );

    return json(array(
        'success' => true,
        'sequences' => $sequences,
        'categories' => [
            'enabled' => $categorySettings['enabled'],
            'showCounts' => $categorySettings['showCounts'],
            'items' => $categoryItems,
            'display' => $categorySettings['display'],
            'automatic' => $categorySettings['automatic'],
        ]
    ));
}

/**
 * Automatic memberships are derived from the already-filtered guest catalogue.
 * Never persist them as manual assignments or change the playback order.
 */
function jukeboxApplyAutomaticCategories(array &$songs, array $config, ?array $stats, int $now): array
{
    $settings = $config['categories'];
    $items = $settings['items'];
    if (!$settings['enabled'] || !in_array(true, $settings['automatic'], true)) {
        return $items;
    }

    $today = date('Y-m-d', $now);
    $allTime = $stats['sequences'] ?? null;
    $daily = $stats['daily'] ?? null;
    $todayCounts = null;
    if (is_array($daily)) {
        if (!array_key_exists($today, $daily)) {
            $todayCounts = [];
        } elseif (is_array($daily[$today])) {
            $todayCounts = $daily[$today]['sequences'] ?? null;
        }
    }
    $added = [];
    foreach ($config['sequences'] as $row) {
        if (is_array($row) && jukeboxIsValidContentFilename($row['sequence'] ?? null)
            && isset($row['categoryAddedAt'])) $added[$row['sequence']] = $row['categoryAddedAt'];
    }
    $rank = static function (array $counts) use ($songs): array {
        $ranked = [];
        foreach ($songs as $index => $song) {
            $count = $counts[$song['id']] ?? 0;
            if (is_numeric($count) && (int)$count > 0) $ranked[$index] = (int)$count;
        }
        // PHP 8 stable sort preserves catalogue order for tied counts.
        arsort($ranked, SORT_NUMERIC);
        return array_keys(array_slice($ranked, 0, 5, true));
    };
    $definitions = [
        'mostPopular' => ['auto-most-popular', 'Most Popular'],
        'trendingToday' => ['auto-trending-today', 'Trending Today'],
        'recentlyAdded' => ['auto-recently-added', 'Recently Added'],
        'notPlayedToday' => ['auto-not-played-today', 'Not Played Today'],
    ];
    $usedNames = array_map(static fn ($item) => strtolower($item['name']), $items);
    foreach ($definitions as $key => [$id, $name]) {
        if (!$settings['automatic'][$key]) continue;
        $indices = [];
        if ($key === 'mostPopular' && is_array($allTime)) {
            $indices = $rank($allTime);
        } elseif ($key === 'trendingToday' && is_array($todayCounts)) {
            $indices = $rank($todayCounts);
        } elseif ($key === 'notPlayedToday' && is_array($todayCounts)) {
            foreach ($songs as $index => $song) {
                $count = $todayCounts[$song['id']] ?? 0;
                if (is_numeric($count) && (int)$count === 0) $indices[] = $index;
            }
        } elseif ($key === 'recentlyAdded') {
            foreach ($songs as $index => $song) {
                $timestamp = $added[$song['id']] ?? null;
                if (is_int($timestamp) && $timestamp > 0 &&
                    $timestamp <= $now && $timestamp >= $now - 7 * 86400) $indices[] = $index;
            }
        }
        // A manual category with the same name remains intact.
        $label = $name;
        for ($suffix = 1; in_array(strtolower($label), $usedNames, true); $suffix++) {
            $label = $name . ($suffix === 1 ? ' (Auto)' : ' (Auto ' . $suffix . ')');
        }
        $usedNames[] = strtolower($label);
        $items[] = ['id' => $id, 'name' => $label];
        foreach ($indices as $index) {
            $songs[$index]['categoryIds'][] = $id;
        }
    }
    return $items;
}

/** Date only newly selectable songs; do not invent dates for older shows. */
function jukeboxTrackCategoryAddedDates(array $oldConfig, array $newConfig, int $now): array
{
    if (!isset($newConfig['sequences']) || !is_array($newConfig['sequences']) ||
        !array_is_list($newConfig['sequences'])) return $newConfig;
    $oldRows = [];
    foreach ($oldConfig['sequences'] as $row) {
        if (is_array($row) && jukeboxIsValidContentFilename($row['sequence'] ?? null)) {
            $oldRows[$row['sequence']] = $row;
        }
    }
    $previousBackground = $oldConfig['backgroundSequence'] ?? '';
    $nextBackground = $newConfig['backgroundSequence'] ?? '';
    foreach ($newConfig['sequences'] as &$row) {
        if (!is_array($row)) continue;
        unset($row['categoryAddedAt']);
        $filename = $row['sequence'] ?? null;
        if (!jukeboxIsValidContentFilename($filename)) continue;
        $previous = $oldRows[$filename] ?? [];
        $known = $previous['categoryAddedAt'] ?? null;
        if (is_int($known) && $known > 0) {
            $row['categoryAddedAt'] = $known;
        } elseif (!empty($row['enabled']) && $filename !== $nextBackground &&
            (empty($previous['enabled']) || $filename === $previousBackground)) {
            $row['categoryAddedAt'] = $now;
        }
    }
    unset($row);
    return $newConfig;
}

// Get sequences available in FPP
function jukeboxGetFppSequences()
{
    $url =
        'http://127.0.0.1/api/sequence';

    $context =
        stream_context_create(
            array(
                'http' => array(
                    'method' => 'GET',
                    'timeout' => 5,
                    'ignore_errors' => true,
                    'follow_location' => 0
                )
            )
        );


    $response =
        @file_get_contents(
            $url,
            false,
            $context
        );


    if ($response === false) {

        return jukeboxError(
            'Unable to retrieve sequences from FPP.'
        );
    }


    $data =
        json_decode(
            $response,
            true
        );


    if (!is_array($data)) {

        return jukeboxError(
            'Invalid sequence response from FPP.'
        );
    }


    return json(
        array(
            'success' => true,
            'sequences' => $data
        )
    );
}

function jukeboxGetFppPlaylists()
{
    $url =
        'http://127.0.0.1/api/playlists';

    $context =
        stream_context_create(
            array(
                'http' => array(
                    'method' => 'GET',
                    'timeout' => 5,
                    'ignore_errors' => true,
                    'follow_location' => 0
                )
            )
        );

    $response =
        @file_get_contents(
            $url,
            false,
            $context
        );

    if ($response === false) {

        return jukeboxError(
            'Unable to retrieve playlists from FPP.'
        );
    }

    $data =
        json_decode(
            $response,
            true
        );

    if (!is_array($data)) {
        return jukeboxError(
            'Invalid sequence response from FPP.'
        );
    }

    return json(
        array(
            'success' => true,
            'playlists' => $data
        )
    );
}

function jukeboxGetFppVideos()
{
    $url =
        'http://127.0.0.1/api/files/videos';

    $context =
        stream_context_create(
            array(
                'http' => array(
                    'method' => 'GET',
                    'timeout' => 5,
                    'ignore_errors' => true,
                    'follow_location' => 0
                )
            )
        );

    $response =
        @file_get_contents(
            $url,
            false,
            $context
        );

    if ($response === false) {

        return jukeboxError(
            'Unable to retrieve videos from FPP.'
        );
    }

    $data =
        json_decode(
            $response,
            true
        );

    if (
        !is_array($data) ||
        ($data['status'] ?? '') !== 'ok' ||
        !isset($data['files']) ||
        !is_array($data['files'])
    ) {
        return jukeboxError(
            'Invalid sequence response from FPP.'
        );
    }

    $videos = array();

    foreach ($data['files'] as $file) {
        if (
            empty($file['name'])
        ) {
            continue;
        }

        $videos[] =
            $file['name'];
    }

    natcasesort(
        $videos
    );

    $videos =
        array_values(
            $videos
        );

    return json(
        array(
            'success' => true,
            'videos' => $videos
        )
    );
}

// Get artwork from FPP media
function jukeboxGetArtwork()
{
    global $settings;

    $mediaDirectory = rtrim(
        $settings['mediaDirectory'],
        '/'
    );

    /*
     * Artwork is expected to live in:
     *
     * media/jukebox/
     *
     * We deliberately restrict the artwork browser to this folder.
     */

    $artworkDirectory = $mediaDirectory . '/images';

    if (!is_dir($artworkDirectory)) {
        return json(array(
            'success' => true,
            'artwork' => array()
        ));
    }

    $allowedExtensions = array(
        'jpg',
        'jpeg',
        'png',
        'gif',
        'webp'
    );

    $artwork = array();

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(
            $artworkDirectory,
            FilesystemIterator::SKIP_DOTS
        )
    );

    foreach ($iterator as $file) {

        if (!$file->isFile()) {
            continue;
        }

        $extension = strtolower(
            $file->getExtension()
        );

        if (!in_array($extension, $allowedExtensions)) {
            continue;
        }

        $absolutePath = $file->getPathname();

        /*
         * Convert absolute media path into a path relative
         * to the FPP media directory.
         */

        $relativePath = substr(
            $absolutePath,
            strlen($mediaDirectory) + 1
        );

        $relativePath = str_replace(
            DIRECTORY_SEPARATOR,
            '/',
            $relativePath
        );

        $artwork[] = array(
            'path' => $relativePath,
            'name' => $file->getFilename(),
            'url' => jukeboxMediaUrl($relativePath)
        );
    }

    usort(
        $artwork,
        function ($a, $b) {
            return strcasecmp(
                $a['path'],
                $b['path']
            );
        }
    );

    return json(array(
        'success' => true,
        'artwork' => $artwork
    ));
}


// Convert media path into browser URL
function jukeboxMediaUrl($relativePath)
{
    $relativePath = ltrim(
        str_replace('\\', '/', $relativePath),
        '/'
    );

    $parts = explode('/', $relativePath);

    $encodedParts = array();

    foreach ($parts as $part) {
        $encodedParts[] = rawurlencode($part);
    }

    /*
     * FPP serves files from its media root at /media/
     */

    return '/api/file/' . implode('/', $encodedParts);
}

/*
 * --------------------------------------------------------------------------
 * Check whether FPP is currently playing
 * --------------------------------------------------------------------------
 */

/**
 * A failed or invalid status response must not be interpreted as idle.
 */
function jukeboxReadFppStatus($timeout = 2)
{
    $result = jukeboxFppRequest('http://127.0.0.1/api/fppd/status', $timeout);
    if (!$result['success']) {
        return null;
    }

    $status = json_decode($result['response'], true);
    if (
        !is_array($status) ||
        !is_string($status['status_name'] ?? null) ||
        trim($status['status_name']) === ''
    ) {
        return null;
    }

    $status['status_name'] = strtolower(trim($status['status_name']));
    return $status;
}

function jukeboxIsPlaying()
{
    $status = jukeboxReadFppStatus();
    return $status === null ? null : $status['status_name'] !== 'idle';
}

/**
 * Preserve the distinction between active guest playback, background,
 * confirmed idle and unavailable status for command/queue decisions.
 */
function jukeboxPlaybackState()
{
    $playing = jukeboxIsPlaying();
    if ($playing === null) {
        return null;
    }
    if (!$playing) {
        return 'idle';
    }

    $background = jukeboxIsBackgroundPlaying();
    return $background === null ? null : ($background ? 'background' : 'guest');
}

function jukeboxPlaybackStatusError()
{
    return jukeboxError('Unable to retrieve FPP playback status. Please try again.', 503);
}

// Get playback status
function jukeboxGetStatus()
{
    $config = jukeboxLoadConfig();

    // Manule enable jukebox switch
    $enabled =
        !empty($config['enabled']);

    // Check the configured schedule
    $scheduled  =
        jukeboxIsWithinSchedule($config);

    // Jukebox is available only when both conditions are satisfied.
    $available =
        $enabled &&
        $scheduled;

    $status = jukeboxReadFppStatus();
    if ($status === null) {
        return jukeboxPlaybackStatusError();
    }

    $statusName = $status['status_name'];
    $playing = $statusName !== 'idle';
    $playlist = $status['current_playlist']['playlist'] ?? null;
    $backgroundPlaying = jukeboxStatusIsBackgroundPlaying($config, $status);
    $contentType = $config['contentType'] ?? 'sequence';
    $contentFilename = jukeboxReportedContentFilename($status, $contentType);

    // Report the actual item inside a playlist without changing the
    // stricter guest-content identity used for playback verification.
    $currentFilename = '';
    if ($playing) {
        $mediaFilename = ($status['media_playing'] ?? true) === true
            ? jukeboxFilenameFromPath($status['current_song'] ?? '') : '';
        $currentFilename = $contentType === 'video' ? $mediaFilename
            : jukeboxFilenameFromPath($status['current_sequence'] ?? '');
        if ($contentType !== 'video' && $currentFilename === '') {
            $currentFilename = $mediaFilename;
        }
    }

    $millisecondsElapsed = null;
    $secondsRemaining = null;
    if ($statusName === 'playing') {
        if (isset($status['milliseconds_elapsed'])) {
            $millisecondsElapsed = (int) $status['milliseconds_elapsed'];
        }
        if (isset($status['seconds_remaining'])) {
            $secondsRemaining = (int) $status['seconds_remaining'];
        }
    }

    // The GET remains read-only. Ask the existing touchscreen monitor to
    // POST only when a new handoff is eligible or a journal needs recovery.
    $advanceState = jukeboxLoadAdvanceState();
    $advanceRequired = is_array($advanceState) && $advanceState !== [];
    if ($advanceState === [] && $available && !empty($config['queueEnabled']) &&
        ($config['backgroundType'] ?? 'sequence') === 'playlist' &&
        !$backgroundPlaying && $statusName === 'playing' &&
        $secondsRemaining !== null && $secondsRemaining >= 1 && $secondsRemaining <= 3) {
        $plan = jukeboxAdvanceQueuePlan($config, $status, jukeboxLoadQueue());
        $advanceRequired = $plan !== null && jukeboxAdvanceIsDistinct($plan);
    }

    return json(array(
        'success' => true,
        'advanceRequired' => $advanceRequired,
        'pendingInsertion' => is_array($advanceState) && $advanceState !== [],
        'enabled' => $enabled,
        'scheduled' => $scheduled,
        'available' => $available,
        'queueEnabled' => !empty($config['queueEnabled']),
        'playing' => $playing,
        'statusName' => $statusName,
        'playlist' => $playlist,
        'backgroundPlaying' => $backgroundPlaying,
        'contentFilename' => $contentFilename,
        'currentFilename' => $currentFilename,
        // 'fppStatus' => $status,
        'milliseconds_elapsed' => $millisecondsElapsed,
        'seconds_remaining' => $secondsRemaining,
        'lockoutSeconds' => (int)$config['lockoutSeconds'],
        'lockoutRemaining' => jukeboxGetLockoutRemaining(),
    ));
}


// Start sequence
/**
 * Build the same FPP playback URL for immediate and queued selections.
 * Encode the literal filename once, as a single URL path segment.
 *
 * After-current insertion is opt-in. The caller must ensure the current
 * guest playback and queue state are eligible before sending that command.
 */
function jukeboxPlaybackUrl($filename, $contentType, $backgroundType, $hasBackground, $afterCurrent = false)
{
    if ($contentType !== 'video' && !str_ends_with(strtolower($filename), '.fseq')) {
        $filename .= '.fseq';
    }

    $encodedFilename = rawurlencode($filename);

    if ($afterCurrent === true) {
        return 'http://127.0.0.1/api/command/' .
            rawurlencode('Insert Playlist After Current') . '/' . $encodedFilename;
    }

    if ($contentType === 'video' || ($hasBackground && $backgroundType === 'playlist')) {
        return 'http://127.0.0.1/api/command/' .
            rawurlencode('Insert Playlist Immediate') . '/' . $encodedFilename;
    }

    return 'http://127.0.0.1/api/playlist/' . $encodedFilename . '/start';
}

function jukeboxPlay()
{
    if (($rejection = jukeboxMutationRejection()) !== null) {
        return jukeboxError($rejection[1], $rejection[0]);
    }
    // Prevent concurrent playback requests.
    $playbackLock = jukeboxAcquirePlaybackLock();

    if ($playbackLock === false) {
        return jukeboxPlaybackBusyError();
    }

    try {

        $config = jukeboxLoadConfig();
        $queue = jukeboxLoadQueue();

        // Prevent new playback during the shared lockout.
        // Queue-enabled mode retains its existing queue behaviour.
        if (empty($config['queueEnabled'])) {
            $remaining = jukeboxGetLockoutRemaining();

            if ($remaining > 0) {
                return jukeboxError(
                    'Please wait ' . $remaining .
                        ' seconds before selecting another song.'
                );
            }
        }

        if (!$config['enabled']) {
            return jukeboxError(
                'The jukebox is currently disabled.'
            );
        }

        if (!jukeboxIsWithinSchedule($config)) {
            return jukeboxError(
                'The jukebox is currently outside its scheduled hours.'
            );
        }

        $raw = file_get_contents(
            'php://input'
        );

        $data = json_decode(
            $raw,
            true
        );

        if (!is_array($data)) {
            return jukeboxError(
                'Invalid request.'
            );
        }

        if (!isset($data['sequence']) || $data['sequence'] === '') {
            return jukeboxError(
                'No sequence specified.'
            );
        }

        $requestedSequence = $data['sequence'];
        if (!jukeboxIsValidContentFilename($requestedSequence)) {
            return jukeboxError('Invalid sequence filename.');
        }

        $selected = null;

        foreach ($config['sequences'] as $sequence) {

            if (
                $sequence['sequence'] === $requestedSequence &&
                !empty($sequence['enabled'])
            ) {
                $selected = $sequence;
                break;
            }
        }

        if ($selected === null) {
            return jukeboxError(
                'Sequence is not available.'
            );
        }

        $contentType = $config['contentType'] ?? 'sequence';
        $backgroundType = $config['backgroundType'] ?? 'sequence';
        $hasBackground = !empty($config['backgroundSequence']);
        $insert = $contentType === 'video' ||
            ($hasBackground && $backgroundType === 'playlist');

        if (!empty($config['queueEnabled']) && $queue === null) {
            return jukeboxError('Unable to read the jukebox queue.');
        }

        $advanceState = jukeboxLoadAdvanceState();
        if ($advanceState === null) {
            return jukeboxError('Unable to read the pending insertion.');
        }
        $pendingInsertion = $advanceState !== [];
        if ($pendingInsertion && empty($config['queueEnabled'])) {
            return jukeboxError('A song has already been handed to FPP. Please wait for playback to update.', 409);
        }

        $playbackState = null;
        if (!$pendingInsertion && (!empty($config['queueEnabled']) || $insert)) {
            $playbackState = jukeboxPlaybackState();
            if ($playbackState === null) {
                return jukeboxPlaybackStatusError();
            }
        }

        // Waiting entries take priority even if FPP has just returned to
        // idle/background. Do not let a new selection jump the FIFO queue.
        if (!empty($config['queueEnabled']) &&
            ($pendingInsertion || $playbackState === 'guest' || !empty($queue))) {
            $queueLimit =
                max(
                    1,
                    (int)(
                        $config['queueLimit']
                        ?? 5
                    )
                );

            // Queue is full.
            if (
                count($queue) >= $queueLimit
            ) {
                return jukeboxError(
                    'The jukebox queue is full.'
                );
            }

            // Check whether duplicate queue entries are allowed.
            if (
                empty($config['allowDuplicateQueueSongs']) &&
                !empty($queue)
            ) {
                foreach ($queue as $queuedItem) {
                    if (
                        isset($queuedItem['sequence']) &&
                        $queuedItem['sequence'] === $selected['sequence']
                    ) {
                        return jukeboxError(
                            $selected['title'] . ' is already in the queue.'
                        );
                    }
                }
            }

            $requestId = bin2hex(random_bytes(16));
            // Add the selected sequence.
            $queue[] = array(
                'sequence' => $selected['sequence'],
                'title' => $selected['title'],
                'artwork' => $selected['artwork'],
                'queuedAt' => time(),
                'requestId' => $requestId,
            );

            // Save the queue.
            if (!jukeboxSaveQueue($queue)) {
                return jukeboxError(
                    'Unable to add sequence to the queue.'
                );
            }

            /*
            * Tell the touchscreen that the
            * sequence has been queued.
            */
            jukeboxRecordAcceptedRequest($selected['sequence'], count($queue), $requestId);
            return json(array(
                'success' => true,
                'queued' => true,
                'startQueue' => !$pendingInsertion && $playbackState !== 'guest',
                'position' => count($queue),
                'queueLength' => count($queue),
                'queueLimit' => $queueLimit,
                'sequence' => $selected['sequence'],
                'title' => $selected['title']
            ));
        }

        $playbackSucceeded = false;

        /*
        * Reserve the shared lockout before starting playback.
        *
        * If the lockout cannot be saved, do not allow
        * playback to start without protection.
        */
        if (!jukeboxStartSharedLockout(
            $config['lockoutSeconds'] ?? 30
        )) {
            jukeboxLog(
                'FPP Jukebox: Unable to reserve shared lockout.'
            );

            return jukeboxError(
                'Unable to start the jukebox. Please try again.'
            );
        }

        // Inserted content must stop an existing guest selection before
        // replacement when queueing is disabled. Leave the background alone.
        if (
            $insert &&
            empty($config['queueEnabled']) &&
            $playbackState === 'guest'
        ) {
            $result = jukeboxFppRequest('http://127.0.0.1/api/playlists/stop');
            if (!$result['success']) {
                return jukeboxError(
                    $contentType === 'video'
                        ? 'FPP could not stop the current video.'
                        : 'FPP could not stop the current sequence.'
                );
            }

            usleep(100000);
        }

        $url = jukeboxPlaybackUrl(
            $requestedSequence, $contentType, $backgroundType, $hasBackground
        );
        $result = jukeboxFppRequest($url);

        if (!$result['success']) {
            return jukeboxError(
                $contentType === 'video'
                    ? 'FPP could not insert the video.'
                    : 'FPP could not insert the sequence.'
            );
        }

        // Verify that FPP started the requested content.
        if (!jukeboxVerifyPlayback(
            $selected['sequence'],
            3000,
            $contentType
        )) {
            return jukeboxError(
                'FPP accepted the command but playback could not be verified.'
            );
        }

        // Playback was successfully verified.
        $playbackSucceeded = true;

        // Record the jukebox play
        $requestId = bin2hex(random_bytes(16));
        jukeboxRecordAcceptedRequest($selected['sequence'], 0, $requestId);
        jukeboxRecordPlay($selected['sequence'], null, null, $requestId);

        return json(array(
            'success' => true,
            'sequence' => $selected['sequence'],
            'title' => $selected['title']
        ));
    } finally {
        // Clear the reserved lockout if playback failed.
        if (
            isset($playbackSucceeded) &&
            $playbackSucceeded === false
        ) {
            jukeboxClearSharedLockout();
        }

        jukeboxReleasePlaybackLock($playbackLock);
    }
}


// Get plugin configuration
function jukeboxGetConfig()
{
    return json(array(
        'success' => true,
        'config' => jukeboxLoadConfig()
    ));
}


/**
 * Error response
 * 
 * @param string $message Error message
 * 
 * @return array
 */

function jukeboxError($message, $httpCode = 400)
{
    http_response_code($httpCode);

    return json(array(
        'success' => false,
        'message' => $message
    ));
}

function jukeboxPlaybackBusyError()
{
    return jukeboxError('The jukebox is busy. Please try again.', 503);
}

/**
 * Send a GET request to the FPP API.
 *
 * @param string $url FPP API URL.
 *
 * @return array
 */
function jukeboxFppRequest($url, $timeout = 5)
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 0
        ]
    ]);

    $response = @file_get_contents(
        $url,
        false,
        $context
    );

    // PHP automatically populates this after the HTTP request.
    $statusLine = $http_response_header[0] ?? '';

    $httpCode = 0;

    if (preg_match(
        '/^HTTP\/\S+\s+(\d{3})/',
        $statusLine,
        $matches
    )) {
        $httpCode = (int) $matches[1];
    }

    $success =
        $response !== false &&
        $httpCode >= 200 &&
        $httpCode < 300;

    if (!$success) {
        jukeboxLog('Local FPP request failed (HTTP ' . $httpCode . ').');
    }

    return [
        'success' => $success,
        'httpCode' => $httpCode,
        'response' => $response
    ];
}

/** Write only curated messages to FPP's single plugin log. */
function jukeboxLog($message)
{
    global $settings;
    $directory = rtrim($settings['logDirectory'] ?? (jukeboxMediaDirectory() . '/logs'), '/\\');
    $path = $directory . '/plugin-fpp-jukebox.log';
    if (is_dir($directory) && !is_link($path)) {
        @file_put_contents($path, '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL,
            FILE_APPEND | LOCK_EX);
    }
}

/** Reject simple cross-site POSTs, including forms and no-CORS fetches. */
function jukeboxMutationRejection()
{
    if (!jukeboxRequestOriginAllowed($_SERVER)) {
        return [403, 'Cross-origin jukebox requests are not allowed.'];
    }
    $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($contentType !== 'application/json') {
        return [415, 'Jukebox POST requests require application/json.'];
    }
    return null;
}

/** Volatile state is deliberately not persisted across device reboots. */
function jukeboxRuntimeDirectory()
{
    return '/dev/shm/fpp-jukebox';
}

function jukeboxEnsureRuntimeDirectory()
{
    $directory = jukeboxRuntimeDirectory();
    if (is_link($directory)) {
        return false;
    }
    if (!is_dir($directory)) {
        @mkdir($directory, 0755);
    }
    return !is_link($directory) && is_dir($directory) && is_writable($directory);
}

/**
 * Acquire an exclusive jukebox playback lock.
 *
 * @return resource|false
 */
function jukeboxAcquirePlaybackLock()
{
    // On a fresh boot the RAM directory is empty. Create it on demand even
    // on installations that do not have Jukebox Online enabled.
    if (!is_file(jukeboxDataFile('storage-v2.ready')) || !jukeboxEnsureRuntimeDirectory()) {
        return false;
    }
    $lockFile = jukeboxRuntimeDirectory() . '/playback.lock';
    if (is_link($lockFile)) {
        return false;
    }

    $handle = @fopen($lockFile, 'c');

    if ($handle === false) {
        jukeboxLog('FPP Jukebox: Unable to open playback lock file.');
        return false;
    }

    // Non-blocking exclusive lock.
    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return false;
    }

    if (!is_file(jukeboxDataFile('storage-v2.ready'))) {
        flock($handle, LOCK_UN);
        fclose($handle);
        return false;
    }

    return $handle;
}

/**
 * Release a jukebox playback lock.
 *
 * @param resource $handle
 */
function jukeboxReleasePlaybackLock($handle)
{
    if (is_resource($handle)) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * The filename used to verify playback and identify guest content to clients.
 * Do not trust a stale video filename or a contradictory sequence report.
 */
function jukeboxReportedContentFilename($status, $contentType)
{
    if ($contentType === 'video') {
        return ($status['media_playing'] ?? true) === true
            ? jukeboxFilenameFromPath($status['current_song'] ?? '') : '';
    }

    $playlist = jukeboxFilenameFromPath($status['current_playlist']['playlist'] ?? '');
    $sequence = jukeboxFilenameFromPath($status['current_sequence'] ?? '');
    if ($sequence !== '' &&
        preg_replace('/\.fseq$/i', '', $sequence) !== preg_replace('/\.fseq$/i', '', $playlist)) {
        return '';
    }

    return $playlist;
}

/**
 * Verify that FPP has started playback.
 *
 * Checks FPP status repeatedly to allow
 * a short delay for playback to begin.
 *
 * @param string $expectedSequence Expected filename.
 * @param int $timeoutMs Maximum wait in milliseconds.
 *
 * @return bool
 */
function jukeboxVerifyPlayback(
    $expectedSequence,
    $timeoutMs = 3000,
    $contentType = 'sequence'
) {
    $expectedSequence = jukeboxFilenameFromPath($expectedSequence);
    $expectedName = $contentType === 'video' ? $expectedSequence :
        preg_replace('/\.fseq$/i', '', $expectedSequence);

    $intervalMs = 250;
    $deadline = microtime(true) + $timeoutMs / 1000;

    do {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            break;
        }

        $status = jukeboxReadFppStatus(min(2, $remaining));
        if ($status !== null && $status['status_name'] === 'playing') {
            $filename = jukeboxReportedContentFilename($status, $contentType);
            $currentName = $contentType === 'video' ? $filename :
                preg_replace('/\.fseq$/i', '', $filename);
            if ($filename !== '' && $currentName === $expectedName) {
                return true;
            }
        }

        $remaining = $deadline - microtime(true);
        if ($remaining > 0) {
            usleep(max(1, (int) ceil(min($intervalMs * 1000, $remaining * 1000000))));
        }
    } while (microtime(true) < $deadline);

    jukeboxLog('Playback verification failed.');

    return false;
}

/**
 * Check whether the jukebox is currently
 * within one of the configured schedule periods.
 *
 * Supports normal schedules:
 * 18:00 -> 23:00
 *
 * And overnight schedules:
 * 22:00 -> 02:00
 *
 * @param array $config Jukebox configuration.
 *
 * @return bool
 */
function jukeboxIsWithinSchedule($config, $timestamp = null)
{
    // The manual Enable Jukebox setting is checked by the caller.
    if (empty($config['scheduleEnabled'])) {
        return true;
    }

    // Missing/invalid schedule rows must not grant access.
    $schedules = jukeboxValidScheduleRows($config['schedules'] ?? []);
    if (empty($schedules)) {
        return false;
    }

    // Use the FPP device's local wall clock, including its configured timezone.
    $currentTime = date('H:i', $timestamp ?? time());

    foreach ($schedules as $schedule) {
        $start = $schedule['start'];
        $end = $schedule['end'];

        // Same start/end means available all day.
        if ($start === $end) {
            return true;
        }

        // Start is inclusive and end is exclusive.
        if ($start < $end) {
            if ($currentTime >= $start && $currentTime < $end) {
                return true;
            }
        } elseif ($currentTime >= $start || $currentTime < $end) {
            // Overnight windows span local midnight.
            return true;
        }
    }

    return false;
}

/** Record a removed waiting entry, never an already committed handoff. */
function jukeboxRecordCancellation($item)
{
    if (empty($item['sequence'])) return;
    try {
        jukeboxInsertActivity(jukeboxStatsDatabase(), ['timestamp' => time(), 'sequence' => $item['sequence'], 'kind' => 'cancelled', 'requestId' => $item['requestId'] ?? null]);
    } catch (Throwable $error) {
        jukeboxLog('Statistics operation failed (cancellation statistics).');
    }
}

function jukeboxInsertActivity($db, $event)
{
    $stmt = $db->prepare('INSERT INTO stats_activity(timestamp,sequence,kind,wait_seconds,queue_depth,request_id) VALUES(?,?,?,?,?,?)');
    $stmt->execute([$event['timestamp'], $event['sequence'], $event['kind'], $event['waitSeconds'] ?? null, $event['queueDepth'] ?? null, $event['requestId'] ?? null]);
}

function jukeboxGetStatisticsActivity()
{
    try {
        $db = jukeboxStatsDatabase();
        $where = [];
        $params = [];
        foreach (['from', 'to'] as $key) {
            $value = $_GET[$key] ?? '';
            if ($value === '') continue;
            if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) return jukeboxError('Invalid date.', 400);
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value) return jukeboxError('Invalid date.', 400);
            $where[] = $key === 'from' ? 'timestamp >= ?' : 'timestamp < ?';
            $params[] = ($key === 'from' ? $date : $date->modify('+1 day'))->getTimestamp();
        }
        if (isset($_GET['from'], $_GET['to']) && $_GET['from'] !== '' && $_GET['to'] !== '' && $_GET['from'] > $_GET['to']) return jukeboxError('Invalid date range.', 400);
        foreach (['kind' => 'kind', 'sequence' => 'sequence'] as $key => $column) {
            $value = $_GET[$key] ?? '';
            if (!is_string($value)) return jukeboxError('Invalid activity filter.', 400);
            if ($value !== '') {
                if ($key === 'kind' && !in_array($value, ['accepted','started','cancelled'], true)) return jukeboxError('Invalid event type.', 400);
                $where[] = $column . ' = ?';
                $params[] = $value;
            }
        }
        $countSql = 'SELECT kind,COUNT(*) FROM stats_activity' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' GROUP BY kind';
        $countStmt = $db->prepare($countSql);
        $countStmt->execute($params);
        $eventCounts = $countStmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $before = filter_var($_GET['before'] ?? PHP_INT_MAX, FILTER_VALIDATE_INT);
        if ($before === false || $before < 1) return jukeboxError('Invalid cursor.', 400);
        $where[] = 'id < ?';
        $params[] = $before;
        $stmt = $db->prepare('SELECT id,timestamp,sequence,kind,request_id AS requestId,wait_seconds AS waitSeconds,queue_depth AS queueDepth FROM stats_activity WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT 101');
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $more = count($rows) > 100;
        if ($more) array_pop($rows);
        return json(['success' => true, 'activity' => $rows, 'eventCounts' => $eventCounts, 'nextBefore' => $more ? (int)end($rows)['id'] : null]);
    } catch (Throwable $error) {
        jukeboxLog('Statistics operation failed (activity).');
        return jukeboxError('Statistics storage unavailable.', 503);
    }
}

function jukeboxStatsDatabase()
{
    static $db = null;
    if ($db !== null) {
        return $db;
    }
    // Use the GC2 durable data layout and refuse to initialise before
    // storage migration or while an ambiguous legacy SQLite copy exists.
    if (!is_file(jukeboxDataFile('storage-v2.ready'))) {
        throw new RuntimeException('Jukebox storage not ready');
    }
    foreach (array_unique([dirname(jukeboxConfigFile()), jukeboxMediaDirectory() . '/config']) as $directory) {
        $legacyDatabase = $directory . '/plugin.fpp-jukebox-stats.sqlite';
        foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
            if (file_exists($legacyDatabase . $suffix) || is_link($legacyDatabase . $suffix)) {
                throw new RuntimeException('Legacy statistics database requires migration');
            }
        }
    }
    $path = jukeboxDataFile('stats.sqlite');
    foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
        if (is_link($path . $suffix) || (file_exists($path . $suffix) && !is_file($path . $suffix))) {
            throw new RuntimeException('Unsafe statistics storage');
        }
    }
    $legacy = jukeboxDataFile('stats.json');
    if (is_link($legacy) || (file_exists($legacy) && !is_file($legacy))) {
        throw new RuntimeException('Unsafe legacy statistics storage');
    }
    $previousUmask = umask(0077);
    try {
        $connection = new PDO('sqlite:' . $path);
    } finally {
        umask($previousUmask);
    }
    $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $connection->exec('PRAGMA busy_timeout = 3000');
    // An initialized database does not need a migration write lock on reads.
    if ((int)$connection->query('PRAGMA user_version')->fetchColumn() === 3) {
        $db = $connection;
        return $db;
    }
    $connection->exec('BEGIN IMMEDIATE');
    try {
        $version = (int)$connection->query('PRAGMA user_version')->fetchColumn();
        if ($version === 0) {
            $connection->exec('CREATE TABLE stats_metadata (id INTEGER PRIMARY KEY CHECK(id = 1), payload TEXT NOT NULL)');
            $connection->exec('CREATE TABLE stats_daily (day TEXT PRIMARY KEY, payload TEXT NOT NULL)');
            $legacy = ['totalPlays' => 0, 'sequences' => [], 'daily' => []];
            if (file_exists(jukeboxDataFile('stats.json'))) {
                $raw = file_get_contents(jukeboxDataFile('stats.json'));
                if ($raw === false) {
                    throw new RuntimeException('Cannot read legacy statistics');
                }
                $import = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($import)) {
                    throw new RuntimeException('Invalid legacy statistics');
                }
                $legacy = array_replace($legacy, $import);
                if (!is_array($legacy['daily']) || !is_array($legacy['sequences'])) {
                    throw new RuntimeException('Invalid legacy statistics counters');
                }
            }
            jukeboxWriteStatsRows($connection, $legacy);
            $connection->exec('PRAGMA user_version = 1');
        } elseif ($version !== 1 && $version !== 2 && $version !== 3) {
            throw new RuntimeException('Unsupported statistics schema version');
        }
        if ($version < 2) {
            $connection->exec('CREATE TABLE stats_activity (id INTEGER PRIMARY KEY AUTOINCREMENT, timestamp INTEGER NOT NULL, sequence TEXT NOT NULL, kind TEXT NOT NULL, wait_seconds INTEGER, queue_depth INTEGER)');
            $connection->exec('CREATE INDEX stats_activity_time ON stats_activity(timestamp, id)');
            $metadata = json_decode($connection->query('SELECT payload FROM stats_metadata WHERE id=1')->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
            foreach ($metadata['recentPlays'] ?? [] as $play) {
                if (isset($play['timestamp'], $play['sequence'])) {
                    $connection->prepare('INSERT INTO stats_activity(timestamp,sequence,kind,wait_seconds) VALUES(?,?,?,?)')->execute([$play['timestamp'], $play['sequence'], 'started', $play['waitSeconds'] ?? null]);
                }
            }
            $connection->exec('PRAGMA user_version = 2');
        }
        if ($version < 3) {
            $connection->exec('ALTER TABLE stats_activity ADD COLUMN request_id TEXT');
            $connection->exec('CREATE UNIQUE INDEX stats_activity_request_kind ON stats_activity(request_id,kind)');
            $connection->exec('PRAGMA user_version = 3');
        }
        $connection->exec('COMMIT');
    } catch (Throwable $error) {
        $connection->exec('ROLLBACK');
        throw $error;
    }
    $db = $connection;
    return $db;
}

/** Store legacy-compatible aggregates as independently updated daily rows. */
function jukeboxWriteStatsRows($db, $stats)
{
    $daily = $stats['daily'];
    unset($stats['daily']);
    $statement = $db->prepare('INSERT INTO stats_metadata(id,payload) VALUES(1,?) ON CONFLICT(id) DO UPDATE SET payload=excluded.payload');
    $statement->execute([json_encode($stats, JSON_THROW_ON_ERROR)]);
    $existing = $db->query('SELECT day,payload FROM stats_daily')->fetchAll(PDO::FETCH_KEY_PAIR);
    $upsert = $db->prepare('INSERT INTO stats_daily(day,payload) VALUES(?,?) ON CONFLICT(day) DO UPDATE SET payload=excluded.payload');
    $delete = $db->prepare('DELETE FROM stats_daily WHERE day=?');
    foreach ($daily as $day => $value) {
        $payload = json_encode($value, JSON_THROW_ON_ERROR);
        if (($existing[$day] ?? null) !== $payload) {
            $upsert->execute([$day, $payload]);
        }
        unset($existing[$day]);
    }
    foreach ($existing as $day => $unused) {
        $delete->execute([$day]);
    }
}

function jukeboxLoadStats()
{
    $db = jukeboxStatsDatabase();
    $db->beginTransaction();
    try {
        $stats = json_decode($db->query('SELECT payload FROM stats_metadata WHERE id=1')->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        $stats['daily'] = [];
        foreach ($db->query('SELECT day,payload FROM stats_daily ORDER BY day') as $row) {
            $stats['daily'][$row['day']] = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
        }
        $db->commit();
        return $stats;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

/** Callers serialize read/modify/write using the existing playback lock. */
function jukeboxSaveStats($stats, $activity = null, $resetActivity = false)
{
    try {
        $db = jukeboxStatsDatabase();
        $db->beginTransaction();
        try {
            jukeboxWriteStatsRows($db, $stats);
            if ($resetActivity) { $db->exec('DELETE FROM stats_activity'); }
            if ($activity !== null) { jukeboxInsertActivity($db, $activity); }
            $db->commit();
            return true;
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    } catch (Throwable $error) {
        jukeboxLog('Statistics operation failed (statistics).');
        return false;
    }
}

/**
 * Record a jukebox sequence play.
 *
 * This increments both the overall play count
 * and the individual sequence count.
 *
 * @param string $sequence Sequence filename.
 *
 * @return bool
 */
function jukeboxRecordAcceptedRequest($sequence, $queueLength, $requestId = null)
{
    try {
        $stats = jukeboxLoadStats();
        $now = time();
        $day = date('Y-m-d', $now);
        $stats['daily'][$day] ??= ['totalPlays' => 0, 'sequences' => []];
        $detail = $stats['daily'][$day]['detail'] ?? [];
        $detail['acceptedRequests'] = ($detail['acceptedRequests'] ?? 0) + 1;
        $detail['requestedSongs'][$sequence] = ($detail['requestedSongs'][$sequence] ?? 0) + 1;
        if ($queueLength > 0) {
            $detail['queuedRequests'] = ($detail['queuedRequests'] ?? 0) + 1;
            $detail['queueLengthTotal'] = ($detail['queueLengthTotal'] ?? 0) + $queueLength;
            $detail['queueLengthMax'] = max($detail['queueLengthMax'] ?? 0, $queueLength);
        }
        $stats['daily'][$day]['detail'] = $detail;
        $stats['requestDetailSince'] ??= $now;
        return jukeboxSaveStats($stats, ['timestamp' => $now, 'sequence' => $sequence, 'kind' => 'accepted', 'queueDepth' => $queueLength, 'requestId' => $requestId]);
    } catch (Throwable $error) {
        jukeboxLog('Statistics operation failed (request statistics).');
        return false;
    }
}

function jukeboxRecordPlay($sequence, $advanceToken = null, $queuedAt = null, $requestId = null)
{
    if (empty($sequence)) {
        return false;
    }

    try {
        $stats = jukeboxLoadStats();
    } catch (Throwable $error) {
        jukeboxLog('Statistics operation failed (statistics).');
        return false;
    }

    // A confirmed handoff may be retried after a partial state write.
    if ($advanceToken !== null && ($stats['lastAdvanceToken'] ?? null) === $advanceToken) {
        return true;
    }

    // Overall play count.
    $stats['totalPlays']++;

    // Individual sequence count.
    if (!isset($stats['sequences'][$sequence])) {
        $stats['sequences'][$sequence] = 0;
    }

    $stats['sequences'][$sequence]++;

    /*
     * Daily statistics.
     *
     * Uses the configured PHP timezone.
     * Format: YYYY-MM-DD
     */
    $now = time();
    $today = date('Y-m-d', $now);

    // Create today's statistics if they don't exist.
    if (!isset($stats['daily'][$today])) {
        $stats['daily'][$today] = array(
            'totalPlays' => 0,
            'sequences' => array()
        );
    }

    // Increment today's total plays.
    $stats['daily'][$today]['totalPlays']++;

    // Initialise today's sequence counter.
    if (
        !isset(
            $stats['daily'][$today]['sequences'][$sequence]
        )
    ) {
        $stats['daily'][$today]['sequences'][$sequence] = 0;
    }

    // Increment today's sequence count.
    $stats['daily'][$today]['sequences'][$sequence]++;

    // Detailed statistics share the existing atomic write and retry guard.
    $hour = date('H', $now);
    $detail = $stats['daily'][$today]['detail'] ?? [];
    $detail['hours'][$hour] = (int)($detail['hours'][$hour] ?? 0) + 1;
    $wait = null;
    if (is_int($queuedAt) && $queuedAt > 0 && $queuedAt <= $now) {
        $wait = $now - $queuedAt;
        $detail['waitCount'] = (int)($detail['waitCount'] ?? 0) + 1;
        $detail['waitTotalSeconds'] = (int)($detail['waitTotalSeconds'] ?? 0) + $wait;
        $detail['waitMaxSeconds'] = max((int)($detail['waitMaxSeconds'] ?? 0), $wait);
    }
    $stats['daily'][$today]['detail'] = $detail;
    $stats['detailSince'] = $stats['detailSince'] ?? $now;
    $recent = $stats['recentPlays'] ?? [];
    if (!is_array($recent)) {
        $recent = [];
    }
    $recent[] = ['timestamp' => $now, 'sequence' => $sequence, 'waitSeconds' => $wait];
    $stats['recentPlays'] = array_slice($recent, -200);

    // Keep the token in the same atomic write as its play count.
    if ($advanceToken !== null) {
        $stats['lastAdvanceToken'] = $advanceToken;
    }

    // Save statistics.
    return jukeboxSaveStats($stats, ['timestamp' => $now, 'sequence' => $sequence, 'kind' => 'started', 'waitSeconds' => $wait, 'requestId' => $requestId]);
}

/*
 * --------------------------------------------------------------------------
 * Get jukebox statistics
 * --------------------------------------------------------------------------
 */

function jukeboxGetStatistics()
{
    try {
        $stats = jukeboxLoadStats();
    } catch (Throwable $error) {
        jukeboxLog('Statistics operation failed (statistics).');
        return jukeboxError('Statistics storage unavailable.', 503);
    }

    // Use the configured PHP timezone.
    $today = (new DateTimeImmutable('@' . time()))->setTimezone(new DateTimeZone(date_default_timezone_get()))->setTime(0, 0);

    $todayDate = $today->format('Y-m-d');

    $yesterdayDate = $today
        ->modify('-1 day')
        ->format('Y-m-d');

    // Daily statistics.
    $daily = $stats['daily'] ?? array();

    // Played today.
    $playedToday = (int)(
        $daily[$todayDate]['totalPlays'] ?? 0
    );

    // Played yesterday.
    $playedYesterday = (int)(
        $daily[$yesterdayDate]['totalPlays'] ?? 0
    );

    // Reporting totals.
    $last7Days = 0;
    $last30Days = 0;

    // Daily chart data.
    $dailyHistory = array();

    /*
     * Calculate the last 30 calendar days,
     * including today.
     */
    for ($i = 29; $i >= 0; $i--) {
        $date = $today
            ->modify("-{$i} days")
            ->format('Y-m-d');

        $plays = (int)(
            $daily[$date]['totalPlays'] ?? 0
        );

        // Last 30 days.
        $last30Days += $plays;

        // Last 7 days.
        if ($i < 7) {
            $last7Days += $plays;
        }

        // Include dates with zero plays.
        $dailyHistory[] = array(
            'date' => $date,
            'plays' => $plays
        );
    }

    // Most Played Songs reporting periods.
    $songPeriods = array(
        'today' => array(),
        'yesterday' => array(),
        'last7Days' => array(),
        'last30Days' => array(),
        'all' => $stats['sequences']
    );

    // Today's songs.
    $songPeriods['today'] =
        $daily[$todayDate]['sequences'] ?? array();

    // Yesterday's songs.
    $songPeriods['yesterday'] =
        $daily[$yesterdayDate]['sequences'] ?? array();

    // Calculate song totals for the last
    // 7 and 30 calendar days.
    for ($i = 29; $i >= 0; $i--) {
        $date = $today
            ->modify("-{$i} days")
            ->format('Y-m-d');

        $songs = $daily[$date]['sequences'] ?? array();

        foreach ($songs as $sequence => $plays) {
            // Last 30 days.
            if (!isset($songPeriods['last30Days'][$sequence])) {
                $songPeriods['last30Days'][$sequence] = 0;
            }

            $songPeriods['last30Days'][$sequence] += (int)$plays;

            // Last 7 days, including today.
            if ($i < 7) {

                if (!isset($songPeriods['last7Days'][$sequence])) {
                    $songPeriods['last7Days'][$sequence] = 0;
                }

                $songPeriods['last7Days'][$sequence] += (int)$plays;
            }
        }
    }

    return json(array(
        'success' => true,
        'totalPlays' => (int)$stats['totalPlays'],
        'sequences' => $stats['sequences'],
        'playedToday' => $playedToday,
        'playedYesterday' => $playedYesterday,
        'last7Days' => $last7Days,
        'last30Days' => $last30Days,
        'dailyHistory' => $dailyHistory,
        'songPeriods' => $songPeriods,
        'timezone' => date_default_timezone_get(),
        'todayDate' => $todayDate,
        'detailSince' => $stats['detailSince'] ?? null,
        'requestDetailSince' => $stats['requestDetailSince'] ?? null,
        'dailyTotals' => array_map(static function ($day) { return ['plays' => (int)($day['totalPlays'] ?? 0), 'sequences' => $day['sequences'] ?? []]; }, $daily),
        'dailyDetails' => array_map(static function ($day) { return $day['detail'] ?? []; }, $daily),
        'recentPlays' => array_reverse($stats['recentPlays'] ?? [])
    ));
}

/*
 * --------------------------------------------------------------------------
 * Reset jukebox statistics
 * --------------------------------------------------------------------------
 */

function jukeboxResetStatistics()
{
    if (($rejection = jukeboxMutationRejection()) !== null) {
        return jukeboxError($rejection[1], $rejection[0]);
    }
    // Serialize resets with the read/modify/write in jukeboxRecordPlay().
    $playbackLock = jukeboxAcquirePlaybackLock();
    if ($playbackLock === false) {
        return jukeboxPlaybackBusyError();
    }

    try {
        $stats = array(
            'totalPlays' => 0,
            'sequences' => array(),
            'daily' => array()
        );

        // Retain the private idempotency marker across a reset. If a
        // confirmed handoff was already counted but its journal could not
        // be cleared, retrying it must not resurrect that deleted count.
        try {
            $previous = jukeboxLoadStats();
        } catch (Throwable $error) {
            return jukeboxError('Statistics storage unavailable.', 503);
        }
        if (is_string($previous['lastAdvanceToken'] ?? null)) {
            $stats['lastAdvanceToken'] = $previous['lastAdvanceToken'];
        }

        if (!jukeboxSaveStats($stats, null, true)) {
            return jukeboxError('Unable to reset jukebox statistics.');
        }

        // The original JSON was retained as a migration archive. A reset
        // explicitly deletes it as well as the active SQLite history.
        $archive = jukeboxDataFile('stats.json');
        if ((file_exists($archive) || is_link($archive)) && !@unlink($archive)) {
            jukeboxLog('Statistics reset could not remove the legacy archive.');
            return jukeboxError('Statistics reset could not remove the legacy archive.', 503);
        }
        return json(array('success' => true));
    } finally {
        jukeboxReleasePlaybackLock($playbackLock);
    }
}

/*
 * --------------------------------------------------------------------------
 * Load queue
 * --------------------------------------------------------------------------
 */

function jukeboxLoadQueue()
{
    if (!file_exists(jukeboxDataFile('queue.json'))) {
        return array();
    }

    $contents = @file_get_contents(jukeboxDataFile('queue.json'));
    if ($contents === false) {
        return null;
    }

    // Decode without associative arrays first: a JSON object is not a queue.
    $decoded = json_decode($contents);
    if (!is_array($decoded)) {
        return null;
    }

    $queue = json_decode($contents, true);
    if (!is_array($queue) || !array_is_list($queue)) {
        return null;
    }

    return $queue;
}

/*
 * Save to a sibling temporary file, then replace the queue atomically.
 * A failed encode/write must not truncate an existing waiting list.
 */
function jukeboxSaveQueue($queue)
{
    return jukeboxAtomicWriteJson(jukeboxDataFile('queue.json'), array_values($queue));
}

/** Shared atomic storage for queue, statistics and lockout snapshots. */
function jukeboxAtomicWriteJson($path, $value)
{
    $encoded = json_encode($value,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        return false;
    }

    return jukeboxAtomicWriteContents($path, $encoded);
}

/** Save the complete Jukebox configuration as standalone JSON. */
function jukeboxSaveConfig($path, array $config)
{
    $encoded = json_encode((object)$config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    return $encoded !== false && jukeboxAtomicWriteContents($path, $encoded . "\n");
}

function jukeboxAtomicWriteContents($path, $encoded)
{
    $temporary = @tempnam(dirname($path), '.jukebox-state-');
    if ($temporary === false) {
        return false;
    }

    try {
        if (realpath(dirname($temporary)) !== realpath(dirname($path))) {
            return false;
        }
        if (@file_put_contents($temporary, $encoded) !== strlen($encoded)) {
            return false;
        }

        // Use private permissions on initial saves,
        // and preserve the existing file's mode on subsequent updates.
        $mode = is_file($path)
            ? @fileperms($path)
            : 0600;
        if ($mode !== false) {
            @chmod($temporary, $mode & 0777);
        }

        return @rename($temporary, $path);
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}

/*
 * --------------------------------------------------------------------------
 * Clear queue
 * --------------------------------------------------------------------------
 */
function jukeboxClearQueue()
{
    $queue = jukeboxLoadQueue();
    $advance = jukeboxLoadAdvanceState();
    if (!jukeboxSaveQueue([])) return false;
    if (is_array($queue) && is_array($advance)) {
        foreach ($queue as $item) {
            if ($advance !== [] && ($item['advanceToken'] ?? null) === $advance['token']) continue;
            jukeboxRecordCancellation($item);
        }
    }
    return true;
}

/**
 * Save settings under the same lock as playback and queue mutations.
 * Disabling never stops active media. Clear before re-enabling so that
 * selections retained by an older installation cannot unexpectedly play.
 */
function jukeboxSaveAdminConfig($configFile, array $newConfig)
{
    $lock = jukeboxAcquirePlaybackLock();
    if ($lock === false) {
        return ['success' => false, 'httpCode' => 503,
            'message' => 'The jukebox is busy. Please save again.'];
    }

    try {
        // Do not create competing settings if the updated source was loaded
        // before the migration hook (or if the hook found a conflict).
        $legacy = jukeboxLegacyConfigFile($configFile);
        if ($legacy !== null && (file_exists($legacy) || is_link($legacy))) {
            return ['success' => false, 'httpCode' => 503,
                'message' => 'Run the Jukebox installer to migrate existing settings before saving.'];
        }
        $oldConfig = jukeboxReadConfig($configFile);
        $newConfig = jukeboxTrackCategoryAddedDates($oldConfig, $newConfig, time());
        $queueEnabled = !empty($newConfig['queueEnabled']);
        $effectiveConfig = jukeboxMergeConfig($newConfig);
        $oldAvailable = !empty($oldConfig['enabled']) && jukeboxIsWithinSchedule($oldConfig);
        $newAvailable = !empty($effectiveConfig['enabled']) && jukeboxIsWithinSchedule($effectiveConfig);

        if ($queueEnabled && (empty($oldConfig['queueEnabled']) ||
            (!$oldAvailable && $newAvailable)) && !jukeboxClearQueue()) {
            return ['success' => false, 'httpCode' => 400,
                'message' => 'Unable to clear the old queue. Previous settings remain active.'];
        }

        if (!jukeboxSaveConfig($configFile, $newConfig)) {
            return ['success' => false, 'httpCode' => 400,
                'message' => 'Unable to save jukebox settings.'];
        }

        $discardWaiting = !$queueEnabled || !$newAvailable ||
            ($oldConfig['contentType'] ?? 'sequence') !== ($effectiveConfig['contentType'] ?? 'sequence');
        if ($discardWaiting && !jukeboxClearQueue()) {
            // The settings remain saved even if clearing the queue fails.
            return ['success' => false, 'httpCode' => 400,
                'message' => !$queueEnabled
                    ? 'Settings saved, but unable to clear the queue. Queueing is disabled; please save again.'
                    : 'Settings saved, but unable to clear the unavailable jukebox queue. Please save again.'];
        }

        $result = ['success' => true, 'httpCode' => 200,
            'message' => 'Jukebox settings saved.'];
        // FPP cannot cancel a submitted insertion. Keep its journal even
        // if the waiting queue was discarded or the configuration changed.
        if ($discardWaiting) {
            $result = array_merge($result, jukeboxAdvanceAdminNotice());
            if (!empty($result['pendingInsertion'])) {
                $result['message'] .= ' A song already handed to FPP may still play.';
            }
        }
        return $result;
    } finally {
        jukeboxReleasePlaybackLock($lock);
    }
}

/** Called with the playback lock held. Never stops active media. */
function jukeboxDiscardDisabledQueue()
{
    if (!jukeboxClearQueue()) {
        return jukeboxError('Unable to clear the disabled jukebox queue.');
    }

    return json(array_merge(array(
        'success' => true,
        'queued' => false,
        'queueEnabled' => false,
        'queueLength' => 0,
        'message' => 'Queue is disabled.'
    ), jukeboxAdvanceAdminNotice()));
}

/*
 * --------------------------------------------------------------------------
 * Play next queued sequence
 * --------------------------------------------------------------------------
 */

/**
 * Called with the playback lock held. Never stops currently playing media.
 */
function jukeboxDiscardUnavailableQueue($config)
{
    if (!jukeboxClearQueue()) {
        return jukeboxError('Unable to clear the jukebox queue.');
    }

    return json(array_merge(array(
        'success' => true,
        'queued' => false,
        'available' => false,
        'enabled' => !empty($config['enabled']),
        'scheduled' => jukeboxIsWithinSchedule($config),
        'queueLength' => 0,
        'message' => 'Jukebox is no longer available.'
    ), jukeboxAdvanceAdminNotice()));
}

/**
 * Plan an after-current insertion without sending a command or changing
 * queue/statistics state. Only configured playlist backgrounds are eligible.
 *
 * A caller must hold the shared playback lock, recheck availability and
 * track an outstanding insertion before actually executing this plan.
 */
function jukeboxAdvanceQueuePlan($config, $status, $queue)
{
    if (
        empty($config['enabled']) ||
        empty($config['queueEnabled']) ||
        !jukeboxIsWithinSchedule($config) ||
        ($config['backgroundType'] ?? 'sequence') !== 'playlist' ||
        !is_string($config['backgroundSequence'] ?? null) ||
        $config['backgroundSequence'] === '' ||
        !is_array($status) ||
        ($status['status_name'] ?? '') !== 'playing' ||
        !empty($status['global_pause']['active']) ||
        jukeboxStatusIsBackgroundPlaying($config, $status) ||
        !is_array($queue) ||
        !array_is_list($queue) ||
        empty($queue) ||
        !is_array($config['sequences'] ?? null)
    ) {
        return null;
    }

    // FPP reports seconds_remaining as a number or a numeric string.
    // Do not guess when the timing is missing, malformed or already zero.
    $secondsRemaining = $status['seconds_remaining'] ?? null;
    if (
        !(is_int($secondsRemaining) ||
            (is_string($secondsRemaining) && preg_match('/\A[0-9]+\z/', $secondsRemaining) === 1)) ||
        (int) $secondsRemaining < 1 ||
        (int) $secondsRemaining > 3
    ) {
        return null;
    }

    // FPP reports whole seconds. Allow one additional second for rounding
    // and avoid committing a song that may start outside scheduled hours.
    if (!jukeboxIsWithinSchedule($config, time() + (int) $secondsRemaining + 1)) {
        return null;
    }

    $contentType = $config['contentType'] ?? 'sequence';
    if (!in_array($contentType, ['sequence', 'video'], true)) {
        return null;
    }

    // A named FPP playlist is not an inserted guest selection.
    if (($status['current_playlist']['generated'] ?? null) === false ||
        ($contentType === 'video' && ($status['media_playing'] ?? false) !== true)) {
        return null;
    }

    $currentFilename = jukeboxReportedContentFilename($status, $contentType);
    $next = $queue[0];
    if (
        !jukeboxIsValidContentFilename($currentFilename) ||
        !is_array($next) ||
        !jukeboxIsValidContentFilename($next['sequence'] ?? null) ||
        !is_string($next['title'] ?? null) ||
        !is_string($next['artwork'] ?? null) ||
        $next['sequence'] === $config['backgroundSequence']
    ) {
        return null;
    }

    // Confirm both the current guest and the FIFO head against enabled
    // selections. Do not skip an invalid head or advance unrelated FPP media.
    $normalize = static function ($filename) use ($contentType) {
        return $contentType === 'video' ? $filename : preg_replace('/\.fseq$/i', '', $filename);
    };
    $current = null;
    $nextEnabled = false;
    foreach ($config['sequences'] ?? [] as $selection) {
        if (!is_array($selection) || empty($selection['enabled']) ||
            !jukeboxIsValidContentFilename($selection['sequence'] ?? null) ||
            $selection['sequence'] === $config['backgroundSequence']) {
            continue;
        }

        if ($normalize($selection['sequence']) === $normalize($currentFilename)) {
            $current = $selection['sequence'];
        }
        if ($selection['sequence'] === $next['sequence']) {
            $nextEnabled = true;
        }
    }
    if ($current === null || !$nextEnabled) {
        return null;
    }

    return [
        'currentSequence' => $current,
        'next' => $next,
        'contentType' => $contentType,
        'secondsRemaining' => (int) $secondsRemaining,
        'url' => jukeboxPlaybackUrl($next['sequence'], $contentType, 'playlist', true, true)
    ];
}

/**
 * Without a verified playback-instance identifier, two consecutive plays
 * of the same content cannot be distinguished by FPP's filename alone.
 */
function jukeboxAdvanceIsDistinct($plan)
{
    $normalize = static function ($filename) use ($plan) {
        return $plan['contentType'] === 'video' ? $filename :
            preg_replace('/\.fseq$/i', '', $filename);
    };
    return $normalize($plan['currentSequence']) !== $normalize($plan['next']['sequence']);
}

/**
 * Read the shared handoff journal. An empty journal is not the same as an
 * unreadable one: never submit another insertion when state is uncertain.
 */
function jukeboxLoadAdvanceState()
{
    if (!file_exists(jukeboxDataFile('advance.json'))) {
        return [];
    }
    $raw = @file_get_contents(jukeboxDataFile('advance.json'));
    $state = $raw === false ? null : json_decode($raw, true);
    if ($state === [] && is_array(json_decode($raw))) {
        return [];
    }
    if (
        !is_array($state) ||
        !is_string($state['token'] ?? null) ||
        preg_match('/\A[a-f0-9]{32}\z/', $state['token']) !== 1 ||
        !in_array($state['phase'] ?? null, ['pending', 'confirmed'], true) ||
        !jukeboxIsValidContentFilename($state['currentSequence'] ?? null) ||
        !jukeboxIsValidContentFilename($state['nextSequence'] ?? null) ||
        (isset($state['nextTitle']) && !is_string($state['nextTitle'])) ||
        (isset($state['nextArtwork']) && !is_string($state['nextArtwork'])) ||
        !in_array($state['contentType'] ?? null, ['sequence', 'video'], true) ||
        !is_string($state['backgroundPlaylist'] ?? null) ||
        !is_int($state['issuedAt'] ?? null)
    ) {
        return null;
    }
    return $state;
}

/** Read-only metadata for queue and administrative responses. */
function jukeboxAdvanceAdminNotice()
{
    $state = jukeboxLoadAdvanceState();
    if ($state === null) {
        return ['pendingInsertionUnknown' => true];
    }
    return $state === [] ? [] : [
        'pendingInsertion' => true,
        'pendingSequence' => $state['nextSequence'],
    ];
}

function jukeboxSaveAdvanceState($state)
{
    return jukeboxAtomicWriteJson(jukeboxDataFile('advance.json'), $state);
}

/**
 * Complete a confirmed journal entry under the playback lock. Remove only
 * the reserved queue item, not a later entry with the same sequence name.
 * Persist confirmation first so retries can finish even after playback ends.
 */
function jukeboxFinishAdvance($state)
{
    $queue = jukeboxLoadQueue();
    if ($queue === null) {
        return jukeboxError('Unable to read the jukebox queue.');
    }
    foreach ($queue as $index => $item) {
        if (($item['advanceToken'] ?? null) === $state['token']) {
            array_splice($queue, $index, 1);
            if (!jukeboxSaveQueue($queue)) {
                return jukeboxError('Unable to remove the started queue item.');
            }
            break;
        }
    }
    if (!jukeboxRecordPlay($state['nextSequence'], $state['token'], $state['queuedAt'] ?? null, $state['requestId'] ?? null)) {
        return jukeboxError('Unable to record the started queue item.');
    }
    if (!jukeboxSaveAdvanceState([])) {
        return jukeboxError('Unable to complete the pending insertion.');
    }
    return json(['success' => true, 'advanceState' => 'started',
        'sequence' => $state['nextSequence'],
        'title' => $state['nextTitle'] ?? $state['nextSequence'],
        'artwork' => !empty($state['nextArtwork']) ? jukeboxMediaUrl($state['nextArtwork']) : null,
        'queueLength' => count($queue)]);
}

/**
 * Reconcile a previously submitted insertion with actual FPP playback.
 * Missing status or an ambiguous command response must not cause a resend.
 */
function jukeboxReconcileAdvance($state, $status)
{
    if ($state['phase'] === 'confirmed') {
        return jukeboxFinishAdvance($state);
    }

    $normalize = static function ($filename) use ($state) {
        return $state['contentType'] === 'video' ? $filename :
            preg_replace('/\.fseq$/i', '', $filename);
    };
    $reported = jukeboxReportedContentFilename($status, $state['contentType']);
    $isPlaying = ($status['status_name'] ?? '') === 'playing';
    $background = jukeboxStatusIsBackgroundPlaying([
        'backgroundType' => 'playlist', 'backgroundSequence' => $state['backgroundPlaylist']
    ], $status);

    if ($isPlaying && !$background && $reported !== '' &&
        $normalize($reported) === $normalize($state['nextSequence']) &&
        ($state['contentType'] !== 'video' || ($status['media_playing'] ?? false) === true) &&
        ($status['current_playlist']['generated'] ?? null) !== false) {
        $state['phase'] = 'confirmed';
        if (!jukeboxSaveAdvanceState($state)) {
            return jukeboxError('Unable to confirm the pending insertion.');
        }
        return jukeboxFinishAdvance($state);
    }

    // The command may have been accepted even after a failed HTTP response.
    // Leave a grace period for FPP to turn over before permitting fallback.
    // Do not discard a pending insertion just because a different guest is
    // playing, the player is paused, or its status is unavailable.
    if (time() - $state['issuedAt'] >= 8 &&
        (($status['status_name'] ?? '') === 'idle' || ($isPlaying && $background))) {
        // Leave the queue untouched. The reservation token is inert after
        // the journal is cleared, and will be replaced on a future reserve.
        // Removing it first would risk losing identity if journal clearing
        // failed and FPP then reports that the pending song did start.
        if (!jukeboxSaveAdvanceState([])) {
            return jukeboxError('Unable to release the pending insertion.');
        }
        return json(['success' => true, 'advanceState' => 'fallback']);
    }

    return json(['success' => true, 'advanceState' => 'pending']);
}

/**
 * Shared touchscreen worker. The server, not the browser, decides if a
 * handoff can be submitted, reconciled or released for normal progression.
 */
function jukeboxProcessAdvanceQueue()
{
    if (($rejection = jukeboxMutationRejection()) !== null) {
        return jukeboxError($rejection[1], $rejection[0]);
    }
    $lock = jukeboxAcquirePlaybackLock();
    if ($lock === false) {
        return jukeboxPlaybackBusyError();
    }

    try {
        $state = jukeboxLoadAdvanceState();
        if ($state === null) {
            return jukeboxError('Unable to read the pending insertion.');
        }
        $config = jukeboxLoadConfig();
        if (empty($config['enabled']) || empty($config['queueEnabled']) ||
            !jukeboxIsWithinSchedule($config)) {
            // Clear only waiting work, never the journal. The submitted
            // song may still start, even after closing scheduled hours.
            if (jukeboxLoadQueue() !== [] && !jukeboxClearQueue()) {
                return jukeboxError('Unable to clear the unavailable jukebox queue.');
            }
            if ($state === []) {
                return json(['success' => true, 'advanceState' => 'ineligible']);
            }
        }

        if (($state['phase'] ?? null) === 'confirmed') {
            return jukeboxFinishAdvance($state);
        }
        $status = jukeboxReadFppStatus(1);
        if ($status === null) {
            return jukeboxPlaybackStatusError();
        }
        if ($state !== []) {
            return jukeboxReconcileAdvance($state, $status);
        }

        $config = jukeboxLoadConfig();
        $queue = jukeboxLoadQueue();
        if ($queue === null) {
            return jukeboxError('Unable to read the jukebox queue.');
        }
        $plan = jukeboxAdvanceQueuePlan($config, $status, $queue);
        if ($plan === null) {
            return json(['success' => true, 'advanceState' => 'ineligible']);
        }

        // The reported filename cannot distinguish consecutive plays of the
        // same content. Use ordinary queue progression for that case until
        // a reliable FPP playback-instance identifier has been validated.
        if (!jukeboxAdvanceIsDistinct($plan)) {
            return json(['success' => true, 'advanceState' => 'ineligible']);
        }

        // Reserve a unique queue entry and durably journal the command
        // BEFORE sending it. A worker crash or timeout must not overwrite
        // FPP's single pending insertion slot with another request.
        $token = bin2hex(random_bytes(16));
        $queue[0]['advanceToken'] = $token;
        if (!jukeboxSaveQueue($queue)) {
            return jukeboxError('Unable to reserve the next queue item.');
        }
        $state = [
            'token' => $token,
            'phase' => 'pending',
            'currentSequence' => $plan['currentSequence'],
            'nextSequence' => $plan['next']['sequence'],
            'nextTitle' => $plan['next']['title'],
            'nextArtwork' => $plan['next']['artwork'],
            'contentType' => $plan['contentType'],
            'backgroundPlaylist' => $config['backgroundSequence'],
            'issuedAt' => time(),
            'queuedAt' => $queue[0]['queuedAt'] ?? null,
            'requestId' => $queue[0]['requestId'] ?? null,
        ];
        if (!jukeboxSaveAdvanceState($state)) {
            return jukeboxError('Unable to save the pending insertion.');
        }

        // Check settings and the schedule again immediately before the
        // irreversible command. A journal saved but never sent can safely
        // be released; no FPP command has been attempted yet.
        $freshConfig = jukeboxLoadConfig();
        $freshPlan = jukeboxAdvanceQueuePlan($freshConfig, $status, $queue);
        if ($freshPlan === null || $freshPlan['url'] !== $plan['url'] ||
            $freshConfig['backgroundSequence'] !== $config['backgroundSequence'] ||
            !jukeboxAdvanceIsDistinct($freshPlan)) {
            if (!jukeboxSaveAdvanceState([])) {
                return jukeboxError('Unable to release the unsent insertion.');
            }
            return json(['success' => true, 'advanceState' => 'ineligible']);
        }

        // Never retry a command solely because the HTTP response failed.
        $result = jukeboxFppRequest($plan['url'], 1);
        return json(['success' => true, 'advanceState' => 'pending',
            'accepted' => $result['success']]);
    } finally {
        jukeboxReleasePlaybackLock($lock);
    }
}

function jukeboxPlayNextQueued()
{
    if (($rejection = jukeboxMutationRejection()) !== null) {
        return jukeboxError($rejection[1], $rejection[0]);
    }
    // Prevent concurrent playback and queue processing.
    $playbackLock = jukeboxAcquirePlaybackLock();

    if ($playbackLock === false) {
        return jukeboxPlaybackBusyError();
    }

    try {
        $config = jukeboxLoadConfig();

        /*
     * Do not start another queued song if
     * the jukebox is no longer available.
     *
     * Clear anything still waiting so the
     * Background Sequence can take over.
     */
        if (
            empty($config['enabled']) ||
            !jukeboxIsWithinSchedule($config)
        ) {
            return jukeboxDiscardUnavailableQueue($config);
        }

        if (empty($config['queueEnabled'])) {
            // Even a delayed request after an external settings change
            // must discard disabled waiting entries without starting FPP.
            return jukeboxDiscardDisabledQueue();
        }

        $queue = jukeboxLoadQueue();
        if ($queue === null) {
            return jukeboxError('Unable to read the jukebox queue.');
        }

        $advanceState = jukeboxLoadAdvanceState();
        if ($advanceState === null) {
            return jukeboxError('Unable to read the pending insertion.');
        }
        if ($advanceState !== []) {
            // FPP may be turning over from the previous song. Never issue
            // an immediate command while its after-current slot is committed.
            return json(array_merge([
                'success' => true, 'queued' => false, 'alreadyPlaying' => true,
                'message' => 'A queued song has already been handed to FPP.'
            ], jukeboxAdvanceAdminNotice()));
        }

        // Nothing waiting.
        if (empty($queue)) {
            return json(array(
                'success' => true,
                'queued' => false,
                'message' => 'Queue is empty.'
            ));
        }

        // An unavailable status is not proof that FPP is idle.
        $playbackState = jukeboxPlaybackState();
        if ($playbackState === null) {
            return jukeboxPlaybackStatusError();
        }

        if ($playbackState === 'guest') {
            // Another tablet may already have started the next queued song.
            return json(array(
                'success' => true,
                'queued' => false,
                'alreadyPlaying' => true,
                'message' => 'A jukebox song is already playing.'
            ));
        }

        // FPP status checks may have taken us across the schedule boundary.
        $config = jukeboxLoadConfig();
        if (empty($config['enabled']) || !jukeboxIsWithinSchedule($config)) {
            return jukeboxDiscardUnavailableQueue($config);
        }

        if (empty($config['queueEnabled'])) {
            return jukeboxDiscardDisabledQueue();
        }

        // Reject an invalid stored filename without losing the queue entry.
        if (!jukeboxIsValidContentFilename($queue[0]['sequence'] ?? null)) {
            return jukeboxError('Invalid queued sequence filename.');
        }

        if (!is_string($queue[0]['title'] ?? null) ||
            !is_string($queue[0]['artwork'] ?? null)) {
            return jukeboxError('Invalid queued selection details.');
        }

        // Get the first item in the queue.
        $next = array_shift(
            $queue
        );

        /*
     * Save the queue immediately.
     *
     * The item has now been removed from the queue.
     */
        if (
            !jukeboxSaveQueue(
                $queue
            )
        ) {
            return jukeboxError(
                'Unable to update the jukebox queue.'
            );
        }

        /*
     * Determine the type of visitor-selectable
     * content and how the Background has been
     * configured.
     */
        $contentType =
            $config['contentType']
            ?? 'sequence';

        $backgroundType =
            $config['backgroundType']
            ?? 'sequence';

        $hasBackground = !empty($config['backgroundSequence']);

        $url = jukeboxPlaybackUrl(
            $next['sequence'], $contentType, $backgroundType, $hasBackground
        );
        $result = jukeboxFppRequest($url);

        // FPP rejected the playback request.
        if (
            !$result['success'] ||
            !jukeboxVerifyPlayback(
                $next['sequence'],
                3000,
                $contentType
            )
        ) {
            // Put it back at the front of the queue.
            array_unshift(
                $queue,
                $next
            );

            if (!jukeboxSaveQueue($queue)) {
                jukeboxLog('FPP Jukebox: Unable to restore failed queued selection.');
                return jukeboxError('Unable to restore the queued selection after playback failed.');
            }

            return jukeboxError(
                $contentType === 'video'
                    ? 'Unable to start the queued video.'
                    : 'Unable to start the queued sequence.'
            );
        }

        // Record the queued song as played
        jukeboxRecordPlay(
            $next['sequence'], null, $next['queuedAt'] ?? null, $next['requestId'] ?? null
        );

        return json(array(
            'success' => true,
            'queued' => true,
            'sequence' => $next['sequence'],
            'title' => $next['title'],
            'artwork' => 'api/file/' . $next['artwork'],
            'queueLength' => count($queue)
        ));
    } finally {
        jukeboxReleasePlaybackLock($playbackLock);
    }
}

// Get jukebox queue
function jukeboxGetQueue()
{
    $queue = jukeboxLoadQueue();
    if ($queue === null) {
        return jukeboxError('Unable to read the jukebox queue.');
    }

    $config = jukeboxLoadConfig();

    $queueLimit =
        max(
            1,
            (int)(
                $config['queueLimit']
                ?? 5
            )
        );

    // Hide the private reservation identifier; only expose whether this
    // particular row is committed, even when duplicate titles exist.
    $advanceState = jukeboxLoadAdvanceState();
    foreach ($queue as &$item) {
        if (!is_array($item)) {
            continue;
        }
        if (isset($item['advanceToken']) && is_array($advanceState) && $advanceState !== [] &&
            $item['advanceToken'] === $advanceState['token']) {
            $item['committed'] = true;
        }
        // These are private bookkeeping fields, not touchscreen/Online data.
        unset($item['advanceToken'], $item['requestId'], $item['queuedAt']);
    }
    unset($item);

    return json(array_merge(array(
        'success' => true,
        'queue' => $queue,
        'queueLength' => count($queue),
        'queueLimit' => $queueLimit
    ), jukeboxAdvanceAdminNotice()));
}

// Remove queue item
function jukeboxRemoveQueueItem()
{
    if (($rejection = jukeboxMutationRejection()) !== null) {
        return jukeboxError($rejection[1], $rejection[0]);
    }
    $input =
        json_decode(
            file_get_contents('php://input'),
            true
        );

    // Only a JSON integer is a valid position; do not coerce strings,
    // floats, booleans or arrays to index zero.
    $index = $input['index'] ?? null;
    if (!is_int($index) || $index < 0) {
        return jukeboxError('Invalid queue item index.');
    }

    $expectedSequence = $input['expectedSequence'] ?? null;
    if ($expectedSequence !== null && !is_string($expectedSequence)) {
        return jukeboxError('Invalid expected queue item.');
    }

    // Acquire lock before loading the queue.
    $playbackLock = jukeboxAcquirePlaybackLock();

    if ($playbackLock === false) {
        return jukeboxPlaybackBusyError();
    }

    try {
        $queue = jukeboxLoadQueue();
        if ($queue === null) {
            return jukeboxError('Unable to read the jukebox queue.');
        }

        // Make sure the requested item exists.
        if (
            $index < 0 ||
            !isset($queue[$index])
        ) {
            return jukeboxError(
                'Queue item not found.'
            );
        }

        if ($expectedSequence !== null &&
            ($queue[$index]['sequence'] ?? null) !== $expectedSequence) {
            return jukeboxError('The queue has changed. Please refresh and try again.', 409);
        }

        $advanceState = jukeboxLoadAdvanceState();
        if ($advanceState === null) {
            return jukeboxError('Unable to read the pending insertion.');
        }
        if ($advanceState !== [] &&
            ($queue[$index]['advanceToken'] ?? null) === $advanceState['token']) {
            return jukeboxError('This song has already been handed to FPP and cannot be cancelled.', 409);
        }

        $removed = $queue[$index];
        // Remove the item.
        array_splice(
            $queue,
            $index,
            1
        );

        // Save the updated queue.
        if (
            !jukeboxSaveQueue(
                $queue
            )
        ) {
            return jukeboxError(
                'Unable to update the queue.'
            );
        }

        jukeboxRecordCancellation($removed);
        return json(array(
            'success' => true,
            'queueLength' => count($queue)
        ));
    } finally {
        jukeboxReleasePlaybackLock($playbackLock);
    }
}

/**
 * Check whether FPP is currently playing the
 * configured Background Sequence.
 *
 * @return bool
 */
/**
 * Evaluate a single FPP status snapshot for both API queue decisions and
 * touchscreen playback recovery. Never classify idle playback as background.
 */
function jukeboxStatusIsBackgroundPlaying($config, $status)
{
    $backgroundType = $config['backgroundType'] ?? 'sequence';
    $backgroundItem = $config['backgroundSequence'] ?? '';

    if (
        !is_string($backgroundItem) ||
        $backgroundItem === '' ||
        !is_array($status) ||
        empty($status['status_name']) ||
        $status['status_name'] === 'idle'
    ) {
        return false;
    }

    // Standalone video is identified by the media currently playing.
    // The playlist name need not match the actual media filename.
    if ($backgroundType === 'video') {
        return (
            ($status['current_playlist']['type'] ?? '') === 'media' &&
            ($status['media_playing'] ?? false) === true &&
            jukeboxFilenameFromPath($status['current_song'] ?? '') === $backgroundItem
        );
    }

    $currentPlaylist = $status['current_playlist']['playlist'] ?? '';

    if (!is_string($currentPlaylist) || $currentPlaylist === '') {
        return false;
    }

    // A named playlist must match exactly; filenames are not playlist names.
    if ($backgroundType === 'playlist') {
        return $currentPlaylist === $backgroundItem;
    }

    // Standalone sequences may be reported with or without .fseq.
    return preg_replace('/\.fseq$/i', '', $currentPlaylist) ===
        preg_replace('/\.fseq$/i', '', $backgroundItem);
}

function jukeboxIsBackgroundPlaying()
{
    $config = jukeboxLoadConfig();

    if (($config['backgroundSequence'] ?? '') === '') {
        return false;
    }

    $status = jukeboxReadFppStatus();
    if ($status === null) {
        return null;
    }

    return jukeboxStatusIsBackgroundPlaying($config, $status);
}

/**
 * Clear the jukebox queue via the API.
 *
 * This does not stop the sequence that is
 * currently playing. It only removes songs
 * waiting in the queue.
 */
function jukeboxClearQueueApi()
{
    if (($rejection = jukeboxMutationRejection()) !== null) {
        return jukeboxError($rejection[1], $rejection[0]);
    }
    $playbackLock = jukeboxAcquirePlaybackLock();

    if ($playbackLock === false) {
        return jukeboxPlaybackBusyError();
    }

    try {
        $input = json_decode(file_get_contents('php://input'), true);
        $onlyIfUnavailable = ($input['onlyIfUnavailable'] ?? false) === true;

        // A delayed touchscreen request must not clear a new window's queue.
        // The administration clear command remains unconditional.
        if ($onlyIfUnavailable) {
            $config = jukeboxLoadConfig();
            if (!empty($config['enabled']) && jukeboxIsWithinSchedule($config)) {
                $queue = jukeboxLoadQueue();
                if ($queue === null) {
                    return jukeboxError('Unable to read the jukebox queue.');
                }
                return json(array(
                    'success' => true,
                    'cleared' => false,
                    'available' => true,
                    'queueLength' => count($queue)
                ));
            }
        }

        if (!jukeboxClearQueue()) {
            return jukeboxError(
                'Unable to clear the jukebox queue.'
            );
        }

        // Clearing waiting work does not cancel the FPP insertion.
        return json(array_merge(array(
            'success' => true,
            'queueLength' => 0,
            'cleared' => true
        ), jukeboxAdvanceAdminNotice()));
    } finally {
        jukeboxReleasePlaybackLock($playbackLock);
    }
}

/**
 * Get the remaining shared lockout time.
 */
function jukeboxGetLockoutRemaining()
{
    if (!is_file(jukeboxRuntimeDirectory() . '/lockout.json')) {
        return 0;
    }

    $data = json_decode(
        @file_get_contents(jukeboxRuntimeDirectory() . '/lockout.json'),
        true
    );

    if (!is_array($data)) {
        return 0;
    }

    $expiresAt = (int)($data['expiresAt'] ?? 0);

    return max(0, $expiresAt - time());
}

/**
 * Start the shared lockout.
 */
function jukeboxStartSharedLockout($seconds)
{
    $seconds = max(0, (int)$seconds);

    $data = [
        'expiresAt' => time() + $seconds
    ];

    return jukeboxEnsureRuntimeDirectory() && jukeboxAtomicWriteJson(jukeboxRuntimeDirectory() . '/lockout.json', $data);
}

/**
 * Clear the shared lockout.
 *
 * Used when playback fails after reserving a lockout.
 */
function jukeboxClearSharedLockout()
{
    return jukeboxStartSharedLockout(0);
}
