<?php

namespace Volcengine\Common\Auth\Providers;

use Volcengine\Common\ApiException;

/**
 * @internal
 *
 * Sentinel exception raised when an OAuth /token endpoint returns
 * HTTP 400 with {@code error: "invalid_grant"}. Used by the SSO and
 * console-login credential providers to report an actionable
 * "please run 've login' / 've sso login'" error.
 *
 * This class is not part of the public credential provider API and is
 * caught at the provider boundary; users only ever see {@link ApiException}.
 */
class InvalidGrantApiException extends ApiException
{
}
