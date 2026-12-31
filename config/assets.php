<?php

/**
 * Version plugin-owned CSS/JS by their actual content, not their mtime.
 * The caller supplies a fixed, plugin-relative path; only safe asset
 * paths are accepted. FPP still serves the original file via plugin.php.
 */
function jukeboxAssetUrl(string $path, ?string $root = null): string
{
    if (!preg_match('~\A(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.(?:css|js)\z~D', $path)) {
        throw new InvalidArgumentException('Invalid Jukebox asset path.');
    }

    $url = '/plugin.php?plugin=fpp-jukebox&file=' . $path . '&nopage=1';
    $file = rtrim($root ?? dirname(__DIR__), '/\\') . '/' . $path;
    $hash = is_file($file) ? @hash_file('sha256', $file) : false;

    // A missing asset should retain its normal URL rather than break the
    // complete page. No invented timestamp or changing cache token.
    return $hash === false ? $url : $url . '&v=' . $hash;
}
