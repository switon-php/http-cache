<?php

declare(strict_types=1);

namespace Switon\HttpCache\Tests\Unit\Filter;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Switon\Core\ContextManagerInterface;
use Switon\Core\StopFlow;
use Switon\Eventing\EventDispatcher;
use Switon\Eventing\ListenerProviderInterface;
use Switon\Http\Event\HeadersSending;
use Switon\Http\Event\RequestReady;
use Switon\Http\Event\RequestReceived;
use Switon\Http\RequestHandlerInterface;
use Switon\Http\RequestInterface;
use Switon\Http\ResponseInterface;
use Switon\Http\ServerInterface;
use Switon\HttpCache\Attribute\PageCache;
use Switon\HttpCache\Filter\PageCacheFilter;
use Switon\HttpCache\Filter\PageCacheFilterContext;
use Switon\Redis\ClientInterface;
use Switon\Testing\Container;

use function gzencode;
use function md5;
use function str_ends_with;
use function strlen;

class PageCacheFilterControllerStub
{
    #[PageCache(ttl: 120)]
    public function withDefaultKey(): void
    {
    }

    #[PageCache(ttl: 60, key: ['uid', 'lang' => 'zh-CN'])]
    public function withArrayKey(): void
    {
    }

    #[PageCache(ttl: 0)]
    public function disabled(): void
    {
    }

    public function withoutCache(): void
    {
    }
}

class PageCacheRedisClientDouble implements ClientInterface
{
    public function getUri(): ?string
    {
        return null;
    }

    public function getTransient(): static
    {
        return $this;
    }

    public function hGet(string $key, string $member): mixed
    {
        return false;
    }

    public function hGetAll(string $key): array|false
    {
        return false;
    }

    public function ttl(string $key): int|false
    {
        return false;
    }

    public function hMSet(string $key, array $pairs): bool
    {
        return true;
    }

    public function expire(string $key, int $ttl): bool
    {
        return true;
    }

    public function del(string $key): int|false
    {
        return 1;
    }
}

class TestablePageCacheFilter extends PageCacheFilter
{
    public function inject(
        ContextManagerInterface $contextManager,
        RequestInterface        $request,
        ResponseInterface       $response,
        ClientInterface         $redisCache
    ): void {
        $this->contextManager = $contextManager;
        $this->request = $request;
        $this->response = $response;
        $this->redisCache = $redisCache;
    }

    public function normalizeEtagPublic(?string $etag): string
    {
        return $this->normalizeEtag($etag);
    }

    public function ifNoneMatchContainsPublic(string $ifNoneMatch, string $etag): bool
    {
        return $this->ifNoneMatchContains($ifNoneMatch, $etag);
    }
}

#[AllowMockObjectsWithoutExpectations]
class PageCacheFilterTest extends TestCase
{
    public function testNormalizeEtagNormalizesWeakAndUnquotedEtags(): void
    {
        $filter = new TestablePageCacheFilter('cache:test:');

        $this->assertSame('"abc"', $filter->normalizeEtagPublic('abc'));
        $this->assertSame('"abc"', $filter->normalizeEtagPublic('"abc"'));
        $this->assertSame('"abc"', $filter->normalizeEtagPublic(' W/"abc" '));
        $this->assertSame('', $filter->normalizeEtagPublic(null));
        $this->assertSame('', $filter->normalizeEtagPublic('   '));
    }

    public function testIfNoneMatchContainsSupportsWildcardAndWeakEtags(): void
    {
        $filter = new TestablePageCacheFilter('cache:test:');

        $this->assertTrue($filter->ifNoneMatchContainsPublic('*', '"x"'));
        $this->assertTrue($filter->ifNoneMatchContainsPublic('W/"abc"', '"abc"'));
        $this->assertTrue($filter->ifNoneMatchContainsPublic('"a", W/"abc" , "b"', 'abc'));
        $this->assertFalse($filter->ifNoneMatchContainsPublic('"a", "b"', '"abc"'));
        $this->assertFalse($filter->ifNoneMatchContainsPublic('', '"abc"'));
    }

    public function testOnReadyReturnsEarlyForUnsupportedVerb(): void
    {
        $context = new PageCacheFilterContext();
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $request->expects($this->once())->method('verb')->willReturn('DELETE');
        $contextManager->expects($this->never())->method('getContext');
        $redis->expects($this->never())->method('hGet');

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject(
            $contextManager,
            $request,
            $response,
            $redis
        );
        $event = $this->createReadyEvent('withArrayKey');

        $filter->onReady($event);

        $this->assertNull($context->ttl);
    }

