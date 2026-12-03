<?php

namespace App\Traits;

trait BookInputValidation
{
    private function normalizeRequiredBookText($value): ?string
    {
        if (!is_string($value)) return null;
        $value = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value);
        return $value === null || $value === '' ? null : $value;
    }

    private function isValidDdcNumber($value): bool
    {
        return is_string($value) && ($value === '' || preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $value) === 1);
    }

    private function isPositiveInteger($value): bool
    {
        return (is_string($value) || is_int($value))
            && preg_match('/\A[0-9]+\z/', (string) $value) === 1
            && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false;
    }

    private function isValidImageLink($value): bool
    {
        return is_string($value) && ($value === '' || str_starts_with($value, 'https://'));
    }
}
