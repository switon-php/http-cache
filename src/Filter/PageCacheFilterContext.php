<?php

declare(strict_types=1);

namespace Switon\HttpCache\Filter;

/**
 * Holds request-local state shared by page-cache filter listeners.
 *
 * Use when <code>\Switon\HttpCache\Filter\PageCacheFilter</code> needs to pass
 * cache metadata between <code>RequestReady</code> and <code>HeadersSending</code>.
 *
 * @see \Switon\HttpCache\Filter\PageCacheFilter
 */
class PageCacheFilterContext
{
    /** Write lifetime in seconds. Null leaves HEAD and unmarked requests read-only. */
    public ?int $ttl = null;

    /** Resolved Redis hash key for the current request. */
    public string $key;

    /** Incoming If-None-Match header value. */
    public string $if_none_match;

    /** True when Redis supplied the body or satisfied a conditional request. */
    public bool $cache_used = false;
}
