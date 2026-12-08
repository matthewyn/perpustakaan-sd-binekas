<?php

use App\Libraries\ReleaseInfo;
use App\Filters\CacheHeaders;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class ReleaseInfoTest extends TestCase
{
    private string $directory;
    private array $release;
    private array $deployment;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/perpus-release-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        $commit = str_repeat('a', 40);
        $this->release = ['format' => 1, 'commit' => $commit, 'releaseId' => $commit . '-42-1', 'phpMinor' => '8.4'];
        $this->deployment = $this->release + ['archiveSha256' => str_repeat('b', 64), 'private' => 'must-not-be-exposed'];
        $this->writeMetadata();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') as $file) unlink($file);
        rmdir($this->directory);
    }

    private function writeMetadata(): void
    {
        file_put_contents($this->directory . '/release.json', json_encode($this->release));
        file_put_contents($this->directory . '/deployment.json', json_encode($this->deployment));
    }

    private function readInfo(string $url = 'https://cccccccccccccccccccc.supabase.co'): ?array
    {
        return ReleaseInfo::read($this->directory, 'qa', $url, '8.4');
    }

    public function testExposesOnlyPublicIdentityAndActualRuntimeLabels(): void
    {
        $info = $this->readInfo();
        $this->assertSame('ok', $info['status']);
        $this->assertSame($this->release['commit'], $info['commit']);
        $this->assertSame(str_repeat('b', 64), $info['archiveSha256']);
        $this->assertSame('qa', $info['environment']);
        $this->assertSame('8.4', $info['phpVersion']);
        $this->assertSame(str_repeat('c', 20), $info['supabaseProjectRef']);
        $this->assertCount(7, $info);
        $this->assertArrayNotHasKey('private', $info);
    }

    public function testRejectsIncoherentMissingAndMalformedMetadata(): void
    {
        foreach (['commit' => str_repeat('d', 40), 'releaseId' => '../outside',
                  'archiveSha256' => 'wrong', 'format' => 2] as $field => $value) {
            $original = $this->deployment;
            $this->deployment[$field] = $value;
            $this->writeMetadata();
            $this->assertNull($this->readInfo());
            $this->deployment = $original;
        }
        $this->writeMetadata();
        $this->assertNull($this->readInfo('https://other.example.com'));
        file_put_contents($this->directory . '/release.json', '{broken');
        $this->assertNull($this->readInfo());
        unlink($this->directory . '/release.json');
        $this->assertNull($this->readInfo());
    }

    public function testHealthProofCannotBeCachedAsOrdinaryJson(): void
    {
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getPath')->willReturn('health/release');
        $headers = [];
        $response = $this->createMock(Response::class);
        $response->method('getHeaderLine')->willReturn('application/json');
        $response->method('setHeader')->willReturnCallback(function ($name, $value) use (&$headers, $response) {
            $headers[$name] = $value;
            return $response;
        });
        (new CacheHeaders())->after($request, $response);
        $this->assertSame('no-store, max-age=0', $headers['Cache-Control']);
        $this->assertSame('no-cache', $headers['Pragma']);
        $this->assertSame('0', $headers['Expires']);
        $this->assertArrayNotHasKey('ETag', $headers);
    }
}
