<?php

use App\Libraries\LibraryLoanData;
use App\Libraries\ClassLoanData;
use PHPUnit\Framework\TestCase;

final class LibraryLoanDataTest extends TestCase
{
    private function cache(): object
    {
        return new class {
            public array $values = [];
            public function get($key) { return $this->values[$key] ?? null; }
            public function save($key, $value, $ttl = 60) { $this->values[$key] = $value; return true; }
        };
    }

    public function testCacheReuseUserIsolationAndInvalidation(): void
    {
        $cache = $this->cache();
        $calls = [];
        $reader = new LibraryLoanData($cache, function ($method, $table, $body, $params) use (&$calls) {
            $calls[] = [$table, $params];
            return match ($table) {
                'transactions' => [['id' => 1, 'user_id' => 3, 'book_id' => 4, 'type' => 'borrow', 'status' => 'active']],
                'users_view' => [['id' => 3, 'nama' => 'Student', 'class_id' => 7]],
                'books_view' => [['id' => 4, 'title' => 'Book']],
            };
        });
        $history = $reader->history('guru', 8);
        $this->assertSame('Student', $history[0]['user_name']);
        $this->assertSame('Book', $history[0]['book_title']);
        $this->assertSame($history, $reader->history('guru', 8));
        $this->assertCount(3, $calls);
        $reader->history('guru', 9);
        $this->assertSame('eq.9', $calls[3][1]['pic_id']);
        $this->assertCount(6, $calls);
        $reader->history('admin', 8);
        $this->assertArrayNotHasKey('pic_id', $calls[6][1]);
        ClassLoanData::invalidateWrite($cache, 'POST', 'transactions');
        $reader->history('guru', 8);
        $this->assertCount(12, $calls);
    }

    public function testClassAndStatusFiltersPrecedePagination(): void
    {
        $rows = [
            ['id' => 1, 'type' => 'borrow', 'status' => 'active', 'user_class_id' => 2],
            ['id' => 2, 'type' => 'borrow', 'status' => 'completed', 'user_class_id' => 3],
            ['id' => 3, 'type' => 'return', 'status' => 'completed', 'user_class_id' => 3],
        ];
        $this->assertSame([$rows[1]], LibraryLoanData::select($rows, 'borrow', false, 3));
        $this->assertSame([], LibraryLoanData::select($rows, 'borrow', true, 3));
        $this->assertSame([$rows[2]], LibraryLoanData::select($rows, 'return', false, 3));
    }

    public function testMissingSessionCannotFetchUnrestrictedHistory(): void
    {
        $this->expectException(RuntimeException::class);
        (new LibraryLoanData($this->cache(), fn() => $this->fail('No database read allowed')))->history('guru', null);
    }

    public function testFailureIsNotCached(): void
    {
        $calls = 0;
        $reader = new LibraryLoanData($this->cache(), function () use (&$calls) {
            return ++$calls === 1 ? ['error' => 'offline'] : [];
        });
        try { $reader->history('admin', 1); $this->fail('Expected failure'); } catch (RuntimeException $e) {}
        $this->assertSame([], $reader->history('admin', 1));
        $this->assertSame(2, $calls);
    }
}
