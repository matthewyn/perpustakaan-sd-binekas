<?php

use App\Libraries\BookUidValidator;
use App\Controllers\BookManagementController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class BookUidValidatorTest extends TestCase
{
    public function testEmptyUidsAreRejectedWithoutDatabaseLookups(): void
    {
        foreach ([null, '', [], ['', '   ']] as $values) {
            $this->assertSame([], BookUidValidator::normalize($values));
            $error = BookUidValidator::validate($values, 1, fn() => $this->fail('Empty list must not query database'));
            $this->assertSame(422, $error['status']);
            $this->assertStringContainsString('wajib diisi', $error['message']);
        }
    }

    public function testInvalidValuesAndDuplicateEntriesAreRejected(): void
    {
        foreach ([['abc1234567'], ['123456789'], ['12345678901'], ['12345678.9'], ['1234567890.0'], ['1e12345678'], [1234567890], [[]], '1234567890', ['1234567890', '1234567890']] as $values) {
            $error = BookUidValidator::validate($values, 1, fn() => $this->fail('Invalid list must not query database'));
            $this->assertSame(422, $error['status']);
        }
    }

    public function testFreshChecksPreserveZerosAndAllowKeepingOwnUids(): void
    {
        $calls = 0;
        $request = function ($method, $table, $body, $params) use (&$calls) {
            $calls++;
            $this->assertSame('book_copies', $table);
            $this->assertSame('in.(0123456789)', $params['uid']);
            $this->assertSame('neq.5', $params['book_id']);
            $this->assertArrayNotHasKey('is_active', $params);
            return $calls === 1 ? [] : [['uid' => '0123456789']];
        };
        $this->assertSame(['0123456789'], BookUidValidator::normalize([' 0123456789 ', '']));
        $this->assertNull(BookUidValidator::validate(['0123456789'], 5, $request));
        $error = BookUidValidator::validate(['0123456789'], 5, $request);
        $this->assertSame(409, $error['status']);
        $this->assertStringContainsString('0123456789', $error['message']);
        $this->assertSame(2, $calls);
    }

    public function testAvailabilityQueriesAreBatched(): void
    {
        $values = array_map(fn($id) => sprintf('%010d', $id), range(1, 101));
        $calls = [];
        $this->assertNull(BookUidValidator::validate($values, 1, function ($method, $table, $body, $params) use (&$calls) {
            $calls[] = $params;
            return [];
        }));
        $this->assertCount(2, $calls);
        $this->assertSame('in.(0000000101)', $calls[1]['uid']);
    }

    public function testFailedAvailabilityChecksBlockSaving(): void
    {
        foreach ([null, ['error' => 'offline']] as $result) {
            $this->assertSame(503, BookUidValidator::validate(['0123456789'], 1, fn() => $result)['status']);
        }
    }

    public function testEditRejectsInvalidUidBeforeDatabaseWork(): void
    {
        $reflection = new ReflectionClass(BookManagementController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getJSON')->with(true)->willReturn([
            'code' => '001', 'title' => 'Book', 'author' => 'Writer', 'genre' => 'Fiction',
            'quantity' => 1, 'year' => '2026', 'uid' => ['abc1234567'],
        ]);
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
        $response->expects($this->once())->method('setJSON')->with($this->callback(
            fn($body) => !$body['success'] && str_contains($body['message'], '10 digit')
        ))->willReturnSelf();
        $reflection->getProperty('request')->setValue($controller, $request);
        $reflection->getProperty('response')->setValue($controller, $response);
        $this->assertSame($response, $controller->edit(1));
    }
    public function testEditRequiresUidEvenWhenOmittedFromPayload(): void
    {
        foreach ([[], ['uid' => null], ['uid' => []], ['uid' => ['   ']]] as $uidInput) {
            $reflection = new ReflectionClass(BookManagementController::class);
            $controller = $reflection->newInstanceWithoutConstructor();
            $request = $this->createMock(IncomingRequest::class);
            $request->method('getJSON')->with(true)->willReturn(array_merge([
                'code' => '001', 'title' => 'Book', 'author' => 'Writer', 'genre' => 'Fiction',
                'quantity' => 1, 'year' => '2026',
            ], $uidInput));
            $response = $this->createMock(Response::class);
            $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
            $response->expects($this->once())->method('setJSON')->with($this->callback(
                fn($body) => !$body['success'] && $body['message'] === 'Setidaknya satu UID buku wajib diisi.'
            ))->willReturnSelf();
            $reflection->getProperty('request')->setValue($controller, $request);
            $reflection->getProperty('response')->setValue($controller, $response);
            $this->assertSame($response, $controller->edit(1));
        }
    }
}
