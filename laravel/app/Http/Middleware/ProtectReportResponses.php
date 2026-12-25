<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Apply privacy headers to every report response, including early denials. */
final class ProtectReportResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->is('api/relatorios/*')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }
        return $response;
    }
}
