<?php

namespace App\Traits;

trait UserTrait
{
    private function createNormalizedUser(array $userData, ?array $studentData = null, ?array $teacherData = null)
    {
        $result = $this->supabaseRequest("POST", "users", $userData);
        if (isset($result["error"]) || empty($result[0]["id"])) {
            return $result;
        }

        $userId = (int) $result[0]["id"];
        if (($userData["role"] ?? null) === "murid" && $studentData !== null) {
            $studentData["user_id"] = $userId;
            $studentResult = $this->supabaseRequest("POST", "students", $studentData);
            if (isset($studentResult["error"])) {
                return $studentResult;
            }
        } elseif (in_array($userData["role"] ?? null, ["guru", "admin"], true) && $teacherData !== null) {
            $teacherData["user_id"] = $userId;
            $teacherResult = $this->supabaseRequest("POST", "teachers", $teacherData);
            if (isset($teacherResult["error"])) {
                return $teacherResult;
            }
        }

        return $result;
    }

    private function updateNormalizedStudent(int $userId, array $userData, array $studentData)
    {
        $result = $this->supabaseRequest("PATCH", "users?id=eq." . $userId, $userData);
        if (isset($result["error"])) {
            return $result;
        }

        $existing = $this->supabaseRequest("GET", "students", null, [
            "user_id" => "eq." . $userId,
            "select" => "user_id",
            "limit" => 1,
        ]);

        if (!is_array($existing) || isset($existing['error'])) return $existing ?? ['error' => 'User lookup failed'];
        if (!empty($existing)) {
            return $this->supabaseRequest("PATCH", "students?user_id=eq." . $userId, $studentData);
        }

        $studentData["user_id"] = $userId;
        return $this->supabaseRequest("POST", "students", $studentData);
    }

    private function updateNormalizedTeacher(int $userId, array $userData, array $teacherData)
    {
        $result = $this->supabaseRequest("PATCH", "users?id=eq." . $userId, $userData);
        if (isset($result["error"])) {
            return $result;
        }

        $existing = $this->supabaseRequest("GET", "teachers", null, [
            "user_id" => "eq." . $userId,
            "select" => "user_id",
            "limit" => 1,
        ]);

        if (!is_array($existing) || isset($existing['error'])) return $existing ?? ['error' => 'User lookup failed'];
        if (!empty($existing)) {
            return $this->supabaseRequest("PATCH", "teachers?user_id=eq." . $userId, $teacherData);
        }

        $teacherData["user_id"] = $userId;
        return $this->supabaseRequest("POST", "teachers", $teacherData);
    }

    private function deleteNormalizedUser(int $userId)
    {
        $activeTransactions = $this->supabaseRequest("GET", "transactions", null, [
            "user_id" => "eq." . $userId,
            "status" => "eq.active",
            "select" => "id",
            "limit" => 1,
        ]);

        if (isset($activeTransactions["error"])) {
            return $activeTransactions;
        }

        if (!empty($activeTransactions)) {
            return [
                "error" => "User has active transactions",
                "message" => "User masih memiliki transaksi peminjaman aktif",
            ];
        }

        $user = $this->supabaseRequest("GET", "users_view", null, [
            "id" => "eq." . $userId,
            "select" => "id,role,class_id",
            "limit" => 1,
        ]);

        if (isset($user["error"])) {
            return $user;
        }

        if (empty($user)) {
            return [
                "error" => "User not found",
                "message" => "User tidak ditemukan",
            ];
        }

        $archiveValue = "999" . time() . str_pad((string) $userId, 6, "0", STR_PAD_LEFT);
        $role = $user[0]["role"] ?? null;
        $classId = $user[0]["class_id"] ?? null;

        if ($role === "murid") {
            $studentResult = $this->supabaseRequest("PATCH", "students?user_id=eq." . $userId, [
                "nisn" => $archiveValue,
                "class_id" => null,
            ]);

            if (isset($studentResult["error"])) {
                return $studentResult;
            }
        } elseif (in_array($role, ["guru", "admin"], true)) {
            $teacherResult = $this->supabaseRequest("PATCH", "teachers?user_id=eq." . $userId, [
                "nip" => $archiveValue,
                "class_id" => null,
            ]);

            if (isset($teacherResult["error"])) {
                return $teacherResult;
            }
        }

        $result = $this->supabaseRequest("PATCH", "users?id=eq." . $userId, [
            "uid" => null,
            "is_active" => false,
            "updated_at" => date("Y-m-d H:i:s"),
        ]);

        if (!isset($result["error"]) && is_array($result)) {
            $result["archived_class_id"] = $classId;
        }

        return $result;
    }
}
