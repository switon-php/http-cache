# HTTP Cache FAQ {#http-cache-faq}

### Why is the filter missing from `filter:list --enabled`? {#manual-filter-registration}

That command reports `RequestHandler.filters`. The event provider registers this package
through Composer listener metadata. Check that the running application installed
`switon/http-cache` and can resolve [the filter configuration](README.md#option-discovery).

### Why does the query run every time? {#cache-not-used}

Repeat the same GET within the configured lifetime. Check the [key inputs](README.md#cache-key),
then inspect the first response. A queued response cookie, a `Set-Cookie` header or
`Cache-Control: private` prevents storage even on a 200. HEAD can reuse an entry but
never fills one.

### Can a signed-in visitor receive a cached page? {#session-cookie}

Yes. A request carrying a session cookie can read and populate the same entry as an
anonymous request. A hit skips the action, so setting `private` inside it comes too
late. Leave `#[PageCache]` off personalized actions.

### Why does the second page show the first page of results? {#wrong-variant}

`/products?page=1` and `/products?page=2` share an entry unless you select `page`.
Use `#[PageCache(ttl: 60, key: ['page'])]`. Path segments such as `/products/42` already
participate in the key.

### Why does a JSON request miss the HTML entry? {#json-variant}

A view and its data can share a URL. Switon uses the same `wantsJson()` decision for
cache selection and view dispatch, including `?ajax` and XMLHttpRequest.

### Why did I get 304 after the query ran? {#missing-304}

The Redis entry expired, but the freshly rendered body still matched the client's
ETag. The filter stored the fresh body before clearing the outgoing response.
