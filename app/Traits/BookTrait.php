<?php

namespace App\Traits;

trait BookTrait
{
    /** Versioned keys invalidate only book data, including requests already in flight. */
    private function bookCacheKey(string $scope, array $params = []): string
    {
        ksort($params);
        $version = $this->cache->get('books_cache_version') ?? 'initial';
        return 'books_' . $scope . '_' . hash('sha256', $version . json_encode($params));
    }

    private function normalizeBookQueryParams(array $queryParams): array
    {
        if (array_key_exists("is_test_data", $queryParams)) {
            if ($queryParams["is_test_data"] === null || $queryParams["is_test_data"] === "") {
                unset($queryParams["is_test_data"]);
            }
        } else {
            $queryParams["is_test_data"] = "eq.false";
        }

        return $queryParams;
    }

    private function normalizeBookRow(array $book): array
    {
        foreach (["authors" => "author", "illustrators" => "illustrator", "genres" => "genre"] as $source => $target) {
            if (isset($book[$source]) && is_array($book[$source])) {
                $book[$target] = implode(", ", array_filter($book[$source]));
            }
        }

        $book["author"] = $book["author"] ?? "";
        $book["illustrator"] = $book["illustrator"] ?? "";
        $book["genre"] = $book["genre"] ?? "";
        $book["publisher"] = $book["publisher"] ?? "";
        $book["series"] = $book["series"] ?? "";
        $book["uid"] = $book["uid"] ?? [];

        return $book;
    }

    private function normalizeBookRows(array $books): array
    {
        return array_map(fn($book) => is_array($book) ? $this->normalizeBookRow($book) : $book, $books);
    }

    /**
     * Fetch all books with pagination
     */
    private function fetchAllBooks($queryParams = [])
    {
        // Try cache first
        $cacheKey = $this->bookCacheKey('all', $this->normalizeBookQueryParams($queryParams));
        $cachedBooks = $this->cache->get($cacheKey);

        if ($cachedBooks !== null) {
            log_message('info', 'Books fetched from cache: ' . count($cachedBooks) . ' books');
            return $cachedBooks;
        }

        $allBooks = [];
        $limit = 1000;
        $offset = 0;

        log_message("info", "Starting fetchAllBooks with pagination");

        while (true) {
            $params = array_merge($this->normalizeBookQueryParams($queryParams), [
                "limit" => $limit,
                "offset" => $offset,
            ]);
            $books = $this->supabaseRequest("GET", "books_view", null, $params);

            if (isset($books["error"]) || !is_array($books)) {
                log_message(
                    "error",
                    "Error fetching books at offset " . $offset
                );
                return $allBooks; // Never cache an incomplete result.
            }

            $count = count($books);
            log_message("info", "Fetched {$count} books at offset {$offset}");

            if ($count === 0) {
                break;
            }

            $allBooks = array_merge($allBooks, $this->normalizeBookRows($books));
            $offset += $limit;

            if ($count < $limit) {
                break;
            }
        }

        $this->cache->save($cacheKey, $allBooks, 300); // Cache for five minutes

        log_message("info", "Total books fetched: " . count($allBooks));
        return $allBooks;
    }

    private function invalidateBooksCache($queryParams = []): void
    {
        // Rotate the namespace instead of clearing unrelated user/class caches.
        $this->cache->save('books_cache_version', bin2hex(random_bytes(16)), 86400);
    }

    /**
     * Get the full genre list, cached for five minutes.
     */
    private function getAllGenres(): array
    {
        $cacheKey = $this->bookCacheKey("genres");
        $genres = $this->cache->get($cacheKey);

        if (!is_array($genres)) {
            $raw = $this->supabaseRequest("GET", "genres", null, [
                "select" => "name",
                "order" => "name.asc",
            ]);

            if (!is_array($raw) || isset($raw["error"])) {
                $raw = $this->supabaseRequest("GET", "distinct_genres");
                if (!is_array($raw) || isset($raw["error"])) {
                    return is_array($genres) ? $genres : [];
                }
            }

            $freshGenres = array_values(
                array_unique(array_filter(array_column($raw, isset($raw[0]["name"]) ? "name" : "genre")))
            );
            sort($freshGenres);

            $genres = $freshGenres;
            $this->cache->save($cacheKey, $genres, 300);
        }

        return is_array($genres) ? $genres : [];
    }

    private function splitBookNames($value): array
    {
        if (is_array($value)) {
            $parts = $value;
        } else {
            $parts = preg_split('/[,;]+/', (string) $value);
        }

        return array_values(array_unique(array_filter(array_map("trim", $parts ?? []))));
    }

    private function getBookCopyUidsFromSource(array $source): array
    {
        return $this->splitBookNames($source["uid"] ?? ($source["rfid_uid"] ?? ""));
    }

