<?php

namespace App\Http\Middleware;

use App\Services\SraAuditReady\SraAuditReadyAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSraAuditReady
{
    public function __construct(private SraAuditReadyAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user, 403);
        $this->access->abortUnlessOverseer($user);

        return $next($request);
    }
}
