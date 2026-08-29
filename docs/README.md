# HTTP Cache {#http-cache-package}

Use `Switon\HttpCache\Attribute\PageCache` for public pages where a repeat request may
skip the action. For conditional requests that must still run the action, see
[PageCache or ETag?](design.md#core-choice).

## Installation {#installation}

```bash
composer require switon/http-cache
```

The Switon event provider discovers `PageCacheFilter` through `extra.switon.listeners`.
Configure a working `Switon\Redis\ClientInterface` and enable gzip support in PHP.
No additional `RequestHandler.filters` entry is needed.

## Quick Start {#quick-start}

On the [product list action](../README.md), `#[PageCache(ttl: 60, key: ['category'])]`
gives each category a minute of reuse. The default lifetime is three seconds.
Zero or less disables both lookup and storage. It does not delete an existing Redis key.

## Core Concepts {#core-concepts}

### Page Cache {#page-cache}

The filter looks up the entry at `RequestReady`, after request-level authorization
and validation events. A hit raises `StopFlow`. Argument binding, action interceptors,
the action and view rendering are skipped. Response finalization still runs.

### Which requests share a key? {#cache-key}

| Input | How the filter uses it |
| --- | --- |
| Application, controller and action | The default prefix includes the app ID. The routed class and method identify the action. |
| Host and path | Lowercase host including an explicit port, plus `RequestInterface::path()` including the mount. Route IDs in the path vary automatically. |
| HTML or JSON | `wantsJson()` groups JSON Accept headers, XMLHttpRequest and the `ajax` flag together. |
| `key: ['category', 'page']` | Read these names from merged request input. Missing, null and empty string values are omitted. Zero is retained. |
| `key: ['category', 'revision' => 'v2']` | Read `category` and add a fixed revision. Change the revision to start a new set of entries. |

With no `key`, query parameters are ignored except for representation selection.
Keys are built before argument binding. An omitted `page` and explicit `page=1` may
produce separate entries even if the action defaults to page one.

The key does not include identity, cookies, scheme or arbitrary headers. For example,
`key: ['lang']` reads request input. It cannot capture a locale chosen from a cookie
or `Accept-Language`. Only cache output that is identical for everyone sharing the key.

### Revalidation {#revalidation}

A matching `If-None-Match` returns 304 with an empty body, the ETag and cache lifetime
headers. The filter accepts weak tags, lists and `*`. If Redis has expired the entry,
the action runs again. Even then, an unchanged body can produce 304 after the fresh
result is stored.

### Redis Storage {#redis-storage}

Each Redis hash holds gzip-compressed content, content type, ETag and original lifetime.
A hit uses the remaining Redis lifetime for `max-age` and `Expires`. The filter can send
stored gzip bytes directly or decode them for clients including those sending `gzip;q=0`.
It adds `Accept`, `X-Requested-With` and `Accept-Encoding` to `Vary` unless `Vary` is `*`.
Custom action headers are not replayed. Set per-request headers in response listeners.

### Method Scope {#method-scope}

| Method | Cache hit | Cache miss |
| --- | --- | --- |
| GET | Reuse the body or return 304 | Store an eligible response at `HeadersSending` |
| HEAD | Reuse GET metadata. The server suppresses the body. | Continue without populating GET |
| POST and other methods | No lookup | No storage |

Only buffered 200 responses with string bodies qualify. Files, streams, pre-encoded
responses, queued cookies, `Set-Cookie` and `private`, `no-store`, `no-cache` or
`max-age=0` directives prevent storage. These checks apply **on a miss**. A previously
cached response can be served before the action has a chance to set any of them.

If Redis returns `false` when storing the page or setting its expiry, the filter
leaves the rendered response unchanged. If expiry fails, it also attempts to delete
the entry.

## Configuration {#configuration}

The default prefix is `cache:{app_id}:page_cache:`. Give each application a separate
namespace if you override it. To use an existing named Redis service called `pageCache`,
configure the filter in `switon.yml`.

```yaml
Switon\HttpCache\Filter\PageCacheFilter:
  prefix: 'cache:catalog:page_cache:'
  redisCache: '#pageCache'
```

## Option Discovery {#option-discovery}

Run this in the application that installed the package.

```bash
bash bin/console config:options 'Switon\HttpCache\Filter\PageCacheFilter'
```

## Keep in Mind {#keep-in-mind}

Domain writes do not invalidate entries. Choose a lifetime that matches how long stale
data is acceptable. After upgrading from action-only keys, expect a cold cache while
old entries expire.

## Next {#next}

- [Diagnose a cache miss or an unexpected response](faq.md)
- [Understand the lookup and storage boundaries](design.md)