    public function testOnReadyReturnsWhenHandlerHasNoPageCacheAttribute(): void
    {
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $request->expects($this->once())->method('verb')->willReturn('GET');
        $contextManager->expects($this->never())->method('getContext');
        $redis->expects($this->never())->method('hGet');

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject(
            $contextManager,
            $request,
            $response,
            $redis
        );
        $event = $this->createReadyEvent('withoutCache');
        $filter->onReady($event);
    }

    public function testRequestReadyDispatchReturnsOnCacheMissWithArrayKey(): void
    {
        $context = new PageCacheFilterContext();
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $contextManager->expects($this->once())
            ->method('getContext')
            ->willReturn($context);
        $request->expects($this->once())->method('verb')->willReturn('GET');
        $request->expects($this->once())
            ->method('get')
            ->with('uid', '')
            ->willReturn('42');
        $request->method('header')
            ->willReturnCallback(
                static fn (string $name, ?string $default = null): ?string => match ($name) {
                    'accept' => null,
                    'if-none-match' => null,
                    default => $default
                }
            );
        $redis->expects($this->once())
            ->method('hGet')
            ->with(
                'cache:test:' . PageCacheFilterControllerStub::class . '::withArrayKey:::html:lang=zh-CN&uid=42',
                'etag'
            )
            ->willReturn(false);

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject(
            $contextManager,
            $request,
            $response,
            $redis
        );
        $event = $this->createReadyEvent('withArrayKey');

        $this->assertSame($event, $this->dispatchReady($filter, $event));

        $this->assertSame(60, $context->ttl);
        $this->assertSame(
            'cache:test:' . PageCacheFilterControllerStub::class . '::withArrayKey:::html:lang=zh-CN&uid=42',
            $context->key
        );
        $this->assertSame('', $context->if_none_match);
    }

    public function testRequestReadyDispatchPropagatesStopFlowWhenEtagMatches(): void
    {
        $context = new PageCacheFilterContext();
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $contextManager->expects($this->once())
            ->method('getContext')
            ->willReturn($context);
        $request->expects($this->once())->method('verb')->willReturn('GET');
        $request->method('header')
            ->willReturnCallback(
                static fn (string $name, ?string $default = null): ?string => match ($name) {
                    'accept' => null,
                    'if-none-match' => '"etag-1"',
                    default => $default
                }
            );
        $redis->expects($this->once())
            ->method('hGet')
            ->with(
                'cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::html',
                'etag'
            )
            ->willReturn('etag-1');
        $redis->method('ttl')->willReturn(25);
        $headers = [];
        $response->method('setHeader')
            ->willReturnCallback(
                static function (string $name, string $value) use (&$headers, $response): ResponseInterface {
                    $headers[$name] = $value;
                    return $response;
                }
            );
        $response->expects($this->once())
            ->method('setStatus')
            ->with(304, 'Not Modified')
            ->willReturnSelf();
        $response->expects($this->once())
            ->method('setContent')
            ->with('')
            ->willReturnSelf();

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject(
            $contextManager,
            $request,
            $response,
            $redis
        );
        $event = $this->createReadyEvent('withDefaultKey');

        try {
            $this->dispatchReady($filter, $event);
            $this->fail('Expected a 304 stop');
        } catch (StopFlow $stop) {
            $this->assertSame('Not Modified - ETag match', $stop->getMessage());
        }
        $this->assertSame('"etag-1"', $headers['ETag'] ?? null);
        $this->assertSame('max-age=25', $headers['Cache-Control'] ?? null);
        $this->assertTrue(str_ends_with($headers['Expires'] ?? '', ' GMT'));
        $this->assertSame('Accept, X-Requested-With, Accept-Encoding', $headers['Vary'] ?? null);
    }

