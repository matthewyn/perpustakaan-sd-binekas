<?php

use App\Controllers\BookManagementController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class BookImageLinkValidationTest extends TestCase
{
    public function testEmptyAndHttpsLinksAreAccepted(): void
    {
        $reflection = new ReflectionClass(BookManagementController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('isValidImageLink');
        foreach (['', 'https://example.com/book.jpg', 'https://res.cloudinary.com/image.png?size=100'] as $value) {
            $this->assertTrue($method->invoke($controller, $value));
        }
    }

    public function testEditRejectsOtherLinkPrefixesBeforeDatabaseCalls(): void
    {
        foreach (['http://example.com/book.jpg', 'example.com/book.jpg', '/uploads/book.jpg', 'ftp://example.com/image.jpg', 'javascript:alert(1)', 'data:image/png;base64,abc', [], null] as $value) {
            $reflection = new ReflectionClass(BookManagementController::class);
            $controller = $reflection->newInstanceWithoutConstructor();
            $request = $this->createMock(IncomingRequest::class);
            $request->method('getJSON')->with(true)->willReturn([
                'code' => '001', 'title' => 'Book', 'author' => 'Writer', 'genre' => 'Fiction',
                'quantity' => 1, 'year' => '2026', 'image' => $value,
            ]);
            $response = $this->createMock(Response::class);
            $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
            $response->expects($this->once())->method('setJSON')->with($this->callback(
                fn($body) => !$body['success'] && str_contains($body['message'], 'https://')
            ))->willReturnSelf();
            $reflection->getProperty('request')->setValue($controller, $request);
            $reflection->getProperty('response')->setValue($controller, $response);
            $this->assertSame($response, $controller->edit(1));
        }
    }
}
