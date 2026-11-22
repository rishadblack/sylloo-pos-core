<?php

namespace Rishadblack\SyllooPosCore\Http;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Rishadblack\SyllooPosCore\Support\BusinessAddress;
use Throwable;

/**
 * The till's address rules on every ERP call, whoever builds it (the till core's ApiService or the shared base's
 * device calls, which start from `erp.base_url`), as an HTTP client middleware ({@see BusinessAddress}):
 *
 * - `POST …/device/api/v1/activate` goes to the portal's door `<portal>/device/v1/activate`; a 404 there (the door is
 *   not deployed yet) asks today's central ERP with the same request.
 * - Any other device or POS API call built on the central address goes to the business's own address once the office
 *   named it (`business.host_url`).
 * - A "wrong server" answer is followed once: 421 with the business's `host_url` (kept for every next call), or a
 *   307/308 redirect (301/302/303 only for a GET) to an allowed Sylloo address. Any other redirect reaches the caller
 *   as a 421 `wrong_server` refusal (the HTTP client's own redirect step never sees it), so the device key never
 *   follows a redirect to another host and never more than once.
 *
 * Only calls that carry the app version header (`X-Sylloo-App`, every ERP call) to `/device/api/` or `/pos/api/` are
 * touched; everything else (pictures, the remote config, updates) passes as it is.
 */
final class FollowBusinessAddress
{
    /** Where the central address tells a device where its business lives now. */
    public const STATE_PATH = '/device/api/v1/state';

    public function __invoke(callable $handler): callable
    {
        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            if (! self::isErpCall($request)) {
                return $handler($request, $options);
            }

            if (self::isActivation($request)) {
                $portal = BusinessAddress::portal();
                $activation = $portal !== null
                    ? $this->activateAtPortal($handler, $request, $options, $portal)
                    : $handler($request, $options)->then(fn (ResponseInterface $response) => $this->followWrongServer($handler, $request, $options, $response));

                return $activation->then(function (ResponseInterface $response) {
                    if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                        BusinessAddress::rememberActivatedCentral();
                    }

                    return $response;
                });
            }

            $business = BusinessAddress::business();

            if ($business !== null && self::originOf($request->getUri()) === BusinessAddress::origin(BusinessAddress::central())) {
                $request = $request->withUri(self::onOrigin($request->getUri(), $business));
            }

            $onBusiness = $business !== null && self::originOf($request->getUri()) === $business;

