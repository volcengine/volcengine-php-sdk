<?php

namespace Volcengine\Common\Auth\Providers;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use Volcengine\Common\ApiException;

/**
 * @internal
 *
 * Internal delegate for CLI config profile mode `console-login`.
 *
 * Contract (shared cache protocol, see {@see CliTokenCacheStore}):
 *   - Every retrieval reads the login cache from disk; the refresh_token is
 *     never reused from memory, so a cache removed by `ve logout` produces an
 *     error instead of a silent renewal.
 *   - A cached access_token outside the 60-second expiry window is used as is
 *     (possibly written back by ve or another process).
 *   - Otherwise the SDK POSTs {endpoint_url}/authorize/oauth/token with
 *     grant_type=refresh_token. By default the result is kept in memory only
 *     and no file is written; with $persist (explicit refresh) it is written
 *     back per the shared cache protocol. Write-back failures never affect the
 *     returned credentials.
 *   - Per-object {@code $cachedCredentials + $expirationTime} fields avoid
 *     re-doing the work within a single request.
 */
class ConsoleLoginCredentialProvider extends Provider
{
    use CliTokenCachePersistTrait;

    const PROVIDER_NAME = 'ConsoleLoginCredentialProvider';
    const EXPIRE_BUFFER_SECONDS = 60;
    const DEFAULT_ENDPOINT = 'https://signin.volcengine.com';
    const TOKEN_PATH = '/authorize/oauth/token';
    const DEFAULT_HTTP_TIMEOUT = 30;

    /** Fields that must be unchanged on disk before writing a refresh back. */
    private static $baselineKeys = [
        'login_session', 'client_id', 'endpoint_url',
        'access_token', 'refresh_token', 'issued_at', 'expires_in',
    ];

    private $profileData;
    private $profileName;
    private $cacheDir;
    private $cachedCredentials;
    private $expirationTime = 0;
    private $rejectedAccessToken;

    /**
     * @param bool $persist write refreshed tokens back to the cache
     */
    public function __construct($profileData, $profileName, $cacheDir, $persist = false)
    {
        $this->profileData = $profileData;
        $this->profileName = $profileName;
        $this->cacheDir = $cacheDir;
        $this->persist = (bool) $persist;
    }

    public function invalidateCredentials()
    {
        if ($this->cachedCredentials !== null) {
            $this->rejectedAccessToken = $this->cachedCredentials;
        }
        $this->cachedCredentials = null;
        $this->expirationTime = 0;
    }

    public function getCredentials()
    {
        if ($this->cachedCredentials !== null && time() < $this->expirationTime) {
            return $this->cachedCredentials;
        }

        $this->cachedCredentials = $this->retrieve();
        return $this->cachedCredentials;
    }

