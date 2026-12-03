<?php

use App\Libraries\UserUidValidator;
use App\Controllers\UserController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class UserUidValidatorTest extends TestCase
{
    public function testInvalidFormatsAreRejectedWithoutDatabaseReads(): void
    {
        foreach (['123456789', '12345678901', '12345abc90', '12345678.9', '1234567890.0', '1e12345678', ' 1234567890', [], 1234567890.0] as $uid) {
            $error = UserUidValidator::validate($uid, null, fn() => $this->fail('Invalid UID must not query database'));
            $this->assertSame(422, $error['status']);
        }
    }
    public function testEmptyAndOmittedUidSkipDatabaseChecks(): void
    {
        foreach ([null, ''] as $uid) {
            foreach ([null, 5] as $currentUserId) {
                $this->assertNull(UserUidValidator::validate($uid, $currentUserId,
                    fn() => $this->fail('Empty UID must not query the database')
                ));
            }
        }
    }

    public function testLeadingZerosAndUncachedCrossRoleLookup(): void
    {
        $calls = 0;
        $request = function ($method, $table, $body, $params) use (&$calls) {
            $calls++;
            $this->assertSame('users', $table);
            $this->assertSame('eq.0123456789', $params['uid']);
            $this->assertArrayNotHasKey('role', $params);
            return $calls === 1 ? [] : [['id' => 9]];
        };
        $this->assertNull(UserUidValidator::validate('0123456789', null, $request));
        $this->assertSame(409, UserUidValidator::validate('0123456789', null, $request)['status']);
        $this->assertSame(2, $calls);
    }
    public function testEditExcludesOnlyTheCurrentUser(): void
    {
        $this->assertNull(UserUidValidator::validate('1234567890', 5, function ($method, $table, $body, $params) {
            $this->assertSame('neq.5', $params['id']);
            return [];
        }));
        $this->assertSame(409, UserUidValidator::validate('1234567890', 5, fn() => [['id' => 6]])['status']);
    }
    public function testReadFailuresBlockSaving(): void
    {
        foreach ([null, ['error' => 'offline']] as $failure) {
            $this->assertSame(503, UserUidValidator::validate('1234567890', null, fn() => $failure)['status']);
        }
    }
    public function testAllActionsEnforceUidValidation(): void
    {
        foreach (['addUser', 'updateUser', 'addGuru', 'updateGuru'] as $action) {
            $reflection = new ReflectionClass(UserController::class);
            $controller = $reflection->newInstanceWithoutConstructor();
            $input = ['nama' => 'Name', 'namaGuru' => 'Name', 'namaGuruUbah' => 'Name', 'nisn' => '0123456789', 'nip' => '0123456', 'nipUbah' => '0123456', 'class_id' => '1', 'classIdUbah' => '1', 'jabatan' => 'Guru', 'jabatanUbah' => 'Guru', 'maxBorrow' => '3', 'uid' => 'abc1234567'];
            $request = $this->createMock(IncomingRequest::class);
            $request->method('getPost')->willReturnCallback(fn($key = null) => $key === null ? $input : ($input[$key] ?? null));
            $response = $this->createMock(Response::class);
            $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
            $response->expects($this->once())->method('setJSON')->with($this->callback(fn($body) => !$body['success'] && str_contains($body['message'], 'UID')))->willReturnSelf();
            $reflection->getProperty('request')->setValue($controller, $request);
            $reflection->getProperty('response')->setValue($controller, $response);
            $this->assertSame($response, $controller->$action());
        }
    }
}
