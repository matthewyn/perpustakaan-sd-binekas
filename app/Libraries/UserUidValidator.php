<?php

namespace App\Libraries;

final class UserUidValidator
{
    /** Availability checks deliberately bypass caches. */
    public static function validate($uid, ?int $currentUserId, callable $request): ?array
    {
        if ($uid === null || $uid === '') return null;
        if (!is_string($uid) || preg_match('/\A[0-9]{10}\z/', $uid) !== 1) {
            return ['status' => 422, 'message' => 'UID harus terdiri dari tepat 10 digit angka, tanpa huruf atau desimal.'];
        }
        $params = ['uid' => 'eq.' . $uid, 'select' => 'id', 'limit' => 1];
        if ($currentUserId !== null) $params['id'] = 'neq.' . $currentUserId;
        $existing = $request('GET', 'users', null, $params);
        if (!is_array($existing) || isset($existing['error'])) {
            return ['status' => 503, 'message' => 'UID belum dapat diperiksa. Silakan coba lagi.'];
        }
        if ($existing !== []) {
            return ['status' => 409, 'message' => 'UID "' . $uid . '" sudah digunakan oleh pengguna lain. Gunakan UID yang berbeda.'];
        }
        return null;
    }
}
