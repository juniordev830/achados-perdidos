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
        // A token identifies the local integration, not an external operator.
        $peer = $request->server->get('REMOTE_ADDR');
        if (!in_array($peer, ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)
            || $request->headers->has('forwarded')
            || $request->headers->has('x-forwarded-for')
            || $request->headers->has('x-real-ip')) {
            error_log('reports_access decision=denied reason=network');
            return response()->json(['message' => 'Acesso restrito ao cliente local.'], 403);
        }

        $expected = config('reports.api_token');
        if (!is_string($expected) || !preg_match('/\A[0-9a-f]{64}\z/', $expected)) {
            return response()->json(['message' => 'Relatórios indisponíveis.'], 503);
        }

        $headers = $request->headers->all('authorization');
        if (count($headers) !== 1
            || !preg_match('/\A(?i:Bearer) ([0-9a-f]{64})\z/', $headers[0], $matches)
            || !hash_equals($expected, $matches[1])) {
            error_log('reports_access decision=denied reason=credential');
            return response()->json(['message' => 'Credencial de relatório inválida ou ausente.'], 401, [
                'WWW-Authenticate' => 'Bearer',
            ]);
        }

        error_log('reports_access decision=allowed scope=report');
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        return $response;
    }
}
