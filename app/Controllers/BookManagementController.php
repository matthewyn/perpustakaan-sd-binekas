<?php

namespace App\Controllers;

use CodeIgniter\Controller;
use App\Traits\BookTrait;

ini_set("max_execution_time", 1000);
ini_set("memory_limit", "512M");

class BookManagementController extends Controller
{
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
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // Even an ambiguous transport failure may have committed a write.
        \App\Libraries\ClassLoanData::invalidateWrite($this->cache, $method, $endpoint);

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

    private function managementData(): \App\Libraries\BookManagementData
    {
        return new \App\Libraries\BookManagementData($this->cache,
            fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params));
    }

    private function managementBooks(): array
    {
        return $this->normalizeBookRows($this->managementData()->books());
    }

    public function index()
    {
        $books = $this->managementBooks();

        return view("management_buku", [
            "books" => $books,
        ]);
    }

    // --- EXPORT TO CSV ---
    public function exportCsv()
    {
        // Fetch ALL books using pagination loop
        $books = $this->managementBooks();

        if (empty($books)) {
            return $this->response
                ->setStatusCode(500)
                ->setBody("Gagal mengambil data buku");
        }

        $filename = "books_export_" . date("Ymd_His") . ".csv";
        $fields = [
            "id",
            "code",
            "title",
            "author",
            "publisher",
            "year",
            "genre",
            "illustrator",
            "series",
            "isbn",
            "ddc_number",
            "quantity",
            "notes",
            "image",
            "synopsis",
            "available",
            "is_one_day_book",
            "shelf_position",
        ];

        // Set headers for download
        header("Content-Type: text/csv; charset=utf-8");
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header("Pragma: no-cache");
        header("Expires: 0");

        // Open output stream
        $output = fopen("php://output", "w");

        // Add BOM for UTF-8
        fprintf($output, chr(0xef) . chr(0xbb) . chr(0xbf));

        // Write header
        fputcsv($output, $fields);

        // Write data
        foreach ($books as $book) {
            $row = [];
            foreach ($fields as $field) {
                $value = $book[$field] ?? "";

                // Handle array fields from compatibility views.
                if (is_array($value)) {
                    $value = json_encode($value);
                }

                // Handle boolean fields
                if (is_bool($value)) {
                    $value = $value ? "true" : "false";
                }

                $row[] = $value;
            }
            fputcsv($output, $row);
        }

        fclose($output);
        exit();
    }

    private function isValidDdcNumber($value): bool
    {
        return is_string($value) && ($value === '' || preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $value) === 1);
    }

    private function isPositiveInteger($value): bool
    {
        return (is_string($value) || is_int($value))
            && preg_match('/\A[0-9]+\z/', (string) $value) === 1
            && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false;
    }

    private function isValidImageLink($value): bool
    {
        return is_string($value) && ($value === '' || str_starts_with($value, 'https://'));
    }

    public function edit($id)
    {
        try {
            $json = $this->request->getJSON(true);
            if (!filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                return $this->response->setStatusCode(400)->setJSON(['success' => false, 'message' => 'ID buku tidak valid']);
            }
            if (!is_array($json) || $json === []) {
                return $this->response->setStatusCode(400)->setJSON([
                    "success" => false,
                    "message" => "No data received",
                ]);
            }

            $json['code'] = \App\Libraries\BookCodeValidator::normalize($json['code'] ?? null);
            if ($json['code'] === null) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false, 'message' => 'Kode wajib diisi dan tidak boleh hanya berisi spasi.',
                ]);
            }

            foreach (['title' => 'Judul', 'author' => 'Penulis'] as $field => $label) {
                $value = $json[$field] ?? null;
                $json[$field] = is_string($value)
                    ? preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value)
                    : null;
                if ($json[$field] === null || $json[$field] === '') {
                    return $this->response->setStatusCode(422)->setJSON([
                        'success' => false,
                        'message' => $label . ' wajib diisi dan tidak boleh hanya berisi spasi.',
                    ]);
                }
            }

            if (empty($json["genre"])) {
                return $this->response->setStatusCode(400)->setJSON([
                    "success" => false,
                    "message" =>
                        "Genre harus diisi",
                ]);
            }

            if (!$this->isPositiveInteger($json['quantity'] ?? null)) {
                return $this->response->setStatusCode(422)->setJSON([
                    "success" => false,
                    "message" => "Quantity harus berupa bilangan bulat minimal 1, tanpa desimal.",
                ]);
            }

            if (array_key_exists('ddcNumber', $json)) {
                if (is_string($json['ddcNumber'])) $json['ddcNumber'] = trim($json['ddcNumber']);
                if (!$this->isValidDdcNumber($json['ddcNumber'])) {
                    return $this->response->setStatusCode(422)->setJSON([
                        'success' => false,
                        'message' => 'DDC Number hanya boleh berisi angka dengan titik desimal opsional (contoh: 398.2), tanpa huruf.',
                    ]);
                }
            }

            $year = $json['year'] ?? date('Y');
            if (!$this->isPositiveInteger($year)) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Tahun harus berupa bilangan bulat lebih dari 0, tanpa huruf atau desimal.',
                ]);
            }

            if (array_key_exists('image', $json)) {
                if (is_string($json['image'])) $json['image'] = trim($json['image']);
                if (!$this->isValidImageLink($json['image'])) {
                    return $this->response->setStatusCode(422)->setJSON([
                        'success' => false, 'message' => 'URL gambar harus diawali dengan https:// atau dikosongkan.',
                    ]);
                }
            }

            $uidError = \App\Libraries\BookUidValidator::validate($json['uid'] ?? null, (int) $id,
                fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params));
            if ($uidError !== null) {
                return $this->response->setStatusCode($uidError['status'])->setJSON([
                    'success' => false, 'message' => $uidError['message'],
                ]);
            }
            $json['uid'] = \App\Libraries\BookUidValidator::normalize($json['uid']);

            $codeError = \App\Libraries\BookCodeValidator::validate($json['code'], (int) $id,
                fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params));
            if ($codeError !== null) {
                return $this->response->setStatusCode($codeError['status'])->setJSON([
                    'success' => false, 'message' => $codeError['message'],
                ]);
            }

            $books = $this->supabaseRequest("GET", "books_view", null, [
                "id" => "eq." . $id,
                "is_test_data" => "eq.false",
                "select" => "id,image,notes,ddc_number,shelf_position,is_in_class",
                "limit" => 1,
            ]);

            if (isset($books["error"]) || empty($books)) {
                return $this->response->setStatusCode(404)->setJSON([
                    "success" => false,
                    "message" => "Buku tidak ditemukan",
                ]);
            }

            $book = $books[0];
            $imageName = isset($json['image']) && is_string($json['image']) ? trim($json['image']) : ($book['image'] ?? '');

            $updateData = [
                "ddc_number" => $json['ddcNumber'] ?? $book['ddc_number'] ?? '',
                "shelf_position" => $json['shelf_position'] ?? $book['shelf_position'] ?? '',
                "is_in_class" => $book['is_in_class'] ?? false,
                "quantity" => (int) $json["quantity"],
                "code" => $json["code"],
                "title" => $json["title"],
                "author" => $json["author"],
                "publisher" => $json["publisher"] ?? "",
                "year" => (int) $year,
                "genre" => $json["genre"],
                "illustrator" => $json["illustrator"] ?? "",
                "series" => $json["series"] ?? "",
                "notes" => $json["notes"] ?? $book["notes"] ?? "",
                "synopsis" => $json["synopsis"] ?? "",
                "is_one_day_book" => (bool) ($json["is_one_day_book"] ?? false),
                "image" => $imageName,
                "isbn" => $json["isbn"] ?? "",
            ];

            $updateData['uid'] = $json['uid'];

            $result = $this->updateNormalizedBook((int) $id, $updateData);

            if (isset($result["error"])) {
                log_message(
                    "error",
                    "Failed to update book: " . print_r($result, true)
                );
                $conflict = \App\Libraries\BookDatabaseError::conflict($result);
                return $this->response->setStatusCode($conflict !== null ? 409 : 502)->setJSON([
                    "success" => false,
                    "message" => \App\Libraries\BookDatabaseError::message($result),
                ]);
            }

            
            return $this->response->setJSON([
                "success" => true,
                "message" => "Buku berhasil diupdate",
                "data" => $result,
            ]);
        } catch (\Exception $e) {
            log_message("error", "Exception in edit: " . $e->getMessage());
            return $this->response->setStatusCode(500)->setJSON([
                "success" => false, "message" => "Terjadi kesalahan saat memperbarui buku. Silakan coba lagi.",
            ]);
        }
    }

    public function delete()
    {
        try {
            $code = $this->request->getGetPost("code");

            if (empty($code)) {
                return redirect()
                    ->to("/management-buku")
                    ->with("error", "Kode buku tidak valid");
            }

            // cari buku by code
            $books = $this->supabaseRequest("GET", "books", null, [
                "code" => "eq." . trim($code),
                "limit" => 1,
            ]);

            if (isset($books["error"]) || empty($books)) {
                log_message("error", "Book not found for delete: " . $code);
                return redirect()
                    ->to("/management-buku")
                    ->with("error", "Buku tidak ditemukan");
            }

            $bookId = $books[0]["id"];

            $result = $this->deleteNormalizedBook((int) $bookId);

            if (isset($result["error"])) {
                log_message(
                    "error",
                    "Failed to delete book: " . print_r($result, true)
                );
                return redirect()
                    ->to("/management-buku")
                    ->with("error", $result["message"] ?? "Gagal menghapus buku");
            }


            return redirect()
                ->to("/management-buku")
                ->with("message", "Buku berhasil dihapus");
        } catch (\Exception $e) {
            log_message("error", "Exception in delete: " . $e->getMessage());
            return redirect()
                ->to("/management-buku")
                ->with("error", "Terjadi kesalahan: " . $e->getMessage());
        }
    }

    public function importJson()
    {
        try {
            $file = $this->request->getFile("json_file");
            if (!$file || !$file->isValid()) {
                return redirect()
                    ->to("/management-buku")
                    ->with("error", "File JSON tidak valid");
            }

            $jsonContent = file_get_contents($file->getTempName());
            $booksData = json_decode($jsonContent, true);

            if (!is_array($booksData)) {
                return redirect()
                    ->to("/management-buku")
                    ->with(
                        "error",
                        "Format JSON tidak valid. Harus berupa array."
                    );
            }

            if (json_last_error() !== JSON_ERROR_NONE) {
                return redirect()
                    ->to("/management-buku")
                    ->with("error", "JSON Error: " . json_last_error_msg());
            }

            $successCount = 0;
            $errorCount = 0;
            $errors = [];

            $batchSize = 10;
            $batches = array_chunk($booksData, $batchSize);

            foreach ($batches as $batchIndex => $batch) {
                foreach ($batch as $index => $book) {
                    try {
                        // Validate required fields
                        if (empty($book["code"]) || empty($book["title"])) {
                            $errorCount++;
                            $errors[] =
                                "Row " .
                                ($batchIndex * $batchSize + $index + 1) .
                                ": Missing required fields (code or title)";
                            continue;
                        }

                        $data = [
                            "uid" => $book["uid"] ?? [],
                            "quantity" => max(
                                1,
                                (int) ($book["quantity"] ?? 1)
                            ),
                            "code" => trim($book["code"]),
                            "genre" => $book["genre"] ?? "",
                            "title" => trim($book["title"]),
                            "author" => $book["author"] ?? "",
                            "illustrator" => $book["illustrator"] ?? "",
                            "publisher" => $book["publisher"] ?? "",
                            "series" => $book["series"] ?? "",
                            "isbn" => $book["isbn"] ?? "",
                            "ddc_number" =>
                                $book["ddc_number"] ??
                                ($book["ddcNumber"] ?? ""),
                            "image" => $book["image"] ?? "",
                            "notes" => $book["notes"] ?? "",
                            "shelf_position" =>
                                $book["shelfPosition"] ??
                                ($book["shelf_position"] ?? ""),
                            "synopsis" => $book["synopsis"] ?? "",
                            "is_in_class" => isset($book["isInClass"])
                                ? (bool) $book["isInClass"]
                                : (isset($book["is_in_class"])
                                    ? (bool) $book["is_in_class"]
                                    : false),
                            "year" => (int) ($book["year"] ?? date("Y")),
                            "is_one_day_book" => isset($book["isOneDayBook"])
                                ? (bool) $book["isOneDayBook"]
                                : (isset($book["is_one_day_book"])
                                    ? (bool) $book["is_one_day_book"]
                                    : false),
                        ];

                        $result = $this->createNormalizedBook($data);

                        if (isset($result["error"])) {
                            $errorCount++;
                            $errors[] =
                                "Row " .
                                ($batchIndex * $batchSize + $index + 1) .
                                " (Code: {$book["code"]}): " .
                                ($result["response"] ?? "Unknown error");
                            log_message(
                                "error",
                                "Failed to import book: " .
                                    print_r($result, true)
                            );
                        } else {
                            $successCount++;
                        }

                        // delay request (menghindari rate limit)
                        usleep(100000);
                    } catch (\Exception $e) {
                        $errorCount++;
                        $errors[] =
                            "Row " . ($batchIndex * $batchSize + $index + 1) . ": " . $e->getMessage();
                        log_message(
                            "error",
                            "Exception importing book: " . $e->getMessage()
                        );
                    }
                }

                // delay
                if ($batchIndex < count($batches) - 1) {
                    sleep(1);
                }
            }

            $message = "Import selesai. Berhasil: $successCount, Gagal: $errorCount";
            if (!empty($errors) && $errorCount <= 10) {
                $message .=
                    "\n\nError details:\n" .
                    implode("\n", array_slice($errors, 0, 10));
            }

            if ($errorCount > 0) {
                log_message(
                    "error",
                    "Import errors: " . print_r($errors, true)
                );
            }

            return redirect()
                ->to("/management-buku")
                ->with("message", $message);
        } catch (\Exception $e) {
            log_message(
                "error",
                "Exception in importJson: " . $e->getMessage()
            );
            return redirect()
                ->to("/management-buku")
                ->with("error", "Terjadi kesalahan: " . $e->getMessage());
        }
    }

    /**
     * Get book borrowers and availability information
     * Called from management_buku.php to show detailed book info with current borrowers
     */
    public function getBookBorrowers()
    {
        $id = filter_var($this->request->getGetPost('book_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id) return $this->response->setStatusCode(400)->setJSON(['error' => 'book_id tidak valid']);
        try {
            return $this->response->setJSON($this->managementData()->borrowers($id));
        } catch (\OutOfBoundsException $e) {
            return $this->response->setStatusCode(404)->setJSON(['error' => $e->getMessage()]);
        } catch (\Exception $e) {
            log_message('error', 'Book borrowers: ' . $e->getMessage());
            return $this->response->setStatusCode(502)->setJSON(['error' => 'Data peminjam gagal dimuat. Silakan coba lagi.']);
        }
    }
}
