<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authentication;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class ExternalIdentityVerifier
{
    public function verify(
        ExternalIdentityProvider $provider,
        string $idToken,
        string $expectedAudience,
        ?string $expectedNonce = null,
    ): ExternalIdentityClaims {
        $token = trim($idToken);
        $audience = trim($expectedAudience);

        if ($token === '' || $audience === '') {
            throw new RuntimeException('External identity token and audience are required.');
        }

        $configuration = match ($provider) {
            ExternalIdentityProvider::GOOGLE => [
                'issuer' => 'https://accounts.google.com',
                'jwks_uri' => 'https://www.googleapis.com/oauth2/v3/certs',
            ],
            ExternalIdentityProvider::APPLE => [
                'issuer' => 'https://appleid.apple.com',
                'jwks_uri' => 'https://appleid.apple.com/auth/keys',
            ],
        };

        try {
            $jwks = Http::timeout(5)->get($configuration['jwks_uri'])->throw()->json();
            $claims = (array) JWT::decode($token, JWK::parseKeySet($jwks));
        } catch (Throwable $exception) {
            throw new RuntimeException('External identity token verification failed.', 0, $exception);
        }

        if (($claims['iss'] ?? null) !== $configuration['issuer']) {
            throw new RuntimeException('External identity token issuer is invalid.');
        }

        $tokenAudience = $claims['aud'] ?? null;
        $audiences = is_array($tokenAudience) ? $tokenAudience : [$tokenAudience];
        if (! in_array($audience, $audiences, true)) {
            throw new RuntimeException('External identity token audience is invalid.');
        }

        if ($expectedNonce !== null && ($claims['nonce'] ?? null) !== $expectedNonce) {
            throw new RuntimeException('External identity token nonce is invalid.');
        }

        $subject = trim((string) ($claims['sub'] ?? ''));
        if ($subject === '') {
            throw new RuntimeException('External identity token subject is missing.');
        }

        $email = isset($claims['email']) ? trim((string) $claims['email']) : null;
        $name = isset($claims['name']) ? trim((string) $claims['name']) : null;

        return new ExternalIdentityClaims(
            provider: $provider,
            subject: $subject,
            email: $email !== '' ? $email : null,
            name: $name !== '' ? $name : null,
        );
    }
}
