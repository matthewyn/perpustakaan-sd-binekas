<?php

use App\Libraries\ClassLoanData;
use PHPUnit\Framework\TestCase;

final class ClassLoanTestCache
{
    public array $values = [];
    public int $now = 0;
    public function get($key) {
        $entry = $this->values[$key] ?? null;
        return $entry && $entry[1] > $this->now ? $entry[0] : null;
    }
    public function save($key, $value, $ttl = 60) { $this->values[$key] = [$value, $this->now + $ttl]; return true; }
}

final class ClassLoanDataTest extends TestCase
{
    public function testLibraryRpcsInvalidateHistoryBooksAndDirectory(): void
    {
        $cache = new ClassLoanTestCache();
        foreach (['rpc/library_borrow', 'rpc/library_return'] as $endpoint) {
            $before = $cache->values;
            ClassLoanData::invalidateWrite($cache, 'POST', $endpoint);
            foreach (['transactions', 'books', 'directory'] as $scope) {
                $key = 'class_loan_version_' . $scope;
                $this->assertArrayHasKey($key, $cache->values);
                $this->assertNotSame($before[$key] ?? null, $cache->values[$key]);
            }
        }
    }

    private ClassLoanTestCache $cache;
    private ClassLoanData $data;
    private array $calls = [];
    private array $responses = [];

    protected function setUp(): void
    {
        $this->cache = new ClassLoanTestCache();
        $this->data = new ClassLoanData($this->cache, function ($method, $table, $body, $params) {
            $this->calls[] = [$table, $params];
            if ($this->responses === []) throw new RuntimeException('Unexpected request: ' . $table);
            return array_shift($this->responses);
        });
    }

    private function fixtures(): array
    {
        return [
            [['id' => 1, 'nama_kelas' => 'Class']],
            [['id' => 2, 'nama' => 'Student']],
            [
                ['id' => 3, 'user_id' => 2, 'book_id' => 5, 'type' => 'borrow', 'status' => 'active', 'created_at' => '2026-12-02', 'transaction_location' => 'kelas'],
                ['id' => 4, 'user_id' => 2, 'book_id' => 5, 'type' => 'return', 'status' => 'completed', 'created_at' => '2026-12-03', 'transaction_location' => 'perpustakaan'],
            ],
            [['id' => 5, 'title' => 'Book']],
        ];
    }

    public function testHistoryUsesOneBookLookupAndCachesBothTypes(): void
    {
        $this->responses = $this->fixtures();
        $history = $this->data->history(1);
        $this->assertSame('Student', $history[0]['user_name']);
        $this->assertSame('Book', $history[0]['book_title']);
        $this->assertSame('perpustakaan', $history[0]['borrowed_from']);
        $this->assertSame('return', $history[0]['type']);
        $this->assertSame($history, $this->data->history(1));
        $this->assertCount(4, $this->calls);
        $this->assertSame('in.(5)', $this->calls[3][1]['id']);
        $this->assertSame('in.(2)', $this->calls[2][1]['user_id']);
    }

    public function testTransactionWritesInvalidateHistoryButKeepDirectoryAndOtherCaches(): void
    {
        $this->responses = $this->fixtures();
        $this->data->history(1);
        $this->cache->save('unrelated', 'kept', 300);
        ClassLoanData::invalidateWrite($this->cache, 'POST', 'transactions');
        $this->responses = [[], /* no referenced books to load */];
        $this->assertSame([], $this->data->history(1));
        $this->assertCount(5, $this->calls);
        $this->assertSame('kept', $this->cache->get('unrelated'));
    }

    public function testMembershipWritesInvalidateStudentAndHistoryCaches(): void
    {
        $this->responses = $this->fixtures();
        $this->data->history(1);
        ClassLoanData::invalidateWrite($this->cache, 'PATCH', 'students?user_id=eq.2');
        $this->responses = [[['id' => 1]], []];
        $this->assertSame([], $this->data->history(1));
        $this->assertCount(6, $this->calls);
    }

    public function testHistoryExpiresWithoutExpiringDirectory(): void
    {
        $this->responses = $this->fixtures();
        $this->data->history(1);
        $this->cache->now = 31;
        $this->responses = [[]];
        $this->assertSame([], $this->data->history(1));
        $this->assertCount(5, $this->calls);
    }

    public function testFailedHistoryIsNotCachedAsAnEmptySuccess(): void
    {
        $this->responses = [[['id' => 1]], [['id' => 2, 'nama' => 'Student']], ['error' => 'offline']];
        try { $this->data->history(1); $this->fail('Expected failed read'); }
        catch (RuntimeException $e) { $this->assertStringContainsString('gagal', $e->getMessage()); }
        $this->responses = [[]];
        $this->assertSame([], $this->data->history(1));
        $this->assertCount(4, $this->calls);
    }

    public function testPaginationDoesNotSilentlyReturnAPartialResult(): void
    {
        $this->responses = [array_fill(0, 1000, ['id' => 1]), ['error' => 'offline']];
        $this->expectException(RuntimeException::class);
        $this->data->rows('transactions', ['order' => 'id.asc']);
    }

    public function testReadsDoNotInvalidateCaches(): void
    {
        $this->responses = [[]];
        $this->assertSame([], $this->data->classes());
        ClassLoanData::invalidateWrite($this->cache, 'GET', 'classes');
        $this->assertSame([], $this->data->classes());
        $this->assertCount(1, $this->calls);
    }
}
