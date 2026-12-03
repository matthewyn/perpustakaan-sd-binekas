<?php

namespace App\Controllers;

use CodeIgniter\Controller;
use App\Traits\BookTrait;

ini_set("max_execution_time", 1000);
ini_set("memory_limit", "512M");

class BookController extends Controller
{
    use BookTrait;
    use \App\Traits\BookInputValidation;
    private $supabaseUrl;
    private $supabaseKey;
    private $perPage = 10;
    private $cache;

    public function __construct()
    {
        $this->supabaseUrl = getenv("SUPABASE_URL");
        $this->supabaseKey = getenv("SUPABASE_SERVICE_ROLE_KEY") ?: getenv("SUPABASE_API_KEY");
        $this->cache = \Config\Services::cache();

        log_message("info", "=== BookController Initialized ===");
    }

    // =========================================================================
    // Supabase HTTP helpers
    // =========================================================================

    private function supabaseRequest(
        $method,
        $endpoint,
        $data = null,
        $queryParams = [],
        $cacheKey = null,
        $cacheTTL = 24 * 60 * 60,
        bool $withCount = false,
        ?int &$totalCount = null
    ) {
        if ($cacheKey && $method === "GET") {
            $cached = $this->cache->get($cacheKey);
            if ($cached !== null) {
                log_message("info", "Cache HIT for: " . $cacheKey);
                return $cached;
            }
        }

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
            "Prefer: " . ($withCount ? "count=exact" : "return=representation"),
        ];

