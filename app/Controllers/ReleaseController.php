<?php

namespace App\Controllers;

use CodeIgniter\Controller;
use App\Libraries\ReleaseInfo;

final class ReleaseController extends Controller
{
    public function show()
    {
        foreach (['intl', 'mbstring', 'curl', 'fileinfo', 'openssl'] as $extension) {
            if (!extension_loaded($extension)) return $this->response->setStatusCode(503)->setJSON(['status' => 'unavailable']);
        }
        $info = ReleaseInfo::read(ROOTPATH, (string) getenv('APP_ENV'), (string) getenv('SUPABASE_URL'),
            PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);
        $this->response->setHeader('Cache-Control', 'no-store, max-age=0');
        return $info === null
            ? $this->response->setStatusCode(503)->setJSON(['status' => 'unavailable'])
            : $this->response->setJSON($info);
    }
}
