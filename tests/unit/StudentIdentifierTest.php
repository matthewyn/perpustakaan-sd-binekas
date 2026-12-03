<?php

use App\Libraries\StudentIdentifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StudentIdentifierTest extends TestCase
{
    public static function examples(): array
    {
        return [
            ['0123456789', true], ['1234567890', true], ['0000000000', true],
            ['123456789', false], ['12345678901', false], ['12345678.9', false],
            ['1234567890.0', false], ['12345abc90', false], ['1e12345678', false],
            ['+123456789', false], ['123 456789', false], ["1234567890\n", false],
            ['１２３４５６７８９０', false], ['', false], [null, false],
            [1234567890.0, false], [['1234567890'], false],
        ];
    }

    #[DataProvider('examples')]
    public function testNisnRequiresExactlyTenAsciiDigits($value, bool $expected): void
    {
        $this->assertSame($expected, StudentIdentifier::isValidNisn($value));
    }
}
