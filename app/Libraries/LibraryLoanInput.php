<?php

namespace App\Libraries;

use InvalidArgumentException;

final class LibraryLoanInput
{
    public static function positiveId($value): ?int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]*$/D', (string) $value)) return null;
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    public static function date($value): ?string
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('Tanggal peminjaman tidak valid');
        }
        return $value;
    }

    public static function idempotencyKey(?string $value): ?string
    {
        if ($value !== null && !preg_match('/^[\x21-\x7e]{1,200}$/D', $value)) {
            throw new InvalidArgumentException('Idempotency-Key tidak valid');
        }
        return $value;
    }

    /** Validate structure/conditions before writes; invalid scalar IDs remain per-item errors. */
    public static function returns($selected, $legacy): array
    {
        if ($selected !== null && $selected !== '') {
            if (!is_string($selected)) throw new InvalidArgumentException('Pilihan peminjaman tidak valid');
            try { $items = json_decode($selected, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING); }
            catch (\JsonException $e) { throw new InvalidArgumentException('Pilihan peminjaman tidak valid'); }
            if (!is_array($items) || !array_is_list($items)) throw new InvalidArgumentException('Pilihan peminjaman tidak valid');
        } else {
            $ids = $legacy === null || $legacy === '' ? [] : (is_array($legacy) ? $legacy : [$legacy]);
            if (!array_is_list($ids)) throw new InvalidArgumentException('Pilihan peminjaman tidak valid');
            $items = array_map(static fn($id) => ['loanId' => $id], $ids);
        }
        if ($items === []) throw new InvalidArgumentException('Pilih minimal satu peminjaman untuk dikembalikan');

        $loans = $seen = [];
        foreach ($items as $item) {
            if (!is_array($item)) throw new InvalidArgumentException('Pilihan peminjaman tidak valid');
            $rawId = $item['loanId'] ?? $item['loan_id'] ?? null;
            if (is_array($rawId) || is_object($rawId)) throw new InvalidArgumentException('ID peminjaman tidak valid');
            $condition = array_key_exists('status', $item) ? $item['status'] : 'baik';
            if (!is_string($condition) || !in_array($condition, ['baik', 'rusak', 'hilang'], true)) {
                throw new InvalidArgumentException('Kondisi buku tidak valid');
            }
            $id = self::positiveId($rawId);
            if ($id !== null && isset($seen[$id])) {
                if ($seen[$id] !== $condition) throw new InvalidArgumentException('Kondisi buku untuk ID yang sama harus konsisten');
                continue;
            }
            if ($id !== null) $seen[$id] = $condition;
            $loans[] = ['id' => $id, 'condition' => $condition];
        }
        return $loans;
    }
}
