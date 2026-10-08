<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authentication;

use Illuminate\Support\Facades\Http;
use RuntimeException;

final class ExternalIdentityVerifier
{
    public function verify(
        ExternalIdentityProvider $provider,
        string $idToken,
        string $expectedAudience,
    ): ExternalIdentityClaims {
        if (trim($idToken) === '' || trim($expectedAudience) === '') {
            throw new RuntimeException('External identity token and audience are required.');
        }

        // Provider-specific OIDC verification is intentionally isolated here.
        // The application must configure issuer/JWKS/audience per provider.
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

        throw new RuntimeException(
            sprintf(
                'OIDC verification for %s requires the configured verifier implementation.',
                $configuration['issuer'],
            ),
        );
    }
}