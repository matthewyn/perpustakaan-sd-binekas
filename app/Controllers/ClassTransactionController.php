<?php

namespace App\Controllers;

use CodeIgniter\Controller;
use App\Traits\TransactionTrait;
use App\Traits\BookTrait;

ini_set("max_execution_time", 1000);
ini_set("memory_limit", "512M");

class ClassTransactionController extends Controller
{
    use TransactionTrait;
    use BookTrait;

    private $supabaseUrl;
    private $supabaseKey;
    private $cache;

    public function __construct()
    {
        $this->supabaseUrl = getenv("SUPABASE_URL");
        $this->supabaseKey = getenv("SUPABASE_SERVICE_ROLE_KEY") ?: getenv("SUPABASE_API_KEY");
        $this->cache = \Config\Services::cache();
    }

    private function supabaseRequest(
        $method,
        $endpoint,
        $data = null,
        $queryParams = []
    ) {
        if (empty($this->supabaseUrl) || empty($this->supabaseKey)) {
            return ["error" => "Supabase credentials not configured"];
        }

        $url = rtrim($this->supabaseUrl, "/") . "/rest/v1/" . $endpoint;

        if (!empty($queryParams)) {
            $url .= "?" . http_build_query($queryParams);
        }

        $headers = [
            "apikey: " . $this->supabaseKey,
            "Authorization: Bearer " . $this->supabaseKey,
            "Content-Type: application/json",
            "Accept: application/json",
            "Prefer: return=representation",
        ];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
        ]);

        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // Even an ambiguous transport failure may have committed a write.
        \App\Libraries\ClassLoanData::invalidateWrite($this->cache, $method, $endpoint);

        $error = curl_error($ch);
        curl_close($ch);
        if ($error) return ["error" => $error];

        if ($httpCode >= 400) {
            return ["error" => "HTTP Error " . $httpCode];
        }

        $decoded = json_decode($response, true);
        return is_array($decoded) ? $decoded : ["error" => "Invalid database response"];
    }

    private function loanData(): \App\Libraries\ClassLoanData
    {
        return new \App\Libraries\ClassLoanData($this->cache, fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params));
    }

    public function index()
    {
        try {
            $classes = $this->loanData()->classes();
        } catch (\RuntimeException $e) {
            log_message('error', $e->getMessage());
            $classes = [];
        }
        return view('peminjaman_kelas', ['classes' => $classes]);
    }

    public function getClassData()
    {
        $id = filter_var($this->request->getGet('class_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id) return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Class ID tidak valid']);
        try {
            return $this->response->setJSON($this->loanData()->classData($id));
        } catch (\RuntimeException $e) {
            return $this->response->setStatusCode(502)->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    public function getClassTransactions()
    {
        $body = $this->request->getJSON(true);
        $id = filter_var($body['class_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $type = $body['type'] ?? null;
        if (!$id || !in_array($type, [null, 'borrow', 'return'], true)) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'transactions' => [], 'message' => 'Filter transaksi tidak valid']);
        }
        try {
            // Membership is read on the server, never trusted from the browser.
            $transactions = $this->loanData()->history($id);
            if ($type !== null) $transactions = array_values(array_filter($transactions, static fn($row) => $row['type'] === $type));
            return $this->response->setJSON(['success' => true, 'transactions' => $transactions]);
        } catch (\RuntimeException $e) {
            return $this->response->setStatusCode(502)->setJSON(['success' => false, 'transactions' => [], 'message' => $e->getMessage()]);
        }
    }

    public function addBorrowing()
    {
        try {
            $classId = $this->request->getPost("class_id");
            $userId = $this->request->getPost("user_id");
            $bookId = $this->request->getPost("book_id");
            $tanggal = $this->request->getPost("tanggal") ?: date("Y-m-d");

            if (!filter_var($classId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ||
                !filter_var($userId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ||
                !filter_var($bookId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "Class, User, dan Buku wajib dipilih",
                ]);
            }

            // Get class name
            $class = $this->supabaseRequest("GET", "classes", null, [
                "id" => "eq." . $classId,
                "limit" => 1,
            ]);

            if (isset($class["error"]) || empty($class)) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "Kelas tidak ditemukan",
                ]);
            }


            // Get book data
            $book = $this->supabaseRequest("GET", "books", null, [
                "id" => "eq." . $bookId,
                "is_test_data" => "eq.false",
                'select' => 'id,quantity,available,is_one_day_book',
                "limit" => 1,
            ]);

            if (isset($book["error"]) || empty($book)) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "Buku tidak ditemukan",
                ]);
            }

            $bookData = $book[0];
            $availableQuantity = (int) ($bookData["available"] ?? 0);

            if ($availableQuantity < 1) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "Stok buku di perpustakaan habis",
                ]);
            }

            // Get user data
            $user = $this->supabaseRequest("GET", "users_view", null, [
                "id" => "eq." . $userId,
                'select' => 'id,max_borrow',
                'is_active' => 'eq.true',
                'class_id' => 'eq.' . $classId,
                'role' => 'eq.murid',
                "limit" => 1,
            ]);

            if (isset($user["error"]) || empty($user)) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "User tidak ditemukan",
                ]);
            }

            $userData = $user[0];
            $maxBorrow = (int) ($userData["max_borrow"] ?? $userData["maxBorrow"] ?? 0);
            $userActiveBorrows = $this->loanData()->rows("transactions", [
                "user_id" => "eq." . $userId,
                "type" => "eq.borrow",
                "select" => "id",
                "status" => "eq.active",
            ]);

            $activeBorrowCount = count($userActiveBorrows);

            if ($activeBorrowCount >= $maxBorrow) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "Batas maksimal peminjaman ($maxBorrow buku) telah tercapai",
                ]);
            }

            // Calculate due date
            $isOneDayBook = $bookData["is_one_day_book"];
            $dueDays = $isOneDayBook ? 1 : 7;
            $dueDate = date("Y-m-d", strtotime($tanggal . " +$dueDays days"));

            $transactionData = [
                "user_id" => $userId,
                "book_id" => $bookId,
                "type" => "borrow",
                "tanggal" => $tanggal,
                "due_date" => $dueDate,
                "status" => "active",
                "pic_id" => session()->get("user_id"),
                "transaction_location" => "kelas",
                "created_at" => date("Y-m-d H:i:s"),
            ];

            $result = $this->supabaseRequest(
                "POST",
                "transactions",
                $transactionData
            );

            if (isset($result["error"])) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "Gagal menyimpan transaksi peminjaman",
                ]);
            }

            // Clear cache

            $this->cache->delete("book_borrowers_" . $bookId);
            $this->invalidateBooksCache(["order" => "created_at.desc"]);

            return $this->response->setJSON([
                "success" => true,
                "message" => "Peminjaman berhasil dicatat",
            ]);
        } catch (\Exception $e) {
            log_message("error", "Error in addBorrowing: " . $e->getMessage());
            return $this->response->setJSON([
                "success" => false,
                "message" => "Terjadi kesalahan: " . $e->getMessage(),
            ]);
        }
    }

    public function returnMultiple()
    {
        $writesAttempted = false;
        try {
            $classId = $this->request->getPost("class_id");

            $selectedLoansJson = $this->request->getPost("selectedLoans");
            $selectedLoans = !empty($selectedLoansJson)
                ? json_decode($selectedLoansJson, true)
                : [];

            $loanIds = [];
            $loanStatusMap = [];
            if (is_array($selectedLoans)) {
                foreach ($selectedLoans as $loan) {
                    if (!is_array($loan) || !filter_var($loan['loanId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) continue;
                    $loanIds[] = $loan['loanId'];
                    $condition = $loan['status'] ?? 'baik';
                    if (!in_array($condition, ['baik', 'rusak', 'hilang'], true)) {
                        return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Kondisi buku tidak valid']);
                    }
                    $loanStatusMap[$loan['loanId']] = $condition;
                }
                $loanIds = array_values(array_unique(array_filter($loanIds, static fn($id) => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false)));
            }

            if (!filter_var($classId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) || empty($loanIds)) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "Class dan Loan IDs wajib diisi",
                ]);
            }

            $class = $this->supabaseRequest("GET", "classes", null, [
                "id" => "eq." . $classId,
                "limit" => 1,
            ]);

            if (isset($class["error"]) || empty($class)) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "Kelas tidak ditemukan",
                ]);
            }


            $processedCount = 0;
            $errors = [];
            $now = date("Y-m-d H:i:s");

            $loanMap = [];
            foreach (array_chunk($loanIds, 100) as $ids) {
                $rows = $this->loanData()->rows('transactions', [
                    'id' => 'in.(' . implode(',', $ids) . ')', 'type' => 'eq.borrow',
                    'status' => 'eq.active', 'order' => 'id.asc',
                ]);
                foreach ($rows as $row) $loanMap[$row['id']] = $row;
            }
            $memberIds = [];
            foreach (array_chunk(array_values(array_unique(array_column($loanMap, 'user_id'))), 100) as $ids) {
                foreach ($this->loanData()->rows('users_view', [
                    'id' => 'in.(' . implode(',', $ids) . ')', 'class_id' => 'eq.' . $classId,
                    'role' => 'eq.murid', 'select' => 'id', 'order' => 'id.asc',
                ]) as $member) $memberIds[$member['id']] = true;
            }
            $affectedUsers = [];
            foreach ($loanIds as $loanId) {
                if (!isset($loanMap[$loanId])) {
                    $errors[] = "Loan ID $loanId tidak ditemukan atau sudah diselesaikan";
                    continue;
                }
                $borrow = $loanMap[$loanId];
                if (!isset($memberIds[$borrow['user_id']])) {
                    $errors[] = "Loan ID $loanId bukan milik siswa kelas yang dipilih";
                    continue;
                }
                $userId = $borrow["user_id"];
                $bookId = $borrow["book_id"];
                $dueDate = $borrow["due_date"];
                $bookCondition = $loanStatusMap[$loanId] ?? "baik";

                // Create return transaction
                $returnData = [
                    "user_id" => $userId,
                    "book_id" => $bookId,
                    "type" => "return",
                    "tanggal" => $now,
                    "status" => "completed",
                    "book_condition" => $bookCondition,
                    "pic_id" => session()->get("user_id"),
                    "transaction_location" => "kelas",
                    "created_at" => $now,
                    "completed_at" => $now,
                    "completed_by_id" => session()->get("user_id"),
                    "due_date" => $dueDate,
                ];

                $writesAttempted = true;
                $result = $this->supabaseRequest(
                    "POST",
                    "transactions",
                    $returnData
                );

                if (isset($result["error"])) {
                    $errors[] = "Gagal menyimpan pengembalian untuk Loan ID $loanId";
                    continue;
                }

                $this->cache->delete("book_borrowers_" . $bookId);
                // Update borrow status
                $updated = $this->supabaseRequest(
                    "PATCH",
                    "transactions?id=eq." . $loanId,
                    [
                        "status" => "completed",
                        "completed_at" => $now,
                        "completed_by_id" => session()->get("user_id"),
                    ]
                );

                if (isset($updated['error'])) {
                    $errors[] = "Pengembalian tersimpan tetapi status Loan ID $loanId gagal diperbarui. Hubungi administrator sebelum mencoba lagi.";
                    continue;
                }
                $affectedUsers[$userId] = true;

                $this->cache->delete("book_borrowers_" . $bookId);

                $processedCount++;
            }

            foreach (array_keys($affectedUsers) as $userId) {
                try {
                $completed = $this->loanData()->rows('transactions', [
                    'user_id' => 'eq.' . $userId, 'type' => 'eq.return', 'status' => 'eq.completed',
                    'is_finished_semester' => 'is.false', 'select' => 'completed_at,due_date,book_condition', 'order' => 'id.asc',
                ]);
                $newTrustScore = $this->calculateTrustScore($userId, $completed);
                $scoreResult = $this->supabaseRequest('PATCH', 'users?id=eq.' . $userId, ['trust_score' => $newTrustScore]);
                if (isset($scoreResult['error'])) $errors[] = "Trust score User ID $userId gagal diperbarui";
                } catch (\RuntimeException $e) {
                    $errors[] = "Trust score User ID $userId gagal diperbarui";
                }
            }

            // Clear cache


            $message =
                "Pengembalian berhasil dicatat untuk " .
                $processedCount .
                " buku!";
            if (!empty($errors)) {
                $message .= " Terdapat " . count($errors) . " kesalahan.";
            }

            return $this->response->setJSON([
                "success" => $processedCount > 0,
                "message" => $message,
                "processed" => $processedCount,
                "errors" => $errors,
            ]);
        } catch (\Exception $e) {
            log_message(
                "error",
                "Exception in returnMultiple: " . $e->getMessage()
            );
            return $this->response->setJSON([
                "success" => false,
                "message" => "Terjadi kesalahan: " . $e->getMessage(),
            ]);
        } finally {
            if ($writesAttempted) $this->invalidateBooksCache();
        }
    }
}