    public function testRequestReadyDispatchPropagatesStopFlowAfterServingCachedBody(): void
    {
        $context = new PageCacheFilterContext();
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $headers = [];
        $contextManager->expects($this->once())
            ->method('getContext')
            ->willReturn($context);
        $request->expects($this->once())->method('verb')->willReturn('GET');
        $request->method('wantsJson')->willReturn(true);
        $request->method('header')
            ->willReturnCallback(
                static fn (string $name, ?string $default = null): ?string => match ($name) {
                    'accept' => 'application/json',
                    'if-none-match' => '',
                    'accept-encoding' => '',
                    default => $default
                }
            );
        $redis->expects($this->once())
            ->method('hGet')
            ->with('cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::json', 'etag')
            ->willReturn('etag-cache');
        $redis->expects($this->once())
            ->method('hGetAll')
            ->with('cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::json')
            ->willReturn([
                'etag' => 'etag-cache',
                'content-type' => 'text/html',
                'content' => gzencode('cached body'),
            ]);
        $redis->expects($this->once())
            ->method('ttl')
            ->with('cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::json')
            ->willReturn(60);
        $response->method('setHeader')
            ->willReturnCallback(
                static function (string $name, string $value) use (&$headers, $response): ResponseInterface {
                    $headers[$name] = $value;
                    return $response;
                }
            );
        $response->expects($this->once())
            ->method('raw')
            ->with('cached body', 'text/html')
            ->willReturnSelf();

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject($contextManager, $request, $response, $redis);
        $event = $this->createReadyEvent('withDefaultKey');

        $this->expectException(StopFlow::class);
        $this->expectExceptionMessage('Page cache hit');
        try {
            $this->dispatchReady($filter, $event);
        } finally {
            $this->assertTrue($context->cache_used);
            $this->assertSame('"etag-cache"', $headers['ETag'] ?? null);
            $this->assertSame('max-age=60', $headers['Cache-Control'] ?? null);
            $this->assertTrue(str_ends_with($headers['Expires'] ?? '', ' GMT'));
        }
    }

    public function testOnReadyServesCachedBodyWhenAcceptEncodingHeaderIsMissing(): void
    {
        $context = new PageCacheFilterContext();
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $headers = [];
        $contextManager->expects($this->once())
            ->method('getContext')
            ->willReturn($context);
        $request->expects($this->once())->method('verb')->willReturn('GET');
        $request->method('header')
            ->willReturnCallback(
                static fn (string $name, ?string $default = null): ?string => match ($name) {
                    'accept' => null,
                    'if-none-match' => '',
                    'accept-encoding' => null,
                    default => $default
                }
            );
        $redis->expects($this->once())
            ->method('hGet')
            ->with(
                'cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::html',
                'etag'
            )
            ->willReturn('etag-missing-encoding');
        $redis->expects($this->once())
            ->method('hGetAll')
            ->with('cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::html')
            ->willReturn([
                'etag' => 'etag-missing-encoding',
                'content-type' => 'text/plain',
                'content' => gzencode('cached body without encoding header'),
            ]);
        $redis->expects($this->once())
            ->method('ttl')
            ->with('cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::html')
            ->willReturn(45);
        $response->method('setHeader')
            ->willReturnCallback(
                static function (string $name, string $value) use (&$headers, $response): ResponseInterface {
                    $headers[$name] = $value;
                    return $response;
                }
            );
        $response->expects($this->once())
            ->method('raw')
            ->with('cached body without encoding header', 'text/plain')
            ->willReturnSelf();

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject($contextManager, $request, $response, $redis);
        $event = $this->createReadyEvent('withDefaultKey');

        $this->expectException(StopFlow::class);
        $this->expectExceptionMessage('Page cache hit');
        try {
            $filter->onReady($event);
        } finally {
            $this->assertTrue($context->cache_used);
            $this->assertSame('"etag-missing-encoding"', $headers['ETag'] ?? null);
            $this->assertSame('max-age=45', $headers['Cache-Control'] ?? null);
            $this->assertArrayNotHasKey('Content-Encoding', $headers);
        }
    }

