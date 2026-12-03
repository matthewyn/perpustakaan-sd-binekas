<?php

namespace App\Libraries;

final class ClassMembershipWriter
{
    public function __construct(private $cache, private $request) {}

    public static function studentIds($value): array
    {
        if (is_string($value)) $value = json_decode($value);
        if (!is_array($value) || !array_is_list($value)) throw new \InvalidArgumentException('Daftar siswa tidak valid');
        $ids = [];
        foreach ($value as $id) {
            if ((!is_string($id) && !is_int($id)) || !ctype_digit((string) $id) || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new \InvalidArgumentException('ID siswa tidak valid');
            }
            $ids[] = (int) $id;
        }
        return array_values(array_unique($ids));
    }

    public function assign(int $classId, array $ids): void
    {
        $reader = new ClassLoanData($this->cache, $this->request);
        $current = $reader->rows('users_view', [
            'class_id' => 'eq.' . $classId, 'role' => 'eq.murid', 'is_active' => 'eq.true', 'select' => 'id', 'order' => 'id.asc',
        ]);
        $currentIds = array_map('intval', array_column($current, 'id'));
        $remove = array_values(array_diff($currentIds, $ids));
        $add = array_values(array_diff($ids, $currentIds));
        // Check all proposed additions before making any membership changes.
        foreach (array_chunk($add, 100) as $chunk) {
            $students = $reader->rows('users_view', [
                'id' => 'in.(' . implode(',', $chunk) . ')', 'role' => 'eq.murid', 'is_active' => 'eq.true',
                'select' => 'id,class_id', 'order' => 'id.asc',
            ]);
            if (count($students) !== count($chunk)) throw new \RuntimeException('Sebagian siswa tidak ditemukan atau sudah tidak aktif');
            foreach ($students as $student) {
                if ($student['class_id'] !== null && (int) $student['class_id'] !== $classId) {
                    throw new \RuntimeException('Sebagian siswa sudah terdaftar di kelas lain. Muat ulang data kelas.');
                }
            }
        }
        foreach ([['ids' => $remove, 'class_id' => null, 'filter' => 'eq.' . $classId], ['ids' => $add, 'class_id' => $classId, 'filter' => 'is.null']] as $operation) {
            foreach (array_chunk($operation['ids'], 100) as $chunk) {
                $result = ($this->request)('PATCH', 'students?user_id=in.(' . implode(',', $chunk) . ')&class_id=' . $operation['filter'], ['class_id' => $operation['class_id']], []);
                if (!is_array($result) || isset($result['error']) || count($result) !== count($chunk)) {
                    throw new \RuntimeException('Perubahan siswa belum tersimpan lengkap. Muat ulang kelas sebelum mencoba lagi.');
                }
            }
        }
    }
}
