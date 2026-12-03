<?php

namespace App\Controllers;

use CodeIgniter\Controller;
use App\Traits\UserTrait;

class ClassController extends Controller
{
    use UserTrait;
    private $supabaseUrl;
    private $supabaseKey;
    private $classTable = "classes";
    private $cache;

    public function __construct()
    {
        $this->supabaseUrl = getenv("SUPABASE_URL");
        $this->supabaseKey = getenv("SUPABASE_SERVICE_ROLE_KEY") ?: getenv("SUPABASE_API_KEY");
        $this->cache = \Config\Services::cache();

        log_message("info", "=== ClassController Initialized ===");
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
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        if ($data !== null) {
            $jsonData = json_encode($data);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonData);
            log_message("info", "Request Body: " . $jsonData);
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // Even an ambiguous transport failure may have committed a write.
        \App\Libraries\ClassLoanData::invalidateWrite($this->cache, $method, $endpoint);

        $error = curl_error($ch);
        curl_close($ch);

        log_message("info", "Response Code: " . $httpCode);
        log_message("info", "Response Body: " . $response);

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

    private function managementData(): \App\Libraries\ClassManagementData
    {
        return new \App\Libraries\ClassManagementData($this->cache,
            fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params));
    }

    private function readRows(string $table, array $params): array
    {
        $reader = new \App\Libraries\ClassLoanData($this->cache,
            fn($method, $table, $data, $query) => $this->supabaseRequest($method, $table, $data, $query));
        return $reader->rows($table, $params);
    }

    public function index()
    {
        $classes = $this->managementData()->snapshot()['classes'];
        $gradeSixClasses = array_values(array_filter($classes, static fn($class) =>
            preg_match('/^\s*(kelas\s*)?6\b/i', $class['nama_kelas'] ?? '') === 1
        ));
        return view('management_class', compact('classes', 'gradeSixClasses'));
    }

    public function list()
    {
        try {
            return $this->response->setJSON(['success' => true, 'classes' => $this->managementData()->classes()]);
        } catch (\RuntimeException $e) {
            return $this->response->setStatusCode(502)->setJSON(['success' => false, 'classes' => [], 'message' => $e->getMessage()]);
        }
    }

    public function add()
    {
        log_message(
            "info",
            "Add Class POST Data: " . json_encode($this->request->getPost())
        );

        $nameInput = $this->request->getPost("nama_kelas");
        $namaKelas = is_string($nameInput) ? preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $nameInput) : null;