    public function testOnReadyUsesMaxAgeOneWhenRedisTtlIsUnavailable(): void
    {
        $context = new PageCacheFilterContext();
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $headers = [];
        $contextManager->expects($this->once())
            ->method('getContext')
            ->willReturn($context);
        $request->expects($this->once())->method('verb')->willReturn('GET');
        $request->method('header')
            ->willReturnCallback(
                static fn (string $name, ?string $default = null): ?string => match ($name) {
                    'accept' => null,
                    'if-none-match' => '',
                    'accept-encoding' => '',
                    default => $default
                }
            );
        $redis->expects($this->once())
            ->method('hGet')
            ->willReturn('etag-without-ttl');
        $redis->expects($this->once())
            ->method('hGetAll')
            ->willReturn([
                'etag' => 'etag-without-ttl',
                'content-type' => 'text/plain',
                'content' => gzencode('cached body'),
            ]);
        $redis->expects($this->once())
            ->method('ttl')
            ->willReturn(false);
        $response->method('setHeader')
            ->willReturnCallback(
                static function (string $name, string $value) use (&$headers, $response): ResponseInterface {
                    $headers[$name] = $value;
                    return $response;
                }
            );
        $response->expects($this->once())->method('raw')->with('cached body', 'text/plain')->willReturnSelf();

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject($contextManager, $request, $response, $redis);
        $event = $this->createReadyEvent('withDefaultKey');

        $this->expectException(StopFlow::class);
        $this->expectExceptionMessage('Page cache hit');
        try {
            $filter->onReady($event);
        } finally {
            $this->assertSame('max-age=1', $headers['Cache-Control'] ?? null);
            $this->assertTrue($context->cache_used);
        }
    }

    public function testOnReadyServesGzipBodyWhenClientAcceptsGzip(): void
    {
        $context = new PageCacheFilterContext();
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $headers = [];
        $compressed = gzencode('cached gzip body');

        $contextManager->expects($this->once())
            ->method('getContext')
            ->willReturn($context);
        $request->expects($this->once())->method('verb')->willReturn('GET');
        $request->method('header')
            ->willReturnCallback(
                static fn (string $name, ?string $default = null): ?string => match ($name) {
                    'accept' => null,
                    'if-none-match' => '',
                    'accept-encoding' => 'gzip,deflate',
                    default => $default
                }
            );
        $redis->expects($this->once())
            ->method('hGet')
            ->with(
                'cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::html',
                'etag'
            )
            ->willReturn('etag-gzip');
        $redis->expects($this->once())
            ->method('hGetAll')
            ->with('cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::html')
            ->willReturn([
                'etag' => 'etag-gzip',
                'content-type' => 'text/plain',
                'content' => $compressed,
            ]);
        $redis->expects($this->once())
            ->method('ttl')
            ->with('cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::html')
            ->willReturn(50);
        $response->method('setHeader')
            ->willReturnCallback(
                static function (string $name, string $value) use (&$headers, $response): ResponseInterface {
                    $headers[$name] = $value;
                    return $response;
                }
            );
        $response->expects($this->once())
            ->method('raw')
            ->with($compressed, 'text/plain')
            ->willReturnSelf();

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject($contextManager, $request, $response, $redis);
        $event = $this->createReadyEvent('withDefaultKey');

        $this->expectException(StopFlow::class);
        $this->expectExceptionMessage('Page cache hit');
        try {
            $filter->onReady($event);
        } finally {
            $this->assertSame('gzip', $headers['Content-Encoding'] ?? null);
            $this->assertSame('"etag-gzip"', $headers['ETag'] ?? null);
            $this->assertTrue($context->cache_used);
        }
    }

    public function testOnReadyPreservesCachedContentTypeExactly(): void
    {
        $context = new PageCacheFilterContext();
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $headers = [];
        $contextManager->expects($this->once())
            ->method('getContext')
            ->willReturn($context);
        $request->expects($this->once())->method('verb')->willReturn('GET');
        $request->method('header')
            ->willReturnCallback(
                static fn (string $name, ?string $default = null): ?string => match ($name) {
                    'accept' => null,
                    'if-none-match' => '',
                    'accept-encoding' => '',
                    default => $default
                }
            );
        $redis->expects($this->once())
            ->method('hGet')
            ->with(
                'cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::html',
                'etag'
            )
            ->willReturn('etag-html-charset');
        $redis->expects($this->once())
            ->method('hGetAll')
            ->with('cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::html')
            ->willReturn([
                'etag' => 'etag-html-charset',
                'content-type' => 'text/html; charset=iso-8859-1',
                'content' => gzencode('cached html body'),
            ]);
        $redis->expects($this->once())
            ->method('ttl')
            ->with('cache:test:' . PageCacheFilterControllerStub::class . '::withDefaultKey:::html')
            ->willReturn(40);
        $response->method('setHeader')
            ->willReturnCallback(
                static function (string $name, string $value) use (&$headers, $response): ResponseInterface {
                    $headers[$name] = $value;
                    return $response;
                }
            );
        $response->expects($this->once())
            ->method('raw')
            ->with('cached html body', 'text/html; charset=iso-8859-1')
            ->willReturnSelf();

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject($contextManager, $request, $response, $redis);
        $event = $this->createReadyEvent('withDefaultKey');

        $this->expectException(StopFlow::class);
        $this->expectExceptionMessage('Page cache hit');
        try {
            $filter->onReady($event);
        } finally {
            $this->assertSame('"etag-html-charset"', $headers['ETag'] ?? null);
            $this->assertArrayNotHasKey('Content-Encoding', $headers);
            $this->assertTrue($context->cache_used);
        }
    }

