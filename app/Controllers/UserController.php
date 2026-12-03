<?php

namespace App\Controllers;

use CodeIgniter\Controller;
use App\Libraries\PasswordHelper;
use App\Traits\UserTrait;

class UserController extends Controller
{
    use UserTrait;

    private $supabaseUrl;
    private $supabaseKey;
    private $cache;

    public function __construct()
    {
        $this->supabaseUrl = getenv("SUPABASE_URL");
        $this->supabaseKey = getenv("SUPABASE_SERVICE_ROLE_KEY") ?: getenv("SUPABASE_API_KEY");
        $this->cache = \Config\Services::cache();

        log_message("info", "=== UserController Initialized ===");
        log_message(
            "info",
            "SUPABASE_URL: " . ($this->supabaseUrl ?: "NOT SET")
        );
        log_message(
            "info",
            "Supabase server key length: " . strlen($this->supabaseKey ?: "")
        );
    }

    private function supabaseRequest($method, $endpoint, $data = null, $queryParams = [])
    {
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

        log_message("info", "Supabase Request: " . $method . " " . $url);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_FOLLOWLOCATION => true,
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
            log_message("error", "Supabase CURL Error: " . $error);
            return ["error" => $error];
        }

        if ($httpCode >= 400) {
            $responseData = json_decode($response, true);
            if (($responseData['code'] ?? null) === '23505' &&
                (\App\Libraries\BookDatabaseError::conflict(['response' => $responseData])['field'] ?? null) === 'uid') {
                return ['error' => 'UID conflict', 'message' => \App\Libraries\BookDatabaseError::message(['response' => $responseData])];
            }

            log_message(
                "error",
                "Supabase HTTP Error " . $httpCode . ": " . $response
            );
            return [
                "error" => "HTTP Error " . $httpCode,
                "response" => $response,
                "details" => $responseData,
            ];
        }

