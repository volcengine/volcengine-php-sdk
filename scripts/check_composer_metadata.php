<?php
/**
 * 发布前元数据卡点：composer.json 必须带 description/homepage/keywords/support，
 * 且 homepage/support 指向官方 GitHub 仓库。缺字段则退出码 1，发版流水线据此失败。
 */

$composerFile = dirname(__DIR__) . '/composer.json';
$raw = file_get_contents($composerFile);
$meta = json_decode($raw, true);

$errors = [];
if (json_last_error() !== JSON_ERROR_NONE) {
    fwrite(STDERR, "[composer-metadata-check] invalid JSON in composer.json: "
        . json_last_error_msg() . PHP_EOL);
    exit(1);
}

foreach (['description', 'homepage', 'keywords', 'support'] as $field) {
    if (!isset($meta[$field]) || $meta[$field] === '' || $meta[$field] === []) {
        $errors[] = "missing or empty {$field}";
    }
}

if (isset($meta['keywords']) && !is_array($meta['keywords'])) {
    $errors[] = 'keywords must be an array';
}
if (isset($meta['homepage']) && strpos($meta['homepage'], 'https://github.com/volcengine/') !== 0) {
    $errors[] = 'homepage must point to the official github.com/volcengine repository';
}
if (isset($meta['support'])) {
    foreach (['issues', 'source'] as $link) {
        if (empty($meta['support'][$link]) || strpos($meta['support'][$link], 'https://github.com/volcengine/') !== 0) {
            $errors[] = "support.{$link} must be an official github.com/volcengine URL";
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
