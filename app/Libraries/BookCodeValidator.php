<?php

namespace App\Libraries;

final class BookCodeValidator
{
    public static function normalize($value): ?string
    {
        if (!is_string($value)) return null;
        $code = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value);
        return $code === null || $code === '' ? null : $code;
    }

    /** Read the base table without caching; hidden books also reserve their codes. */
    public static function validate($code, ?int $currentBookId, callable $request): ?array
    {
        $code = self::normalize($code);
        if ($code === null) {
            return ['status' => 422, 'message' => 'Kode wajib diisi dan tidak boleh hanya berisi spasi.'];
        }
        $params = ['code' => 'eq.' . $code, 'select' => 'id', 'limit' => 1];
        if ($currentBookId !== null) $params['id'] = 'neq.' . $currentBookId;
        $existing = $request('GET', 'books', null, $params);
        if (!is_array($existing) || isset($existing['error'])) {
            return ['status' => 503, 'message' => 'Kode belum dapat diperiksa. Silakan coba lagi.'];
        }
        if ($existing !== []) {
            return ['status' => 409, 'message' => 'Kode "' . $code . '" sudah digunakan oleh buku lain. Gunakan kode yang berbeda.'];
        }
        return null;
    }
}
