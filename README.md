# Switon HTTP Cache Package

[![HTTP Cache CI](https://img.shields.io/github/actions/workflow/status/switon-php/http-cache/ci.yml?branch=main&label=HTTP%20Cache%20CI)](https://github.com/switon-php/http-cache/actions/workflows/ci.yml) [![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4)](https://www.php.net/)

## Can a repeat request skip the database query entirely?

`#[PageCache]` lets Switon answer a public GET from Redis before binding arguments or
calling the action. A matching `If-None-Match` can skip fetching the body from Redis too.

```bash
composer require switon/http-cache
```

In a Switon app with Redis configured, put the policy next to the query.

```php
namespace App\Controller;

use App\Entity\Product;
use App\Repository\ProductRepository;
use Switon\Core\Attribute\Autowired;
use Switon\Http\Controller;
use Switon\HttpCache\Attribute\PageCache;
use Switon\Routing\Attribute\GetMapping;
use Switon\Routing\Attribute\RequestMapping;

#[RequestMapping('/products')]
class ProductController extends Controller
{
    #[Autowired] protected ProductRepository $productRepository;

    /** @return list<Product> */
    #[GetMapping('')]
    #[PageCache(ttl: 60, key: ['category'])]
    public function indexAction(string $category = 'all'): array
    {
        return $this->productRepository->all(['category' => $category], ['id', 'name']);
    }
}
```

`ProductRepository` belongs to the application. For a public catalog with identical
results for all visitors, the next minute looks like this.

| Request | Result |
| --- | --- |
| First `GET /products?category=books` | Run the query and cache the rendered response. |
| Same URL with `&utm_source=mail` | Reuse the books response. Only `category` was selected. |
| Same URL with a matching `If-None-Match` | Return 304 with the ETag and no body. |
| `GET /products?category=games` | Use a separate entry. |

**Keep personalized pages out of this cache.** A hit skips the action, including any
user-specific checks inside it.

Read [how to choose a key](docs/README.md#cache-key), [when to use ETag alone](docs/design.md)
or [why a request missed](docs/faq.md).

## License

MIT.
