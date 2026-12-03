<?php

use App\Controllers\UserController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class UserNameValidationTest extends TestCase
{
    public function testNamesAreTrimmedWithoutChangingInternalSpacing(): void
    {
        $reflection = new ReflectionClass(UserController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('normalizeRequiredText');
        foreach (['', '   ', "\t\r\n", "\u{00A0}\u{2003}", null, [], 123] as $value) {
            $this->assertNull($method->invoke($controller, $value));
        }
        $this->assertSame('Siti  Aminah', $method->invoke($controller, '  Siti  Aminah  '));
        $this->assertSame('José', $method->invoke($controller, "\u{00A0}José\u{00A0}"));
    }

    public function testAllFourActionsRejectBlankNamesBeforeDatabaseWork(): void
    {
        foreach (['addUser', 'updateUser', 'addGuru', 'updateGuru'] as $action) {
            $reflection = new ReflectionClass(UserController::class);
            $controller = $reflection->newInstanceWithoutConstructor();
            $request = $this->createMock(IncomingRequest::class);
            $request->method('getPost')->willReturn('   ');
            $response = $this->createMock(Response::class);
            $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
            $response->expects($this->once())->method('setJSON')->with($this->callback(
                fn($body) => $body['success'] === false && str_contains($body['message'], 'Nama lengkap')
            ))->willReturnSelf();
            $reflection->getProperty('request')->setValue($controller, $request);
            $reflection->getProperty('response')->setValue($controller, $response);
            $this->assertSame($response, $controller->$action());
        }
    }
}
