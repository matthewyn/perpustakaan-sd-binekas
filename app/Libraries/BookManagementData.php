<?php

namespace App\Libraries;

final class BookManagementData
{
    public function __construct(private $cache, private $request) {}

    private function remember(string $name, int $ttl, callable $load): array
    {
        $versions = [$this->cache->get('books_cache_version') ?? 'initial'];
        foreach (['books', 'transactions', 'directory'] as $scope) {
            $versions[] = $this->cache->get('class_loan_version_' . $scope) ?? 'initial';
        }
        $key = 'book_management_' . hash('sha256', $name . date('Y-m-d') . json_encode($versions));
        $cached = $this->cache->get($key);
        if (is_array($cached)) return $cached;
        $result = $load();
        $this->cache->save($key, $result, $ttl);
        return $result;
    }

    public function books(): array
    {
        return $this->remember('catalog', 60, function () {
            $reader = new ClassLoanData($this->cache, $this->request);
            return $reader->rows('books_view', ['select' => '*', 'is_test_data' => 'eq.false', 'order' => 'created_at.desc,id.desc']);
        });
    }

    public function borrowers(int $id): array
    {
        return $this->remember('borrowers_' . $id, 30, function () use ($id) {
            $reader = new ClassLoanData($this->cache, $this->request);
            $books = $reader->rows('books_view', ['id' => 'eq.' . $id, 'is_test_data' => 'eq.false']);
            if ($books === []) throw new \OutOfBoundsException('Buku tidak ditemukan');
            $book = $books[0];
            foreach (['authors' => 'author', 'illustrators' => 'illustrator', 'genres' => 'genre'] as $source => $target) {
                if (isset($book[$source]) && is_array($book[$source])) $book[$target] = implode(', ', array_filter($book[$source]));
            }
            $loans = $reader->rows('transactions', [
                'book_id' => 'eq.' . $id, 'status' => 'eq.active', 'type' => 'eq.borrow',
                'select' => 'id,user_id,pic_id,tanggal,due_date', 'order' => 'tanggal.desc,id.desc',
            ]);
            $users = [];
            foreach (array_chunk(array_values(array_unique(array_filter(array_column($loans, 'user_id')))), 100) as $ids) {
                foreach ($reader->rows('users_view', ['id' => 'in.(' . implode(',', $ids) . ')', 'select' => 'id,nama,nama_kelas', 'order' => 'id.asc']) as $user) {
                    $users[$user['id']] = $user;
                }
            }
            $borrowers = [];
            foreach ($loans as $loan) {
                $user = $users[$loan['user_id']] ?? [];
                $borrowers[] = [
                    'pic_name' => $user['nama'] ?? '-', 'pic_class' => $user['nama_kelas'] ?? '-',
                    'borrow_date' => $loan['tanggal'] ?? '-', 'due_date' => $loan['due_date'] ?? '-',
                    'status' => !empty($loan['due_date']) && new \DateTimeImmutable() > new \DateTimeImmutable($loan['due_date']) ? 'TERLAMBAT' : 'AKTIF',
                    'recorded_by' => $loan['pic_id'] ?? '-',
                ];
            }
            $available = (int) ($book['available'] ?? 0);
            return [
                'success' => true, 'book_id' => $id, 'total_quantity' => (int) ($book['quantity'] ?? 0),
                'borrowed_count' => count($loans), 'available_quantity' => $available,
                'is_out_of_stock' => $available <= 0, 'borrowers' => $borrowers,
                'book_info' => array_intersect_key($book, array_flip([
                    'code', 'title', 'author', 'illustrator', 'publisher', 'year', 'genre', 'series',
                    'isbn', 'ddc_number', 'synopsis', 'is_one_day_book', 'shelf_position', 'available',
                ])),
            ];
        });
    }
}
