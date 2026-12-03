<?php

use App\Controllers\UserController;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class TrustScoreValidationTest extends TestCase
{
    private function assertValidationMessage($score, string $expectedField): void
    {
        $reflection = new ReflectionClass(UserController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $input = [
            'nama' => 'Student', 'nisn' => '0123456789', 'class_id' => '1',
            'maxBorrow' => '3', 'trust_score' => $score,
            // Stop at the next validation rule so no database writes are made.
            'uid' => 'invalid',
        ];
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getPost')->willReturnCallback(
            fn($key = null) => $key === null ? $input : ($input[$key] ?? null)
        );
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
        $response->expects($this->once())->method('setJSON')->with($this->callback(
            fn($body) => !$body['success'] && str_contains($body['message'], $expectedField)
        ))->willReturnSelf();
        $reflection->getProperty('request')->setValue($controller, $request);
        $reflection->getProperty('response')->setValue($controller, $response);
        $this->assertSame($response, $controller->updateUser(1));
    }

    public function testOutOfRangeAndInvalidScoresAreRejected(): void
    {
        foreach (['200.1', '201', '999', '-0.1', 'abc', '1e999', ['200']] as $score) {
            $this->assertValidationMessage($score, 'Trust Score');
        }
    }

    public function testScoresUpToTwoHundredPassRangeValidation(): void
    {
        foreach (['0', '100', '150.5', '199.9', '200', '200.0'] as $score) {
            $this->assertValidationMessage($score, 'UID');
        }
    }
}
