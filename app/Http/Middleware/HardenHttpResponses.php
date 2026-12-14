<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class HardenHttpResponses
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');

        if ($request->isSecure() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        if ($request->hasSession() || $this->isPrivateApiRequest($request)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        $mediaType = explode(';', $response->headers->get('Content-Type', ''), 2)[0];
        if (strtolower(trim($mediaType)) === 'text/html') {
            $this->protectHtml($response, $nonce);
        }

        return $response;
    }

    private function isPrivateApiRequest(Request $request): bool
    {
        return $request->is('api/v1/*') && (
            $request->headers->has('Authorization')
            || $request->routeIs('api.v1.auth.*', 'api.v1.chatbot.store')
            || in_array('auth:sanctum', $request->route()?->gatherMiddleware() ?? [], true)
        );
    }

    private function protectHtml(Response $response, string $nonce): void
    {
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Cache-Control', 'no-store, private');

        if (app()->isLocal() && Vite::isRunningHot()) {
            return;
        }

        $assetOrigin = $this->httpsOrigin(config('app.asset_url'));
        $imageOrigin = $this->httpsOrigin(config('filesystems.disks.public.url'));
        $assetSources = $assetOrigin === null ? "'self'" : "'self' ".$assetOrigin;
        $imageSources = $imageOrigin === null ? $assetSources : $assetSources.' '.$imageOrigin;

        $styleSources = $response->isClientError() || $response->isServerError()
            // Laravel's error templates embed their own stylesheet.
            ? $assetSources." 'unsafe-inline'"
            : $assetSources." 'nonce-{$nonce}'";

        $policy = [
            "default-src 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            "frame-ancestors 'none'",
            "form-action 'self'",
            "script-src {$assetSources} 'nonce-{$nonce}'",
            "style-src {$styleSources}",
            "style-src-attr 'unsafe-inline'",
            "img-src {$imageSources} data: blob: https://tile.openstreetmap.org",
            "font-src {$assetSources}",
        ];

        $header = config('security.csp_enforce') ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';
        $response->headers->set($header, implode('; ', $policy));
    }

    private function httpsOrigin(?string $url): ?string
    {
        $parts = parse_url($url ?? '');

        if (($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host'])) {
            return null;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return 'https://'.$parts['host'].$port;
    }
}