        $decoded = json_decode($response, true);
        return is_array($decoded) ? $decoded : ["error" => "Invalid database response"];
    }

    public function index()
    {
        $reader = new \App\Libraries\ClassLoanData($this->cache,
            fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params));
        return view('user', ['classes' => $reader->classes()]);
    }

    public function list($role = null)
    {
        try {
            $projection = $this->request->getGet('projection') ?? '';
            if (!is_string($projection)) throw new \InvalidArgumentException('Kolom tidak valid');
            $directory = new \App\Libraries\UserDirectory($this->cache,
                fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params));
            return $this->response->setJSON(['success' => true, 'users' => $directory->users((string) $role, $projection)]);
        } catch (\InvalidArgumentException $e) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'users' => [], 'message' => $e->getMessage()]);
        } catch (\RuntimeException $e) {
            return $this->response->setStatusCode(502)->setJSON(['success' => false, 'users' => [], 'message' => 'Data pengguna gagal dimuat. Silakan coba lagi.']);
        }
    }

    private function normalizeRequiredText($value): ?string
    {
        if (!is_string($value)) return null;
        $text = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value);
        return $text === null || $text === '' ? null : $text;
    }

    private function isValidBorrowLimit($value): bool
    {
        return is_string($value) && preg_match('/\A(?:[1-9]|10)\z/', $value) === 1;
    }

    private function validateUid($uid, ?int $userId = null)
    {
        $error = \App\Libraries\UserUidValidator::validate($uid, $userId,
            fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params));
        return $error === null ? null : $this->response->setStatusCode($error['status'])->setJSON([
            'success' => false, 'message' => $error['message'], 'data' => null,
        ]);
    }

    public function addUser()
    {
        log_message(
            "info",
            "Add User - All POST: " . json_encode($this->request->getPost())
        );

        $nama = $this->normalizeRequiredText($this->request->getPost("nama"));
        if ($nama === null) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "Nama lengkap wajib diisi dan tidak boleh hanya berisi spasi.",
                "data" => null,
            ]);
        }
        $nisn = $this->request->getPost("nisn");
        $classId = $this->request->getPost("class_id");
        $maxBorrow = $this->request->getPost("maxBorrow");
        $isFreezed = $this->request->getPost("isFreezed");
        $uid = $this->request->getPost("uid");

        if (
            empty($nama) ||
            empty($nisn) ||
            empty($classId)
        ) {
            return $this->response->setJSON([
                "success" => false,
                "message" =>
                    "Data tidak lengkap. Nama, NISN, Kelas, dan Maksimal Peminjaman wajib diisi.",
                "data" => null,
            ]);
        }

        if (!\App\Libraries\StudentIdentifier::isValidNisn($nisn)) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "NISN harus terdiri dari tepat 10 digit angka, tanpa huruf atau desimal.",
                "data" => null,
            ]);
        }

        if (!$this->isValidBorrowLimit($maxBorrow)) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "Maksimal Peminjaman harus berupa bilangan bulat antara 1 dan 10, tanpa desimal.",
                "data" => null,
            ]);
        }

        $uidError = $this->validateUid($uid);
        if ($uidError !== null) return $uidError;

        $data = [
            "nama" => $nama,
            "max_borrow" => (int) $maxBorrow,
            "role" => "murid",
            "uid" => $uid === "" ? null : $uid,
            "trust_score" => 0.0,
            "is_freezed" => (int) $isFreezed,
            "password" => PasswordHelper::hashPassword($nisn),
        ];

        log_message("info", "Add User - Data to insert: " . json_encode($data));

        $result = $this->createNormalizedUser($data, [
            "nisn" => $nisn,
            "class_id" => (int) $classId,
        ]);

        log_message(
            "info",
            "Add User - Supabase Response: " . json_encode($result)
        );


        return $this->response->setJSON([
            "success" => !isset($result["error"]),
            "message" => isset($result["error"])
                ? "Gagal menambahkan siswa: " .
                    ($result["message"] ?? json_encode($result["details"] ?? $result["error"]))
                : "Berhasil menambahkan siswa",
            "data" => $result,
        ]);
    }

    public function updateUser($id = null)
    {
        log_message(
            "info",
            "Update User ID: " .
                $id .
                " POST Data: " .
                json_encode($this->request->getPost())
        );

        $nama = $this->normalizeRequiredText($this->request->getPost("nama"));
        if ($nama === null) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "Nama lengkap wajib diisi dan tidak boleh hanya berisi spasi.",
                "data" => null,
            ]);
        }

        $classId = $this->request->getPost("class_id");
        $trustScore = $this->request->getPost("trust_score");
        $isFreezed = $this->request->getPost("isFreezed");
        $nisn = $this->request->getPost("nisn");
        $maxBorrow = $this->request->getPost("maxBorrow");
        $uid = $this->request->getPost("uid");
        if (!\App\Libraries\StudentIdentifier::isValidNisn($nisn)) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "NISN harus terdiri dari tepat 10 digit angka, tanpa huruf atau desimal.",
                "data" => null,
            ]);
        }

        if (!$this->isValidBorrowLimit($maxBorrow)) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "Maksimal Peminjaman harus berupa bilangan bulat antara 1 dan 10, tanpa desimal.",
                "data" => null,
            ]);
        }

        if (
            $trustScore !== null && $trustScore !== "" &&
            (!is_numeric($trustScore) || !is_finite((float) $trustScore) || $trustScore < 0 || $trustScore > 200)
        ) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "Trust Score harus berupa angka antara 0 dan 200.",
                "data" => null,
            ]);
        }

        $uidError = $this->validateUid($uid, (int) $id);
        if ($uidError !== null) return $uidError;

        $data = [
            "nama" => $nama,
            "uid" => $uid === "" ? null : $uid,
            "max_borrow" => (int) $maxBorrow,
            "trust_score" => (float) $trustScore,
            "is_freezed" => (int) $isFreezed,
            "password" => PasswordHelper::hashPassword(
                $this->request->getPost("nisn")
            ),
            "updated_at" => date("Y-m-d H:i:s"),
        ];

        $result = $this->updateNormalizedStudent((int) $id, $data, [
            "nisn" => $this->request->getPost("nisn"),
            "class_id" => (int) $classId,
        ]);

        log_message("info", "Update User Response: " . json_encode($result));

        return $this->response->setJSON([
            "success" => !isset($result["error"]),
            "message" => isset($result["error"])
                ? ($result["message"] ?? "Gagal mengubah siswa")
                : "Berhasil mengubah siswa",
            "data" => $result,
        ]);
    }

    public function deleteUser($id = null)
    {
        if (empty($id)) {
            return $this->response->setJSON([
                "success" => false,
                "message" => "ID user tidak valid",
            ]);
        }

        $result = $this->deleteNormalizedUser((int) $id);

        if (isset($result["error"])) {
            log_message("error", "Delete User Response: " . json_encode($result));
            return $this->response->setJSON([
                "success" => false,
                "message" => $result["message"] ?? "Gagal menghapus user",
                "data" => $result,
            ]);
        }


        return $this->response->setJSON([
            "success" => true,
            "message" => "User berhasil dihapus",
            "data" => $result,
        ]);
    }

    public function resetTrustScore()
    {
        $userResult = $this->supabaseRequest(
            "PATCH",
            "users?role=eq.murid",
            [
                "trust_score" => 0.0,
            ]
        );

        $transactionResult = $this->supabaseRequest(
            "PATCH",
            "transactions?is_finished_semester=eq.false",
            ["is_finished_semester" => true]
        );

        $userError = isset($userResult["error"]);
        $transactionError = isset($transactionResult["error"]);

        if ($userError || $transactionError) {
            return $this->response->setJSON([
                "success" => false,
                "message" => "Gagal mereset data. Silakan coba lagi.",
                "data" => [
                    "users" => $userResult,
                    "transactions" => $transactionResult,
                ],
            ]);
        }


        return $this->response->setJSON([
            "success" => true,
            "message" => "Berhasil mereset trust score, jumlah peminjaman, dan status semester.",
            "data" => [
                "users" => $userResult,
                "transactions" => $transactionResult,
            ],
        ]);
    }

    private function isValidNip($value): bool
    {
        return is_string($value) && preg_match('/\A[0-9]{7}\z/', $value) === 1;
    }

    public function addGuru()
    {
        log_message(
            "info",
            "Add Guru POST Data: " . json_encode($this->request->getPost())
        );

        $nama = $this->normalizeRequiredText($this->request->getPost("namaGuru"));
        if ($nama === null) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "Nama lengkap wajib diisi dan tidak boleh hanya berisi spasi.",
                "data" => null,
            ]);
        }
        $nip = $this->request->getPost("nip");
        if (!$this->isValidNip($nip)) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "NIP harus terdiri dari tepat 7 digit angka, tanpa huruf atau desimal.",
                "data" => null,
            ]);
        }

        $jabatan = $this->normalizeRequiredText($this->request->getPost("jabatan"));
        if ($jabatan === null) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "Jabatan wajib diisi dan tidak boleh hanya berisi spasi.",
                "data" => null,
            ]);
        }
        $uid = $this->request->getPost("uid");
        $classId = $this->request->getPost("class_id");

        if (empty($nama) || empty($nip) || empty($jabatan) || empty($classId)) {
            return $this->response->setJSON([
                "success" => false,
                "message" =>
                    "Data tidak lengkap. Nama, NIP, Jabatan, dan Kelas wajib diisi.",
                "data" => null,
            ]);
        }


        $uidError = $this->validateUid($uid);
        if ($uidError !== null) return $uidError;

        $data = [
            "nama" => $nama,
            "role" => "guru",
            "uid" => $uid === "" ? null : $uid,
            "password" => PasswordHelper::hashPassword($nip),
        ];

        $result = $this->createNormalizedUser($data, null, [
            "nip" => $nip,
            "jabatan" => $jabatan,
            "class_id" => (int) $classId,
        ]);

        log_message("info", "Add Guru Response: " . json_encode($result));

        return $this->response->setJSON([
            "success" => !isset($result["error"]),
            "message" => isset($result["error"])
                ? ($result["message"] ?? "Gagal menambahkan guru")
                : "Berhasil menambahkan guru",
            "data" => $result,
        ]);
    }

    public function updateGuru($id = null)
    {
        log_message(
            "info",
            "Update Guru ID: " .
                $id .
                " POST Data: " .
                json_encode($this->request->getPost())
        );

        $namaUbah = $this->normalizeRequiredText($this->request->getPost("namaGuruUbah"));
        if ($namaUbah === null) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "Nama lengkap wajib diisi dan tidak boleh hanya berisi spasi.",
                "data" => null,
            ]);
        }
        $nipUbah = $this->request->getPost("nipUbah");
        if (!$this->isValidNip($nipUbah)) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "NIP harus terdiri dari tepat 7 digit angka, tanpa huruf atau desimal.",
                "data" => null,
            ]);
        }

        $jabatanUbah = $this->normalizeRequiredText($this->request->getPost("jabatanUbah"));
        if ($jabatanUbah === null) {
            return $this->response->setStatusCode(422)->setJSON([
                "success" => false,
                "message" => "Jabatan wajib diisi dan tidak boleh hanya berisi spasi.",
                "data" => null,
            ]);
        }
        $classIdUbah = $this->request->getPost("classIdUbah");
        $uid = $this->request->getPost("uid");

        if (empty($namaUbah) || empty($nipUbah) || empty($jabatanUbah)) {
            return $this->response->setJSON([
                "success" => false,
                "message" =>
                    "Data tidak lengkap. Nama, NIP, Jabatan, dan Kelas wajib diisi.",
                "data" => null,
            ]);
        }

        if (!ctype_digit((string) $classIdUbah)) {
            return $this->response->setJSON([
                "success" => false,
                "message" => "ID Kelas harus berupa angka.",
                "data" => null,
            ]);
        }

        $uidError = $this->validateUid($uid, (int) $id);
        if ($uidError !== null) return $uidError;

        $data = [
            "nama" => $namaUbah,
            "uid" => $uid === "" ? null : $uid,
            "password" => PasswordHelper::hashPassword($nipUbah),
            "updated_at" => date("Y-m-d H:i:s"),
        ];

        $result = $this->updateNormalizedTeacher((int) $id, $data, [
            "nip" => $nipUbah,
            "jabatan" => $jabatanUbah,
            "class_id" => (int) $classIdUbah,
        ]);

        log_message("info", "Update Guru Response: " . json_encode($result));

        return $this->response->setJSON([
            "success" => !isset($result["error"]),
            "message" => isset($result["error"])
                ? ($result["message"] ?? "Gagal mengubah guru")
                : "Berhasil mengubah guru",
            "data" => $result,
        ]);
    }
}
