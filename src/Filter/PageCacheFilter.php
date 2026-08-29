<?php

declare(strict_types=1);

namespace Switon\HttpCache\Filter;

use ReflectionMethod;
use Switon\Core\AppInterface;
use Switon\Core\Attributes;
use Switon\Core\Attribute\Autowired;
use Switon\Core\ContextAware;
use Switon\Core\ContextManagerInterface;
use Switon\Core\StopFlow;
use Switon\Eventing\Attribute\EventListener;
use Switon\Http\Event\HeadersSending;
use Switon\Http\Event\RequestReady;
use Switon\Http\RequestInterface;
use Switon\Http\ResponseInterface;
use Switon\HttpCache\Attribute\PageCache as PageCacheAttribute;
use Switon\Redis\ClientInterface;

use function array_map;
use function explode;
use function http_build_query;
use function implode;
use function in_array;
use function is_int;
use function is_string;
use function ksort;
use function max;
use function md5;
use function preg_match;
use function rawurlencode;
use function sprintf;
use function str_starts_with;
use function strtolower;
use function trim;

/**
 * Caches controller action responses and serves conditional HTTP responses from Redis.
 *
 * Use only for public representations. A hit skips argument binding, action interceptors
 * and rendering. The host, path and JSON preference vary automatically. The action
 * declares additional input keys. Cookies and user identity never partition entries.
 *
 * Road-signs:
 * - GET and HEAD lookup before argument binding: RequestReady
 * - rendered GET storage and conditional responses: HeadersSending
 *
 * @see \Switon\HttpCache\Attribute\PageCache
 * @see \Switon\Http\Event\RequestReady
 * @see \Switon\Http\Event\HeadersSending
 */
class PageCacheFilter implements ContextAware
{
    #[Autowired] protected AppInterface $app;
    #[Autowired] protected ContextManagerInterface $contextManager;
    #[Autowired] protected RequestInterface $request;
    #[Autowired] protected ResponseInterface $response;
    #[Autowired] protected ClientInterface $redisCache;

    protected string $prefix;
    /** @var array<string, PageCacheAttribute|false> Per-handler cache attribute lookup table. */
    protected array $pageCaches = [];

    /** @noinspection PhpTypedPropertyMightBeUninitializedInspection */
    public function __construct(?string $prefix = null)
    {
        $this->prefix = $prefix ?? sprintf('cache:%s:page_cache:', $this->app->id());
    }

    /**
     * Return request-local page-cache state for the current request.
     */
    public function getContext(): PageCacheFilterContext
    {
        return $this->contextManager->getContext($this);
    }

    /**
     * Resolve the page-cache attribute for one controller method.
     */
    protected function getPageCache(ReflectionMethod $rMethod): PageCacheAttribute|false
    {
        /** @noinspection PhpIncompatibleReturnTypeInspection */
        return Attributes::first($rMethod, PageCacheAttribute::class) ?? false;
    }

    /**
     * Format a strong ETag from cached content.
     */
    protected function formatEtag(string $content): string
    {
        return '"' . md5($content) . '"';
    }

    /**
     * Normalize ETag values for weak/quoted comparison.
     */
    protected function normalizeEtag(?string $etag): string
    {
        $etag = trim((string)$etag);
        if ($etag === '') {
            return '';
        }

        if (str_starts_with($etag, 'W/')) {
            $etag = trim(substr($etag, 2));
        }

        return '"' . trim($etag, '"') . '"';
    }

    /**
     * Check whether If-None-Match contains the resolved ETag.
     */
    protected function ifNoneMatchContains(string $ifNoneMatch, string $etag): bool
    {
        $etag = $this->normalizeEtag($etag);
        if ($etag === '') {
            return false;
        }

        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*') {
                return true;
            }

