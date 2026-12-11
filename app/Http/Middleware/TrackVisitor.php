<?php

namespace App\Http\Middleware;

use App\Models\Visitor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class TrackVisitor
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);

        try {
            if ($this->shouldTrack($request)) {
                Visitor::create([
                    'ip' => Str::limit((string) $request->ip(), 45, ''),
                    'url' => Str::limit($request->fullUrl(), 250, ''),
                    'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
                    'created_at' => now('Asia/Jakarta'),
                ]);
            }
        } catch (Throwable $e) {
            // Jangan sampai kegagalan pencatatan pengunjung membuat halaman error.
            report($e);
        }

        return $response;
    }

    private function shouldTrack(Request $request): bool
    {
        if (app()->runningUnitTests()) {
            return false;
        }

        if (! $request->isMethod('GET')) {
            return false;
        }

        // Hanya catat pengunjung publik, bukan aktivitas admin yang sudah login.
        if ($request->user()) {
            return false;
        }

        if ($request->is('admin/*', 'login', 'api/*', 'up', 'build/*', 'storage/*')) {
            return false;
        }

        if ($request->ajax() || $request->expectsJson()) {
            return false;
        }

        $userAgent = strtolower((string) $request->userAgent());

        if ($userAgent === '') {
            return false;
        }

        foreach (['bot', 'crawl', 'spider', 'slurp', 'bingpreview', 'facebookexternalhit', 'curl', 'wget', 'python-requests', 'headless'] as $needle) {
            if (str_contains($userAgent, $needle)) {
                return false;
            }
        }

        return true;
    }
}
