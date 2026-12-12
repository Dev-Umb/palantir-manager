<?php

namespace App\Http\Middleware;

use App\Support\QuotationAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureExcelQuotationEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('quotation.excel_assistant.enabled') === true, 404);
        abort_unless(QuotationAccess::allows($request->user()), 403);
        $session = $request->route('session');
        abort_if($session && $session->user_id !== $request->user()->id, 404);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
