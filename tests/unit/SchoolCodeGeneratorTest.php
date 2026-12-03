<?php

use App\Libraries\SchoolCodeGenerator;
use App\Libraries\BookDatabaseError;
use PHPUnit\Framework\TestCase;

final class SchoolCodeGeneratorTest extends TestCase
{
    public function testFreshCodesIncludeAllRowsAndCompareNumbersNumerically(): void
    {
        $params = [];
        $code = SchoolCodeGenerator::generate(function ($query) use (&$params) {
            $params = $query;
            return [['code' => '999/YCB-CB/I/2026'], ['code' => '1000/YCB-CB/II/2026'], ['code' => '__deleted_9'], ['code' => '9000/YCB-CB/I/2025']];
        }, new DateTimeImmutable('2026-12-02'));
        $this->assertSame('1001/YCB-CB/XII/2026', $code);
        $this->assertArrayNotHasKey('is_test_data', $params);
        $this->assertSame('id.asc', $params['order']);
    }

    public function testPaginationAndEmptyYear(): void
    {
        $calls = 0;
        $code = SchoolCodeGenerator::generate(function ($params) use (&$calls) {
            $calls++;
            return $params['offset'] === 0 ? array_fill(0, 1000, ['code' => '001/YCB-CB/I/2026']) : [['code' => '900/YCB-CB/X/2026']];
        }, new DateTimeImmutable('2026-12-02'));
        $this->assertSame(2, $calls);
        $this->assertSame('901/YCB-CB/XII/2026', $code);
        $this->assertSame('001/YCB-CB/I/2027', SchoolCodeGenerator::generate(fn() => [], new DateTimeImmutable('2027-01-01')));
    }

    public function testReadFailureDoesNotIssueAnUnverifiedCode(): void
    {
        $this->expectException(RuntimeException::class);
        SchoolCodeGenerator::generate(fn() => ['error' => 'offline']);
    }

    public function testConflictMessagesIdentifyFieldAndValue(): void
    {
        foreach (['code' => 'Kode sekolah', 'uid' => 'RFID UID', 'isbn' => 'ISBN'] as $field => $label) {
            $result = ['error' => 'HTTP Error 409', 'response' => json_encode([
                'code' => '23505', 'details' => "Key ($field)=(3196915711123) already exists.",
            ])];
            $this->assertSame($field, BookDatabaseError::conflict($result)['field']);
            $this->assertStringContainsString($label . ' "3196915711123" sudah digunakan', BookDatabaseError::message($result));
        }
        $this->assertNull(BookDatabaseError::conflict(['error' => 'offline']));
    }
}
