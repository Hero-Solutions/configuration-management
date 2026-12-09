<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
}

// The Datahub checkout and shared directory are siblings, even through /opt/datahub.
const KMSKA_SHARED = __DIR__ . '/../shared';

function kmskaDatabase(): PDO
{
    $settings = json_decode(file_get_contents(KMSKA_SHARED . '/kmska.json'), true, 512, JSON_THROW_ON_ERROR);
    $db = $settings['database'];

    return new PDO($db['dsn'], $db['username'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_STRINGIFY_FETCHES => true,
    ]);
}

// Readers must never see a partially written export.
function publishKmskaFile(string $path, string $contents, int $mode): void
{
    $temp = tempnam(dirname($path), '.export-');
    if ($temp === false) {
        throw new RuntimeException("Cannot create temporary file for $path");
    }
    try {
        if (file_put_contents($temp, $contents) !== strlen($contents)
            || !chmod($temp, $mode) || !rename($temp, $path)) {
            throw new RuntimeException("Cannot publish $path");
        }
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

function publishKmskaJson(string $name, array $data): void
{
    // An empty result must never replace the last good export.
    if ($data !== []) {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        publishKmskaFile(KMSKA_SHARED . '/kmska-json/' . $name, $json, 0640);
    }
}

function sendKmskaJson(string $name): void
{
    header('Content-Type: application/json; charset=utf-8');
    $path = KMSKA_SHARED . "/kmska-json/$name.json";
    if (!is_file($path) || !readfile($path)) {
        http_response_code(503);
    }
}