            if ($this->normalizeEtag($candidate) === $etag) {
                return true;
            }
        }

        return false;
    }

    /**
     * Serve a cached response or 304 before the controller action runs.
     */
    #[EventListener] public function onReady(RequestReady $event): void
    {
        $verb = $this->request->verb();
        if (!in_array($verb, ['GET', 'HEAD'], true)) {
            return;
        }

        $key = $event->controller . '::' . $event->action;
        if (($pageCache = $this->pageCaches[$key] ?? null) === null) {
            $pageCache = $this->pageCaches[$key] = $this->getPageCache($event->method);
        }

        if ($pageCache === false || $pageCache->ttl <= 0) {
            return;
        }

        $context = $this->getContext();
        // HEAD may reuse GET bytes for Content-Length, but a HEAD miss must never populate GET.
        $context->ttl = $verb === 'GET' ? $pageCache->ttl : null;
        $params = [];
        foreach ($pageCache->key ?? [] as $name => $value) {
            if (is_int($name)) {
                $name = $value;
                $value = $this->request->get($name, '');
            }
            if ($value !== '') {
                $params[$name] = $value;
            }
        }
        ksort($params);
        $query = http_build_query($params);
        $context->key = $this->prefix . $key . ':' . rawurlencode(strtolower($this->request->host()))
            . ':' . rawurlencode($this->request->path())
            . ($this->request->wantsJson() ? ':json' : ':html')
            . ($query === '' ? '' : ':' . $query);

        $context->if_none_match = $this->request->header('if-none-match') ?? '';

        if (($etag = $this->redisCache->hGet($context->key, 'etag')) === false) {
            return;
        }

        if ($this->ifNoneMatchContains($context->if_none_match, (string)$etag)) {
            $this->varyResponse();
            $context->cache_used = true;
            $this->response->setHeader('ETag', $this->normalizeEtag((string)$etag));
            $ttl = max($this->redisCache->ttl($context->key), 1);
            $this->response->setHeader('Cache-Control', "max-age=$ttl");
            $this->response->setHeader('Expires', gmdate('D, d M Y H:i:s', time() + $ttl) . ' GMT');
            $this->response->setStatus(304, 'Not Modified');
            $this->response->setContent('');
            throw StopFlow::because('Not Modified - ETag match');
        }

        if (!$cache = $this->redisCache->hGetAll($context->key)) {
            return;
        }
        if (!isset($cache['etag'], $cache['content'])) {
            return;
        }

        $contentType = (string)($cache['content-type'] ?? '') ?: 'text/plain';
        $acceptEncoding = $this->request->header('accept-encoding') ?? '';
        $gzip = preg_match('/(?:^|,)\s*gzip\s*(?:;\s*q\s*=\s*([0-9.]+)\s*)?(?:,|$)/i', $acceptEncoding, $matches)
            && (float)($matches[1] ?? 1) > 0;
        $raw = (string)$cache['content'];
        $body = $gzip ? $raw : gzdecode($raw);
        if ($body === false) {
            return;
        }

        $this->varyResponse();
        $this->response->setHeader('ETag', $this->normalizeEtag((string)$cache['etag']));
        $ttl = max($this->redisCache->ttl($context->key), 1);
        $this->response->setHeader('Cache-Control', "max-age=$ttl");
        $this->response->setHeader('Expires', gmdate('D, d M Y H:i:s', time() + $ttl) . ' GMT');
        if ($gzip) {
            $this->response->setHeader('Content-Encoding', 'gzip');
        }
        $this->response->raw($body, $contentType);
        $context->cache_used = true;

        throw StopFlow::because('Page cache hit');
    }

    /** Add representation-varying request headers unless `Vary` is already `*`. */
    protected function varyResponse(): void
    {
        $vary = trim($this->response->getHeader('Vary') ?? '');
        if ($vary === '*') {
            return;
        }

        $fields = $vary === '' ? [] : array_map('trim', explode(',', $vary));
        $existing = array_map('strtolower', $fields);
        foreach (['Accept', 'X-Requested-With', 'Accept-Encoding'] as $field) {
            if (!in_array(strtolower($field), $existing, true)) {
                $fields[] = $field;
            }
        }
        $this->response->setHeader('Vary', implode(', ', $fields));
    }

    /**
     * Persist a successful response into Redis and finalize cache headers.
     *
     * @noinspection PhpUnusedParameterInspection
     */
    #[EventListener] public function onResponseHeadersSending(HeadersSending $event): void
    {
        $context = $this->getContext();

        if ($context->cache_used === true || $context->ttl === null || $context->ttl <= 0) {
            return;
        }

        if ($this->response->getStatusCode() !== 200
            || $this->response->hasFile() || $this->response->isChunked()
            || $this->response->getCookies() !== [] || $this->response->hasHeader('Set-Cookie')
            || $this->response->hasHeader('Content-Encoding')
            || preg_match('/(?:^|,)\s*(?:private|no-store|no-cache|max-age\s*=\s*0(?![\d.]))/i', $this->response->getHeader('Cache-Control') ?? '')
        ) {
            return;
        }

        $content = $this->response->getContent();
        if (!is_string($content)) {
            return;
        }
        $etag = $this->formatEtag($content);

        $stored = $this->redisCache->hMSet(
            $context->key,
            [
                'ttl' => $context->ttl,
                'etag' => $etag,
                'content-type' => $this->response->getHeader('Content-Type') ?? 'text/plain',
                'content' => gzencode($content)
            ]
        );
        if (!$stored) {
            return;
        }
        if (!$this->redisCache->expire($context->key, $context->ttl)) {
            // A new hash without an expiry could serve stale content indefinitely.
            $this->redisCache->del($context->key);
            return;
        }

        $this->varyResponse();
        $this->response->setHeader('ETag', $etag);
        $this->response->setHeader('Cache-Control', "max-age=$context->ttl");
        $this->response->setHeader('Expires', gmdate('D, d M Y H:i:s', time() + $context->ttl) . ' GMT');
        if ($this->ifNoneMatchContains($context->if_none_match, $etag)) {
            $this->response->setStatus(304, 'Not Modified');
            $this->response->setContent('');
        }
    }
}
