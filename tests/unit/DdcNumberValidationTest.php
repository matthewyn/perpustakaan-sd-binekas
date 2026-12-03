<?php

use App\Controllers\BookManagementController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class DdcNumberValidationTest extends TestCase
{
    public function testOptionalNumericDdcPreservesDecimalAndLeadingZeroFormats(): void
    {
        $reflection = new ReflectionClass(BookManagementController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('isValidDdcNumber');
        foreach (['', '000', '398', '398.2', '001.23'] as $value) {
            $this->assertTrue($method->invoke($controller, $value));
        }
    }

    public function testEditRejectsAlphanumericAndMalformedDdcBeforeDatabaseCalls(): void
    {
        foreach (['398A', 'abc', '398.2A', '1e3', '398.2.1', '-398', '398 2', '398,2', [], null] as $value) {
            $reflection = new ReflectionClass(BookManagementController::class);
            $controller = $reflection->newInstanceWithoutConstructor();
            $request = $this->createMock(IncomingRequest::class);
            $request->method('getJSON')->with(true)->willReturn([
                'code' => '001', 'title' => 'Book', 'author' => 'Writer', 'genre' => 'Fiction',
                'quantity' => 1, 'ddcNumber' => $value,
            ]);
            $response = $this->createMock(Response::class);
            $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
            $response->expects($this->once())->method('setJSON')->with($this->callback(
                fn($body) => !$body['success'] && str_contains($body['message'], 'DDC Number')
            ))->willReturnSelf();
            $reflection->getProperty('request')->setValue($controller, $request);
            $reflection->getProperty('response')->setValue($controller, $response);
            $this->assertSame($response, $controller->edit(1));
        }
    }
}
