<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SpaController extends Controller
{
    /**
     * Content Security Policy of the React app. Styles allow inline attributes (React style props) and the web font.
     */
    private const CONTENT_SECURITY_POLICY = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.bunny.net; "
        ."font-src 'self' https://fonts.bunny.net data:; img-src 'self' data: blob:; connect-src 'self'; frame-src 'self' blob:; "
        ."frame-ancestors 'self'; object-src 'none'; base-uri 'self'; form-action 'self'";

    /**
     * Serves the built React app for every non-API path, so the app and the API share one origin (and one session cookie)
     * in production. Without a build (development) the app runs on the Vite dev server instead.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $index = config('wgad.spa_index');

        if (! is_string($index) || ! is_file($index)) {
            $path = $request->path() === '/' ? '' : '/'.$request->path();
            $query = $request->getQueryString();

            return redirect()->away(rtrim((string) config('app.frontend_url'), '/').$path.($query ? "?{$query}" : ''));
        }

        return response((string) file_get_contents($index), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            // The file names of the scripts change with every build; the page itself must never be served stale.
            'Cache-Control' => 'no-cache, must-revalidate',
            'Content-Security-Policy' => self::CONTENT_SECURITY_POLICY,
        ]);
    }
}
