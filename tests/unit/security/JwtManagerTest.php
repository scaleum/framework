<?php

declare(strict_types=1);

namespace Scaleum\Tests\Security\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Scaleum\Security\Services\JwtManager;
use Scaleum\Stdlib\Exceptions\EInvalidArgumentException;

final class JwtManagerTest extends TestCase
{
    public function testLeewayIsOptInAndDoesNotChangeLifetime(): void
    {
        $jwt = new JwtManager(['secret' => 'test', 'offset' => 60]);
        self::assertSame(0, $jwt->getLeeway());
        self::assertSame($jwt, $jwt->setLeeway(5));
        self::assertSame(5, $jwt->getLeeway());
        $claims = $jwt->verify($jwt->generate([]))->getAttributes();
        self::assertSame(60, $claims['exp'] - $claims['iat']);
    }

    public function testNegativeLeewayIsRejected(): void
    {
        $this->expectException(EInvalidArgumentException::class);
        new JwtManager(['leeway' => -1]);
    }

    public static function timeCases(): array
    {
        return [
            'default future' => [0, 1, 60, 'Token is not active yet'],
            'default expired' => [0, null, -1, 'Token has expired'],
            'default expiration boundary' => [0, null, 0, ''],
            'within start tolerance' => [5, 1, 60, ''],
            'start boundary' => [5, 5, 60, ''],
            'before start boundary' => [5, 6, 60, 'Token is not active yet'],
            'within expiry tolerance' => [5, null, -1, ''],
            'expiry boundary' => [5, null, -5, ''],
            'after expiry boundary' => [5, null, -6, 'Token has expired'],
        ];
    }

    #[DataProvider('timeCases')]
    public function testTimeChecks(int $leeway, ?int $start, int $expiry, string $error): void
    {
        $jwt = new JwtManager(['secret' => 'test', 'leeway' => $leeway]);
        // Repeat only if the clock ticked while building and verifying the token.
        do {
            $now = time();
            $payload = $start === null ? [] : ['nbf' => $now + $start];
            $result = $jwt->verify($jwt->generate($payload, $now + $expiry));
        } while (time() !== $now);

        self::assertSame($error, $jwt->getLastError());
        self::assertSame($error === '', $result !== null);
    }

    public function testLeewayDoesNotBypassSignatureVerification(): void
    {
        $jwt = new JwtManager(['secret' => 'test', 'leeway' => 5]);
        $token = (new JwtManager(['secret' => 'other']))->generate([]);
        self::assertNull($jwt->verify($token));
        self::assertSame('Token has invalid signature', $jwt->getLastError());
    }
}
