<?php

namespace App\Libraries;

final class BookDatabaseError
{
    public static function conflict(array $result): ?array
    {
        $error = $result['response'] ?? [];
        if (is_string($error)) {
            $error = json_decode($error, true);
        }
        if (!is_array($error) || ($error['code'] ?? '') !== '23505') {
            return null;
        }
        if (!preg_match('/Key \(([^)]+)\)=\((.*?)\) already exists/s', $error['details'] ?? '', $matches)) {
            return ['field' => null, 'value' => null];
        }
        return ['field' => $matches[1], 'value' => $matches[2]];
    }

    public static function message(array $result): string
    {
        $conflict = self::conflict($result);
        if ($conflict === null) {
            return 'Data buku gagal disimpan. Silakan coba lagi atau hubungi administrator.';
        }
        $labels = ['code' => 'Kode sekolah', 'uid' => 'RFID UID', 'isbn' => 'ISBN', 'name' => 'Nama', 'title' => 'Judul'];
        $label = $labels[$conflict['field']] ?? null;
        if ($label === null) {
            return 'Data bentrok dengan data yang sudah tersimpan. Periksa kode sekolah, RFID UID, dan ISBN.';
        }
        return sprintf('%s "%s" sudah digunakan. Gunakan %s yang berbeda.', $label, $conflict['value'], $label);
    }
}
