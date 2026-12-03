<?php

namespace App\Libraries;

use CodeIgniter\HTTP\Files\UploadedFile;

final class WebsiteImageValidator
{
    private const TYPES = [
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp',
    ];

    public static function validate(?UploadedFile $file): ?string
    {
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) return null;
        if (!$file->isValid() || $file->hasMoved()) return 'Unggahan gambar gagal. Silakan pilih file lagi.';
        $expected = self::TYPES[strtolower($file->getClientExtension())] ?? null;
        if ($expected === null || $file->getMimeType() !== $expected) {
            return 'Hanya file PNG, JPG/JPEG, atau WebP yang diperbolehkan.';
        }
        $image = @getimagesize($file->getTempName());
        if ($image === false || ($image['mime'] ?? null) !== $expected) {
            return 'File harus berupa gambar PNG, JPG/JPEG, atau WebP yang valid.';
        }
        return null;
    }
}
