<?php

use App\Controllers\BookController;
use CodeIgniter\HTTP\IncomingRequest;
use PHPUnit\Framework\TestCase;

final class BookControllerCatalogTest extends TestCase
{
    public function testCatalogQueryKeepsFiltersAndPagination(): void
    {
        $reflection = new ReflectionClass(BookController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $params = $reflection->getMethod('buildBookQueryParams')->invoke(
            $controller, 'science', [' Fiction ', 'Children'], true, 3,
            ['select' => 'id,title,authors,genres,image,year']
        );

        $this->assertSame(10, $params['limit']);
        $this->assertSame(20, $params['offset']);
        $this->assertSame('eq.false', $params['is_test_data']);
        $this->assertSame('cs.{Fiction,Children}', $params['genres']);
        $this->assertStringContainsString('title.ilike.*science*', $params['or']);
        $this->assertSame('id,title,authors,genres,image,year', $params['select']);
    }

    public function testMalformedFiltersDoNotCauseTypeErrors(): void
    {
        $reflection = new ReflectionClass(BookController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getGet')->willReturnMap([
            ['search', null, null, ['unexpected']],
            ['genres', null, null, ['Fiction', ['unexpected']]],
            ['page', null, null, -2],
        ]);
        $reflection->getProperty('request')->setValue($controller, $request);

        $this->assertSame(['', ['Fiction'], 1], $reflection->getMethod('catalogFilters')->invoke($controller));
    }
    public function testCachedCatalogPageSkipsRemoteRequests(): void
    {
        $reflection = new ReflectionClass(BookController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $cache = new class {
            public array $values = [];
            public function get($key) { return $this->values[$key] ?? null; }
        };
        $reflection->getProperty('cache')->setValue($controller, $cache);
        $params = $reflection->getMethod('buildBookQueryParams')->invoke($controller, '', [], true, 1, []);
        $key = $reflection->getMethod('bookCacheKey')->invoke($controller, 'catalog', $params);
        $page = ['books' => [['id' => 5]], 'totalBooks' => 1, 'totalPages' => 1];
        $cache->values[$key] = $page;
        // No credentials or HTTP client are configured; this must be served from cache.
        $this->assertSame($page, $reflection->getMethod('fetchBooksPage')->invoke($controller, '', [], 1));
    }

    public function testEquivalentGenresShareTheSameCacheFilters(): void
    {
        $reflection = new ReflectionClass(BookController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('normalizeCatalogGenres');
        $this->assertSame(
            $method->invoke($controller, ['Fiction', 'Science']),
            $method->invoke($controller, [' Science ', 'Fiction', 'Science', ''])
        );
    }
}
