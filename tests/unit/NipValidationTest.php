<?php

use App\Controllers\UserController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class NipValidationTest extends TestCase
{
    public function testExactlySevenDigitsWithLeadingZerosAreValid(): void
    {
        $reflection = new ReflectionClass(UserController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('isValidNip');
        foreach (['0123456', '1234567', '0000000'] as $nip) {
            $this->assertTrue($method->invoke($controller, $nip));
        }
    }

    public function testAddAndEditRejectInvalidNipBeforeDatabaseWork(): void
    {
        foreach (['addGuru', 'updateGuru'] as $action) {
            foreach (['', '123456', '12345678', '123abc4', '12345.6', '1234567.0', '1e12345', ' 1234567', "1234567\n", null, [], 1234567.0] as $nip) {
                $reflection = new ReflectionClass(UserController::class);
                $controller = $reflection->newInstanceWithoutConstructor();
                $input = [
                    'namaGuru' => 'Teacher', 'namaGuruUbah' => 'Teacher',
                    'nip' => $nip, 'nipUbah' => $nip, 'jabatan' => 'Guru', 'jabatanUbah' => 'Guru',
                    'class_id' => '1', 'classIdUbah' => '1', 'uid' => '0123456789',
                ];
                $request = $this->createMock(IncomingRequest::class);
                $request->method('getPost')->willReturnCallback(fn($key = null) => $key === null ? $input : ($input[$key] ?? null));
                $response = $this->createMock(Response::class);
                $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
                $response->expects($this->once())->method('setJSON')->with($this->callback(
                    fn($body) => !$body['success'] && str_contains($body['message'], 'tepat 7 digit')
                ))->willReturnSelf();
                $reflection->getProperty('request')->setValue($controller, $request);
                $reflection->getProperty('response')->setValue($controller, $response);
                $this->assertSame($response, $controller->$action());
            }
        }
    }
}