            return self::send($handler, $request, $options)->then(
                function (ResponseInterface $response) use ($handler, $request, $options, $onBusiness) {
                    if ($onBusiness) {
                        BusinessAddress::hostReached();
                    }

                    return $this->followWrongServer($handler, $request, $options, $response);
                },
                fn (Throwable $error) => $onBusiness ? $this->askCentral($handler, $request, $options, $error) : Create::rejectionFor($error),
            );
        };
    }

    /**
     * The business host gave no answer at all (DNS, refused, timed out; an HTTP refusal is an answer). After
     * {@see BusinessAddress::FALLBACK_AFTER_FAILURES} such calls in a row the till asks the central address it was
     * activated against where its business lives now (`GET state`, or its 421 answer), keeps that, and sends this call
     * once more to the new address. Never anywhere the till was not activated ({@see BusinessAddress::fallbackCentral()}).
     *
     * @param  array<string, mixed>  $options
     */
    protected function askCentral(callable $handler, RequestInterface $request, array $options, Throwable $error): PromiseInterface
    {
        if (! $error instanceof ConnectException || BusinessAddress::hostFailed() < BusinessAddress::FALLBACK_AFTER_FAILURES
            || ($central = BusinessAddress::fallbackCentral()) === null) {
            return Create::rejectionFor($error);
        }

        $dead = self::originOf($request->getUri());
        BusinessAddress::hostReached();

        $ask = new Request('GET', $central.self::STATE_PATH, array_filter([
            'Accept' => 'application/json',
            'X-Sylloo-App' => $request->getHeaderLine('X-Sylloo-App'),
            'X-Device-Key' => $request->getHeaderLine('X-Device-Key'),
        ], fn (string $value) => $value !== ''));

        return self::send($handler, $ask, $options)->then(function (ResponseInterface $answer) use ($handler, $request, $options, $error, $dead) {
            if ($answer->getStatusCode() === 421 && ($hostUrl = self::hostUrlOf($answer)) !== null) {
                BusinessAddress::remember($hostUrl);
            } elseif ($answer->getStatusCode() === 200) {
                $state = json_decode((string) $answer->getBody(), true);

                if (! is_array($state)) {
                    return Create::rejectionFor($error);
                }

                BusinessAddress::rememberCentralAnswer($state);
            } else {
                return Create::rejectionFor($error);
            }

            $now = BusinessAddress::erp();

            if (BusinessAddress::origin($now) === $dead) {
                return Create::rejectionFor($error);
            }

            Log::info('ERP call: the business host gave no answer, the central address named another', ['host' => parse_url($now, PHP_URL_HOST)]);
            self::rewind($request);

            return $handler($request->withUri(self::onOrigin($request->getUri(), BusinessAddress::origin($now))), $options)
                ->then(fn (ResponseInterface $followed) => self::withoutRedirect($followed));
        }, fn () => Create::rejectionFor($error));
    }

    /**
     * Whether a request is a call to the ERP's device or POS API.
     */
    public static function isErpCall(RequestInterface $request): bool
    {
        return $request->hasHeader('X-Sylloo-App') && preg_match('#/(device|pos)/api/#', $request->getUri()->getPath()) === 1;
    }

    public static function isActivation(RequestInterface $request): bool
    {
        return strtoupper($request->getMethod()) === 'POST'
            && str_ends_with(rtrim($request->getUri()->getPath(), '/'), BusinessAddress::ERP_ACTIVATE_PATH);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function activateAtPortal(callable $handler, RequestInterface $request, array $options, string $portal): PromiseInterface
    {
        $door = $request->withUri(Utils::uriFor($portal.BusinessAddress::PORTAL_ACTIVATE_PATH));

        return $handler($door, $options)->then(function (ResponseInterface $response) use ($handler, $request, $options) {
            if ($response->getStatusCode() !== 404) {
                return $response;
            }

            Log::info('Activation: the portal has no device door yet, asking the central ERP');
            self::rewind($request);

            return $handler($request, $options);
        });
    }

    /**
     * Follow a "wrong server" answer once (no further answer is followed).
     *
     * @param  array<string, mixed>  $options
     */
    protected function followWrongServer(callable $handler, RequestInterface $request, array $options, ResponseInterface $response): ResponseInterface|PromiseInterface
    {
        $status = $response->getStatusCode();
        $target = null;

        if ($status === 421) {
            $hostUrl = self::hostUrlOf($response);
            $target = $hostUrl !== null ? self::onOrigin($request->getUri(), BusinessAddress::origin($hostUrl)) : null;
        } elseif (in_array($status, [307, 308], true) || (in_array($status, [301, 302, 303], true) && in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true))) {
            $location = $response->getHeaderLine('Location');
            $target = $location !== '' ? rescue(fn () => UriResolver::resolve($request->getUri(), Utils::uriFor($location)), null, false) : null;
        }

        if ($target === null || ! BusinessAddress::isAllowedUrl((string) $target) || (string) $target === (string) $request->getUri()) {
            return self::withoutRedirect($response);
        }

        Log::info('ERP call: the server sent the till to the business\'s own address', ['status' => $status, 'host' => $target->getHost()]);
        self::rewind($request);

        return $handler($request->withUri($target), $options)->then(function (ResponseInterface $followed) use ($status, $target) {
            if ($status === 421 && $followed->getStatusCode() < 500 && $followed->getStatusCode() !== 421) {
                BusinessAddress::remember(self::originOf($target));
            }

            return self::withoutRedirect($followed);
        });
    }

    /**
     * A redirect the till does not follow becomes a 421 refusal `wrong_server` (no `Location`, so the HTTP client does
     * not follow it either, and the caller handles it like any refusal: the call waits for its next try).
     */
    protected static function withoutRedirect(ResponseInterface $response): ResponseInterface
    {
        if ($response->getStatusCode() < 300 || $response->getStatusCode() >= 400) {
            return $response;
        }

        return new Response(421, ['Content-Type' => 'application/json'], (string) json_encode([
            'code' => 'wrong_server',
            'message' => 'The Sylloo server sent this device to an address it does not use.',
        ]));
    }

    /**
     * The business address a 421 answer names (`host_url`, or `business.host_url`).
     */
    protected static function hostUrlOf(ResponseInterface $response): ?string
    {
        try {
            $body = json_decode((string) $response->getBody(), true);
        } catch (Throwable) {
            return null;
        } finally {
            rescue(fn () => $response->getBody()->rewind(), report: false);
        }

        $url = is_array($body) ? ($body['host_url'] ?? ($body['business']['host_url'] ?? null)) : null;

        return BusinessAddress::isAllowedUrl($url) ? $url : null;
    }

    protected static function onOrigin(UriInterface $uri, string $origin): UriInterface
    {
        $target = Utils::uriFor($origin);

        return $uri->withScheme($target->getScheme())->withHost($target->getHost())->withPort($target->getPort());
    }

    protected static function originOf(UriInterface $uri): string
    {
        return BusinessAddress::origin((string) $uri->withPath('')->withQuery('')->withFragment(''));
    }

    /**
     * The next handler's promise; a handler that throws instead of rejecting (a test fake) gives a rejection too.
     *
     * @param  array<string, mixed>  $options
     */
    protected static function send(callable $handler, RequestInterface $request, array $options): PromiseInterface
    {
        try {
            return $handler($request, $options);
        } catch (ConnectException $error) {
            return Create::rejectionFor($error);
        }
    }

    protected static function rewind(RequestInterface $request): void
    {
        if ($request->getBody()->isSeekable()) {
            $request->getBody()->rewind();
        }
    }
}
