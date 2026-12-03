<?php

namespace App\Libraries;

final class UserDirectory
{
    private const FIELDS = [
        'murid' => 'id,nama,nisn,uid,num_borrows,class_id,max_borrow,trust_score,is_freezed',
        'guru' => 'id,nama,nip,jabatan,uid,class_id',
    ];
    public function __construct(private $cache, private $request) {}

    private function remember(string $name, array $scopes, callable $load): array
    {
        $versions = array_map(fn($scope) => $this->cache->get('class_loan_version_' . $scope) ?? 'initial', $scopes);
        $key = 'user_directory_' . hash('sha256', $name . json_encode($versions));
        $cached = $this->cache->get($key);
        if (is_array($cached)) return $cached;
        $result = $load();
        $this->cache->save($key, $result, 60);
        return $result;
    }

    public function users(string $role, string $projection = ''): array
    {
        if (!isset(self::FIELDS[$role])) throw new \InvalidArgumentException('Role tidak valid');
        $fields = self::FIELDS[$role];
        if ($projection !== '') {
            $fields = str_starts_with($projection, 'select=') ? substr($projection, 7) : $projection;
            $selected = array_map('trim', explode(',', str_replace('maxBorrow', 'max_borrow', $fields)));
            if (array_diff($selected, explode(',', self::FIELDS[$role])) !== []) throw new \InvalidArgumentException('Kolom tidak valid');
            $selected[] = 'id';
            $selected = array_unique($selected);
            sort($selected);
            $fields = implode(',', $selected);
        }
        $needsCounts = $role === 'murid' && in_array('num_borrows', explode(',', $fields), true);
        return $this->remember($role . ':' . $fields, $needsCounts ? ['directory', 'transactions'] : ['directory'], function () use ($role, $fields, $needsCounts) {
            $reader = new ClassLoanData($this->cache, $this->request);
            $rows = $reader->rows('users_view', ['select' => $fields, 'role' => 'eq.' . $role, 'is_active' => 'eq.true', 'order' => 'id.desc']);
            $counts = $needsCounts && $rows !== [] ? $this->borrowCounts() : [];
            foreach ($rows as &$row) {
                if (isset($row['max_borrow'])) $row['maxBorrow'] = $row['max_borrow'];
                if ($needsCounts) $row['num_borrows'] = $counts[$row['id']] ?? 0;
            }
            unset($row);
            return $rows;
        });
    }

    private function borrowCounts(): array
    {
        return $this->remember('borrow_counts', ['transactions'], function () {
            $reader = new ClassLoanData($this->cache, $this->request);
            $counts = [];
            foreach ($reader->rows('transactions', ['type' => 'eq.borrow', 'select' => 'user_id', 'order' => 'id.asc']) as $row) {
                $id = $row['user_id'] ?? null;
                if ($id !== null) $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
            return $counts;
        });
    }
}
