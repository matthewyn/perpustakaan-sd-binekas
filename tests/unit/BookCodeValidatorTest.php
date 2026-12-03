<?php

use App\Libraries\BookCodeValidator;
use App\Controllers\BookManagementController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class BookCodeValidatorTest extends TestCase
{
    public function testBlankCodesAreRejectedWithoutDatabaseReads(): void
    {
        foreach (['', '   ', "\t\n", "\u{00A0}\u{2003}", null, [], 123] as $code) {
            $result = BookCodeValidator::validate($code, 1, fn() => $this->fail('Invalid code must not query database'));
            $this->assertSame(422, $result['status']);
        }
        $this->assertSame('001/YCB-CB/XII/2026', BookCodeValidator::normalize(' 001/YCB-CB/XII/2026 '));
    }

    public function testDuplicateCheckIncludesHiddenBooksAndExcludesCurrentBook(): void
    {
        $calls = 0;
        $request = function ($method, $table, $body, $params) use (&$calls) {
            $this->assertSame('books', $table);
            $this->assertSame('eq.001', $params['code']);
            $this->assertSame('neq.5', $params['id']);
            $this->assertArrayNotHasKey('is_test_data', $params);
            return ++$calls === 1 ? [] : [['id' => 9]];
        };
        $this->assertNull(BookCodeValidator::validate(' 001 ', 5, $request));
        $error = BookCodeValidator::validate('001', 5, $request);
        $this->assertSame(409, $error['status']);
        $this->assertStringContainsString('"001"', $error['message']);
        $this->assertSame(2, $calls); // Availability is always checked fresh.
    }

    public function testFailedCheckBlocksSaving(): void
    {
        foreach ([null, ['error' => 'offline']] as $result) {
            $this->assertSame(503, BookCodeValidator::validate('001', 5, fn() => $result)['status']);
        }
    }

    public function testEditActionRejectsWhitespaceOnlyCode(): void
    {
        $reflection = new ReflectionClass(BookManagementController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getJSON')->with(true)->willReturn(['code' => '   ']);
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
        $response->expects($this->once())->method('setJSON')->with($this->callback(
            fn($body) => !$body['success'] && str_contains($body['message'], 'Kode wajib diisi')
        ))->willReturnSelf();
        $reflection->getProperty('request')->setValue($controller, $request);
        $reflection->getProperty('response')->setValue($controller, $response);
        $this->assertSame($response, $controller->edit(5));
    }
}
