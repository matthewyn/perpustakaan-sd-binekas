<?php

namespace App\Libraries;

final class ClassLoanData
{
    public function __construct(private $cache, private $request) {}

    public static function invalidateWrite($cache, string $method, string $endpoint): void
    {
        if (!in_array(strtoupper($method), ['POST', 'PATCH', 'DELETE', 'PUT'], true)) return;
        $table = explode('?', $endpoint, 2)[0];
        $scopes = match ($table) {
            'classes', 'users', 'students', 'teachers' => ['directory'],
            'transactions' => ['transactions'],
            'books', 'book_copies' => ['books'],
            'rpc/library_borrow', 'rpc/library_return' => ['transactions', 'books', 'directory'],
            default => [],
        };
        foreach ($scopes as $scope) $cache->save('class_loan_version_' . $scope, bin2hex(random_bytes(16)), 86400);
    }

    private function remember(string $name, array $scopes, int $ttl, callable $load): array
    {
        $versions = array_map(fn($scope) => $this->cache->get('class_loan_version_' . $scope) ?? 'initial', $scopes);
        $key = 'class_loan_' . hash('sha256', $name . json_encode($versions));
        $cached = $this->cache->get($key);
        if (is_array($cached)) return $cached;
        $data = $load();
        $this->cache->save($key, $data, $ttl);
        return $data;
    }

    /** Never return/cache a partially fetched history after a failed page. */
    public function rows(string $table, array $params): array
    {
        $rows = [];
        for ($offset = 0; ; $offset += 1000) {
            $page = ($this->request)('GET', $table, null, array_merge($params, ['limit' => 1000, 'offset' => $offset]));
            if (!is_array($page) || isset($page['error'])) throw new \RuntimeException('Data gagal dimuat. Silakan coba lagi.');
            array_push($rows, ...$page);
            if (count($page) < 1000) return $rows;
        }
    }

    public function classes(): array
    {
        return $this->remember('classes', ['directory'], 120, fn() => $this->rows('classes', ['select' => '*', 'order' => 'nama_kelas.asc,id.asc']));
    }

    public function classData(int $id): array
    {
        return $this->remember('class_' . $id, ['directory'], 120, function () use ($id) {
            $classes = $this->rows('classes', ['id' => 'eq.' . $id, 'select' => '*']);
            if ($classes === []) throw new \RuntimeException('Kelas tidak ditemukan');
            $students = $this->rows('users_view', ['class_id' => 'eq.' . $id, 'role' => 'eq.murid', 'is_active' => 'eq.true', 'select' => 'id,nama', 'order' => 'id.asc']);
            return ['success' => true, 'class' => $classes[0], 'students' => $students];
        });
    }

    public function history(int $id): array
    {
        return $this->remember('history_' . $id, ['directory', 'transactions', 'books'], 30, function () use ($id) {
            $students = $this->classData($id)['students'];
            $names = array_column($students, 'nama', 'id');
            $transactions = [];
            foreach (array_chunk(array_keys($names), 100) as $ids) {
                array_push($transactions, ...$this->rows('transactions', [
                    'user_id' => 'in.(' . implode(',', $ids) . ')', 'type' => 'in.(borrow,return)',
                    'select' => 'id,user_id,book_id,tanggal,status,type,transaction_location,created_at',
                    'order' => 'created_at.desc,id.desc',
                ]));
            }
            $titles = [];
            foreach (array_chunk(array_values(array_unique(array_column($transactions, 'book_id'))), 100) as $ids) {
                foreach ($this->rows('books_view', ['id' => 'in.(' . implode(',', $ids) . ')', 'select' => 'id,title', 'order' => 'id.asc']) as $book) {
                    $titles[$book['id']] = $book['title'];
                }
            }
            usort($transactions, static fn($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? '') ?: ($b['id'] <=> $a['id']));
            foreach ($transactions as &$transaction) {
                $transaction['user_name'] = $names[$transaction['user_id']] ?? '-';
                $transaction['book_title'] = $titles[$transaction['book_id']] ?? '-';
                $transaction['borrowed_from'] = $transaction['transaction_location'] ?? 'perpustakaan';
            }
            unset($transaction);
            return $transactions;
        });
    }
}
