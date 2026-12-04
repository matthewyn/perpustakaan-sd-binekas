<?php

use App\Libraries\AutomaticLoanProcessor;
use App\Libraries\AutomaticLoanHistory;
use PHPUnit\Framework\TestCase;

final class AutomaticLoanTest extends TestCase
{
    private array $calls = [];
    private array $responses = [];
    private array $scores = [];

    private function processor(): AutomaticLoanProcessor
    {
        $cache = new class {
            public function get($key) { return null; }
            public function save($key, $value, $ttl = 60) { return true; }
        };
        return new AutomaticLoanProcessor($cache, function ($method, $table, $body, $params) {
            $this->calls[] = [$method, $table, $body, $params];
            if ($this->responses === []) throw new RuntimeException('Unexpected database request: ' . $table);
            return array_shift($this->responses);
        }, function ($userId, $completed) {
            $this->scores[] = [$userId, $completed];
            return 50.0;
        });
    }

    private function prefix(array $book = [], array $user = []): array
    {
        return [
            [array_merge(['id' => 1, 'nama' => 'Student', 'max_borrow' => 3, 'is_freezed' => false], $user)],
            [['id' => 2, 'book_id' => 3]],
            [array_merge(['id' => 3, 'title' => 'Book', 'available' => 1, 'is_one_day_book' => false], $book)],
        ];
    }

    public function testBorrowUsesFreshBoundedChecksAndRecordsTheCopy(): void
    {
        $this->responses = array_merge($this->prefix(), [[], [['id' => 7]], [['id' => 8]]]);
        $result = $this->processor()->process('book-uid', 'user-uid', 9);
        $this->assertTrue($result['success']);
        $this->assertSame('borrow', $result['type']);
        $this->assertCount(6, $this->calls);
        $this->assertSame(1, $this->calls[3][3]['limit']);
        $this->assertSame(3, $this->calls[4][3]['limit']);
        $this->assertSame(2, $this->calls[5][2]['book_copy_id']);
        $this->assertSame(date('Y-m-d', strtotime('+7 days')), $result['due_date']);
    }

    public function testOneDayBookUsesOneDayDueDate(): void
    {
        $this->responses = array_merge($this->prefix(['is_one_day_book' => true]), [[], [], [['id' => 8]]]);
        $this->assertSame(date('Y-m-d', strtotime('+1 day')), $this->processor()->process('B', 'U', 9)['due_date']);
    }

    public function testNoStockOrReachedBorrowLimitDoesNotInsert(): void
    {
        $this->responses = array_merge($this->prefix(['available' => 0]), [[]]);
        $this->assertFalse($this->processor()->process('B', 'U', 9)['success']);
        $this->assertCount(4, $this->calls);
        $this->calls = [];
        $this->responses = array_merge($this->prefix(), [[], [['id' => 5], ['id' => 6], ['id' => 7]]]);
        $this->assertFalse($this->processor()->process('B', 'U', 9)['success']);
        $this->assertCount(5, $this->calls);
        foreach ($this->calls as $call) $this->assertSame('GET', $call[0]);
    }

    public function testFailedActiveLoanReadNeverCreatesANewLoan(): void
    {
        $this->responses = array_merge($this->prefix(), [['error' => 'offline']]);
        $this->expectException(RuntimeException::class);
        try { $this->processor()->process('B', 'U', 9); }
        finally {
            $this->assertCount(4, $this->calls);
            foreach ($this->calls as $call) $this->assertSame('GET', $call[0]);
        }
    }

    public function testLoanOwnedByAnotherUserIsNotReturned(): void
    {
        $this->responses = array_merge($this->prefix(), [[['id' => 4, 'user_id' => 99]]]);
        $this->assertFalse($this->processor()->process('B', 'U', 9)['success']);
        $this->assertCount(4, $this->calls);
    }

    public function testExistingLoanCanBeReturnedWhenStockIsZero(): void
    {
        $completed = [['completed_at' => '2026-12-03', 'due_date' => '2026-12-04', 'book_condition' => 'baik']];
        $this->responses = array_merge($this->prefix(['available' => 0]), [
            [['id' => 4, 'user_id' => 1, 'due_date' => '2026-12-04']],
            [['id' => 5]], [['id' => 4]], $completed, [['id' => 1]],
        ]);
        $result = $this->processor()->process('B', 'U', 9);
        $this->assertTrue($result['success']);
        $this->assertSame('return', $result['type']);
        $this->assertSame(50.0, $result['trust_score']);
        $this->assertSame([[1, $completed]], $this->scores);
        $this->assertSame('transactions?id=eq.4&status=eq.active', $this->calls[5][1]);
        $this->assertCount(8, $this->calls);
    }

    public function testScoreFailureDoesNotReportTheCompletedReturnAsFailed(): void
    {
        $this->responses = array_merge($this->prefix(), [
            [['id' => 4, 'user_id' => 1]], [['id' => 5]], [['id' => 4]], ['error' => 'offline'],
        ]);
        $result = $this->processor()->process('B', 'U', 9);
        $this->assertTrue($result['success']);
        $this->assertNull($result['trust_score']);
        $this->assertStringContainsString('Trust score belum diperbarui', $result['message']);
        $this->assertSame([], $this->scores);
    }

    public function testPartialReturnFailureInstructsUserNotToRescan(): void
    {
        $this->responses = array_merge($this->prefix(), [
            [['id' => 4, 'user_id' => 1]], [['id' => 5]], ['error' => 'offline'],
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Hubungi administrator sebelum melakukan scan ulang');
        $this->processor()->process('B', 'U', 9);
    }

    public function testRepeatedScansDoNotReuseStaleStock(): void
    {
        $processor = $this->processor();
        $this->responses = array_merge($this->prefix(), [[], [], [['id' => 8]]]);
        $this->assertTrue($processor->process('B', 'U', 9)['success']);
        $this->responses = array_merge($this->prefix(['available' => 0]), [[]]);
        $this->assertFalse($processor->process('B', 'U', 9)['success']);
        $this->assertCount(10, $this->calls);
    }

    public function testHistoryFiltersAndPaginatesBothTables(): void
    {
        $history = [];
        for ($id = 1; $id <= 30; $id++) $history[] = ['id' => $id, 'type' => 'borrow', 'user_name' => 'Student', 'book_title' => 'Book'];
        $history[] = ['id' => 31, 'type' => 'return', 'user_name' => 'Teacher', 'book_title' => 'Science'];
        $pages = AutomaticLoanHistory::pages($history, ['borrow_page' => 99, 'return_search' => ' SCIENCE ']);
        $this->assertSame(2, $pages['borrowings']['page']);
        $this->assertCount(5, $pages['borrowings']['transactions']);
        $this->assertSame(30, $pages['borrowings']['totalCount']);
        $this->assertSame(1, $pages['returns']['totalCount']);
        $this->assertCount(1, $pages['returns']['transactions']);
        $empty = AutomaticLoanHistory::pages($history, ['borrow_search' => 'no match', 'borrow_page' => -1]);
        $this->assertSame([], $empty['borrowings']['transactions']);
        $this->assertSame(1, $empty['borrowings']['page']);
    }
}
