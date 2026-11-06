<?php

declare(strict_types=1);

namespace App\\Http\\Middleware;

use Closure;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use Symfony\\Component\\HttpFoundation\\Response;

final class RejectFilledHoneypot
{
    /**
     * The frontend must render this input visually hidden and leave it empty.
     * Humans never interact with it; basic bots commonly fill every input.
     */
    public const FIELD = 'website_url';

    public function handle(Request $request, Closure $next): Response
    {
        $value = $request->input(self::FIELD);

        if ($value !== null && (! is_string($value) || trim($value) !== '')) {
            // Keep the response generic so the trap is not disclosed to bots.
            return new JsonResponse(['message' => 'Request rejected.'], 422);
        }

        return $next($request);
    }
}
