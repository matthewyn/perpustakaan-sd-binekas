<?php

use App\Controllers\BookManagementController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class BookQuantityValidationTest extends TestCase
{
    public function testPositiveWholeQuantitiesAreAccepted(): void
    {
        $reflection = new ReflectionClass(BookManagementController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $validator = $reflection->getMethod('isPositiveInteger');
        foreach ([1, '1', 25, '1000'] as $quantity) {
            $this->assertTrue($validator->invoke($controller, $quantity));
        }
    }

    public function testEditRejectsDecimalsAndOtherInvalidQuantitiesBeforeDatabaseWork(): void
    {
        foreach (['1.5', '1.0', 1.5, 1.0, '1e2', '0', '-1', 'abc', '', null, [], true] as $quantity) {
            $reflection = new ReflectionClass(BookManagementController::class);
            $controller = $reflection->newInstanceWithoutConstructor();
            $request = $this->createMock(IncomingRequest::class);
            $request->method('getJSON')->with(true)->willReturn([
                'code' => '001', 'title' => 'Book', 'author' => 'Writer', 'genre' => 'Fiction',
                'quantity' => $quantity, 'year' => '2026',
            ]);
            $response = $this->createMock(Response::class);
            $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
            $response->expects($this->once())->method('setJSON')->with($this->callback(
                fn($body) => !$body['success'] && str_contains($body['message'], 'Quantity harus berupa bilangan bulat')
            ))->willReturnSelf();
            $reflection->getProperty('request')->setValue($controller, $request);
            $reflection->getProperty('response')->setValue($controller, $response);
            $this->assertSame($response, $controller->edit(1));
        }
    }
}
