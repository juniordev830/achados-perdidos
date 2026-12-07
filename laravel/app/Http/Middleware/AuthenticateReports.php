<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateReports
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('reports.api_token');
        if (!is_string($expected) || !preg_match('/\A[0-9a-f]{64}\z/', $expected)) {
            return response()->json(['message' => 'Relatórios indisponíveis.'], 503);
        }

        $headers = $request->headers->all('authorization');
        if (count($headers) !== 1
            || !preg_match('/\A(?i:Bearer) ([0-9a-f]{64})\z/', $headers[0], $matches)
            || !hash_equals($expected, $matches[1])) {
            return response()->json(['message' => 'Credencial de relatório inválida ou ausente.'], 401, [
                'WWW-Authenticate' => 'Bearer',
            ]);
        }

        return $next($request);
    }
}
