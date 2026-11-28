<?php
/**
 * 发布前元数据卡点：composer.json 必须带 description/homepage/keywords/support，
 * 且 homepage/support 指向本官方 GitHub 仓库。缺字段或格式不合法则退出码 1。
 */

$composerFile = dirname(__DIR__) . '/composer.json';
$expectedRepo = 'https://github.com/volcengine/volcengine-php-sdk';

$raw = @file_get_contents($composerFile);
if ($raw === false) {
    fwrite(STDERR, "[composer-metadata-check] failed to read composer.json" . PHP_EOL);
    exit(1);
}

$meta = json_decode($raw, true);
if (json_last_error() !== JSON_ERROR_NONE || !is_array($meta)) {
    fwrite(STDERR, "[composer-metadata-check] invalid JSON in composer.json: "
        . json_last_error_msg() . PHP_EOL);
    exit(1);
}

$errors = [];

if (!isset($meta['description']) || !is_string($meta['description']) || trim($meta['description']) === '') {
    $errors[] = 'description must be a non-empty string';
}

if (!isset($meta['keywords']) || !is_array($meta['keywords']) || count($meta['keywords']) === 0) {
    $errors[] = 'keywords must be a non-empty array';
} else {
    foreach ($meta['keywords'] as $idx => $kw) {
        if (!is_string($kw) || trim($kw) === '') {
            $errors[] = "keywords[{$idx}] must be a non-empty string";
        }
    }
}

if (!isset($meta['homepage']) || !is_string($meta['homepage'])
    || ($meta['homepage'] !== $expectedRepo && strpos($meta['homepage'], $expectedRepo . '#') !== 0)) {
    $errors[] = "homepage must point to {$expectedRepo}";
}

if (!isset($meta['support']) || !is_array($meta['support'])) {
    $errors[] = 'support must be an object with issues and source URLs';
} else {
    $expectedSupport = [
        'issues' => $expectedRepo . '/issues',
        'source' => $expectedRepo,
    ];
    foreach ($expectedSupport as $link => $expectedUrl) {
        if (!isset($meta['support'][$link]) || !is_string($meta['support'][$link])
            || $meta['support'][$link] !== $expectedUrl) {
            $errors[] = "support.{$link} must be {$expectedUrl}";
        }
    }
}

if ($errors) {
    fwrite(STDERR, "[composer-metadata-check] FAILED with " . count($errors) . " issue(s):" . PHP_EOL);
    foreach ($errors as $issue) {
        fwrite(STDERR, "  - {$issue}" . PHP_EOL);
    }
    exit(1);
}

echo "[composer-metadata-check] OK" . PHP_EOL;
