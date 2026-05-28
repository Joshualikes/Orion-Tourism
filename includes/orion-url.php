<?php
declare(strict_types=1);

/**
 * Web path to the directory containing the current script (e.g. "/Orion Tourism").
 * Empty string when the site lives at the server document root.
 */
function orion_base_url_path(): string
{
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $script = str_replace('\\', '/', (string) $script);
    $dir = dirname($script);
    if ($dir === '/' || $dir === '.' || $dir === '') {
        return '';
    }
    return rtrim($dir, '/');
}

/** URL path to a project asset (CSS/JS/images), safe for subfolders and spaces in folder names. */
function orion_asset_url(string $relativePath): string
{
    $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
    $base = orion_base_url_path();
    $path = $base === '' ? $relativePath : $base . '/' . $relativePath;
    return str_replace(' ', '%20', $path);
}
