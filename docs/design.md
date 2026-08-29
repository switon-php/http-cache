# Design Rationale {#design-rationale}

## PageCache or ETag? {#core-choice}

| What must happen on a repeat GET? | Choose |
| --- | --- |
| Run the action and suppress an unchanged response body | `#[ETag]` from Switon HTTP |
| Reuse a public result and skip the action on a hit | `#[PageCache]` with Redis |

PageCache supplies its own validator. On an eligible response it takes precedence
over the HTTP ETag transformer. Adding both does not make a cache hit run the action.

## Why check Redis before binding arguments? {#core-problem}

Binding a route ID to an entity can already involve a database query. `RequestReady`
comes after request-level checks and before binding, so a hit can avoid that query too.
Keep required access checks before lookup. A check inside the action only runs on misses.

## Why wait until headers are sent to store the result? {#primary-goal}

The action may return an array that becomes a JSON envelope or data for a template.
At `HeadersSending` the filter can see the rendered bytes, content type, status and queued
cookies. It can store the bytes and still change the outgoing status to 304.

## Which inputs deserve a separate entry? {#trade-off}

A product ID in the path always distinguishes resources. A tracking parameter usually
does not. Switon includes the host, path and HTML/JSON choice automatically and leaves
query selection to the action. See [key examples](README.md#cache-key).