        if ($namaKelas === null || $namaKelas === '') {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "Nama kelas wajib diisi dan tidak boleh hanya berisi spasi.",
            ]);
        }

        $data = [
            "nama_kelas" => $namaKelas,
            "created_at" => date("Y-m-d H:i:s"),
        ];

        $result = $this->supabaseRequest("POST", $this->classTable, $data);

        log_message("info", "Add Class Response: " . json_encode($result));


        if (isset($result["error"])) {
            return $this->response->setJSON([
                "success" => false,
                "message" =>
                    "Gagal menambahkan kelas: " .
                    ($result["response"] ?? "Unknown error"),
            ]);
        }

        return $this->response->setJSON([
            "success" => true,
            "message" => "Kelas berhasil ditambahkan",
            "data" => $result,
        ]);
    }

    public function update($id = null)
    {
        if (!filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'ID kelas tidak valid']);
        }
        $name = $this->request->getPost('nama_kelas');
        if ($name !== null && (!is_string($name) || trim($name) === '')) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Nama kelas harus diisi']);
        }
        try {
            $studentInput = $this->request->getPost('student_ids');
            $studentIds = $studentInput === null ? null : \App\Libraries\ClassMembershipWriter::studentIds($studentInput);
            $classes = $this->readRows('classes', ['id' => 'eq.' . $id, 'select' => 'id,nama_kelas']);
            if ($classes === []) return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => 'Kelas tidak ditemukan']);
            if ($studentIds !== null) {
                $writer = new \App\Libraries\ClassMembershipWriter($this->cache,
                    fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params));
                $writer->assign((int) $id, $studentIds);
            }
            if ($name !== null && trim($name) !== $classes[0]['nama_kelas']) {
                $result = $this->supabaseRequest('PATCH', 'classes?id=eq.' . $id, ['nama_kelas' => trim($name), 'updated_at' => date('Y-m-d H:i:s')]);
                if (isset($result['error']) || $result === []) throw new \RuntimeException('Nama kelas gagal diperbarui');
            }
            return $this->response->setJSON(['success' => true, 'message' => 'Kelas berhasil diupdate']);
        } catch (\InvalidArgumentException $e) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => $e->getMessage()]);
        } catch (\RuntimeException $e) {
            return $this->response->setStatusCode(502)->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    public function delete($id = null)
    {
        log_message("info", "Delete Class ID: " . $id);

        if (!filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            return $this->response->setJSON([
                "success" => false,
                "message" => "ID kelas tidak valid",
            ]);
        }

        $class = $this->supabaseRequest("GET", $this->classTable, null, [
            "id" => "eq." . $id,
            "limit" => 1,
        ]);

        if (isset($class["error"]) || empty($class)) {
            return $this->response->setJSON([
                "success" => false,
                "message" => "Kelas tidak ditemukan",
            ]);
        }

        // Remove class_id from all students in this class
        $unlinked = $this->supabaseRequest("PATCH", "students?class_id=eq." . $id, [
            "class_id" => null,
        ]);

        if (isset($unlinked['error'])) return $this->response->setStatusCode(502)->setJSON(['success' => false, 'message' => 'Siswa gagal dilepas dari kelas']);

        // Delete the class
        $endpoint = $this->classTable . "?id=eq." . $id;
        $result = $this->supabaseRequest("DELETE", $endpoint);

        log_message("info", "Delete Class Response: " . json_encode($result));

        if (isset($result["error"])) {
            return $this->response->setJSON([
                "success" => false,
                "message" => "Gagal menghapus kelas",
            ]);
        }



        return $this->response->setJSON([
            "success" => true,
            "message" => "Kelas berhasil dihapus",
        ]);
    }

    public function resetStudents()
    {
        $result = $this->supabaseRequest("PATCH", "students?class_id=not.is.null", [
            "class_id" => null,
        ]);

        if (isset($result["error"])) {
            log_message("error", "Reset Class Students Response: " . json_encode($result));
            return $this->response->setJSON([
                "success" => false,
                "message" => "Gagal mereset kelas siswa",
                "data" => $result,
            ]);
        }


        return $this->response->setJSON([
            "success" => true,
            "message" => "Semua siswa berhasil dilepas dari kelas",
            "data" => $result,
        ]);
    }

    public function deleteStudentsByClass()
    {
        $classId = $this->request->getPost("class_id");

        if (empty($classId) || !ctype_digit((string) $classId)) {
            return $this->response->setJSON([
                "success" => false,
                "message" => "Kelas harus dipilih",
            ]);
        }

        $class = $this->supabaseRequest("GET", $this->classTable, null, [
            "id" => "eq." . $classId,
            "select" => "id,nama_kelas",
            "limit" => 1,
        ]);

        if (isset($class["error"]) || empty($class)) {
            return $this->response->setJSON([
                "success" => false,
                "message" => "Kelas tidak ditemukan",
            ]);
        }

        $namaKelas = $class[0]["nama_kelas"] ?? "";
        if (preg_match('/^\s*(kelas\s*)?6\b/i', $namaKelas) !== 1) {
            return $this->response->setJSON([
                "success" => false,
                "message" => "Hapus siswa per kelas hanya tersedia untuk kelas 6",
            ]);
        }

        try {
            $students = $this->readRows("users_view", [
                "class_id" => "eq." . $classId,
                "role" => "eq.murid",
                "select" => "id,nama,nisn,class_id", "is_active" => "eq.true", "order" => "id.asc",
            ]);
        } catch (\RuntimeException $e) {
            return $this->response->setStatusCode(502)->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }

        if (empty($students)) {
            return $this->response->setJSON([
                "success" => false,
                "message" => "Tidak ada siswa aktif di kelas ini",
            ]);
        }

        $studentIds = array_map(fn($student) => (int) $student["id"], $students);
        foreach (array_chunk($studentIds, 100) as $chunk) {
            $activeTransactions = $this->supabaseRequest('GET', 'transactions', null, [
                'user_id' => 'in.(' . implode(',', $chunk) . ')', 'status' => 'eq.active', 'select' => 'id,user_id', 'limit' => 1,
            ]);
            if (isset($activeTransactions['error'])) {
                return $this->response->setStatusCode(502)->setJSON(['success' => false, 'message' => 'Gagal mengecek transaksi aktif siswa']);
            }
            if ($activeTransactions !== []) {
                return $this->response->setJSON(['success' => false, 'message' => 'Masih ada siswa yang memiliki peminjaman aktif. Selesaikan pengembalian dulu.']);
            }
        }

        $deletedCount = 0;
        foreach ($studentIds as $studentId) {
            $result = $this->deleteNormalizedUser($studentId);
            if (isset($result["error"])) {
                log_message("error", "Delete Class Student Response: " . json_encode($result));
                return $this->response->setJSON([
                    "success" => false,
                    "message" => $result["message"] ?? "Gagal menghapus salah satu siswa",
                    "data" => $result,
                ]);
            }

            $deletedCount++;
        }



        return $this->response->setJSON([
            "success" => true,
            "message" => $deletedCount . " siswa dari " . $namaKelas . " berhasil dihapus",
            "deleted_count" => $deletedCount,
        ]);
    }

    public function getClassMembers($id)
    {
        if (!filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'ID kelas tidak valid']);
        }
        try {
            return $this->response->setJSON($this->managementData()->members((int) $id, $this->request->getGet('include_available') === '1'));
        } catch (\OutOfBoundsException $e) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => $e->getMessage()]);
        } catch (\RuntimeException $e) {
            return $this->response->setStatusCode(502)->setJSON(['success' => false, 'message' => $e->getMessage()]);
        }
    }
}
