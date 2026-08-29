<?php

declare(strict_types=1);

namespace Switon\HttpCache\Attribute;

use Attribute;
use Switon\Core\Attribute\AiEntry;

/**
 * Reuse a public GET response before the action runs.
 * HEAD can reuse a GET entry but never populates it on a miss.
 *
 * Requests with session cookies share the same entry. A response cookie prevents
 * storage on a miss. Keep personalized actions out of the page cache.
 *
 * The filter varies by action, host, path and JSON preference. List every additional
 * input that changes the result, for example `#[PageCache(60, ['category', 'page'])]`.
 * Missing inputs and empty strings share the same cache key.
 * A named entry such as `['version' => 'v2']` supplies a fixed value.
 *
 * Road-signs:
 * - public response reuse before action execution: PageCacheFilter
 * - conditional requests without page storage: ETag
 *
 * @see \Switon\Caching\SimpleCache Cache application data through PSR-16
 * @see \Switon\HttpCache\Filter\PageCacheFilter
 * @see \Switon\Http\Attribute\ETag
 */
#[AiEntry('page-cache', 'http-cache', 'response-cache')]
#[Attribute(Attribute::TARGET_METHOD)]
class PageCache
{
    /** Cache lifetime in seconds. Zero or less disables reads and writes. */
    public int $ttl;

    /** @var array<int|string, mixed>|null Cache key rule list or fixed key-value map. */
    public ?array $key;

    /**
     * @param int $ttl Cache lifetime in seconds. Defaults to three.
     * @param array<int|string, mixed>|null $key Request key rules or fixed key-value pairs
     */
    public function __construct(int $ttl = 3, ?array $key = null)
    {
        $this->ttl = $ttl;
        $this->key = $key;
    }
}
