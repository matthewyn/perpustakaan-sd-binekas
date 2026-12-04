<?php

namespace App\Libraries;

final class AutomaticLoanHistory
{
    public static function pages(array $history, array $filters): array
    {
        $result = ['success' => true];
        foreach (['borrow' => 'borrowings', 'return' => 'returns'] as $type => $key) {
            $query = $filters[$type . '_search'] ?? '';
            $query = is_string($query) ? mb_strtolower(trim($query)) : '';
            $rows = array_values(array_filter($history, static fn($row) => $row['type'] === $type &&
                ($query === '' || str_contains(mb_strtolower($row['user_name'] ?? ''), $query) || str_contains(mb_strtolower($row['book_title'] ?? ''), $query))
            ));
            $requestedPage = $filters[$type . '_page'] ?? 1;
            $page = is_scalar($requestedPage) ? max(1, (int) $requestedPage) : 1;
            $totalPages = max(1, (int) ceil(count($rows) / 25));
            $page = min($page, $totalPages);
            $result[$key] = ['transactions' => array_slice($rows, ($page - 1) * 25, 25), 'page' => $page, 'totalPages' => $totalPages, 'totalCount' => count($rows)];
        }
        return $result;
    }
}
