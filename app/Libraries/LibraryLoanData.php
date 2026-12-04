<?php

namespace App\Libraries;

final class LibraryLoanData
{
    public function __construct(private $cache, private $request) {}

    public function history(string $role, $picId): array
    {
        if ($role !== 'admin' && !$picId) throw new \RuntimeException('Sesi tidak valid. Silakan login kembali.');
        $versions = [];
        foreach (['directory', 'transactions', 'books'] as $scope) $versions[] = $this->cache->get('class_loan_version_' . $scope) ?? 'initial';
        $key = 'library_loans_' . hash('sha256', json_encode([$role, $role === 'admin' ? null : $picId, $versions]));
        $cached = $this->cache->get($key);
        if (is_array($cached)) return $cached;
        $reader = new ClassLoanData($this->cache, $this->request);
        $params = ['select' => 'id,user_id,book_id,tanggal,type,status,pic_id,created_at', 'type' => 'in.(borrow,return)', 'order' => 'created_at.desc,id.desc'];
        if ($role !== 'admin') $params['pic_id'] = 'eq.' . $picId;
        $transactions = $reader->rows('transactions', $params);
        $users = $books = [];
        foreach (array_chunk(array_values(array_unique(array_filter(array_column($transactions, 'user_id')))), 100) as $ids) {
            foreach ($reader->rows('users_view', ['select' => 'id,nama,class_id,nama_kelas', 'id' => 'in.(' . implode(',', $ids) . ')', 'order' => 'id.asc']) as $row) $users[$row['id']] = $row;
        }
        foreach (array_chunk(array_values(array_unique(array_filter(array_column($transactions, 'book_id')))), 100) as $ids) {
            foreach ($reader->rows('books_view', ['select' => 'id,title', 'id' => 'in.(' . implode(',', $ids) . ')', 'order' => 'id.asc']) as $row) $books[$row['id']] = $row['title'];
        }
        foreach ($transactions as &$row) {
            $row['book_title'] = $books[$row['book_id']] ?? '-';
            $row['user_name'] = $users[$row['user_id']]['nama'] ?? '-';
            $row['user_class_name'] = $users[$row['user_id']]['nama_kelas'] ?? '-';
            $row['user_class_id'] = $users[$row['user_id']]['class_id'] ?? null;
        }
        unset($row);
        $this->cache->save($key, $transactions, 30);
        return $transactions;
    }

    public static function select(array $history, string $type, bool $active, $classId): array
    {
        return array_values(array_filter($history, static fn($row) =>
            $row['type'] === $type && (!$active || $row['status'] === 'active') &&
            ($classId === null || (string) ($row['user_class_id'] ?? '') === (string) $classId)
        ));
    }
}
