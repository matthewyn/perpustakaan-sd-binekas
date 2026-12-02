<?php

namespace App\Libraries;

final class SchoolCodeGenerator
{
    /** Read the base table so hidden/test rows still reserve their unique codes. */
    public static function generate(callable $fetch, ?\DateTimeInterface $date = null): string
    {
        $date ??= new \DateTimeImmutable();
        $year = $date->format('Y');
        $months = [1 => 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];
        $maximum = 0;
        $limit = 1000;
        for ($offset = 0; ; $offset += $limit) {
            $rows = $fetch([
                'select' => 'id,code', 'code' => 'like.*/' . $year,
                'order' => 'id.asc', 'limit' => $limit, 'offset' => $offset,
            ]);
            if (!is_array($rows) || isset($rows['error'])) {
                throw new \RuntimeException('Kode sekolah tidak dapat dibuat karena data kode gagal dimuat. Silakan coba lagi.');
            }
            foreach ($rows as $row) {
                if (preg_match('~^(\d+)/YCB-CB/[IVX]+/' . $year . '$~', $row['code'] ?? '', $matches)) {
                    $maximum = max($maximum, (int) $matches[1]);
                }
            }
            if (count($rows) < $limit) {
                break;
            }
        }
        return sprintf('%03d/YCB-CB/%s/%s', $maximum + 1, $months[(int) $date->format('n')], $year);
    }
}