    public function testOnResponseHeadersSendingReturnsEarlyWhenCacheAlreadyUsed(): void
    {
        $context = new PageCacheFilterContext();
        $context->ttl = 120;
        $context->cache_used = true;
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $contextManager->expects($this->once())
            ->method('getContext')
            ->willReturn($context);
        $response->expects($this->never())->method('getStatusCode');
        $redis->expects($this->never())->method('hMSet');
        $redis->expects($this->never())->method('expire');

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject($contextManager, $request, $response, $redis);
        $event = new HeadersSending($this->createStub(ServerInterface::class), $response);
        $filter->onResponseHeadersSending($event);
    }

    public function testOnResponseHeadersSendingReturnsEarlyWhenTtlIsNull(): void
    {
        $context = new PageCacheFilterContext();
        $context->ttl = null;
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $contextManager->expects($this->once())
            ->method('getContext')
            ->willReturn($context);
        $response->expects($this->never())->method('getStatusCode');
        $redis->expects($this->never())->method('hMSet');

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject($contextManager, $request, $response, $redis);
        $event = new HeadersSending($this->createStub(ServerInterface::class), $response);
        $filter->onResponseHeadersSending($event);
    }

    public function testOnResponseHeadersSendingReturnsEarlyWhenTtlIsZeroOrNegative(): void
    {
        foreach ([0, -1] as $ttl) {
            $context = new PageCacheFilterContext();
            $context->ttl = $ttl;
            $contextManager = $this->createMock(ContextManagerInterface::class);
            $request = $this->createMock(RequestInterface::class);
            $response = $this->createMock(ResponseInterface::class);
            $redis = $this->createMock(PageCacheRedisClientDouble::class);

            $contextManager->expects($this->once())
                ->method('getContext')
                ->willReturn($context);
            $response->expects($this->never())->method('getStatusCode');
            $redis->expects($this->never())->method('hMSet');

            $filter = new TestablePageCacheFilter('cache:test:');
            $filter->inject($contextManager, $request, $response, $redis);
            $event = new HeadersSending($this->createStub(ServerInterface::class), $response);
            $filter->onResponseHeadersSending($event);
        }
    }

    public function testOnResponseHeadersSendingReturnsEarlyWhenStatusIsNot200(): void
    {
        $context = new PageCacheFilterContext();
        $context->ttl = 120;
        $context->key = 'cache:test:not-200';
        $context->if_none_match = '';
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $contextManager->expects($this->once())
            ->method('getContext')
            ->willReturn($context);
        $response->expects($this->once())->method('getStatusCode')->willReturn(500);
        $response->expects($this->never())->method('getContent');
        $redis->expects($this->never())->method('hMSet');
        $redis->expects($this->never())->method('expire');

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject($contextManager, $request, $response, $redis);
        $event = new HeadersSending($this->createStub(ServerInterface::class), $response);
        $filter->onResponseHeadersSending($event);
    }

