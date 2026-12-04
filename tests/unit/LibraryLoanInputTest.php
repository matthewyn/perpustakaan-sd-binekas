<?php

use App\Libraries\LibraryLoanInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LibraryLoanInputTest extends TestCase
{
    public static function invalidIds(): array
    {
        return [[null], [0], [-1], [1.5], [true], [false], [['value' => 1]], [(object) ['value' => 1]],
            ['1.5'], ['1e2'], ['+1'], ["1\n"], ['9223372036854775808']];
    }

    #[DataProvider('invalidIds')]
    public function testIdsRejectMalformedValuesWithoutCoercion($value): void
    {
        $this->assertNull(LibraryLoanInput::positiveId($value));
    }

    public function testValidIdsAndDatesPreserveTheirValues(): void
    {
        $this->assertSame(1, LibraryLoanInput::positiveId('1'));
        $this->assertSame(PHP_INT_MAX, LibraryLoanInput::positiveId((string) PHP_INT_MAX));
        $this->assertNull(LibraryLoanInput::date(''));
        $this->assertSame('2024-02-29', LibraryLoanInput::date('2024-02-29'));
    }

    public static function invalidDates(): array { return [['2026-02-30'], ['2025-02-29'], ['0000-01-01'], ['2026-1-01'], [['2026-01-01']]]; }

    #[DataProvider('invalidDates')]
    public function testDatesMustBeRealCalendarDates($value): void
    {
        $this->expectException(InvalidArgumentException::class);
        LibraryLoanInput::date($value);
    }

    public function testMixedBatchesRetainPerItemInvalidIdAndDeduplicateValidLoans(): void
    {
        $this->assertSame([
            ['id' => null, 'condition' => 'baik'], ['id' => 4, 'condition' => 'baik'],
        ], LibraryLoanInput::returns('[{"loanId":"invalid"},{"loanId":4},{"loanId":"4"}]', null));
        $this->assertSame([['id' => 4, 'condition' => 'baik']], LibraryLoanInput::returns(null, '4'));
    }

    public static function unsafeBatches(): array
    {
        return [['{"loanId":1}'], ['[null]'], ['[{"loanId":{"value":1}}]'],
            ['[{"loanId":1,"status":["baik"]}]'], ['[{"loanId":1,"status":null}]'],
            ['[{"loanId":1,"status":"baik"},{"loanId":1,"status":"rusak"}]']];
    }

    #[DataProvider('unsafeBatches')]
    public function testUnsafeBatchStructureAndConflictsRejectBeforeWrites(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        LibraryLoanInput::returns($value, null);
    }

    public function testIdempotencyKeyBoundaries(): void
    {
        $this->assertNull(LibraryLoanInput::idempotencyKey(null));
        $this->assertSame(str_repeat('a', 200), LibraryLoanInput::idempotencyKey(str_repeat('a', 200)));
        $this->expectException(InvalidArgumentException::class);
        LibraryLoanInput::idempotencyKey(str_repeat('a', 201));
    }
}
