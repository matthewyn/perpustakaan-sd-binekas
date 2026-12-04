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

    private function libraryWrite(string $function, array $payload): array
    {
        $result = $this->supabaseRequest('POST', 'rpc/' . $function, $payload);
        // Invalidate even after an ambiguous transport failure: it may have committed.
        $this->invalidateBooksCache(['order' => 'created_at.desc']);
        if (isset($result['error']) || !isset($result['success']) || !is_bool($result['success'])) {
            throw new \RuntimeException('Library RPC failed: ' . ($result['error'] ?? 'Invalid database response'));
        }
        return $result;
    }

    private function libraryWriteFailure(\Throwable $error): ResponseInterface
    {
        log_message('error', 'Library write: ' . $error->getMessage());
        return $this->response->setStatusCode(503)->setJSON([
            'success' => false,
            'message' => 'Hasil transaksi belum dapat dipastikan. Periksa riwayat sebelum mengulangi transaksi.',
        ]);
    }

    public function addBorrowing()
    {
        $denied = $this->authorizeLibraryWrite();
        if ($denied !== null) return $denied;
        try {
            $userId = \App\Libraries\LibraryLoanInput::positiveId($this->request->getPost('user_id'));
            $bookId = \App\Libraries\LibraryLoanInput::positiveId($this->request->getPost('book_id'));
            if ($userId === null || $bookId === null) {
                throw new \InvalidArgumentException('User dan Buku wajib dipilih dengan ID yang valid');
            }
            $date = \App\Libraries\LibraryLoanInput::date($this->request->getPost('tanggal'));
            $key = \App\Libraries\LibraryLoanInput::idempotencyKey(
                $this->request->hasHeader('Idempotency-Key') ? $this->request->getHeaderLine('Idempotency-Key') : null
            );
            $result = $this->libraryWrite('library_borrow', [
                'p_actor_id' => (int) session()->get('user_id'), 'p_user_id' => $userId,
                'p_book_id' => $bookId, 'p_tanggal' => $date, 'p_idempotency_key' => $key,
            ]);
            if (($result['code'] ?? null) === 'forbidden') $this->response->setStatusCode(403);
            if (($result['code'] ?? null) === 'idempotency_conflict') $this->response->setStatusCode(409);
            return $this->response->setJSON($result);
        } catch (\InvalidArgumentException $e) {
            return $this->response->setJSON(['success' => false, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $this->libraryWriteFailure($e);
        }
    }

    public function addReturn()
    {
        $denied = $this->authorizeLibraryWrite();
        if ($denied !== null) return $denied;
        try {
            $loans = \App\Libraries\LibraryLoanInput::returns(
                $this->request->getPost('selectedLoans'), $this->request->getPost('loan_id')
            );
            $processed = 0;
            $errors = [];
            foreach ($loans as $loan) {
                if ($loan['id'] === null) {
                    $errors[] = 'ID peminjaman tidak valid';
                    continue;
                }
                $result = $this->libraryWrite('library_return', [
                    'p_actor_id' => (int) session()->get('user_id'),
                    'p_loan_id' => $loan['id'], 'p_condition' => $loan['condition'],
                ]);
                if (($result['code'] ?? null) === 'forbidden') return $this->response->setStatusCode(403)->setJSON($result);
                if ($result['success']) $processed += (int) ($result['processed'] ?? 0);
                else $errors[] = $result['message'] ?? 'Peminjaman tidak dapat dikembalikan';
            }
            $message = 'Pengembalian berhasil untuk ' . $processed . ' buku!';
            if ($errors !== []) $message .= ' Terdapat ' . count($errors) . ' kesalahan.';
            return $this->response->setJSON(['success' => true, 'message' => $message, 'processed' => $processed, 'errors' => $errors]);
        } catch (\InvalidArgumentException $e) {
            return $this->response->setJSON(['success' => false, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $this->libraryWriteFailure($e);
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