    public function testOnResponseHeadersSendingWritesCacheAndResponseValidators(): void
    {
        $context = new PageCacheFilterContext();
        $context->ttl = 120;
        $context->key = 'cache:test:key';
        $context->if_none_match = 'outdated-etag';
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $headers = [];
        $body = 'fresh-content';
        $etag = '"' . md5($body) . '"';

        $contextManager->expects($this->once())
            ->method('getContext')
            ->willReturn($context);
        $response->expects($this->once())->method('getStatusCode')->willReturn(200);
        $response->expects($this->once())->method('getContent')->willReturn($body);
        $response->method('getHeader')->willReturnMap([['Content-Type', null, 'text/html']]);
        $redis->expects($this->once())
            ->method('hMSet')
            ->with(
                'cache:test:key',
                [
                    'ttl' => 120,
                    'etag' => $etag,
                    'content-type' => 'text/html',
                    'content' => gzencode($body),
                ]
            )
            ->willReturn(true);
        $redis->expects($this->once())
            ->method('expire')
            ->with('cache:test:key', 120)
            ->willReturn(true);
        $response->expects($this->never())->method('setStatus');
        $response->method('setHeader')
            ->willReturnCallback(
                static function (string $name, string $value) use (&$headers, $response): ResponseInterface {
                    $headers[$name] = $value;
                    return $response;
                }
            );

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject($contextManager, $request, $response, $redis);
        $event = new HeadersSending($this->createStub(ServerInterface::class), $response);
        $filter->onResponseHeadersSending($event);

        $this->assertSame("max-age={$context->ttl}", $headers['Cache-Control'] ?? null);
        $this->assertSame($etag, $headers['ETag'] ?? null);
        $this->assertTrue(str_ends_with($headers['Expires'] ?? '', ' GMT'));
        $this->assertGreaterThan(10, strlen($headers['Expires'] ?? ''));
    }

    public function testRejectedWriteLeavesExistingCacheLifetimeUntouched(): void
    {
        $redis = $this->createMock(PageCacheRedisClientDouble::class);
        $redis->expects($this->once())->method('hMSet')->willReturn(false);
        $redis->expects($this->never())->method('expire');
        $redis->expects($this->never())->method('del');

        $this->assertFailedWritePreservesResponse($redis);
    }

    public function testRejectedExpiryAttemptsDeletionEvenWhenCleanupFails(): void
    {
        $redis = $this->createMock(PageCacheRedisClientDouble::class);
        $redis->expects($this->once())->method('hMSet')->with('cache:test:page')->willReturn(true);
        $redis->expects($this->once())->method('expire')->with('cache:test:page', 60)->willReturn(false);
        $redis->expects($this->once())->method('del')->with('cache:test:page')->willReturn(false);

        $this->assertFailedWritePreservesResponse($redis);
    }

    protected function assertFailedWritePreservesResponse(ClientInterface $redis): void
    {
        $container = new Container();
        $container->replace(ClientInterface::class, $redis);
        $filter = $container->make(PageCacheFilter::class, ['prefix' => 'cache:test:']);
        $context = $filter->getContext();
        $context->key = 'cache:test:page';
        $context->ttl = 60;
        $context->if_none_match = '*';
        $response = $container->get(ResponseInterface::class)->text('fresh');

        $filter->onResponseHeadersSending(new HeadersSending($this->createStub(ServerInterface::class), $response));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('fresh', $response->getContent());
        foreach (['ETag', 'Cache-Control', 'Expires', 'Vary'] as $header) {
            $this->assertFalse($response->hasHeader($header), $header);
        }
    }

    public function testOnResponseHeadersSendingSets304WhenNewEtagMatchesIfNoneMatch(): void
    {
        $context = new PageCacheFilterContext();
        $context->ttl = 30;
        $context->key = 'cache:test:key304';
        $context->if_none_match = '"' . md5('same-content') . '"';
        $contextManager = $this->createMock(ContextManagerInterface::class);
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $redis = $this->createMock(PageCacheRedisClientDouble::class);

        $contextManager->expects($this->once())
            ->method('getContext')
            ->willReturn($context);
        $response->expects($this->once())->method('getStatusCode')->willReturn(200);
        $response->expects($this->once())->method('getContent')->willReturn('same-content');
        $response->method('getHeader')->willReturnMap([['Content-Type', null, 'text/plain']]);
        $redis->expects($this->once())->method('hMSet')->willReturn(true);
        $redis->expects($this->once())->method('expire')->with('cache:test:key304', 30)->willReturn(true);
        $response->expects($this->once())
            ->method('setStatus')
            ->with(304, 'Not Modified')
            ->willReturnSelf();
        $response->expects($this->once())
            ->method('setContent')
            ->with('')
            ->willReturnSelf();
        $headers = [];
        $response->method('setHeader')
            ->willReturnCallback(
                static function (string $name, string $value) use (&$headers, $response): ResponseInterface {
                    $headers[$name] = $value;
                    return $response;
                }
            );

        $filter = new TestablePageCacheFilter('cache:test:');
        $filter->inject($contextManager, $request, $response, $redis);
        $event = new HeadersSending($this->createStub(ServerInterface::class), $response);
        $filter->onResponseHeadersSending($event);

        $this->assertSame('"' . md5('same-content') . '"', $headers['ETag'] ?? null);
        $this->assertSame('max-age=30', $headers['Cache-Control'] ?? null);
        $this->assertTrue(str_ends_with($headers['Expires'] ?? '', ' GMT'));
        $this->assertSame('Accept, X-Requested-With, Accept-Encoding', $headers['Vary'] ?? null);
    }

