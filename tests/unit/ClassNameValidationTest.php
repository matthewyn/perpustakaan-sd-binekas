<?php

use App\Controllers\ClassController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class ClassNameValidationTest extends TestCase
{
    public function testAddRejectsWhitespaceOnlyNamesBeforeDatabaseWrites(): void
    {
        foreach (['', '   ', "\t\r\n", "\u{00A0}\u{2003}", null, [], 123] as $name) {
            $reflection = new ReflectionClass(ClassController::class);
            $controller = $reflection->newInstanceWithoutConstructor();
            $request = $this->createMock(IncomingRequest::class);
            $request->method('getPost')->willReturnCallback(fn($key = null) => $key === null ? ['nama_kelas' => $name] : $name);
            $response = $this->createMock(Response::class);
            $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
            $response->expects($this->once())->method('setJSON')->with($this->callback(
                fn($body) => !$body['success'] && $body['message'] === 'Nama kelas wajib diisi dan tidak boleh hanya berisi spasi.'
            ))->willReturnSelf();
            $reflection->getProperty('request')->setValue($controller, $request);
            $reflection->getProperty('response')->setValue($controller, $response);
            $this->assertSame($response, $controller->add());
        }
    }
}
