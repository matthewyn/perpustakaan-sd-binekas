<?php

use App\Traits\BookTrait;
use PHPUnit\Framework\TestCase;

final class BookMemoryCache
{
    public array $values = [];
    public function get($key) { return $this->values[$key] ?? null; }
    public function save($key, $value, $ttl = 60) { $this->values[$key] = $value; return true; }
}

final class BookCacheHarness
{
    use BookTrait {
        fetchAllBooks as public;
        getAllGenres as public;
        bookCacheKey as public;
        invalidateBooksCache as public;
        createNormalizedBook as public;
        updateNormalizedBook as public;
        deleteNormalizedBook as public;
        getOrCreateNameId as public;
    }
    public BookMemoryCache $cache;
    private function generateKodeSekolah(): string { return '002/YCB-CB/XII/2026'; }
    public array $calls = [];
    public array $responses = [];
    public function __construct() { $this->cache = new BookMemoryCache(); }
    private function supabaseRequest($method, $endpoint, $data = null, $params = [])
    {
        $this->calls[] = [$method, $endpoint, $data, $params];
        if ($this->responses === []) { throw new RuntimeException('Unexpected database request: ' . $endpoint); }
        return array_shift($this->responses);
    }
}

final class BookCacheTest extends TestCase
{
    public function testRepeatedListsAndEmptyGenresAvoidDatabaseCalls(): void
    {
        $books = new BookCacheHarness();
        $books->responses = [[['id' => 1, 'title' => 'Book']], []];
        $this->assertSame($books->fetchAllBooks(), $books->fetchAllBooks());
        $this->assertSame([], $books->getAllGenres());
        $this->assertSame([], $books->getAllGenres());
        $this->assertCount(2, $books->calls);
    }

    public function testInvalidationRefreshesBooksWithoutClearingOtherCaches(): void
    {
        $books = new BookCacheHarness();
        $books->cache->save('users', ['kept']);
        $books->responses = [[], [['id' => 2]]];
        $this->assertSame([], $books->fetchAllBooks());
        $oldKey = $books->bookCacheKey('catalog');
        $books->invalidateBooksCache();
        $this->assertNotSame($oldKey, $books->bookCacheKey('catalog'));
        $this->assertCount(1, $books->fetchAllBooks());
        $this->assertSame(['kept'], $books->cache->get('users'));
    }

    public function testFailedReadsAreNotCached(): void
    {
        $books = new BookCacheHarness();
        $books->responses = [['error' => 'offline'], [['id' => 2]]];
        $this->assertSame([], $books->fetchAllBooks());
        $this->assertCount(1, $books->fetchAllBooks());
        $this->assertCount(2, $books->calls);
    }

    public function testMetadataLookupCachesIdsAndDoesNotCreateOnReadFailure(): void
    {
        $books = new BookCacheHarness();
        $books->responses = [[['id' => 7]], ['error' => 'offline']];
        $this->assertSame(7, $books->getOrCreateNameId('authors', 'Writer'));
        $this->assertSame(7, $books->getOrCreateNameId('authors', 'Writer'));
        try {
            $books->getOrCreateNameId('genres', 'Fiction');
            $this->fail('Failed lookups must not cause inserts');
        } catch (RuntimeException $e) {
            $this->assertCount(2, $books->calls);
            $this->assertSame('GET', $books->calls[1][0]);
        }
    }

    public function testCreateBatchesRelationshipsAndCopiesWithoutRedundantReads(): void
    {
        $books = new BookCacheHarness();
        $oldKey = $books->bookCacheKey('catalog');
        $books->responses = [[['id' => 10]], [['id' => 1]], [['id' => 2]], [['id' => 3]], [], [], []];
        $result = $books->createNormalizedBook([
            'title' => 'Book', 'author' => 'One, Two', 'genre' => 'Fiction', 'uid' => 'A,B',
        ]);
        $this->assertSame(10, $result[0]['id']);
        $this->assertCount(7, $books->calls);
        $this->assertSame('book_authors', $books->calls[4][1]);
        $this->assertCount(2, $books->calls[4][2]);
        $this->assertSame('book_copies', $books->calls[6][1]);
        $this->assertCount(2, $books->calls[6][2]);
        $this->assertNotSame($oldKey, $books->bookCacheKey('catalog'));
    }

    public function testPartialCreateFailureStillInvalidatesCachedPages(): void
    {
        $books = new BookCacheHarness();
        $oldKey = $books->bookCacheKey('catalog');
        $books->responses = [[['id' => 10]], ['error' => 'offline']];
        try {
            $books->createNormalizedBook(['title' => 'Book', 'author' => 'Writer']);
            $this->fail('Metadata failure must not report success');
        } catch (RuntimeException $e) {
            $this->assertNotSame($oldKey, $books->bookCacheKey('catalog'));
        }
    }

    public function testUpdateAndDeleteInvalidateCatalog(): void
    {
        $books = new BookCacheHarness();
        $books->responses = [[['id' => 10]], [], [], [], [], [], [], [], []];
        $oldKey = $books->bookCacheKey('catalog');
        $books->updateNormalizedBook(10, ['title' => 'Updated']);
        $this->assertNotSame($oldKey, $books->bookCacheKey('catalog'));
        $oldKey = $books->bookCacheKey('catalog');
        $books->deleteNormalizedBook(10);
        $this->assertNotSame($oldKey, $books->bookCacheKey('catalog'));
    }
    public function testCodeConflictRetriesOnlyTheRejectedBookInsert(): void
    {
        $books = new BookCacheHarness();
        $books->responses = [
            ['error' => 'HTTP Error 409', 'response' => json_encode(['code' => '23505', 'details' => 'Key (code)=(001/YCB-CB/XII/2026) already exists.'])],
            [['id' => 10, 'code' => '002/YCB-CB/XII/2026']],
        ];
        $result = $books->createNormalizedBook(['title' => 'Test', 'code' => '001/YCB-CB/XII/2026', '_retry_school_code' => true]);
        $this->assertSame('002/YCB-CB/XII/2026', $result[0]['code']);
        $this->assertCount(2, $books->calls);
        $this->assertSame('002/YCB-CB/XII/2026', $books->calls[1][2]['code']);
    }

    public function testRfidConflictDoesNotRetryAnAlreadyInsertedBook(): void
    {
        $books = new BookCacheHarness();
        $error = ['error' => 'HTTP Error 409', 'response' => json_encode(['code' => '23505', 'details' => 'Key (uid)=(123) already exists.'])];
        $books->responses = [[['id' => 10]], $error];
        $this->assertSame($error, $books->createNormalizedBook(['title' => 'Test', 'uid' => '123', '_retry_school_code' => true]));
        $this->assertCount(2, $books->calls);
    }
}