    public function testOneWorkerSeparatesMountedPathsHostsAndJsonRequests(): void
    {
        $container = new Container();
        $redis = $this->createMock(PageCacheRedisClientDouble::class);
        $redis->expects($this->exactly(7))->method('hGet')->willReturn(false);
        $container->replace(ClientInterface::class, $redis);
        $filter = $container->make(PageCacheFilter::class, ['prefix' => 'cache:test:']);
        $request = $container->get(RequestInterface::class);
        $server = $this->createStub(ServerInterface::class);
        $event = $this->createReadyEvent('withDefaultKey');
        $keys = [];
        foreach ([
            ['a.test', '/one/items/1', [], []],
            ['b.test', '/one/items/1', [], []],
            ['a.test', '/two/items/1', [], []],
            ['a.test', '/one/items/2', [], []],
            ['a.test', '/one/items/1', ['ajax' => ''], []],
            ['a.test', '/one/items/1', [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']],
            ['a.test', '/one/items/1', [], ['HTTP_ACCEPT' => 'application/json']],
        ] as [$host, $uri, $query, $headers]) {
            $container->get(ContextManagerInterface::class)->reset();
            $request->onRequestReceived(new RequestReceived($server, $query, [], $headers + [
                'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => $host, 'REQUEST_URI' => $uri,
            ], '', [], []));
            $filter->onReady($event);
            $keys[] = $filter->getContext()->key;
        }
        $this->assertCount(5, array_unique($keys));
        $this->assertSame($keys[4], $keys[5]);
        $this->assertSame($keys[4], $keys[6]);
    }

    public function testPostAndDisabledActionsBypassRedisAndHeadMissDoesNotWrite(): void
    {
        $container = new Container();
        $redis = $this->createMock(PageCacheRedisClientDouble::class);
        $redis->expects($this->once())->method('hGet')->willReturn(false);
        $redis->expects($this->never())->method('hMSet');
        $container->replace(ClientInterface::class, $redis);
        $filter = $container->make(PageCacheFilter::class, ['prefix' => 'cache:test:']);
        $server = $this->createStub(ServerInterface::class);
        foreach (['POST' => 'withDefaultKey', 'GET' => 'disabled', 'HEAD' => 'withDefaultKey'] as $verb => $action) {
            $container->get(ContextManagerInterface::class)->reset();
            $container->get(RequestInterface::class)->onRequestReceived(new RequestReceived(
                $server,
                [],
                [],
                ['REQUEST_METHOD' => $verb, 'REQUEST_URI' => '/'],
                '',
                [],
                []
            ));
            $filter->onReady($this->createReadyEvent($action));
            $this->assertNull($filter->getContext()->ttl);
            $filter->onResponseHeadersSending(new HeadersSending($server, $container->get(ResponseInterface::class)->text('result')));
        }
    }

    public function testHeadReusesGetAndHonorsGzipExclusion(): void
    {
        $container = new Container();
        $redis = $this->createMock(PageCacheRedisClientDouble::class);
        $redis->expects($this->once())->method('hGet')->willReturn('tag');
        $redis->expects($this->once())->method('hGetAll')->willReturn(['etag' => 'tag', 'content' => gzencode('result')]);
        $redis->method('ttl')->willReturn(20);
        $container->replace(ClientInterface::class, $redis);
        $filter = $container->make(PageCacheFilter::class, ['prefix' => 'cache:test:']);
        $container->get(RequestInterface::class)->onRequestReceived(new RequestReceived(
            $this->createStub(ServerInterface::class),
            [],
            [],
            [
                'REQUEST_METHOD' => 'HEAD', 'REQUEST_URI' => '/', 'HTTP_ACCEPT_ENCODING' => 'br, gzip;q=0',
            ],
            '',
            [],
            []
        ));
        $container->get(ResponseInterface::class)->setHeader('Vary', 'Origin, accept');
        try {
            $filter->onReady($this->createReadyEvent('withDefaultKey'));
            $this->fail('Expected a cache hit');
        } catch (StopFlow) {
            $response = $container->get(ResponseInterface::class);
            $this->assertSame('Origin, accept, X-Requested-With, Accept-Encoding', $response->getHeader('Vary'));
            $this->assertSame('result', $response->getContent());
            $this->assertSame('text/plain', $response->getHeader('Content-Type'));
            $this->assertFalse($response->hasHeader('Content-Encoding'));
        }
    }

    public function testPublicPageCanBeStoredAndReusedAcrossIncomingSessionCookies(): void
    {
        $container = new Container();
        $redis = $this->createMock(PageCacheRedisClientDouble::class);
        $pages = [];
        $redis->expects($this->exactly(2))->method('hGet')->willReturnCallback(
            static function (string $key, string $field) use (&$pages) {
                return $pages[$key][$field] ?? false;
            }
        );
        $redis->expects($this->once())->method('hMSet')->willReturnCallback(
            static function (string $key, array $pairs) use (&$pages): bool {
                $pages[$key] = $pairs;
                return true;
            }
        );
        $redis->expects($this->once())->method('expire')->willReturn(true);
        $redis->expects($this->once())->method('hGetAll')->willReturnCallback(
            static function (string $key) use (&$pages): array {
                return $pages[$key];
            }
        );
        $redis->method('ttl')->willReturn(100);
        $container->replace(ClientInterface::class, $redis);
        $filter = $container->make(PageCacheFilter::class, ['prefix' => 'cache:test:']);
        $server = $this->createStub(ServerInterface::class);
        $request = $container->get(RequestInterface::class);
        $response = $container->get(ResponseInterface::class);
        $event = $this->createReadyEvent('withDefaultKey');
        $headers = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/public'];

        $request->onRequestReceived(new RequestReceived(
            $server,
            [],
            [],
            $headers + ['HTTP_COOKIE' => 'sid=first'],
            '',
            ['sid' => 'first'],
            []
        ));
        $filter->onReady($event);
        $filter->onResponseHeadersSending(new HeadersSending($server, $response->text('public page')));

        $container->get(ContextManagerInterface::class)->reset();
        $request->onRequestReceived(new RequestReceived(
            $server,
            [],
            [],
            $headers + ['HTTP_COOKIE' => 'sid=second'],
            '',
            ['sid' => 'second'],
            []
        ));
        try {
            $filter->onReady($event);
            $this->fail('Expected the public page to be reused');
        } catch (StopFlow) {
            $this->assertSame('public page', $response->getContent());
        }
    }

    public function testSkipPrivateAndNonBufferedResponses(): void
    {
        $container = new Container();
        $redis = $this->createMock(PageCacheRedisClientDouble::class);
        $redis->expects($this->never())->method('hMSet');
        $container->replace(ClientInterface::class, $redis);
        $filter = $container->make(PageCacheFilter::class, ['prefix' => 'cache:test:']);
        $response = $container->get(ResponseInterface::class);
        $server = $this->createStub(ServerInterface::class);
        foreach (['private', 'public, NO-STORE', 'no-cache', 'max-age=0', 'cookie', 'header', 'file', 'stream', 'encoded'] as $case) {
            $container->get(ContextManagerInterface::class)->reset();
            $filter->getContext()->ttl = 60;
            $response->text('result');
            match ($case) {
                'cookie' => $response->setCookie('theme', 'blue'),
                'header' => $response->setHeader('Set-Cookie', 'theme=blue'),
                'file' => $response->setFile(__FILE__),
                'stream' => $response->getContext()->chunked = true,
                'encoded' => $response->setHeader('Content-Encoding', 'br'),
                default => $response->setHeader('Cache-Control', $case),
            };
            $filter->onResponseHeadersSending(new HeadersSending($server, $response));
            $this->assertFalse($response->hasHeader('ETag'));
        }
    }

    protected function dispatchReady(PageCacheFilter $filter, RequestReady $event): object
    {
        $container = new Container();
        $container->get(ListenerProviderInterface::class)->register($filter);
        return $container->get(EventDispatcher::class)->dispatch($event);
    }

    protected function createReadyEvent(string $method): RequestReady
    {
        return new RequestReady(
            $this->createStub(RequestHandlerInterface::class),
            new ReflectionMethod(PageCacheFilterControllerStub::class, $method)
        );
    }
}
