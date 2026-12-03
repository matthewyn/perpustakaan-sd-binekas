<?php

use App\Controllers\BookController;
use App\Libraries\BookCodeValidator;
use App\Libraries\BookUidValidator;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HomepageBookValidationTest extends TestCase
{
    public static function invalidInputs(): array
    {
        return [
            ['kode_sekolah', '   ', 'Kode'], ['kode_sekolah', "\u{00A0}", 'Kode'],
            ['judul', '   ', 'Judul'], ['judul', [], 'Judul'],
            ['pengarang', "\t\r\n", 'Penulis'], ['kategori', ' ', 'Kategori'],
            ['quantity', '1.5', 'Quantity'], ['quantity', '1.0', 'Quantity'],
            ['quantity', 1.0, 'Quantity'], ['quantity', '0', 'Quantity'],
            ['quantity', '-1', 'Quantity'], ['quantity', '1e2', 'Quantity'],
            ['ddcNumber', '398A', 'DDC Number'], ['ddcNumber', '398.2.1', 'DDC Number'],
            ['gambar', 'http://example.com/book.jpg', 'https://'], ['gambar', '/uploads/book.jpg', 'https://'],
            ['rfid_uid', '', 'UID'], ['rfid_uid', null, 'UID'],
            ['rfid_uid', '123456789', 'UID'], ['rfid_uid', '12345678901', 'UID'],
            ['rfid_uid', 'abc1234567', 'UID'], ['rfid_uid', '12345678.9', 'UID'],
            ['rfid_uid', ['0123456789'], 'UID'],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function testAddRejectsInvalidInputsBeforeDatabaseRequests(string $field, $value, string $message): void
    {
        $reflection = new ReflectionClass(BookController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $input = [
            'kode_sekolah' => '001', 'judul' => 'Book', 'pengarang' => 'Writer', 'kategori' => 'Fiction',
            'quantity' => '1', 'ddcNumber' => '398.2', 'gambar' => 'https://example.com/book.jpg', 'rfid_uid' => '0123456789',
        ];
        $input[$field] = $value;
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getJSON')->with(true)->willReturn($input);
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
        $response->expects($this->once())->method('setJSON')->with($this->callback(
            fn($body) => !$body['success'] && str_contains($body['message'], $message)
        ))->willReturnSelf();
        $reflection->getProperty('request')->setValue($controller, $request);
        $reflection->getProperty('response')->setValue($controller, $response);
        $this->assertSame($response, $controller->add());
    }

    public function testNewBookCodeChecksDoNotExcludeAnyBook(): void
    {
        $error = BookCodeValidator::validate('001', null, function ($method, $table, $data, $params) {
            $this->assertSame('books', $table);
            $this->assertArrayNotHasKey('id', $params);
            $this->assertArrayNotHasKey('is_test_data', $params);
            return [['id' => 1]];
        });
        $this->assertSame(409, $error['status']);
    }

    public function testNewBookUidChecksDoNotExcludeAnyCopy(): void
    {
        $error = BookUidValidator::validate(['0123456789'], null, function ($method, $table, $data, $params) {
            $this->assertSame('book_copies', $table);
            $this->assertSame('in.(0123456789)', $params['uid']);
            $this->assertArrayNotHasKey('book_id', $params);
            $this->assertArrayNotHasKey('is_active', $params);
            return [['uid' => '0123456789']];
        });
        $this->assertSame(409, $error['status']);
    }

    public function testHomepageUsesTheSameRulesForValidValues(): void
    {
        $reflection = new ReflectionClass(BookController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $this->assertSame('Book  Title', $reflection->getMethod('normalizeRequiredBookText')->invoke($controller, '  Book  Title  '));
        $this->assertTrue($reflection->getMethod('isPositiveInteger')->invoke($controller, '1'));
        $this->assertTrue($reflection->getMethod('isValidDdcNumber')->invoke($controller, '001.23'));
        $this->assertTrue($reflection->getMethod('isValidDdcNumber')->invoke($controller, ''));
        $this->assertTrue($reflection->getMethod('isValidImageLink')->invoke($controller, ''));
        $this->assertTrue($reflection->getMethod('isValidImageLink')->invoke($controller, 'https://example.com/book.jpg'));
    }
}
