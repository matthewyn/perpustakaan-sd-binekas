<?php

use App\Controllers\WebsiteManagementController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class WebsiteNameValidationTest extends TestCase
{
    public function testUpdateRejectsEmptyNamesBeforeDatabaseOrFileOperations(): void
    {
        foreach (['', '   ', "\t\r\n", "\u{00A0}\u{2003}", null, [], 123] as $name) {
            $reflection = new ReflectionClass(WebsiteManagementController::class);
            $controller = $reflection->newInstanceWithoutConstructor();
            $request = $this->createMock(IncomingRequest::class);
            $request->method('isAJAX')->willReturn(true);
            $request->method('getPost')->with('site_name')->willReturn($name);
            $request->expects($this->never())->method('getFile');
            $response = $this->createMock(Response::class);
            $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
            $response->expects($this->once())->method('setJSON')->with($this->callback(
                fn($body) => !$body['success'] && $body['message'] === 'Nama website wajib diisi dan tidak boleh hanya berisi spasi.'
            ))->willReturnSelf();
            $reflection->getProperty('request')->setValue($controller, $request);
            $reflection->getProperty('response')->setValue($controller, $response);
            $this->assertSame($response, $controller->update());
        }
    }
}