        log_message("info", "Supabase Request: " . $method . " " . $url);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$totalCount): int {
                if (preg_match('/^content-range:\s*(?:\d+-\d+|\*)\/(\d+)/i', $header, $matches)) {
                    $totalCount = (int) $matches[1];
                }
                return strlen($header);
            },
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TCP_KEEPALIVE => 1,
            CURLOPT_TCP_KEEPIDLE => 60,
            CURLOPT_TCP_KEEPINTVL => 30,
            CURLOPT_FORBID_REUSE => false,
            CURLOPT_FRESH_CONNECT => false,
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

        if ($error) {
            log_message("error", "Supabase CURL Error: " . $error);
            return ["error" => $error];
        }

        if ($httpCode >= 400) {
            log_message(
                "error",
                "Supabase HTTP Error " . $httpCode . ": " . $response
            );
            return [
                "error" => "HTTP Error " . $httpCode,
                "response" => $response,
            ];
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            return ["error" => "Invalid Supabase response"];
        }

        if ($cacheKey && $method === "GET" && !isset($decoded["error"])) {
            $this->cache->save($cacheKey, $decoded, $cacheTTL);
            log_message("info", "Cache SET for: " . $cacheKey);
        }

        return $decoded;
    }

    /**
     * Build Supabase query params from search/genre filters.
     * Returns params ready to pass to supabaseRequest.
     */
    private function buildBookQueryParams(
        string $search,
        array $selectedGenres,
        bool $withPagination = false,
        int $page = 1,
        array $extraParams = []
    ): array {
        $params = [
            "select" => "*",
            "order" => "created_at.desc",
            "is_test_data" => "eq.false",
        ];

        if ($withPagination) {
            $params["limit"] = $this->perPage;
            $params["offset"] = ($page - 1) * $this->perPage;
        }

        if (!empty($search)) {
            $params[
                "or"
            ] = "(title.ilike.*{$search}*,code.ilike.*{$search}*,isbn.ilike.*{$search}*,publisher.ilike.*{$search}*,series.ilike.*{$search}*)";
        }

        if (!empty($selectedGenres)) {
            $params["genres"] = "cs.{" . implode(",", array_map("trim", $selectedGenres)) . "}";
        }

        // Extra params (e.g. select override) are merged last so they can override defaults
        return array_merge($params, $extraParams);
    }

    /**
     * Fetch books and their exact count in a single Supabase request.
     *
     * @return array{books: array, totalBooks: int, totalPages: int}
     */
    private function fetchBooksPage(
        string $search,
        array $selectedGenres,
        int $page,
        array $selectParams = []
    ): array {
        $queryParams = $this->buildBookQueryParams(
            $search,
            $selectedGenres,
            true,
            $page,
            $selectParams
        );
        $cacheKey = $this->bookCacheKey('catalog', $queryParams);
        $cached = $this->cache->get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $totalBooks = null;
        $books = $this->supabaseRequest(
            "GET", "books_view", null, $queryParams, null, 0, true, $totalBooks
        );

        $cacheable = is_array($books) && !isset($books["error"]) && $totalBooks !== null;
        if (!is_array($books) || isset($books["error"])) {
            log_message(
                "error",
                "Failed to fetch books: " . print_r($books, true)
            );
            $books = [];
        }
        $books = $this->normalizeBookRows($books);

        $totalBooks ??= 0;
        $totalPages = max(1, (int) ceil($totalBooks / $this->perPage));

        $result = compact("books", "totalBooks", "totalPages");
        if ($cacheable) {
            $this->cache->save($cacheKey, $result, 60);
        }
        return $result;
    }

    // =========================================================================
    // Public actions
    // =========================================================================

    private function normalizeCatalogGenres($genres): array
    {
        $genres = is_array($genres) ? array_filter($genres, 'is_string') : [];
        $genres = array_values(array_unique(array_filter(array_map('trim', $genres), static fn($name) => $name !== '')));
        sort($genres);
        return $genres;
    }

    private function catalogFilters(): array
    {
        $search = $this->request->getGet("search");
        $genres = $this->request->getGet("genres");
        $page = $this->request->getGet("page");

        return [
            is_string($search) ? trim($search) : "",
            $this->normalizeCatalogGenres($genres),
            is_scalar($page) ? max(1, (int) $page) : 1,
        ];
    }

    public function index()
    {
        [$search, $selectedGenres, $page] = $this->catalogFilters();

        [
            "books" => $books,
            "totalBooks" => $totalBooks,
            "totalPages" => $totalPages,
        ] = $this->fetchBooksPage($search, $selectedGenres, $page, [
            "select" => "id,title,authors,genres,image,year",
        ]);

        $latestBooks = $this->supabaseRequest(
            "GET",
            "books_view",
            null,
            [
                "select" => "title,synopsis,image",
                "order" => "created_at.desc",
                "limit" => 5,
                "is_test_data" => "eq.false",
            ],
            $this->bookCacheKey('latest'),
            60
        );

        return view("homepage", [
            "booksOnPage" => $books,
            "latestBooks" => is_array($latestBooks) && !isset($latestBooks["error"]) ? $latestBooks : [],
            "genres" => $this->getAllGenres(),
            "search" => $search,
            "selectedGenres" => $selectedGenres,
            "page" => $page,
            "totalPages" => $totalPages,
            "totalBooks" => $totalBooks,
        ]);
    }

    public function filter()
    {
        [$search, $selectedGenres, $page] = $this->catalogFilters();

        [
            "books" => $books,
            "totalBooks" => $totalBooks,
            "totalPages" => $totalPages,
        ] = $this->fetchBooksPage($search, $selectedGenres, $page, [
            "select" => "id,title,authors,genres,image,year",
        ]);

        return $this->response->setJSON([
            "booksOnPage" => $books,
            "page" => $page,
            "totalPages" => $totalPages,
            "totalBooks" => $totalBooks,
            "genres" => $this->getAllGenres(),
        ]);
    }

    public function getNextKodeSekolah()
    {
        try {
            return $this->response->setJSON([
                "success" => true,
                "kode_sekolah" => $this->generateKodeSekolah(),
            ]);
        } catch (\Exception $e) {
            return $this->response->setJSON([
                "success" => false,
                "message" => "Error: " . $e->getMessage(),
            ]);
        }
    }

    public function add()
    {
        try {
            $json = $this->request->getJSON(true);

            if (!is_array($json) || $json === []) {
                return $this->response->setJSON([
                    "success" => false,
                    "message" => "No data received",
                ]);
            }

            foreach (['judul' => 'Judul', 'pengarang' => 'Penulis', 'kode_sekolah' => 'Kode', 'kategori' => 'Kategori'] as $field => $label) {
                $json[$field] = $this->normalizeRequiredBookText($json[$field] ?? null);
                if ($json[$field] === null) {
                    return $this->response->setStatusCode(422)->setJSON([
                        'success' => false, 'message' => $label . ' wajib diisi dan tidak boleh hanya berisi spasi.',
                    ]);
                }
            }
            foreach (['illustrator', 'publisher', 'series', 'isbn', 'ddcNumber', 'gambar', 'sinopsis'] as $field) {
                if (isset($json[$field]) && !is_string($json[$field])) {
                    return $this->response->setStatusCode(422)->setJSON([
                        'success' => false, 'message' => 'Field tidak valid: ' . $field,
                    ]);
                }
            }
            if (!$this->isPositiveInteger($json['quantity'] ?? null)) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false, 'message' => 'Quantity harus berupa bilangan bulat minimal 1, tanpa desimal.',
                ]);
            }
            $json['ddcNumber'] = trim($json['ddcNumber'] ?? '');
            if (!$this->isValidDdcNumber($json['ddcNumber'])) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false, 'message' => 'DDC Number hanya boleh berisi angka dengan titik desimal opsional (contoh: 398.2), tanpa huruf.',
                ]);
            }
            $json['gambar'] = trim($json['gambar'] ?? '');
            if (!$this->isValidImageLink($json['gambar'])) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false, 'message' => 'URL gambar harus diawali dengan https:// atau dikosongkan.',
                ]);
            }
            $uid = $json['rfid_uid'] ?? null;
            if (!is_string($uid) || preg_match('/\A[0-9]{10}\z/', trim($uid)) !== 1) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false, 'message' => 'UID buku wajib terdiri dari tepat 10 digit angka, tanpa huruf atau desimal.',
                ]);
            }
            $json['rfid_uid'] = trim($uid);
            $request = fn($method, $table, $data, $params) => $this->supabaseRequest($method, $table, $data, $params);
            $error = \App\Libraries\BookUidValidator::validate([$json['rfid_uid']], null, $request)
                ?? \App\Libraries\BookCodeValidator::validate($json['kode_sekolah'], null, $request);
            if ($error !== null) {
                return $this->response->setStatusCode($error['status'])->setJSON([
                    'success' => false, 'message' => $error['message'],
                ]);
            }

            $bookData = [
                "_retry_school_code" => true,
                "uid" => $json["rfid_uid"] ?? "",
                "code" => $json["kode_sekolah"] ?? "",
                "title" => $json["judul"] ?? "",
                "author" => $json["pengarang"] ?? "",
                "illustrator" => $json["illustrator"] ?? "",
                "publisher" => $json["publisher"] ?? "",
                "series" => $json["series"] ?? "",
                "genre" => $json["kategori"] ?? "",
                "isbn" => $json["isbn"] ?? "",
                "ddc_number" => $json["ddcNumber"] ?? "",
                "image" => $json["gambar"] ?? "",
                "quantity" => (int) ($json["quantity"] ?? 1),
                "synopsis" => $json["sinopsis"] ?? "",
                "year" => (int) date("Y"),
            ];

            $result = $this->createNormalizedBook($bookData);

            if (isset($result["error"])) {
                $conflict = \App\Libraries\BookDatabaseError::conflict($result);
                return $this->response->setStatusCode($conflict !== null ? 409 : 502)->setJSON([
                    "success" => false,
                    "message" => \App\Libraries\BookDatabaseError::message($result),
                    "conflict" => $conflict,
                ]);
            }


            return $this->response->setJSON([
                "success" => true,
                "message" => "Buku berhasil ditambahkan",
                "data" => $result,
            ]);
        } catch (\Exception $e) {
            log_message("error", "Error adding book: " . $e->getMessage());
            return $this->response->setJSON([
                "success" => false,
                "message" => "Terjadi kesalahan: " . $e->getMessage(),
            ]);
        }
    }

    public function detail()
    {
        $title = $this->request->getGet("title");

        $books = $this->supabaseRequest("GET", "books_view", null, [
            "title" => "eq." . $title,
            "is_test_data" => "eq.false",
            "limit" => 1,
        ]);

        if (isset($books["error"]) || empty($books)) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound(
                "Book not found"
            );
        }

        $book = $this->normalizeBookRow($books[0]);
        $bookId = $book["id"];

        $activeBorrowers = $this->supabaseRequest("GET", "transactions", null, [
            "book_id" => "eq." . $bookId,
            "status" => "eq.active",
            "type" => "eq.borrow",
            "order" => "created_at.desc",
        ]);

        $borrowersWithDetails = [];
        if (!isset($activeBorrowers["error"]) && !empty($activeBorrowers)) {
            foreach ($activeBorrowers as $tx) {
                $userResult = $this->supabaseRequest("GET", "users_view", null, [
                    "id" => "eq." . $tx["user_id"],
                    "limit" => 1,
                ]);

                if (!isset($userResult["error"]) && !empty($userResult)) {
                    $borrowersWithDetails[] = [
                        "transaction" => $tx,
                        "user" => $userResult[0],
                    ];
                }
            }
        }

        return view("detail_buku", [
            "book" => $book,
            "borrowers" => $borrowersWithDetails,
        ]);
    }

    public function searchBooks()
    {
        $search = trim($this->request->getGet("search") ?? "");
        $limit = min(100, max(1, (int) ($this->request->getGet("limit") ?? 20)));

        if ($search === "") {
            return $this->response->setJSON([
                "success" => false,
                "books" => [],
            ]);
        }

        $queryParams = [
            "select" => "id,title",
            "title" => "ilike.*{$search}*",
            "is_test_data" => "eq.false",
            "order" => "title.asc",
            "limit" => $limit,
        ];

        $books = $this->supabaseRequest(
            "GET", "books_view", null, $queryParams,
            $this->bookCacheKey('autocomplete', $queryParams), 60
        );

        if (is_array($books) && !isset($books["error"])) {
            return $this->response->setJSON([
                "success" => true,
                "books" => $books,
            ]);
        }

        return $this->response->setJSON([
            "success" => false,
            "books" => [],
            "error" => "Search failed",
        ]);
    }

    // =========================================================================
    // Private helpers
    // =========================================================================

    private function generateKodeSekolah(): string
    {
        return \App\Libraries\SchoolCodeGenerator::generate(
            fn(array $params) => $this->supabaseRequest('GET', 'books', null, $params)
        );
    }

}
