<?php

namespace App\Libraries;

final class ClassManagementData
{
    public function __construct(private $cache, private $request) {}

    public function classes(): array
    {
        $reader = new ClassLoanData($this->cache, $this->request);
        $classes = $reader->classes();
        usort($classes, static fn($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? '') ?: ($b['id'] <=> $a['id']));
        return $classes;
    }

    public function snapshot(): array
    {
        $version = $this->cache->get('class_loan_version_directory') ?? 'initial';
        $key = 'class_management_' . hash('sha256', $version);
        $cached = $this->cache->get($key);
        if (is_array($cached)) return $cached;
        $reader = new ClassLoanData($this->cache, $this->request);
        $classes = $this->classes();
        $students = $reader->rows('users_view', [
            'role' => 'eq.murid', 'is_active' => 'eq.true', 'select' => 'id,nama,nisn,class_id', 'order' => 'nama.asc,id.asc',
        ]);
        $members = $unassigned = [];
        foreach ($students as $student) {
            if ($student['class_id'] === null) $unassigned[] = $student;
            else $members[$student['class_id']][] = $student;
        }
        foreach ($classes as &$class) $class['student_count'] = count($members[$class['id']] ?? []);
        unset($class);
        $result = ['classes' => $classes, 'members' => $members, 'unassigned' => $unassigned];
        $this->cache->save($key, $result, 60);
        return $result;
    }

    public function members(int $id, bool $includeAvailable = false): array
    {
        $snapshot = $this->snapshot();
        $classes = array_column($snapshot['classes'], null, 'id');
        if (!isset($classes[$id])) throw new \OutOfBoundsException('Kelas tidak ditemukan');
        $result = ['success' => true, 'class' => $classes[$id], 'students' => $snapshot['members'][$id] ?? []];
        if ($includeAvailable) $result['available_students'] = $snapshot['unassigned'];
        return $result;
    }
}
