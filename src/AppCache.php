<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\PlatformHttpCacheBundle;

use FOS\HttpCacheBundle\SymfonyCache\EventDispatchingHttpCache;
use EzSystems\PlatformHttpCacheBundle\Proxy\TagAwareStore;
use EzSystems\PlatformHttpCacheBundle\Proxy\UserContextSubscriber;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Custom AppCache.
 *
 * "deprecated" This and classes used here will be removed once this package moves to FosHttpCache 2.x.
 */
class AppCache extends EventDispatchingHttpCache
{
    /**
     * {@inheritdoc}
     */
    protected function createStore()
    {
        return new TagAwareStore($this->cacheDir ?: $this->kernel->getCacheDir() . '/http_cache');
    }

    /**
     * {@inheritdoc}
     */
    public function handle(Request $request, $type = HttpKernelInterface::MASTER_REQUEST, $catch = true)
    {
        $response = parent::handle($request, $type, $catch);

        if (!$this->getKernel()->isDebug()) {
            $this->cleanupHeadersForProd($response);
        }

        return $response;
    }

    /**
     * {@inheritdoc}
     */
    protected function getDefaultSubscribers()
    {
        // Currently we don't reuse purge/refresh subscribers from FosHttpCache as we need custom invalidation logic
        return [new UserContextSubscriber(['user_hash_header' => 'X-User-Hash', 'session_name_prefix' => 'eZSESSID'])];
    }

    /**
     * {@inheritdoc}
     */
    protected function invalidate(Request $request, $catch = false)
    {
        if ($request->getMethod() !== 'PURGE' && $request->getMethod() !== 'BAN') {
            return parent::invalidate($request, $catch);
        }

        // Reject all non-authorized clients
        if (!$this->isClientAddressKnown($request) || !in_array($request->getClientIp(), $this->getInternalAllowedIPs(), true)) {
            return new Response('', 405);
        }

        $response = new Response();
        $store = $this->getStore();
        if ($store instanceof RequestAwarePurger) {
            $result = $store->purgeByRequest($request);
        } else {
            $result = $store->purge($request->getUri());
        }

        if ($result === true) {
            $response->setStatusCode(200, 'Purged');
        } else {
            $response->setStatusCode(404, 'Not purged');
        }

        return $response;
    }

    /**
     * Checks if getClientIp() is the address of the client, not that of a proxy in front of the site.
     *
     * For a forwarded request this is so when it comes from a trusted proxy (see Request::setTrustedProxies()) and
     * the header with the address of the client is a trusted one.
     *
     * @param Request $request
     *
     * @return bool
     */
    private function isClientAddressKnown(Request $request)
    {
        $isTrustedProxy = IpUtils::checkIp((string)$request->server->get('REMOTE_ADDR'), Request::getTrustedProxies());

        foreach (['X-Forwarded-For', 'Forwarded'] as $header) {
            if ($request->headers->has($header) && !($isTrustedProxy && $this->isTrustedHeader($header))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string $header "X-Forwarded-For" or "Forwarded"
     *
     * @return bool
     */
    private function isTrustedHeader($header)
    {
        $isForwarded = $header === 'Forwarded';

        // Symfony 3.3 and later
        if (method_exists(Request::class, 'getTrustedHeaderSet')) {
            return (bool)(Request::getTrustedHeaderSet() & ($isForwarded ? Request::HEADER_FORWARDED : Request::HEADER_X_FORWARDED_FOR));
        }

        $name = Request::getTrustedHeaderName($isForwarded ? Request::HEADER_FORWARDED : Request::HEADER_CLIENT_IP);

        return strcasecmp(str_replace('_', '-', (string)$name), $header) === 0;
    }

    /**
     * Returns an array of allowed IPs for Http PURGE requests.
     *
     * @return array
     */
    protected function getInternalAllowedIPs()
    {
        return ['127.0.0.1', '::1'];
    }

    /**
     * Perform cleanup of reponse.
     *
     * @param Response $response
     */
    protected function cleanupHeadersForProd(Response $response)
    {
        // remove headers that identify the content or internal digest info
        $response->headers->remove('xkey');
        $response->headers->remove('x-content-digest');

        // remove vary by X-User-Hash header
        $varyValues = [];
        $variesByUser = false;
        foreach ($response->getVary() as $value) {
            if ($value === 'X-User-Hash') {
                $variesByUser = true;
            } else {
                $varyValues[] = $value;
            }
        }

        // update resulting vary header in normalized form (comma separated)
        if (empty($varyValues)) {
            $response->headers->remove('Vary');
        } else {
            $response->setVary(implode(', ', $varyValues));
        }

        // If cache varies by user hash, then make sure other proxies don't cache this
        if ($variesByUser) {
            $response->setPrivate();
            $response->headers->removeCacheControlDirective('s-maxage');
            $response->headers->addCacheControlDirective('no-cache');
        }
    }
}
