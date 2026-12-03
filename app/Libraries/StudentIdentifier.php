<?php

namespace App\Libraries;

final class StudentIdentifier
{
    public static function isValidNisn($value): bool
    {
        return is_string($value) && preg_match('/\A[0-9]{10}\z/', $value) === 1;
    }
}
