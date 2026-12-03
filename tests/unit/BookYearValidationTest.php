<?php

use App\Controllers\BookManagementController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class BookYearValidationTest extends TestCase
{
    public function testPositiveIntegerYearsAreAccepted(): void
    {
        $reflection = new ReflectionClass(BookManagementController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('isPositiveInteger');
        foreach (['1', '2026', 2026, '3000'] as $value) {
            $this->assertTrue($method->invoke($controller, $value));
        }
    }

    public function testEditRejectsInvalidYearsBeforeDatabaseReads(): void
    {
        foreach (['0', 0, '-2026', '2026.5', '2026.0', 2026.0, '20A6', 'abc', '2e3', '', ' ', [], true] as $value) {
            $reflection = new ReflectionClass(BookManagementController::class);
            $controller = $reflection->newInstanceWithoutConstructor();
            $request = $this->createMock(IncomingRequest::class);
            $request->method('getJSON')->with(true)->willReturn([
                'code' => '001', 'title' => 'Book', 'author' => 'Writer', 'genre' => 'Fiction',
                'quantity' => 1, 'year' => $value,
            ]);
            $response = $this->createMock(Response::class);
            $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
            $response->expects($this->once())->method('setJSON')->with($this->callback(
                fn($body) => !$body['success'] && str_contains($body['message'], 'Tahun harus berupa bilangan bulat lebih dari 0')
            ))->willReturnSelf();
            $reflection->getProperty('request')->setValue($controller, $request);
            $reflection->getProperty('response')->setValue($controller, $response);
            $this->assertSame($response, $controller->edit(1));
        }
    }
}
