<?php

namespace App\Libraries;

final class BookUidValidator
{
    public static function normalize($values): ?array
    {
        if ($values === null || $values === '') return [];
        if (!is_array($values)) return null;
        $uids = [];
        foreach ($values as $value) {
            if (!is_string($value)) return null;
            $value = trim($value);
            if ($value !== '') $uids[] = $value;
        }
        return $uids;
    }

    /** Check every copy, including inactive copies which still reserve a UID. */
    public static function validate($values, ?int $bookId, callable $request): ?array
    {
        $uids = self::normalize($values);
        if ($uids === null) return ['status' => 422, 'message' => 'Daftar UID tidak valid. UID harus berupa teks berisi tepat 10 digit angka.'];
        if ($uids === []) return ['status' => 422, 'message' => 'Setidaknya satu UID buku wajib diisi.'];
        foreach ($uids as $uid) {
            if (preg_match('/\A[0-9]{10}\z/', $uid) !== 1) {
                return ['status' => 422, 'message' => 'Setiap UID harus terdiri dari tepat 10 digit angka, tanpa huruf atau desimal.'];
            }
        }
        if (count($uids) !== count(array_unique($uids))) {
            return ['status' => 422, 'message' => 'UID yang sama tidak boleh dimasukkan lebih dari satu kali.'];
        }
        foreach (array_chunk($uids, 100) as $chunk) {
            $params = ['uid' => 'in.(' . implode(',', $chunk) . ')', 'select' => 'uid', 'limit' => 1];
            if ($bookId !== null) $params['book_id'] = 'neq.' . $bookId;
            $existing = $request('GET', 'book_copies', null, $params);
            if (!is_array($existing) || isset($existing['error'])) {
                return ['status' => 503, 'message' => 'UID belum dapat diperiksa. Silakan coba lagi.'];
            }
            if ($existing !== []) {
                return ['status' => 409, 'message' => 'UID "' . ($existing[0]['uid'] ?? '-') . '" sudah digunakan oleh buku lain. Gunakan UID yang berbeda.'];
            }
        }
        return null;
    }
}
