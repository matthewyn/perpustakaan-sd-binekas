<?php

use App\Controllers\BookManagementController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class BookRequiredTextTest extends TestCase
{
    public function testEditRejectsBlankTitlesAndAuthorsBeforeDatabaseReads(): void
    {
        foreach (['title' => 'Judul', 'author' => 'Penulis'] as $field => $label) {
            foreach (['', '   ', "\t\r\n", "\u{00A0}\u{2003}", null, [], 123] as $value) {
                $reflection = new ReflectionClass(BookManagementController::class);
                $controller = $reflection->newInstanceWithoutConstructor();
                $input = ['code' => '001', 'title' => 'Book', 'author' => 'Writer', 'genre' => 'Fiction', 'quantity' => 1];
                $input[$field] = $value;
                $request = $this->createMock(IncomingRequest::class);
                $request->method('getJSON')->with(true)->willReturn($input);
                $response = $this->createMock(Response::class);
                $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
                $response->expects($this->once())->method('setJSON')->with($this->callback(
                    fn($body) => !$body['success'] && $body['message'] === $label . ' wajib diisi dan tidak boleh hanya berisi spasi.'
                ))->willReturnSelf();
                $reflection->getProperty('request')->setValue($controller, $request);
                $reflection->getProperty('response')->setValue($controller, $response);
                $this->assertSame($response, $controller->edit(5));
            }
        }
    }
}
