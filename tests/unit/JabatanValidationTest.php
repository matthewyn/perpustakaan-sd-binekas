<?php

use App\Controllers\UserController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class JabatanValidationTest extends TestCase
{
    public function testAddAndEditRejectBlankPositionsBeforeDatabaseWork(): void
    {
        foreach (['addGuru', 'updateGuru'] as $action) {
            foreach (['', '   ', "\t\r\n", "\u{00A0}\u{2003}", null, [], 123] as $position) {
                $reflection = new ReflectionClass(UserController::class);
                $controller = $reflection->newInstanceWithoutConstructor();
                $input = [
                    'namaGuru' => 'Teacher', 'namaGuruUbah' => 'Teacher',
                    'nip' => '0123456', 'nipUbah' => '0123456',
                    'jabatan' => $position, 'jabatanUbah' => $position,
                    'class_id' => '1', 'classIdUbah' => '1', 'uid' => '0123456789',
                ];
                $request = $this->createMock(IncomingRequest::class);
                $request->method('getPost')->willReturnCallback(fn($key = null) => $key === null ? $input : ($input[$key] ?? null));
                $response = $this->createMock(Response::class);
                $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
                $response->expects($this->once())->method('setJSON')->with($this->callback(
                    fn($body) => !$body['success'] && str_contains($body['message'], 'Jabatan wajib diisi')
                ))->willReturnSelf();
                $reflection->getProperty('request')->setValue($controller, $request);
                $reflection->getProperty('response')->setValue($controller, $response);
                $this->assertSame($response, $controller->$action());
            }
        }
    }

    public function testValidPositionsAreTrimmedAndKeepInternalSpaces(): void
    {
        $reflection = new ReflectionClass(UserController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $normalize = $reflection->getMethod('normalizeRequiredText');
        $this->assertSame('Guru  Kelas', $normalize->invoke($controller, " \tGuru  Kelas\u{00A0}"));
    }
}
