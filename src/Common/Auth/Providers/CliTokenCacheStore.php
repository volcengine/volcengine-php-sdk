<?php

namespace Volcengine\Common\Auth\Providers;

use Volcengine\Common\ApiException;

/**
 * Shared token cache protocol (common to the ve CLI and the SDKs of every
 * language) for the `console-login` and `sso` CLI caches:
 *
 *   - OAuth refresh is not locked; signin / SSO refresh does not revoke the
 *     previous refresh_token or STS credentials, so concurrent refreshes only
 *     cost extra calls.
 *   - Write-back (explicit refresh only) holds `<cache>.lock`, created with
 *     fopen mode 'x' (O_EXCL). If the lock exists and is not older than
 *     {@see LOCK_STALE_SECONDS} (by mtime) the write-back is skipped;
 *     otherwise it is treated as stale, removed and tried once more. Two
 *     processes removing the same stale lock may both write back; each
 *     write-back atomically replaces the whole file with valid credentials, so
 *     this is harmless.
 *   - After acquiring the lock the cache is read again: a missing cache (logged
 *     out) is never recreated; a changed baseline field (refreshed by another
 *     process or re-login) aborts the write-back.
 *   - The write-back patches top-level keys of the latest on-disk JSON object
 *     and keeps the raw JSON text of every other member (unknown fields, big
 *     integers), then replaces the file atomically via a temporary file in
 *     the same directory and rename. Any failure only skips the write-back.
 *   - login / logout have the highest priority: they remove `<cache>.lock`
 *     first and then write or delete the cache without waiting.
 */
class CliTokenCacheStore
{
    const LOCK_SUFFIX = '.lock';
    const LOCK_STALE_SECONDS = 10;
    const RENAME_RETRY_SECONDS = 1;

    /** Write-back skipped because another process holds the lock. */
    const COMMIT_LOCK_BUSY = 'lock_busy';
    /** Write-back skipped because the cache was removed (logout). */
    const COMMIT_GONE = 'gone';
    /** Write-back skipped because another process already updated the cache. */
    const COMMIT_CHANGED = 'changed';
    /** Write-back succeeded. */
    const COMMIT_OK = 'ok';

    /**
     * Returns the console-login cache path for $loginSession, following the
     * ve CLI naming rule `<cacheDir>/sha1(loginSession).json`.
     */
    public static function loginTokenCachePath($cacheDir, $loginSession)
    {
        return $cacheDir . DIRECTORY_SEPARATOR . sha1($loginSession) . '.json';
    }

