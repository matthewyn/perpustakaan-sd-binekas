<?php

use App\Controllers\UserController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class BorrowLimitValidationTest extends TestCase
{
    public function testOnlyWholeNumbersFromOneToTenAreAccepted(): void
    {
        $reflection = new ReflectionClass(UserController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('isValidBorrowLimit');
        foreach (range(1, 10) as $value) {
            $this->assertTrue($method->invoke($controller, (string) $value));
        }
        foreach (['0', '11', '-1', '1.5', '10.0', '1e1', 'abc', '', ' ', "10\n", null, [], 1.5] as $value) {
            $this->assertFalse($method->invoke($controller, $value));
        }
    }

    public function testAddAndEditRejectInvalidLimitsBeforeWriting(): void
    {
        foreach (['addUser', 'updateUser'] as $action) {
            foreach (['0', '11', '2.5', '10.0'] as $limit) {
                $reflection = new ReflectionClass(UserController::class);
                $controller = $reflection->newInstanceWithoutConstructor();
                $input = ['nama' => 'Student', 'nisn' => '0123456789', 'class_id' => '1', 'maxBorrow' => $limit];
                $request = $this->createMock(IncomingRequest::class);
                $request->method('getPost')->willReturnCallback(fn($key = null) => $key === null ? $input : ($input[$key] ?? null));
                $response = $this->createMock(Response::class);
                $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
                $response->expects($this->once())->method('setJSON')->with($this->callback(
                    fn($body) => !$body['success'] && str_contains($body['message'], 'antara 1 dan 10')
                ))->willReturnSelf();
                $reflection->getProperty('request')->setValue($controller, $request);
                $reflection->getProperty('response')->setValue($controller, $response);
                $this->assertSame($response, $controller->$action());
            }
        }
    }
}
