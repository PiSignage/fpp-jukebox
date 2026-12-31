<?php

/**
 * Shared configuration defaults and loading for the touchscreen API and admin.
 * Saved lists replace defaults; nested settings inherit missing fields.
 */
function jukeboxDefaultConfig()
{
    return array(
        'enabled' => true,
        'title' => 'Jukebox',
        'scheduleEnabled' => false,
        'schedules' => [
            [
                'start' => '18:00',
                'end' => '20:00'
            ]
        ],
        'lockoutSeconds' => 30,
        'lockoutStarts' => 'play',
        'queueEnabled' => false,
        'queueLimit' => 5,
        'allowDuplicateQueueSongs' => false,
        "contentType" => "sequence",
        "backgroundType" => "sequence",
        "backgroundSequence" => "",
        "clockFormat" => "24",
        "showSongProgress" => true,
        "qrcode" => [
            "enabled" => false,
            "buttonText" => "Support Our Charity",
            "title" => "Support Our Charity",
            "url" => "",
            "message" => "Scan the QR code with your phone to visit our page.",
        ],
        "theme" => [
            "preset" => "default",
            "background" => "#111111",
            "cardBackground" => "#222222",
            "panelBackground" => "#252525",
            "text" => "#ffffff",
            "accent" => "#ffffff",
            "accentText" => "#000000",
            "playingBorder" => "#ffffff",
            "queuedBorder" => "#b0b0b0",
        ],
        "ui" => [
            "layout" => "grid",
            "highlightPlaying" => true,
            "highlightQueued" => true,
            "showQueuePositions" => true,
            "showMostPopular" => true,
            "hideClock" => false,
            "hideAttractScreen" => false,
        ],
        'sequences' => array()
    );
}

function jukeboxMergeConfig(array $saved)
{
    $defaults = jukeboxDefaultConfig();

    // Some older installation files used jukeboxTitle.
    if (!array_key_exists('title', $saved) &&
        isset($saved['jukeboxTitle']) && is_string($saved['jukeboxTitle'])) {
        $saved['title'] = $saved['jukeboxTitle'];
    }

    // Preserve unknown settings for compatibility with other plugin versions.
    $config = array_replace($defaults, $saved);

    foreach (['schedules', 'sequences'] as $key) {
        // Do not merge array indexes: an empty saved list is intentional.
        // A malformed list container must not silently activate a default row.
        if (array_key_exists($key, $saved) &&
            (!is_array($saved[$key]) || !array_is_list($saved[$key]))) {
            $config[$key] = [];
        }
    }

    foreach (['qrcode', 'theme', 'ui'] as $key) {
        $group = $saved[$key] ?? [];
        if (!is_array($group) || ($group !== [] && array_is_list($group))) {
            $group = [];
        }
        $config[$key] = array_replace($defaults[$key], $group);
    }

    foreach (['playingBorder' => 'accent', 'queuedBorder' => 'text'] as $key => $fallback) {
        $colour = $saved['theme'][$key] ?? null;
        if (!is_string($colour) || !preg_match('/^#[0-9a-fA-F]{6}$/D', $colour)) {
            $colour = ($config['theme']['preset'] === 'custom') ? $config['theme'][$fallback] : $defaults['theme'][$key];
        }
        $config['theme'][$key] = is_string($colour) && preg_match('/^#[0-9a-fA-F]{6}$/D', $colour)
            ? strtolower($colour) : $defaults['theme'][$key];
    }

    if (!in_array($config['ui']['layout'], ['grid', 'list', 'split'], true)) {
        $config['ui']['layout'] = 'grid';
    }

    foreach (['highlightPlaying', 'highlightQueued', 'showQueuePositions', 'showMostPopular'] as $key) {
        if (!is_bool($config['ui'][$key])) {
            $config['ui'][$key] = $defaults['ui'][$key];
        }
    }

    return $config;
}

/** Resolve plugin paths from FPP's active settings, not the checkout location. */
function jukeboxMediaDirectory()
{
    global $settings;
    return rtrim($settings['mediaDirectory'] ?? dirname(__DIR__, 3), '/\\');
}

function jukeboxConfigFile()
{
    global $settings;
    return rtrim($settings['configDirectory'] ?? (jukeboxMediaDirectory() . '/config'), '/\\')
        . '/plugin.fpp-jukebox.json';
}

function jukeboxDataFile($name)
{
    return jukeboxMediaDirectory() . '/plugindata/fpp-jukebox/' . $name;
}

function jukeboxLegacyConfigFile($configFile)
{
    return basename($configFile) === 'plugin.fpp-jukebox.json'
        ? dirname($configFile) . '/plugin.fpp-jukebox' : null;
}

