<?php

namespace App\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use App\Traits\TransactionTrait;
use App\Traits\BookTrait;

ini_set("max_execution_time", 1000);
ini_set("memory_limit", "512M");

class TransactionController extends Controller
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
            CURLOPT_TCP_KEEPALIVE => 1,
            CURLOPT_TCP_KEEPIDLE => 60,
            CURLOPT_TCP_KEEPINTVL => 30,
            CURLOPT_FORBID_REUSE => false,
            CURLOPT_FRESH_CONNECT => false,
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

    private function authorizeLibraryWrite(): ?ResponseInterface
    {
        $session = session();
        $actorId = filter_var($session->get('user_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($actorId === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Silakan login terlebih dahulu.',
            ]);
        }

        if (!in_array($session->get('role'), ['admin', 'guru'], true)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Anda tidak memiliki izin untuk memproses transaksi perpustakaan.',
            ]);
        }

        return null;
    }

    private function libraryHistory(): array
    {
        $reader = new \App\Libraries\LibraryLoanData($this->cache,
            fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params));
        return $reader->history((string) session()->get('role'), session()->get('user_id'));
    }

    public function peminjaman()
    {
        $transactions = $this->libraryHistory();
        $books = $this->fetchAllBooks(['select' => 'id']);

        // Calculate statistics
        $totalAvailable = count($books);

        // Chart data (daily, monthly, yearly)
        $borrowingsByDay = [];
        $returnsByDay = [];

        foreach ($transactions as $t) {
            $date = $t["tanggal"] ?? null;
            if (!$date) {
                continue;
            }

            if ($t["type"] === "borrow") {
                $borrowingsByDay[$date] = ($borrowingsByDay[$date] ?? 0) + 1;
            } elseif ($t["type"] === "return") {
                $returnsByDay[$date] = ($returnsByDay[$date] ?? 0) + 1;
            }
        }

        // Aggregate by month and year
        $borrowingsByMonth = [];
        $returnsByMonth = [];
        $borrowingsByYear = [];
        $returnsByYear = [];

        foreach ($borrowingsByDay as $date => $count) {
            $month = substr($date, 0, 7);
            $year = substr($date, 0, 4);

            $borrowingsByMonth[$month] =
                ($borrowingsByMonth[$month] ?? 0) + $count;
            $borrowingsByYear[$year] = ($borrowingsByYear[$year] ?? 0) + $count;
        }

        foreach ($returnsByDay as $date => $count) {
            $month = substr($date, 0, 7);
            $year = substr($date, 0, 4);

            $returnsByMonth[$month] = ($returnsByMonth[$month] ?? 0) + $count;
            $returnsByYear[$year] = ($returnsByYear[$year] ?? 0) + $count;
        }

        $chartData = [
            "harian" => [
                "borrowings" => $borrowingsByDay,
                "returns" => $returnsByDay,
            ],
            "bulanan" => [
                "borrowings" => $borrowingsByMonth,
                "returns" => $returnsByMonth,
            ],
            "tahunan" => [
                "borrowings" => $borrowingsByYear,
                "returns" => $returnsByYear,
            ],
        ];

        $currentMonth = date("Y-m");
        $prevMonth = date("Y-m", strtotime("-1 month"));

        $totalBorrowed = $borrowingsByMonth[$currentMonth] ?? 0;
        $totalReturned = $returnsByMonth[$currentMonth] ?? 0;
        $prevBorrowed = $borrowingsByMonth[$prevMonth] ?? 0;
        $prevReturned = $returnsByMonth[$prevMonth] ?? 0;

        $totalBorrowedPercent =
            $prevBorrowed > 0
                ? round(
                    (($totalBorrowed - $prevBorrowed) / $prevBorrowed) * 100,
                    1
                )
                : 0;

        $totalReturnedPercent =
            $prevReturned > 0
                ? round(
                    (($totalReturned - $prevReturned) / $prevReturned) * 100,
                    1
                )
                : 0;

        // Calculate percentage change based on net books (borrowed - returned)
        $currentNetBooks = $totalBorrowed - $totalReturned;
        $prevNetBooks = $prevBorrowed - $prevReturned;

        $totalAvailablePercent =
            $prevNetBooks > 0
                ? round(
                    (($currentNetBooks - $prevNetBooks) / $prevNetBooks) * 100,
                    1
                )
                : ($currentNetBooks > 0
                    ? 100
                    : 0);

        $data = [
            "totalBorrowed" => $totalBorrowed,
            "totalReturned" => $totalReturned,
            "totalAvailable" => $totalAvailable,
            "totalBorrowedPercent" => $totalBorrowedPercent,
            "totalReturnedPercent" => $totalReturnedPercent,
            "totalAvailablePercent" => $totalAvailablePercent,
            "chartData" => $chartData,
        ];

        return view("peminjaman_perpustakaan", $data);
    }

    public function addBorrowing()
    {
        $denied = $this->authorizeLibraryWrite();
        if ($denied !== null) return $denied;

        try {
            $userId = $this->request->getPost("user_id");
            $bookId = $this->request->getPost("book_id");
            $tanggal = $this->request->getPost("tanggal") ?: date("Y-m-d");
            $picId = session()->get("user_id");

            if (empty($userId) || empty($bookId)) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "User, dan Buku wajib dipilih",
                ]);
            }

            // Get book data
            $book = $this->supabaseRequest("GET", "books", null, [
                "id" => "eq." . $bookId,
                "is_test_data" => "eq.false",
                "select" => "id,quantity,available,is_one_day_book",
                "limit" => 1,
            ]);

            if (isset($book["error"]) || empty($book)) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "Buku tidak ditemukan",
                ]);
            }

            $bookData = $book[0];
            $currentAvailable = (int) ($bookData["available"] ?? 0);

            if ($currentAvailable < 1) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "Stok buku di perpustakaan habis",
                ]);
            }

            // Get user data for trust score validation
            $user = $this->supabaseRequest("GET", "users", null, [
                "id" => "eq." . $userId,
                "select" => "id,max_borrow,num_borrows",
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
            $userActiveBorrows = $this->fetchAllTransactions([
                "user_id" => "eq." . $userId,
                "type" => "eq.borrow",
                "status" => "eq.active",
                "select" => "id",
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
                "pic_id" => $picId,
                "transaction_location" => "perpustakaan",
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

    public function addReturn()
    {
        $denied = $this->authorizeLibraryWrite();
        if ($denied !== null) return $denied;

        try {
            $selectedLoans = $this->request->getPost("selectedLoans");
            $loanIds = $this->request->getPost("loan_id");

            $loansToProcess = [];
            $loanStatusMap = [];

            if (!empty($selectedLoans)) {
                $decoded = json_decode($selectedLoans, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $loan) {
                        $loanId = $loan["loanId"] ?? ($loan["loan_id"] ?? null);
                        if ($loanId) {
                            $loansToProcess[] = $loanId;
                            $loanStatusMap[$loanId] = $loan["status"] ?? "baik";
                        }
                    }
                }
            } elseif (!empty($loanIds)) {
                if (!is_array($loanIds)) {
                    $loansToProcess = [$loanIds];
                } else {
                    $loansToProcess = $loanIds;
                }
            }

            if (empty($loansToProcess)) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" =>
                        "Pilih minimal satu peminjaman untuk dikembalikan",
                ]);
            }

            $processedCount = 0;
            $errors = [];
            $now = date("Y-m-d H:i:s");

            foreach ($loansToProcess as $loanId) {
                if (empty($loanId)) {
                    continue;
                }

                // Get borrow transaction
                $borrowTransaction = $this->supabaseRequest(
                    "GET",
                    "transactions",
                    null,
                    [
                        "id" => "eq." . $loanId,
                        "type" => "eq.borrow",
                        "status" => "eq.active",
                        "limit" => 1,
                    ]
                );

                if (
                    isset($borrowTransaction["error"]) ||
                    empty($borrowTransaction)
                ) {
                    $errors[] = "Peminjaman ID " . $loanId . " tidak ditemukan";
                    continue;
                }

                $borrow = $borrowTransaction[0];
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
                    "transaction_location" => "perpustakaan",
                    "created_at" => $now,
                    "completed_at" => $now,
                    "completed_by_id" => session()->get("user_id"),
                    "due_date" => $dueDate,
                ];

                $result = $this->supabaseRequest(
                    "POST",
                    "transactions",
                    $returnData
                );

                if (isset($result["error"])) {
                    $errors[] =
                        "Gagal menyimpan pengembalian untuk peminjaman ID " .
                        $loanId;
                    continue;
                }

                // Update borrow status
                $this->supabaseRequest(
                    "PATCH",
                    "transactions?id=eq." . $loanId,
                    [
                        "status" => "completed",
                        "completed_at" => $now,
                        "completed_by_id" => session()->get("user_id"),
                    ]
                );

                $newTrustScore = $this->calculateTrustScore($userId);
                $this->supabaseRequest("PATCH", "users?id=eq." . $userId, [
                    "trust_score" => $newTrustScore,
                ]);

                $this->invalidateBooksCache(["order" => "created_at.desc"]);

                $processedCount++;
            }

            $message =
                "Pengembalian berhasil untuk " . $processedCount . " buku!";
            if (!empty($errors)) {
                $message .= " Terdapat " . count($errors) . " kesalahan.";
            }

            return $this->response->setJSON([
                "success" => true,
                "message" => $message,
                "processed" => $processedCount,
                "errors" => $errors,
            ]);
        } catch (\Exception $e) {
            log_message("error", "Error in addReturn: " . $e->getMessage());
            return $this->response->setJSON([
                "success" => false,
                "message" => "Terjadi kesalahan: " . $e->getMessage(),
            ]);
        }
    }

    private function transactionResponse(string $type, bool $paginate = false)
    {
        $key = $type === 'borrow' ? 'borrowings' : 'returns';
        try {
            $classId = $this->request->getVar('class_id');
            if ($classId === '') $classId = null;
            if ($classId !== null && !filter_var($classId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                return $this->response->setStatusCode(422)->setJSON(['success' => false, $key => [], 'totalCount' => 0]);
            }
            $rows = \App\Libraries\LibraryLoanData::select($this->libraryHistory(), $type, !$paginate && $type === 'borrow', $classId);
            $totalCount = count($rows);
            $page = max(1, (int) ($this->request->getVar('page') ?? 1));
            $limit = min(100, max(1, (int) ($this->request->getVar('limit') ?? 10)));
            if ($paginate && $this->request->getVar('all') != '1') $rows = array_slice($rows, ($page - 1) * $limit, $limit);
            return $this->response->setJSON(['success' => true, $key => $rows, 'totalCount' => $totalCount, 'page' => $page, 'limit' => $limit]);
        } catch (\Exception $e) {
            log_message('error', 'Library transactions: ' . $e->getMessage());
            return $this->response->setStatusCode(502)->setJSON(['success' => false, $key => [], 'totalCount' => 0, 'message' => 'Data transaksi gagal dimuat. Silakan coba lagi.']);
        }
    }

    public function getBorrowings() { return $this->transactionResponse('borrow'); }
    public function getAllBorrowings() { return $this->transactionResponse('borrow', true); }
    public function getAllReturns() { return $this->transactionResponse('return', true); }
}