    private function getOrCreateNameId(string $table, string $name): ?int
    {
        $name = trim($name);
        if ($name === "") {
            return null;
        }

        $cacheKey = 'book_name_' . hash('sha256', $table . "\0" . $name);
        $cached = $this->cache->get($cacheKey);
        if (is_int($cached)) {
            return $cached;
        }

        $existing = $this->supabaseRequest("GET", $table, null, [
            "name" => "eq." . $name,
            "select" => "id",
            "limit" => 1,
        ]);

        if (!is_array($existing) || isset($existing["error"])) {
            throw new \RuntimeException("Unable to look up " . $table);
        }
        if (!empty($existing[0]["id"])) {
            $id = (int) $existing[0]["id"];
            $this->cache->save($cacheKey, $id, 300);
            return $id;
        }

        $created = $this->supabaseRequest("POST", $table, ["name" => $name]);
        if (isset($created["error"]) || empty($created[0]["id"])) {
            throw new \RuntimeException(\App\Libraries\BookDatabaseError::message(is_array($created) ? $created : []));
        }

        $id = (int) $created[0]["id"];
        $this->cache->save($cacheKey, $id, 300);
        return $id;
    }

    private function buildBookBaseData(array $source): array
    {
        $data = [
            "code" => trim($source["code"] ?? ($source["kode_sekolah"] ?? "")),
            "title" => trim($source["title"] ?? ($source["judul"] ?? "")),
            "year" => (int) ($source["year"] ?? date("Y")),
            "isbn" => $source["isbn"] ?? "",
            "ddc_number" => $source["ddc_number"] ?? ($source["ddcNumber"] ?? ""),
            "image" => $source["image"] ?? ($source["gambar"] ?? ""),
            "synopsis" => $source["synopsis"] ?? ($source["sinopsis"] ?? ""),
            "notes" => $source["notes"] ?? "",
            "shelf_position" => $source["shelf_position"] ?? ($source["shelfPosition"] ?? ""),
            "quantity" => max(1, (int) ($source["quantity"] ?? 1), count($this->getBookCopyUidsFromSource($source))),
            "is_one_day_book" => (bool) ($source["is_one_day_book"] ?? ($source["isOneDayBook"] ?? false)),
            "is_in_class" => (bool) ($source["is_in_class"] ?? ($source["isInClass"] ?? false)),
        ];

        $publisherId = $this->getOrCreateNameId("publishers", $source["publisher"] ?? "");
        $seriesId = $this->getOrCreateNameId("book_series", $source["series"] ?? "");

        if ($publisherId !== null) {
            $data["publisher_id"] = $publisherId;
        }

        if ($seriesId !== null) {
            $data["series_id"] = $seriesId;
        }

        return $data;
    }

    private function writeBookRelations(string $method, string $endpoint, ?array $data = null): void
    {
        $result = $this->supabaseRequest($method, $endpoint, $data);
        if (!is_array($result) || isset($result['error'])) {
            throw new \RuntimeException(\App\Libraries\BookDatabaseError::message(is_array($result) ? $result : []));
        }
    }

    private function syncBookMetadata(int $bookId, array $source, bool $isNew = false): void
    {
        $people = [];
        foreach ([
            'penulis' => $source['author'] ?? ($source['pengarang'] ?? ''),
            'ilustrator' => $source['illustrator'] ?? '',
        ] as $role => $names) {
            foreach ($this->splitBookNames($names) as $name) {
                $people[] = [
                    'book_id' => $bookId,
                    'author_id' => $this->getOrCreateNameId('authors', $name),
                    'role' => $role,
                ];
            }
        }
        $genres = [];
        foreach ($this->splitBookNames($source['genre'] ?? ($source['kategori'] ?? '')) as $name) {
            $genres[] = [
                'book_id' => $bookId,
                'genre_id' => $this->getOrCreateNameId('genres', $name),
            ];
        }

        // A newly inserted book cannot have old relationships to delete.
        if (!$isNew) {
            $this->writeBookRelations('DELETE', 'book_authors?book_id=eq.' . $bookId);
            $this->writeBookRelations('DELETE', 'book_genres?book_id=eq.' . $bookId);
        }
        if ($people !== []) {
            $this->writeBookRelations('POST', 'book_authors', $people);
        }
        if ($genres !== []) {
            $this->writeBookRelations('POST', 'book_genres', $genres);
        }
    }

    private function syncBookCopies(int $bookId, array $source, bool $isNew = false)
    {
        if (!array_key_exists("uid", $source) && !array_key_exists("rfid_uid", $source)) {
            return null;
        }

        $uids = $this->getBookCopyUidsFromSource($source);
        if ($isNew) {
            if ($uids === []) {
                return null;
            }
            $result = $this->supabaseRequest('POST', 'book_copies', array_map(
                static fn($uid) => ['book_id' => $bookId, 'uid' => $uid, 'is_active' => true],
                $uids
            ));
            return is_array($result) && !isset($result['error']) ? null : ($result ?? ['error' => 'Invalid copy response']);
        }
        $existing = $this->supabaseRequest("GET", "book_copies", null, [
            "book_id" => "eq." . $bookId,
            "select" => "id,uid",
        ]);

        if (isset($existing["error"])) {
            return $existing;
        }

        $existingByUid = [];
        foreach ($existing as $copy) {
            $existingByUid[$copy["uid"]] = $copy;
        }

        foreach ($existing as $copy) {
            if (!in_array($copy["uid"], $uids, true)) {
                $result = $this->supabaseRequest("PATCH", "book_copies?id=eq." . $copy["id"], [
                    "is_active" => false,
                    "updated_at" => date("Y-m-d H:i:s"),
                ]);
                if (isset($result["error"])) {
                    return $result;
                }
            }
        }

        foreach ($uids as $uid) {
            if (isset($existingByUid[$uid])) {
                $result = $this->supabaseRequest("PATCH", "book_copies?id=eq." . $existingByUid[$uid]["id"], [
                    "is_active" => true,
                    "updated_at" => date("Y-m-d H:i:s"),
                ]);
            } else {
                $result = $this->supabaseRequest("POST", "book_copies", [
                    "book_id" => $bookId,
                    "uid" => $uid,
                    "is_active" => true,
                ]);
            }

            if (isset($result["error"])) {
                return $result;
            }
        }

        return null;
    }

