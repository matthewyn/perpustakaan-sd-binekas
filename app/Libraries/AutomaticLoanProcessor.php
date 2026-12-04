<?php

namespace App\Libraries;

final class AutomaticLoanProcessor
{
    public function __construct(private $cache, private $request, private $score) {}

    private function read(string $table, array $params): array
    {
        $result = ($this->request)('GET', $table, null, $params);
        if (!is_array($result) || isset($result['error'])) throw new \RuntimeException('Data transaksi gagal diperiksa. Silakan coba lagi.');
        return $result;
    }

    private function write(string $method, string $table, array $data, string $message): array
    {
        $result = ($this->request)($method, $table, $data, []);
        if (!is_array($result) || isset($result['error']) || $result === []) throw new \RuntimeException($message);
        return $result;
    }

    public function process(string $uid, string $userUid, $picId): array
    {
        $users = $this->read('users', ['uid' => 'eq.' . $userUid, 'is_active' => 'eq.true', 'select' => 'id,nama,max_borrow,is_freezed', 'limit' => 1]);
        if (!$users) return ['success' => false, 'message' => 'UID user tidak ditemukan'];
        $user = $users[0];
        if (!empty($user['is_freezed'])) return ['success' => false, 'message' => 'User sedang dibekukan dan tidak dapat melakukan transaksi'];
        $copies = $this->read('book_copies', ['uid' => 'eq.' . $uid, 'is_active' => 'eq.true', 'select' => 'id,book_id', 'limit' => 1]);
        if (!$copies) return ['success' => false, 'message' => 'UID buku tidak ditemukan'];
        $copy = $copies[0];
        $books = $this->read('books', ['id' => 'eq.' . $copy['book_id'], 'is_test_data' => 'eq.false', 'select' => 'id,title,available,is_one_day_book', 'limit' => 1]);
        if (!$books) return ['success' => false, 'message' => 'Data buku tidak ditemukan'];
        $book = $books[0];
        // These decision reads are deliberately never cached.
        $loans = $this->read('transactions', ['book_copy_id' => 'eq.' . $copy['id'], 'status' => 'eq.active', 'type' => 'eq.borrow', 'select' => 'id,user_id,due_date', 'limit' => 1]);
        $now = date('Y-m-d H:i:s');
        $base = ['user_id' => $user['id'], 'book_id' => $book['id'], 'book_copy_id' => $copy['id'], 'tanggal' => date('Y-m-d'), 'pic_id' => $picId, 'transaction_location' => 'perpustakaan', 'created_at' => $now];
        if ($loans !== []) {
            $loan = $loans[0];
            if ((string) $loan['user_id'] !== (string) $user['id']) return ['success' => false, 'message' => 'Buku sedang dipinjam oleh user lain'];
            $this->write('POST', 'transactions', array_merge($base, [
                'type' => 'return', 'status' => 'completed', 'book_condition' => 'baik',
                'completed_at' => $now, 'completed_by_id' => $picId, 'due_date' => $loan['due_date'] ?? null,
            ]), 'Gagal menyimpan transaksi pengembalian');
            $this->write('PATCH', 'transactions?id=eq.' . $loan['id'] . '&status=eq.active', [
                'status' => 'completed', 'completed_at' => $now, 'completed_by_id' => $picId,
            ], 'Pengembalian tersimpan, tetapi status peminjaman gagal diperbarui. Hubungi administrator sebelum melakukan scan ulang.');
            $message = 'Pengembalian berhasil';
            $trustScore = null;
            try {
                $reader = new ClassLoanData($this->cache, $this->request);
                $completed = $reader->rows('transactions', ['user_id' => 'eq.' . $user['id'], 'type' => 'eq.return', 'status' => 'eq.completed', 'is_finished_semester' => 'is.false', 'select' => 'completed_at,due_date,book_condition', 'order' => 'id.asc']);
                $trustScore = ($this->score)($user['id'], $completed);
                $this->write('PATCH', 'users?id=eq.' . $user['id'], ['trust_score' => $trustScore], 'Trust score gagal diperbarui');
            } catch (\RuntimeException $e) {
                $message .= '. Trust score belum diperbarui; hubungi administrator.';
                $trustScore = null;
                log_message('error', 'Automatic return trust score: ' . $e->getMessage());
            }
            return ['success' => true, 'message' => $message, 'book' => $book['title'], 'type' => 'return', 'user' => $user['nama'], 'trust_score' => $trustScore];
        }
        if ((int) ($book['available'] ?? 0) < 1) return ['success' => false, 'message' => 'Stok buku habis'];
        $maxBorrow = (int) ($user['max_borrow'] ?? 0);
        if ($maxBorrow <= 0) return ['success' => false, 'message' => 'Batas maksimal peminjaman (0 buku) telah tercapai'];
        // Only the first max_borrow rows are needed to determine whether the limit was reached.
        $active = $this->read('transactions', ['user_id' => 'eq.' . $user['id'], 'type' => 'eq.borrow', 'status' => 'eq.active', 'select' => 'id', 'limit' => min(1000, $maxBorrow)]);
        if (count($active) >= $maxBorrow) return ['success' => false, 'message' => "Batas maksimal peminjaman ($maxBorrow buku) telah tercapai"];
        if ($maxBorrow > 1000 && count($active) === 1000) {
            $reader = new ClassLoanData($this->cache, $this->request);
            $active = $reader->rows('transactions', ['user_id' => 'eq.' . $user['id'], 'type' => 'eq.borrow', 'status' => 'eq.active', 'select' => 'id', 'order' => 'id.asc']);
            if (count($active) >= $maxBorrow) return ['success' => false, 'message' => "Batas maksimal peminjaman ($maxBorrow buku) telah tercapai"];
        }
        $dueDate = date('Y-m-d', strtotime(!empty($book['is_one_day_book']) ? '+1 day' : '+7 days'));
        $this->write('POST', 'transactions', array_merge($base, ['type' => 'borrow', 'status' => 'active', 'due_date' => $dueDate]), 'Gagal menyimpan transaksi peminjaman');
        return ['success' => true, 'message' => 'Peminjaman berhasil', 'book' => $book['title'], 'type' => 'borrow', 'user' => $user['nama'], 'due_date' => $dueDate, 'max_borrow' => $maxBorrow];
    }
}
