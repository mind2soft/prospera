<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Api\ErrorCode;
use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API version negotiation (issue #148): the version travels on the
 * Content-Type header's `version` parameter (`application/json; version=1`),
 * not in the query string — a bodyless GET or DELETE may carry the header
 * with the version parameter alone.
 *
 * The order is fixed: the media type is checked before the version (a
 * non-JSON Content-Type is 415 whatever version it claims), an absent
 * version means the latest (never an error), and an unknown or malformed
 * one is 400. The negotiated version is stored on the request so every
 * response — successes and error envelopes alike — echoes it.
 */
final class NegotiateApiVersion
{
    /** The request attribute carrying the negotiated version. */
    public const VERSION_ATTRIBUTE = 'api_version';

    /** The latest supported version: the default when none is requested. */
    public const LATEST = '1';

    /** Every version this deployment serves. */
    private const SUPPORTED = [self::LATEST];

    public function handle(Request $request, Closure $next): Response
    {
        $version = $this->negotiate($request);

        $request->attributes->set(self::VERSION_ATTRIBUTE, $version);

        $response = $next($request);

        $response->headers->set('Content-Type', 'application/json; version='.$version);

        return $response;
    }

    /**
     * @throws ApiException when the media type or the version is refused
     */
    private function negotiate(Request $request): string
    {
        $contentType = $request->headers->get('Content-Type');

        if ($contentType === null) {
            return self::LATEST;
        }

        $parts = array_map(trim(...), explode(';', $contentType));
        $mediaType = strtolower($parts[0]);

        if (! self::isJsonMediaType($mediaType)) {
            throw new ApiException(ErrorCode::UnsupportedMediaType);
        }

        $version = self::versionParam($parts);

        if ($version === null) {
            return self::LATEST;
        }

        if (! in_array($version, self::SUPPORTED, true)) {
            throw new ApiException(ErrorCode::VersionUnsupported);
        }

        return $version;
    }

    /**
     * A JSON media type: application/json or any structured +json suffix.
     */
    private static function isJsonMediaType(string $mediaType): bool
    {
        return $mediaType === 'application/json' || str_ends_with($mediaType, '+json');
    }

    /**
     * The version parameter of the Content-Type header, or null when it is
     * absent. A parameter without a usable value counts as present (and is
     * refused as unsupported).
     *
     * @param  list<string>  $parts  the Content-Type split on ';'
     */
    private static function versionParam(array $parts): ?string
    {
        foreach (array_slice($parts, 1) as $parameter) {
            if (preg_match('/^version=(.*)$/i', trim($parameter), $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }
}