    private function deleteNormalizedBook(int $bookId)
    {
        try {
            return $this->deleteNormalizedBookUncached($bookId);
        } finally {
            $this->invalidateBooksCache();
        }
    }

    private function deleteNormalizedBookUncached(int $bookId)
    {
        $activeTransactions = $this->supabaseRequest("GET", "transactions", null, [
            "book_id" => "eq." . $bookId,
            "status" => "eq.active",
            "select" => "id",
            "limit" => 1,
        ]);

        if (isset($activeTransactions["error"])) {
            return $activeTransactions;
        }

        if (!empty($activeTransactions)) {
            return [
                "error" => "Book has active transactions",
                "message" => "Buku masih memiliki transaksi peminjaman aktif",
            ];
        }

        $transactions = $this->supabaseRequest("GET", "transactions", null, [
            "book_id" => "eq." . $bookId,
            "select" => "id",
            "limit" => 1,
        ]);

        if (isset($transactions["error"])) {
            return $transactions;
        }

        if (!empty($transactions)) {
            $book = $this->supabaseRequest("GET", "books", null, [
                "id" => "eq." . $bookId,
                "select" => "code",
                "limit" => 1,
            ]);

            if (isset($book["error"])) {
                return $book;
            }

            $copyResult = $this->supabaseRequest("PATCH", "book_copies?book_id=eq." . $bookId, [
                "is_active" => false,
                "updated_at" => date("Y-m-d H:i:s"),
            ]);

            if (isset($copyResult["error"])) {
                return $copyResult;
            }

            return $this->supabaseRequest("PATCH", "books?id=eq." . $bookId, [
                "code" => "__deleted_" . $bookId . "_" . time(),
                "is_test_data" => true,
                "updated_at" => date("Y-m-d H:i:s"),
            ]);
        }

        foreach ([
            "book_copies?book_id=eq." . $bookId,
            "book_authors?book_id=eq." . $bookId,
            "book_genres?book_id=eq." . $bookId,
        ] as $endpoint) {
            $result = $this->supabaseRequest("DELETE", $endpoint);
            if (isset($result["error"])) {
                return $result;
            }
        }

        return $this->supabaseRequest("DELETE", "books?id=eq." . $bookId);
    }

    private function createNormalizedBook(array $source)
    {
        try {
            return $this->createNormalizedBookUncached($source);
        } finally {
            $this->invalidateBooksCache();
        }
    }

    private function createNormalizedBookUncached(array $source)
    {
        $baseData = $this->buildBookBaseData($source);
        for ($attempt = 0; ; $attempt++) {
            $created = $this->supabaseRequest("POST", "books", $baseData);
            $conflict = is_array($created) ? \App\Libraries\BookDatabaseError::conflict($created) : null;
            // Retry only a rejected base insert, never a partially saved book.
            if (empty($source['_retry_school_code']) || $attempt >= 2 || ($conflict['field'] ?? null) !== 'code') {
                break;
            }
            $baseData['code'] = $this->generateKodeSekolah();
        }
        if (!is_array($created) || isset($created["error"]) || empty($created[0]["id"])) {
            return is_array($created) && isset($created['error']) ? $created : ['error' => 'Invalid book creation response'];
        }

        $this->syncBookMetadata((int) $created[0]["id"], $source, true);
        $copyResult = $this->syncBookCopies((int) $created[0]["id"], $source, true);
        if (is_array($copyResult) && isset($copyResult["error"])) {
            return $copyResult;
        }
        return $created;
    }

    private function updateNormalizedBook(int $bookId, array $source)
    {
        try {
            return $this->updateNormalizedBookUncached($bookId, $source);
        } finally {
            $this->invalidateBooksCache();
        }
    }

    private function updateNormalizedBookUncached(int $bookId, array $source)
    {
        $updated = $this->supabaseRequest("PATCH", "books?id=eq." . $bookId, $this->buildBookBaseData($source));
        if (isset($updated["error"])) {
            return $updated;
        }

        $this->syncBookMetadata($bookId, $source);
        $copyResult = $this->syncBookCopies($bookId, $source);
        if (is_array($copyResult) && isset($copyResult["error"])) {
            return $copyResult;
        }
        return $updated;
    }
}
