<?php

use App\Libraries\BookManagementData;
use App\Libraries\ClassLoanData;
use PHPUnit\Framework\TestCase;

final class BookManagementDataTest extends TestCase
{
    private object $cache;
    private BookManagementData $data;
    private array $calls = [];
    private array $responses = [];
    protected function setUp(): void
    {
        $this->cache = new class {
            public int $now = 0;
            public array $values = [];
            public function get($key) {
                $value = $this->values[$key] ?? null;
                return $value && $value[1] > $this->now ? $value[0] : null;
            }
            public function save($key, $value, $ttl = 60) { $this->values[$key] = [$value, $this->now + $ttl]; return true; }
        };
        $this->data = new BookManagementData($this->cache, function ($method, $table, $body, $params) {
            $this->calls[] = [$table, $params];
            if ($this->responses === []) throw new RuntimeException('Unexpected request');
            return array_shift($this->responses);
        });
    }

    private function borrowersFixture(): array
    {
        return [
            [['id' => 1, 'quantity' => 5, 'available' => 2, 'authors' => ['Writer']]],
            [
                ['id' => 1, 'user_id' => 2, 'tanggal' => '2026-01-01', 'due_date' => '2000-01-01'],
                ['id' => 2, 'user_id' => 2, 'tanggal' => '2026-01-01', 'due_date' => '2999-01-01'],
                ['id' => 3, 'user_id' => 3, 'tanggal' => '2026-01-01'],
            ],
            [['id' => 2, 'nama' => 'Student', 'nama_kelas' => 'Class']],
        ];
    }

    public function testBorrowersUseOneUserLookupAndCountLoansWithMissingUsers(): void
    {
        $this->responses = $this->borrowersFixture();
        $result = $this->data->borrowers(1);
        $this->assertSame(3, $result['borrowed_count']);
        $this->assertSame(2, $result['available_quantity']);
        $this->assertSame('Writer', $result['book_info']['author']);
        $this->assertSame('TERLAMBAT', $result['borrowers'][0]['status']);
        $this->assertSame('AKTIF', $result['borrowers'][1]['status']);
        $this->assertSame('-', $result['borrowers'][2]['pic_name']);
        $this->assertSame('in.(2,3)', $this->calls[2][1]['id']);
        $this->assertSame($result, $this->data->borrowers(1));
        $this->assertCount(3, $this->calls);
    }

    public function testRelatedWritesRefreshCachedBorrowers(): void
    {
        foreach (['transactions', 'users', 'students', 'books', 'book_copies'] as $table) {
            $this->responses = $this->borrowersFixture();
            $this->data->borrowers(1);
            ClassLoanData::invalidateWrite($this->cache, 'PATCH', $table);
            $this->responses = [[['id' => 1, 'quantity' => 5, 'available' => 5]], []];
            $this->assertSame(0, $this->data->borrowers(1)['borrowed_count']);
        }
    }

    public function testCatalogSharedCacheExpiresAndReadsAllPages(): void
    {
        $this->responses = [array_fill(0, 1000, ['id' => 1]), [['id' => 1001]]];
        $this->assertCount(1001, $this->data->books());
        $this->assertCount(1001, $this->data->books());
        $this->assertCount(2, $this->calls);
        $this->assertSame(1000, $this->calls[1][1]['offset']);
        $this->cache->now = 61;
        $this->responses = [[]];
        $this->assertSame([], $this->data->books());
    }

    public function testIncompleteCatalogIsNotCached(): void
    {
        $this->responses = [array_fill(0, 1000, ['id' => 1]), ['error' => 'offline']];
        try { $this->data->books(); $this->fail('Expected incomplete fetch failure'); } catch (RuntimeException $e) {}
        $this->responses = [[['id' => 2]]];
        $this->assertSame([['id' => 2]], $this->data->books());
    }

    public function testFailedBorrowerReadIsNotCachedAsEmptySuccess(): void
    {
        $this->responses = [[['id' => 1]], ['error' => 'offline']];
        try { $this->data->borrowers(1); $this->fail('Expected failure'); } catch (RuntimeException $e) {}
        $this->responses = [[['id' => 1]], []];
        $this->assertSame([], $this->data->borrowers(1)['borrowers']);
    }

    public function testBookMutationNamespaceRefreshesCatalog(): void
    {
        $this->responses = [[['id' => 1]]];
        $this->data->books();
        $this->cache->save('books_cache_version', 'updated', 86400);
        $this->responses = [[['id' => 2]]];
        $this->assertSame([['id' => 2]], $this->data->books());
    }
}