    private function retrieve()
    {
        $loginSession = isset($this->profileData['login-session']) ? trim($this->profileData['login-session']) : '';
        if ($loginSession === '') {
            throw new ApiException(
                self::PROVIDER_NAME . ": profile '{$this->profileName}' did not contain login-session; please run 've login' to re-authenticate"
            );
        }

        $this->resetRefreshOutcome();
        $tokenPath = $this->resolveTokenCachePath($loginSession);
        list($tokenCache, $baselineJson) = $this->loadTokenCache($tokenPath);

        // Fast path: cached access_token still within TTL.
        $applied = $this->tryApplyCache($tokenCache, $tokenPath);
        if ($applied !== null) {
            return $applied;
        }

        // Slow path: refresh via OAuth with the refresh_token just read from disk.
        try {
            return $this->refreshAccessToken($tokenCache, $tokenPath, $baselineJson);
        } catch (InvalidGrantApiException $e) {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login refresh token was rejected by signin service; please run 've login' to re-authenticate. underlying error: "
                    . $e->getMessage()
            );
        }
    }

    /**
     * tryApplyCache returns the credential array if the cached access_token is
     * still within TTL and parseable as STS; otherwise null.
     */
    private function tryApplyCache($tokenCache, $tokenPath)
    {
        $expiration = $this->consoleLoginExpiration($tokenCache, $tokenPath);
        if (time() >= $expiration - self::EXPIRE_BUFFER_SECONDS) {
            return null;
        }
        $stsCreds = $this->parseAccessToken($tokenCache, $tokenPath);
        if ($this->rejectedAccessToken !== null
            && $this->rejectedAccessToken['AccessKeyId'] === $stsCreds['access_key_id']
            && $this->rejectedAccessToken['SecretAccessKey'] === $stsCreds['secret_access_key']
            && $this->rejectedAccessToken['SessionToken'] === $stsCreds['session_token']) {
            return null;
        }
        $this->expirationTime = $expiration - self::EXPIRE_BUFFER_SECONDS;
        return [
            'AccessKeyId' => $stsCreds['access_key_id'],
            'SecretAccessKey' => $stsCreds['secret_access_key'],
            'SessionToken' => $stsCreds['session_token'],
            'ProviderName' => self::PROVIDER_NAME,
        ];
    }

    /**
     * refreshAccessToken POSTs the refresh_token grant to the signin OAuth
     * endpoint and returns the new credential array. When $persist is set the
     * result is written back to the cache (never throws on write-back).
     *
     * Throws {@see InvalidGrantApiException} on HTTP 400 invalid_grant. All
     * other failures throw {@see ApiException} with an actionable hint.
     */
    private function refreshAccessToken($tokenCache, $tokenPath, $baselineJson)
    {
        $refreshToken = isset($tokenCache['refresh_token']) && is_string($tokenCache['refresh_token'])
            ? trim($tokenCache['refresh_token']) : '';
        if ($refreshToken === '') {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login cache {$tokenPath} did not contain refresh_token; please run 've login' to re-authenticate"
            );
        }
        $clientId = isset($tokenCache['client_id']) && is_string($tokenCache['client_id'])
            ? trim($tokenCache['client_id']) : '';
        if ($clientId === '') {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login cache {$tokenPath} did not contain client_id; please run 've login' to re-authenticate"
            );
        }
        $endpoint = isset($tokenCache['endpoint_url']) && is_string($tokenCache['endpoint_url'])
            ? trim($tokenCache['endpoint_url']) : '';
        if ($endpoint === '') {
            $endpoint = self::DEFAULT_ENDPOINT;
        }
        $scope = isset($tokenCache['scope']) && is_string($tokenCache['scope'])
            ? trim($tokenCache['scope']) : '';

        $url = rtrim($endpoint, '/') . self::TOKEN_PATH;
        $form = [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $refreshToken,
        ];
        if ($scope !== '') {
            $form['scope'] = $scope;
        }

        $issuedAt = gmdate('Y-m-d\TH:i:s\Z');
        $client = new Client([
            'timeout' => self::DEFAULT_HTTP_TIMEOUT,
            'connect_timeout' => 5,
            'verify' => true,
            'http_errors' => false,
        ]);
        try {
            $response = $client->post($url, [
                'headers' => [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    'Accept' => 'application/json',
                ],
                'form_params' => $form,
            ]);
        } catch (TransferException $e) {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login refresh HTTP POST to {$url} failed - "
                    . $e->getMessage() . "; please run 've login' to re-authenticate"
            );
        }

        $statusCode = $response->getStatusCode();
        $responseBody = (string) $response->getBody();

        if ($statusCode === 400) {
            $decoded = json_decode($responseBody, true);
            $err = is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])
                ? $decoded['error'] : '';
            if ($err === 'invalid_grant') {
                throw new InvalidGrantApiException(
                    'console-login refresh_token rejected (invalid_grant): ' . $responseBody
                );
            }
        }
        if ($statusCode < 200 || $statusCode >= 300) {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login refresh failed with HTTP {$statusCode}: {$responseBody}; please run 've login' to re-authenticate"
            );
        }

        $payload = json_decode($responseBody, true);
        if (!is_array($payload)) {
            throw new ApiException(
                self::PROVIDER_NAME . ": failed to parse console-login refresh response as JSON object; please run 've login' to re-authenticate"
            );
        }
        $newAccess = isset($payload['access_token']) && is_string($payload['access_token'])
            ? trim($payload['access_token']) : '';
        $newExpiresIn = isset($payload['expires_in']) ? (int) $payload['expires_in'] : 0;
        if ($newAccess === '' || $newExpiresIn <= 0) {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login refresh response missing access_token or expires_in; please run 've login' to re-authenticate"
            );
        }

        $tokenCache['access_token'] = $newAccess;
        $tokenCache['issued_at'] = $issuedAt;
        $tokenCache['expires_in'] = $newExpiresIn;
        $applied = $this->tryApplyCache($tokenCache, $tokenPath);
        if ($applied === null) {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login refresh succeeded but the new access_token could not be parsed into STS credentials; please run 've login' to re-authenticate"
            );
        }
        $this->lastRefreshed = true;

        if ($this->persist) {
            // access_token is stored as raw JSON when it is JSON, otherwise as
            // a string (same as ve). refresh_token / token_type / id_token /
            // scope are only updated when the server returned a non-empty value.
            $patch = [
                'access_token' => CliTokenCacheStore::isValidJson($newAccess)
                    ? $newAccess : CliTokenCacheStore::encode($newAccess),
                'issued_at' => CliTokenCacheStore::encode($issuedAt),
                'expires_in' => CliTokenCacheStore::encode($newExpiresIn),
            ];
            foreach (['refresh_token', 'token_type', 'id_token', 'scope'] as $key) {
                if (isset($payload[$key]) && is_string($payload[$key]) && trim($payload[$key]) !== '') {
                    $patch[$key] = CliTokenCacheStore::encode($payload[$key]);
                }
            }
            $this->persistRefreshedToken($tokenPath, $baselineJson, self::$baselineKeys, $patch);
        }
        return $applied;
    }

    private function resolveTokenCachePath($loginSession)
    {
        if ($this->cacheDir === '') {
            throw new ApiException(
                self::PROVIDER_NAME . ': could not resolve console-login cache directory'
            );
        }

        $tokenPath = CliTokenCacheStore::loginTokenCachePath($this->cacheDir, $loginSession);
        if (!file_exists($tokenPath)) {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login token cache file {$tokenPath} does not exist; please run 've login' to re-authenticate"
            );
        }

        return $tokenPath;
    }

    /**
     * @return array [decoded cache, raw file content]
     */
    private function loadTokenCache($tokenPath)
    {
        $content = @file_get_contents($tokenPath);
        if ($content === false) {
            throw new ApiException(
                self::PROVIDER_NAME . ": failed to read console-login token cache file {$tokenPath}; please run 've login' to re-authenticate"
            );
        }

        if (trim($content) === '') {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login token cache file {$tokenPath} was empty; please run 've login' to re-authenticate"
            );
        }

        $data = json_decode($content, true);
        if (!is_array($data)) {
            throw new ApiException(
                self::PROVIDER_NAME . ": failed to parse console-login token cache file {$tokenPath}; please run 've login' to re-authenticate"
            );
        }

        return [$data, $content];
    }

    private function consoleLoginExpiration($tokenCache, $tokenPath)
    {
        $issuedAt = isset($tokenCache['issued_at']) && is_string($tokenCache['issued_at'])
            ? trim($tokenCache['issued_at']) : '';
        if ($issuedAt === '') {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login token cache {$tokenPath} did not contain issued_at; please run 've login' to re-authenticate"
            );
        }

        $expiresIn = isset($tokenCache['expires_in']) ? (int) $tokenCache['expires_in'] : 0;
        if ($expiresIn <= 0) {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login token cache {$tokenPath} did not contain valid expires_in; please run 've login' to re-authenticate"
            );
        }

        $issuedAtTs = strtotime($issuedAt);
        if ($issuedAtTs === false) {
            throw new ApiException(
                self::PROVIDER_NAME . ": failed to parse console-login issued_at in {$tokenPath}: {$issuedAt}; please run 've login' to re-authenticate"
            );
        }

        return $issuedAtTs + $expiresIn;
    }

    private function parseAccessToken($tokenCache, $tokenPath)
    {
        if (!array_key_exists('access_token', $tokenCache)) {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login token cache {$tokenPath} did not contain access_token; please run 've login' to re-authenticate"
            );
        }

        $accessToken = $tokenCache['access_token'];
        if (is_array($accessToken)) {
            $stsCreds = $accessToken;
        } elseif (is_string($accessToken)) {
            $stsCreds = json_decode($accessToken, true);
            if (!is_array($stsCreds)) {
                throw new ApiException(
                    self::PROVIDER_NAME . ": failed to parse console-login access_token in {$tokenPath}; please run 've login' to re-authenticate"
                );
            }
        } else {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login access_token in {$tokenPath} must be an object or JSON string; please run 've login' to re-authenticate"
            );
        }

        $ak = isset($stsCreds['access_key_id']) && is_string($stsCreds['access_key_id'])
            ? trim($stsCreds['access_key_id']) : '';
        $sk = isset($stsCreds['secret_access_key']) && is_string($stsCreds['secret_access_key'])
            ? trim($stsCreds['secret_access_key']) : '';
        $sessionToken = isset($stsCreds['session_token']) && is_string($stsCreds['session_token'])
            ? trim($stsCreds['session_token']) : '';
        if ($ak === '' || $sk === '' || $sessionToken === '') {
            throw new ApiException(
                self::PROVIDER_NAME . ": console-login access_token in {$tokenPath} is missing STS credential fields; please run 've login' to re-authenticate"
            );
        }

        return [
            'access_key_id' => $ak,
            'secret_access_key' => $sk,
            'session_token' => $sessionToken,
        ];
    }
}