function jukeboxReadConfig($configFile)
{
    // A checkout may be updated just before the installer runs. Read the
    // previous settings, rather than briefly showing factory defaults.
    $legacy = jukeboxLegacyConfigFile($configFile);
    if (!is_file($configFile) && $legacy !== null && is_file($legacy)) {
        $configFile = $legacy;
    }
    if (!is_file($configFile)) {
        return jukeboxDefaultConfig();
    }

    $contents = @file_get_contents($configFile);
    if ($contents === false) {
        return jukeboxDefaultConfig();
    }

    // Read the temporary GC2C key/value format for backwards compatibility.
    // All new saves are standalone JSON.
    if (preg_match('/^jukeboxConfig[ \t]*=[ \t]*(.+)$/m', $contents, $match)) {
        $contents = trim($match[1]);
        if (str_starts_with($contents, '"{') && str_ends_with($contents, '}"')) {
            $contents = substr($contents, 1, -1);
        }
    }

    $saved = json_decode($contents, true);
    if (!is_array($saved) || ($saved !== [] && array_is_list($saved))) {
        return jukeboxDefaultConfig();
    }

    return jukeboxMergeConfig($saved);
}

/**
 * Only canonical 24-hour HH:MM strings are valid schedule times.
 */
function jukeboxIsValidScheduleTime($value)
{
    return is_string($value) &&
        preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $value) === 1;
}

/**
 * Return usable schedule rows in their saved order, without inventing times.
 */
function jukeboxValidScheduleRows($schedules)
{
    if (!is_array($schedules)) {
        return [];
    }

    $valid = [];
    foreach ($schedules as $schedule) {
        if (!is_array($schedule)) {
            continue;
        }

        $start = $schedule['start'] ?? null;
        $end = $schedule['end'] ?? null;

        if (jukeboxIsValidScheduleTime($start) && jukeboxIsValidScheduleTime($end)) {
            $valid[] = ['start' => $start, 'end' => $end];
        }
    }

    return $valid;
}

/**
 * Convert submitted schedule rows to the saved format.
 * Pair fields by their submitted index; never supply an implicit time window.
 */
function jukeboxSchedulesFromForm($starts, $ends)
{
    if (!is_array($starts) || !is_array($ends)) {
        return [];
    }

    $schedules = [];
    foreach ($starts as $index => $start) {
        $end = $ends[$index] ?? null;
        if (!is_string($start) || !is_string($end)) {
            continue;
        }

        $schedules[] = ['start' => trim($start), 'end' => trim($end)];
    }

    return jukeboxValidScheduleRows($schedules);
}


/**
 * Extract a filename from an FPP-reported path without locale-dependent
 * basename() behaviour or URL decoding. FPP runs on a Unix filesystem.
 */
function jukeboxFilenameFromPath($path)
{
    if (!is_string($path)) {
        return '';
    }

    $separator = strrpos($path, '/');
    return $separator === false ? $path : substr($path, $separator + 1);
}

/** Validate a single literal filename (percent signs are not decoded). */
function jukeboxIsValidContentFilename($filename)
{
    return is_string($filename) &&
        $filename !== '' &&
        $filename !== '.' &&
        $filename !== '..' &&
        strpbrk($filename, "/\\") === false &&
        preg_match('/[\x00-\x1F\x7F]/', $filename) === 0;
}


/** Verify browser origin without treating an absent Origin as LAN authentication. */
function jukeboxRequestOriginAllowed(array $server, bool $requireBrowserProof = false): bool
{
    $site = $server['HTTP_SEC_FETCH_SITE'] ?? '';
    if (!is_string($site) || !in_array($site, ['', 'same-origin', 'none'], true)) {
        return false;
    }

    $origin = $server['HTTP_ORIGIN'] ?? null;
    $referer = $server['HTTP_REFERER'] ?? null;
    if ($origin === null && $referer === null) {
        return !$requireBrowserProof || $site === 'same-origin';
    }

    $host = $server['HTTP_HOST'] ?? '';
    if (!is_string($host) || $host === '' || preg_match('/\s/', $host)
        || strpbrk($host, "/\\?#@") !== false) {
        return false;
    }
    $scheme = (!empty($server['HTTPS']) && strtolower((string)$server['HTTPS']) !== 'off')
        || (string)($server['SERVER_PORT'] ?? '') === '443' ? 'https' : 'http';
    $expected = parse_url($scheme . '://' . $host);
    if (!is_array($expected) || !isset($expected['host'])) {
        return false;
    }
    $port = $expected['port'] ?? ($scheme === 'https' ? 443 : 80);
    foreach ([$origin, $referer] as $value) {
        if ($value === null) {
            continue;
        }
        if (!is_string($value) || $value === '' || preg_match('/[\x00-\x20\x7f]/', $value)) {
            return false;
        }
        $actual = parse_url($value);
        if ($value === $origin && (isset($actual['path']) || isset($actual['query']) || isset($actual['fragment']))) {
            return false;
        }
        if (!is_array($actual) || isset($actual['user']) || isset($actual['pass'])
            || ($actual['scheme'] ?? '') !== $scheme
            || strtolower($actual['host'] ?? '') !== strtolower($expected['host'])
            || ($actual['port'] ?? ($scheme === 'https' ? 443 : 80)) !== $port) {
            return false;
        }
    }
    return true;
}

function jukeboxFormText($value, string $fallback = ''): string
{
    return is_string($value) ? trim($value) : $fallback;
}