    /**
     * Returns the SSO token cache path for ($startUrl, $sessionName), following
     * the ve CLI naming rule `<cacheDir>/sha1({"start_url","session_name"}).json`.
     */
    public static function ssoTokenCachePath($cacheDir, $startUrl, $sessionName)
    {
        $payload = json_encode([
            'start_url' => $startUrl,
            'session_name' => $sessionName,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $cacheDir . DIRECTORY_SEPARATOR . sha1($payload) . '.json';
    }

    /**
     * saveTokenCacheFile writes a complete token cache (e.g. after `ve login`).
     * login has the highest priority: the cache lock is removed first and the
     * file is replaced atomically without waiting for other processes.
     *
     * @param string $path cache file path
     * @param string $json complete JSON object text
     * @throws ApiException when $json is not a JSON object or writing fails
     */
    public static function saveTokenCacheFile($path, $json)
    {
        if (self::parseObject($json) === null) {
            throw new ApiException("token cache data for {$path} is not a valid JSON object");
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new ApiException("failed to create token cache directory for {$path}");
        }
        self::removeLock($path);
        $error = self::writeFileAtomic($path, $json);
        if ($error !== null) {
            throw new ApiException($error);
        }
    }

    /**
     * removeTokenCacheFile deletes a token cache (e.g. on logout). The cache
     * lock is removed first; a missing cache file counts as success.
     *
     * @param string $path cache file path
     * @throws ApiException when the cache file exists but cannot be removed
     */
    public static function removeTokenCacheFile($path)
    {
        self::removeLock($path);
        clearstatcache(true, $path);
        if (!@unlink($path)) {
            clearstatcache(true, $path);
            if (file_exists($path)) {
                throw new ApiException("failed to remove token cache file {$path}");
            }
        }
    }

    /**
     * commitRefresh writes a refresh result back to the cache while holding
     * the cache lock.
     *
     * @param string $path cache file path
     * @param string $baselineJson cache content read before the refresh
     * @param string[] $baselineKeys keys that must be unchanged on disk
     * @param array $patch top-level key => raw JSON text of the new value
     * @return string one of the COMMIT_* constants
     * @throws ApiException when the write-back fails for any other reason
     */
    public static function commitRefresh($path, $baselineJson, array $baselineKeys, array $patch)
    {
        $baseline = self::parseObject($baselineJson);
        if ($baseline === null) {
            throw new ApiException("token cache {$path} read before refresh is not a JSON object");
        }

        $lockToken = self::acquireLock($path);
        if ($lockToken === null) {
            return self::COMMIT_LOCK_BUSY;
        }
        try {
            clearstatcache(true, $path);
            $content = @file_get_contents($path);
            if ($content === false) {
                clearstatcache(true, $path);
                if (!file_exists($path)) {
                    return self::COMMIT_GONE;
                }
                throw new ApiException("failed to reload token cache {$path}");
            }
            $current = self::parseObject($content);
            if ($current === null) {
                throw new ApiException("token cache {$path} is not a JSON object");
            }
            foreach ($baselineKeys as $key) {
                $a = isset($baseline[$key]) ? $baseline[$key][1] : null;
                $b = isset($current[$key]) ? $current[$key][1] : null;
                if (!self::rawValueEqual($a, $b)) {
                    return self::COMMIT_CHANGED;
                }
            }
            foreach ($patch as $key => $raw) {
                if (isset($current[$key])) {
                    $current[$key][1] = $raw;
                } else {
                    $current[$key] = [self::encode($key), $raw];
                }
            }
            $json = self::serializeObject($current);
            if (self::parseObject($json) === null) {
                throw new ApiException("failed to encode token cache {$path}");
            }
            // login / logout may remove the lock and write or delete the cache
            // while the temp file is written: just before the rename, the lock
            // must still be ours and the cache unchanged, otherwise skip.
            $aborted = false;
            $error = self::writeFileAtomic($path, $json, function () use ($path, $lockToken, $content) {
                return CliTokenCacheStore::isLockOwnedAndCacheUnchanged($path, $lockToken, $content);
            }, $aborted);
            if ($error !== null) {
                throw new ApiException($error);
            }
            if ($aborted) {
                clearstatcache(true, $path);
                return file_exists($path) ? self::COMMIT_CHANGED : self::COMMIT_GONE;
            }
            return self::COMMIT_OK;
        } finally {
            self::releaseLock($path, $lockToken);
        }
    }

    /**
     * encode returns the JSON text of a scalar or array value, matching the
     * ve CLI encoding (no escaped slashes or unicode).
     */
    public static function encode($value)
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * isValidJson reports whether $text is a complete JSON value.
     */
    public static function isValidJson($text)
    {
        if (!is_string($text) || trim($text) === '') {
            return false;
        }
        json_decode($text);
        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * parseObject splits a JSON object into its top-level members without
     * decoding their values, so unknown fields and big integers are kept as
     * their original text.
     *
     * @return array|null key => [raw key text, raw value text] in file order,
     *                    or null when $text is not a JSON object
     */
    public static function parseObject($text)
    {
        if (!is_string($text) || !self::isValidJson($text) || !is_object(json_decode($text))) {
            return null;
        }
        $len = strlen($text);
        $pos = self::skipWhitespace($text, 0, $len);
        $pos++; // '{'
        $members = [];
        $pos = self::skipWhitespace($text, $pos, $len);
        if ($text[$pos] === '}') {
            return $members;
        }
        while ($pos < $len) {
            $keyEnd = self::skipString($text, $pos, $len);
            $rawKey = substr($text, $pos, $keyEnd - $pos);
            $pos = self::skipWhitespace($text, $keyEnd, $len) + 1; // ':'
            $pos = self::skipWhitespace($text, $pos, $len);
            $valueEnd = self::skipValue($text, $pos, $len);
            // Duplicate keys: the last one wins, as with json_decode.
            $members[(string) json_decode($rawKey)] = [$rawKey, substr($text, $pos, $valueEnd - $pos)];
            $pos = self::skipWhitespace($text, $valueEnd, $len);
            if ($text[$pos] === '}') {
                break;
            }
            $pos = self::skipWhitespace($text, $pos + 1, $len); // ','
        }
        return $members;
    }

    /**
     * serializeObject renders members produced by {@see parseObject} as an
     * indented JSON object; each value keeps its raw text.
     */
    public static function serializeObject(array $members)
    {
        if (empty($members)) {
            return '{}';
        }
        $lines = [];
        foreach ($members as $member) {
            $lines[] = '  ' . $member[0] . ': ' . $member[1];
        }
        return "{\n" . implode(",\n", $lines) . "\n}";
    }

    /**
     * rawValueEqual compares two raw JSON values ignoring insignificant
     * whitespace; null means the key is absent.
     */
    public static function rawValueEqual($a, $b)
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        return self::compact($a) === self::compact($b);
    }

    private static function compact($raw)
    {
        $out = '';
        $len = strlen($raw);
        for ($i = 0; $i < $len; $i++) {
            $c = $raw[$i];
            if ($c === '"') {
                $end = self::skipString($raw, $i, $len);
                $out .= substr($raw, $i, $end - $i);
                $i = $end - 1;
            } elseif ($c !== ' ' && $c !== "\t" && $c !== "\n" && $c !== "\r") {
                $out .= $c;
            }
        }
        return $out;
    }

    private static function skipWhitespace($text, $pos, $len)
    {
        while ($pos < $len && strpos(" \t\n\r", $text[$pos]) !== false) {
            $pos++;
        }
        return $pos;
    }

    /** Returns the offset just after the string starting at $pos. */
    private static function skipString($text, $pos, $len)
    {
        for ($i = $pos + 1; $i < $len; $i++) {
            if ($text[$i] === '\\') {
                $i++;
            } elseif ($text[$i] === '"') {
                return $i + 1;
            }
        }
        return $len;
    }

    /** Returns the offset just after the value starting at $pos. */
    private static function skipValue($text, $pos, $len)
    {
        $c = $text[$pos];
        if ($c === '"') {
            return self::skipString($text, $pos, $len);
        }
        if ($c === '{' || $c === '[') {
            $depth = 0;
            for ($i = $pos; $i < $len; $i++) {
                $ch = $text[$i];
                if ($ch === '"') {
                    $i = self::skipString($text, $i, $len) - 1;
                } elseif ($ch === '{' || $ch === '[') {
                    $depth++;
                } elseif ($ch === '}' || $ch === ']') {
                    $depth--;
                    if ($depth === 0) {
                        return $i + 1;
                    }
                }
            }
            return $len;
        }
        while ($pos < $len && strpos(",}] \t\n\r", $text[$pos]) === false) {
            $pos++;
        }
        return $pos;
    }

    private static function lockPath($cachePath)
    {
        return $cachePath . self::LOCK_SUFFIX;
    }

    private static function removeLock($cachePath)
    {
        @unlink(self::lockPath($cachePath));
    }

    /**
     * acquireLock creates `<cache>.lock` without waiting.
     *
     * @return string|null the lock token, or null when another process holds
     *                     a lock that is not stale
     * @throws ApiException when the lock cannot be created for another reason
     */
    private static function acquireLock($cachePath)
    {
        $lockPath = self::lockPath($cachePath);
        $token = self::createLock($lockPath);
        if ($token !== null) {
            return $token;
        }
        clearstatcache(true, $lockPath);
        $mtime = @filemtime($lockPath);
        if ($mtime !== false && time() - $mtime <= self::LOCK_STALE_SECONDS) {
            return null;
        }
        // Stale (or just released) lock: remove it and try once more.
        @unlink($lockPath);
        return self::createLock($lockPath);
    }

    /**
     * @return string|null the lock token, or null when the lock already exists
     * @throws ApiException when the lock cannot be created for another reason
     */
    private static function createLock($lockPath)
    {
        $token = self::randomToken();
        $hostname = function_exists('gethostname') ? gethostname() : '';
        $content = json_encode([
            'token' => $token,
            'pid' => getmypid(),
            'host' => $hostname === false ? '' : $hostname,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
        $fp = @fopen($lockPath, 'x');
        if ($fp === false) {
            clearstatcache(true, $lockPath);
            // On Windows a lock being deleted may briefly deny access.
            if (file_exists($lockPath) || self::isWindows()) {
                return null;
            }
            throw new ApiException("failed to create token cache lock {$lockPath}");
        }
        @chmod($lockPath, 0600);
        $written = @fwrite($fp, $content);
        $closed = @fclose($fp);
        if ($written !== strlen($content) || !$closed) {
            @unlink($lockPath);
            throw new ApiException("failed to write token cache lock {$lockPath}");
        }
        return $token;
    }

    /** releaseLock removes the lock only if it is still ours. */
    private static function releaseLock($cachePath, $token)
    {
        if (self::isLockOwned($cachePath, $token)) {
            @unlink(self::lockPath($cachePath));
        }
    }

    /** isLockOwned reports whether `<cache>.lock` exists and carries $token. */
    private static function isLockOwned($cachePath, $token)
    {
        $content = @file_get_contents(self::lockPath($cachePath));
        if ($content === false) {
            return false;
        }
        $data = json_decode($content, true);
        return is_array($data) && isset($data['token']) && $data['token'] === $token;
    }

    /**
     * @internal used by the pre-rename check of {@see commitRefresh()}.
     *
     * Reports whether the lock is still ours and the cache still holds exactly
     * $content (the bytes re-read under the lock).
     */
    public static function isLockOwnedAndCacheUnchanged($cachePath, $token, $content)
    {
        // The lock is checked last: login / logout remove it first, so this
        // keeps the window before the rename as short as possible.
        clearstatcache(true, $cachePath);
        return @file_get_contents($cachePath) === $content && self::isLockOwned($cachePath, $token);
    }

    /**
     * writeFileAtomic replaces $path through a unique temporary file in the
     * same directory and rename, with permissions 0600. The target is never
     * deleted first, so readers always see a complete file.
     *
     * @param callable|null $beforeRename called just before the rename; when it
     *                                    returns false the temp file is removed,
     *                                    $aborted is set and nothing is replaced
     * @param bool $aborted
     * @return string|null an error message, or null on success / abort
     */
    private static function writeFileAtomic($path, $data, $beforeRename = null, &$aborted = false)
    {
        $aborted = false;
        $tmp = dirname($path) . DIRECTORY_SEPARATOR . '.' . basename($path) . '.tmp-' . self::randomToken();
        $fp = @fopen($tmp, 'x');
        if ($fp === false) {
            return "failed to create temp file for {$path}";
        }
        if (!@chmod($tmp, 0600) && !self::isWindows()) {
            @fclose($fp);
            @unlink($tmp);
            return "failed to set permissions on {$tmp}";
        }
        $error = null;
        $total = strlen($data);
        $offset = 0;
        while ($offset < $total) {
            $n = @fwrite($fp, substr($data, $offset));
            if ($n === false || $n === 0) {
                $error = "failed to write {$tmp}";
                break;
            }
            $offset += $n;
        }
        if ($error === null && !@fflush($fp)) {
            $error = "failed to flush {$tmp}";
        }
        // fsync() is only available on PHP 8.1+.
        if ($error === null && function_exists('fsync') && !@fsync($fp)) {
            $error = "failed to sync {$tmp}";
        }
        if (!@fclose($fp) && $error === null) {
            $error = "failed to close {$tmp}";
        }
        if ($error === null && $beforeRename !== null && !call_user_func($beforeRename)) {
            $aborted = true;
            @unlink($tmp);
            return null;
        }
        if ($error === null && !self::renameReplace($tmp, $path)) {
            $error = "failed to replace {$path}";
        }
        if ($error !== null) {
            @unlink($tmp);
        }
        return $error;
    }

    /**
     * renameReplace retries for a bounded time on Windows, where the target
     * may be briefly opened by another process.
     */
    private static function renameReplace($from, $to)
    {
        $deadline = microtime(true) + self::RENAME_RETRY_SECONDS;
        while (true) {
            if (@rename($from, $to)) {
                return true;
            }
            if (!self::isWindows() || microtime(true) >= $deadline) {
                return false;
            }
            usleep(10000);
        }
    }

    private static function randomToken()
    {
        if (function_exists('random_bytes')) {
            try {
                return bin2hex(random_bytes(16));
            } catch (\Exception $e) {
                // fall through
            }
        }
        if (function_exists('openssl_random_pseudo_bytes')) {
            $bytes = openssl_random_pseudo_bytes(16);
            if ($bytes !== false) {
                return bin2hex($bytes);
            }
        }
        return md5(uniqid((string) mt_rand(), true) . getmypid());
    }

    private static function isWindows()
    {
        return strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
    }
}
