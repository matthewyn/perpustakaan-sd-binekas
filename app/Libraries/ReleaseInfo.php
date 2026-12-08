<?php

namespace App\Libraries;

final class ReleaseInfo
{
    public static function read(string $root, string $environment, string $supabaseUrl, string $phpVersion): ?array
    {
        try {
            $values = [];
            foreach (['release.json', 'deployment.json'] as $name) {
                $path = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
                if (!is_file($path) || filesize($path) > 16384) return null;
                $values[] = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
            }
            [$release, $deployment] = $values;
            if (!is_array($release) || !is_array($deployment)) return null;
            $commit = $release['commit'] ?? '';
            $id = $release['releaseId'] ?? '';
            $digest = $deployment['archiveSha256'] ?? '';
            if (!is_string($commit) || !preg_match('/^[a-f0-9]{40}$/D', $commit) ||
                !is_string($id) || !preg_match('/^' . $commit . '-[1-9][0-9]*-[1-9][0-9]*$/D', $id) ||
                !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest) ||
                ($release['format'] ?? null) !== 1 || ($deployment['format'] ?? null) !== 1 ||
                ($deployment['commit'] ?? null) !== $commit || ($deployment['releaseId'] ?? null) !== $id) return null;
            $host = parse_url($supabaseUrl, PHP_URL_HOST);
            if (!is_string($host) || !preg_match('/^([a-z]{20})\.supabase\.co$/D', $host, $match)) return null;
            // Only public release identity and runtime labels are exposed; no environment dump.
            return ['status' => 'ok', 'commit' => $commit, 'releaseId' => $id, 'archiveSha256' => $digest,
                'environment' => $environment, 'supabaseProjectRef' => $match[1], 'phpVersion' => $phpVersion];
        } catch (\Throwable $e) {
            return null;
        }
    }
}
