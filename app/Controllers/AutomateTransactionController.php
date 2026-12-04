<?php
namespace App\Controllers;

use CodeIgniter\Controller;
use App\Traits\BookTrait;
use App\Traits\TransactionTrait;

class AutomateTransactionController extends Controller
{
    use BookTrait;
    use TransactionTrait;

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
            log_message("error", "Supabase credentials not configured");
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

        if ($method !== 'GET' && explode('?', $endpoint, 2)[0] === 'transactions') {
            $this->invalidateBooksCache();
        }
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            log_message("error", "cURL Error: " . $error);
            return ["error" => $error];
        }

        if ($httpCode >= 400) {
            log_message("error", "HTTP Error " . $httpCode . ": " . $response);
            return [
                "error" => "HTTP Error " . $httpCode,
                "response" => $response,
            ];
        }

        $decoded = json_decode($response, true);
        return is_array($decoded) ? $decoded : ["error" => "Invalid database response"];
    }

    public function automateView()
    {
        return view("peminjaman_otomatis");
    }

    public function history()
    {
        try {
            $reader = new \App\Libraries\LibraryLoanData($this->cache,
                fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params));
            $history = $reader->history((string) session()->get('role'), session()->get('user_id'));
            return $this->response->setJSON(\App\Libraries\AutomaticLoanHistory::pages($history, $this->request->getGet() ?? []));
        } catch (\Exception $e) {
            log_message('error', 'Automatic history: ' . $e->getMessage());
            return $this->response->setStatusCode(502)->setJSON(['success' => false, 'message' => 'Riwayat transaksi gagal dimuat. Silakan coba lagi.']);
        }
    }

    public function automateTransaction()
    {
        $uid = $this->request->getPost('uid');
        $userUid = $this->request->getPost('user_uid');
        if (!is_string($uid) || !is_string($userUid) || trim($uid) === '' || trim($userUid) === '') {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'UID buku dan UID user wajib diisi']);
        }
        try {
            $processor = new \App\Libraries\AutomaticLoanProcessor($this->cache,
                fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params),
                fn($userId, $completed) => $this->calculateTrustScore($userId, $completed));
            return $this->response->setJSON($processor->process(trim($uid), trim($userUid), session()->get('user_id')));
        } catch (\Exception $e) {
            log_message('error', 'Automate Transaction Error: ' . $e->getMessage());
            return $this->response->setStatusCode(502)->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }
    }
}
