<?php

use App\Libraries\UserDirectory;
use App\Libraries\ClassLoanData;
use PHPUnit\Framework\TestCase;

final class UserDirectoryTest extends TestCase
{
    private object $cache;
    private UserDirectory $directory;
    private array $responses = [];
    private array $calls = [];
    protected function setUp(): void
    {
        $this->cache = new class {
            public array $data = [];
            public function get($key) { return $this->data[$key] ?? null; }
            public function save($key, $value, $ttl = 60) { $this->data[$key] = $value; return true; }
        };
        $this->directory = new UserDirectory($this->cache, function ($method, $table, $data, $params) {
            $this->calls[] = [$table, $params];
            if (!$this->responses) throw new RuntimeException('Unexpected request');
            return array_shift($this->responses);
        });
    }
    public function testListsReuseTotalCountsAndRefreshAfterWrites(): void
    {
        $this->responses = [[['id' => 1, 'max_borrow' => 3, 'num_borrows' => 0]], [['user_id' => 1], ['user_id' => 1]]];
        $users = $this->directory->users('murid');
        $this->assertSame(2, $users[0]['num_borrows']);
        $this->assertSame(3, $users[0]['maxBorrow']);
        $this->assertSame($users, $this->directory->users('murid'));
        $this->assertCount(2, $this->calls);
        ClassLoanData::invalidateWrite($this->cache, 'PATCH', 'students?user_id=eq.1');
        $this->responses = [[['id' => 1, 'nama' => 'Updated']]];
        $this->assertSame(2, $this->directory->users('murid')[0]['num_borrows']);
        $this->assertCount(3, $this->calls); // Counts survive a name/class edit.
        ClassLoanData::invalidateWrite($this->cache, 'POST', 'transactions');
        $this->responses = [[['id' => 1]], [['user_id' => 1]]];
        $this->assertSame(1, $this->directory->users('murid')[0]['num_borrows']);
    }
    public function testNameProjectionSkipsTransactionReads(): void
    {
        $this->responses = [[['id' => 1, 'nama' => 'Name']]];
        $this->assertCount(1, $this->directory->users('murid', 'select=id,nama'));
        $this->assertCount(1, $this->calls);
        $this->assertSame('id,nama', $this->calls[0][1]['select']);
    }
    public function testUsersBeyondFirstThousandAreIncluded(): void
    {
        $this->responses = [array_fill(0, 1000, ['id' => 1]), [['id' => 1001]]];
        $this->assertCount(1001, $this->directory->users('guru'));
        $this->assertSame(1000, $this->calls[1][1]['offset']);
    }
    public function testFailedReadIsNotCached(): void
    {
        $this->responses = [['error' => 'offline'], []];
        try { $this->directory->users('guru'); $this->fail('Expected failure'); } catch (RuntimeException $e) {}
        $this->assertSame([], $this->directory->users('guru'));
        $this->assertCount(2, $this->calls);
    }
    public function testPrivateFieldsCannotBeRequested(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->directory->users('murid', 'select=id,password');
    }
}
