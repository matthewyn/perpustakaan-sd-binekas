<?php

use App\Libraries\ClassLoanData;
use App\Libraries\ClassManagementData;
use App\Libraries\ClassMembershipWriter;
use PHPUnit\Framework\TestCase;

final class ClassManagementTest extends TestCase
{
    private function cache(): object
    {
        return new class {
            public int $now = 0;
            public array $data = [];
            public function get($key) {
                $value = $this->data[$key] ?? null;
                return $value && $value[1] > $this->now ? $value[0] : null;
            }
            public function save($key, $value, $ttl = 60) { $this->data[$key] = [$value, $this->now + $ttl]; return true; }
        };
    }

    public function testCountsMembersAndUnassignedReuseOnePaginatedSnapshot(): void
    {
        $calls = [];
        $responses = [
            [['id' => 1, 'nama_kelas' => 'Class', 'created_at' => '2026-01-01']],
            array_fill(0, 1000, ['id' => 2, 'nama' => 'Student', 'nisn' => '123', 'class_id' => 1]),
            [['id' => 3, 'nama' => 'Free', 'nisn' => '456', 'class_id' => null]],
        ];
        $service = new ClassManagementData($this->cache(), function ($method, $table, $body, $params) use (&$calls, &$responses) {
            $calls[] = [$table, $params];
            if (!$responses) throw new RuntimeException('Unexpected database call');
            return array_shift($responses);
        });
        $snapshot = $service->snapshot();
        $this->assertSame(1000, $snapshot['classes'][0]['student_count']);
        $this->assertCount(1, $snapshot['unassigned']);
        $this->assertCount(1000, $service->members(1, true)['students']);
        $this->assertCount(1, $service->members(1, true)['available_students']);
        $this->assertCount(1, $service->classes());
        $this->assertCount(3, $calls);
        $this->assertSame(1000, $calls[2][1]['offset']);
        $this->assertSame('eq.true', $calls[1][1]['is_active']);
    }

    public function testMembershipWritesInvalidateCountsAndMembers(): void
    {
        $cache = $this->cache();
        $responses = [[['id' => 1]], [['id' => 2, 'class_id' => 1]], [['id' => 1]], []];
        $service = new ClassManagementData($cache, function () use (&$responses) { return array_shift($responses); });
        $this->assertSame(1, $service->snapshot()['classes'][0]['student_count']);
        ClassLoanData::invalidateWrite($cache, 'PATCH', 'students?user_id=eq.2');
        $this->assertSame(0, $service->snapshot()['classes'][0]['student_count']);
    }

    public function testSnapshotExpiresAndDoesNotCacheReadFailures(): void
    {
        $cache = $this->cache();
        $responses = [[['id' => 1]], ['error' => 'offline'], [], [['id' => 2, 'class_id' => 1]]];
        $service = new ClassManagementData($cache, function () use (&$responses) { return array_shift($responses); });
        try { $service->snapshot(); $this->fail('Expected failure'); } catch (RuntimeException $e) {}
        $this->assertSame(0, $service->snapshot()['classes'][0]['student_count']);
        $cache->now = 61;
        $this->assertSame(1, $service->snapshot()['classes'][0]['student_count']);
    }

    public function testMissingClassIsNotReturnedAsEmptySuccess(): void
    {
        $service = new ClassManagementData($this->cache(), fn() => []);
        $this->expectException(OutOfBoundsException::class);
        $service->members(1);
    }

    public function testStudentIdParsingRejectsMalformedInput(): void
    {
        $this->assertSame([1, 2], ClassMembershipWriter::studentIds('[1,"2",1]'));
        $this->assertSame([], ClassMembershipWriter::studentIds('[]'));
        foreach (['{}', '{"id":1}', 'invalid', '[1.5]', '[true]', '[-1]', '[0]', '["1e2"]', '["999999999999999999999999999999"]'] as $input) {
            try { ClassMembershipWriter::studentIds($input); $this->fail('Expected invalid IDs'); }
            catch (InvalidArgumentException $e) { $this->assertNotSame('', $e->getMessage()); }
        }
    }

    public function testUnchangedMembershipDoesNotWriteAnything(): void
    {
        $calls = [];
        $writer = new ClassMembershipWriter($this->cache(), function ($method, $table, $body, $params) use (&$calls) {
            $calls[] = $method;
            return [['id' => 1], ['id' => 2]];
        });
        $writer->assign(5, [1, 2]);
        $this->assertSame(['GET'], $calls);
    }

    public function testMembershipChangesUseBatchesAndConditionalFilters(): void
    {
        $calls = [];
        $responses = [
            [['id' => 1], ['id' => 2]],
            [['id' => 3, 'class_id' => null], ['id' => 4, 'class_id' => null]],
            [['user_id' => 1]], [['user_id' => 3], ['user_id' => 4]],
        ];
        $writer = new ClassMembershipWriter($this->cache(), function ($method, $table, $body, $params) use (&$calls, &$responses) {
            $calls[] = [$method, $table, $body];
            if (!$responses) throw new RuntimeException('Unexpected request');
            return array_shift($responses);
        });
        $writer->assign(5, [2, 3, 4]);
        $this->assertCount(4, $calls);
        $this->assertSame(['PATCH', 'students?user_id=in.(1)&class_id=eq.5', ['class_id' => null]], $calls[2]);
        $this->assertSame(['PATCH', 'students?user_id=in.(3,4)&class_id=is.null', ['class_id' => 5]], $calls[3]);
    }

    public function testStudentsInAnotherClassAreRejectedBeforeAnyRemoval(): void
    {
        $responses = [[['id' => 1]], [['id' => 2, 'class_id' => 6]]];
        $writer = new ClassMembershipWriter($this->cache(), function ($method) use (&$responses) {
            $this->assertSame('GET', $method);
            return array_shift($responses);
        });
        $this->expectException(RuntimeException::class);
        $writer->assign(5, [2]);
    }

    public function testFailedMembershipReadDoesNotClearTheClass(): void
    {
        $writer = new ClassMembershipWriter($this->cache(), function ($method) {
            $this->assertSame('GET', $method);
            return ['error' => 'offline'];
        });
        $this->expectException(RuntimeException::class);
        $writer->assign(5, []);
    }

    public function testFailedBatchWriteIsReported(): void
    {
        $responses = [[['id' => 1]], ['error' => 'offline']];
        $writer = new ClassMembershipWriter($this->cache(), function () use (&$responses) { return array_shift($responses); });
        $this->expectException(RuntimeException::class);
        $writer->assign(5, []);
    }
    public function testLargeAssignmentUsesBoundedBatches(): void
    {
        $calls = [];
        $writer = new ClassMembershipWriter($this->cache(), function ($method, $table, $body, $params) use (&$calls) {
            $calls[] = $method;
            $filter = $method === 'GET' ? ($params['id'] ?? '') : $table;
            if (!preg_match('/in\.\(([0-9,]+)\)/', $filter, $match)) return [];
            $ids = explode(',', $match[1]);
            $this->assertLessThanOrEqual(100, count($ids));
            return array_map(fn($id) => ['id' => (int) $id, 'class_id' => null], $ids);
        });
        $writer->assign(5, range(1, 250));
        $this->assertSame(4, count(array_filter($calls, fn($method) => $method === 'GET')));
        $this->assertSame(3, count(array_filter($calls, fn($method) => $method === 'PATCH')));
    }
}
