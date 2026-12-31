<?php

/**
 * @copyright Copyright (C) 7x. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace EzSystems\PlatformHttpCacheBundle\Tests\Handler;

use EzSystems\PlatformHttpCacheBundle\Handler\TagHandler;
use EzSystems\PlatformHttpCacheBundle\PurgeClient\PurgeClientInterface;
use EzSystems\PlatformHttpCacheBundle\RepositoryTagPrefix;
use FOS\HttpCacheBundle\CacheManager;
use FOS\HttpCacheBundle\EventListener\TagSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\FilterResponseEvent;
use Symfony\Component\HttpKernel\Event\GetResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Several main requests in one process, with one tag handler.
 */
class TagHandlerTest extends TestCase
{
    private $tagHandler;

    private $dispatcher;

    private $kernel;

    protected function setUp(): void
    {
        parent::setUp();

        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->method('supports')->willReturn(true);
        $prefix = $this->createMock(RepositoryTagPrefix::class);
        $prefix->method('getRepositoryPrefix')->willReturn('');

        $this->tagHandler = new TagHandler($cacheManager, 'xkey', $this->createMock(PurgeClientInterface::class), $prefix);
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addSubscriber(new TagSubscriber($this->tagHandler));
        $this->kernel = $this->createMock(HttpKernelInterface::class);
    }

    public function testEachMainRequestHasItsOwnTags()
    {
        $this->start(HttpKernelInterface::MASTER_REQUEST);
        $this->tagHandler->addTags(['first']);
        $this->assertTags(['first'], $this->finish(HttpKernelInterface::MASTER_REQUEST));

        $this->start(HttpKernelInterface::MASTER_REQUEST);
        $this->tagHandler->addTags(['second']);
        $this->assertTags(['second'], $this->finish(HttpKernelInterface::MASTER_REQUEST));
    }

    public function testRequestWithoutResponseLeavesNoTags()
    {
        $this->start(HttpKernelInterface::MASTER_REQUEST);
        $this->tagHandler->addTags(['failed']);

        $this->start(HttpKernelInterface::MASTER_REQUEST);
        $this->tagHandler->addTags(['next']);
        $this->assertTags(['next'], $this->finish(HttpKernelInterface::MASTER_REQUEST));
    }

    public function testTagsOfSubRequestsAreKept()
    {
        $this->start(HttpKernelInterface::MASTER_REQUEST);
        $this->tagHandler->addTags(['page']);
        $this->start(HttpKernelInterface::SUB_REQUEST);
        $this->tagHandler->addTags(['block']);
        $this->finish(HttpKernelInterface::SUB_REQUEST);

        $this->assertTags(['page', 'block'], $this->finish(HttpKernelInterface::MASTER_REQUEST));
    }

    public function testResponseCanBeTaggedAgain()
    {
        $this->start(HttpKernelInterface::MASTER_REQUEST);
        $this->tagHandler->addTags(['page']);
        $response = $this->finish(HttpKernelInterface::MASTER_REQUEST);

        $this->tagHandler->addTags(['late']);
        $this->tagHandler->tagResponse($response);
        $this->assertTags(['page', 'late'], $response);
    }

    private function start($type)
    {
        $this->dispatcher->dispatch(KernelEvents::REQUEST, new GetResponseEvent($this->kernel, new Request(), $type));
    }

    private function finish($type)
    {
        $response = new Response();
        $this->dispatcher->dispatch(KernelEvents::RESPONSE, new FilterResponseEvent($this->kernel, new Request(), $type, $response));

        return $response;
    }

    private function assertTags(array $tags, Response $response)
    {
        $actual = explode(' ', $response->headers->get('xkey'));
        sort($actual);
        $expected = array_merge(['ez-all'], $tags);
        sort($expected);
        $this->assertSame($expected, $actual);
    }
}
