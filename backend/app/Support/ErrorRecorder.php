<?php

namespace App\Support;

use App\Models\ErrorLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Throwable;

/**
 * Saves unhandled errors to error_logs for the administrator's Error Logs page (registered in bootstrap/app.php as
 * an exception reporter, so Laravel still writes the server log file as usual).
 *
 * What is never stored: request bodies (passwords, uploaded files), query strings (reset tokens, signatures), SQL
 * binding values, or function arguments in the stack trace. Values that look like secrets are masked in the message.
 * Recording never throws: if the database itself is the problem, the error is still in the log file.
 */
class ErrorRecorder
{
    private const TRACE_FRAMES = 25;

    /** True while an error is being saved, so an error raised by saving it cannot start a loop. */
    private static bool $recording = false;

    public function record(Throwable $e): ?ErrorLog
    {
        if (self::$recording) {
            return null;
        }
        self::$recording = true;

        try {
            return $this->save($e);
        } catch (Throwable) {
            return null;
        } finally {
            self::$recording = false;
        }
    }

    private function save(Throwable $e): ErrorLog
    {
        // A routed request is web traffic; anything else in the console is the queue worker, scheduler or a command.
        $source = request()->route() !== null || ! app()->runningInConsole() ? 'web' : 'background';
        $file = $this->relativePath($e->getFile());
        $fingerprint = sha1(implode('|', [$e::class, $file, $e->getLine(), $source]));
        $now = now();

        $context = $source === 'web' ? $this->requestContext() : [];
        $context['request_id'] = Context::get('request_id');

        // The same error happening again while it is still open counts on the existing row instead of adding one.
        $open = ErrorLog::query()->where('fingerprint', $fingerprint)->whereNull('resolved_at')->latest('id')->first();
        if ($open !== null) {
            $open->forceFill($context + ['last_seen_at' => $now, 'message' => $this->message($e)])->save();
            $open->increment('occurrences');

            return $open;
        }

        return ErrorLog::create($context + [
            'fingerprint' => $fingerprint,
            'source' => $source,
            'exception' => Str::limit($e::class, 250, ''),
            'message' => $this->message($e),
            'file' => Str::limit($file, 250, ''),
            'line' => $e->getLine(),
            'trace' => $this->trace($e),
            'first_seen_at' => $now,
            'last_seen_at' => $now,
        ]);
    }

    /**
     * @return array{method: string, url: string, route: ?string, user_id: ?int, ip_address: ?string, user_agent: string}
     */
    private function requestContext(): array
    {
        $request = request();
        $route = $request->route();

        return [
            'method' => $request->method(),
            // url() has no query string: reset tokens and signed-URL signatures stay out of the log.
            'url' => Str::limit($request->url(), 490, ''),
            'route' => $route ? Str::limit($route->getName() ?? $route->uri(), 145, '') : null,
            'user_id' => $request->user()?->getAuthIdentifier(),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
        ];
    }

    private function message(Throwable $e): string
    {
        // A database error's message lists the values bound into the query (e-mail addresses, names, hashes):
        // keep the error code and the SQL with placeholders only.
        $message = $e instanceof QueryException
            ? 'Database error (SQLSTATE '.$e->getCode().'). SQL: '.$e->getSql()
            : $e->getMessage();

        return Str::limit(self::mask($message !== '' ? $message : '(no message)'), 2000);
    }

    /**
     * Mask values that follow a secret-sounding name, e.g. "password=abc" or "api_key: abc".
     */
    public static function mask(string $text): string
    {
        $text = (string) preg_replace(
            '/\b(password|passwd|pwd|secret|token|api[_-]?key|authorization)(["\']?\s*[:=]\s*)["\']?[^\s"\'&,;]+/i',
            '$1$2[hidden]',
            $text,
        );

        return (string) preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer [hidden]', $text);
    }

    /**
     * The first frames as "#0 app/Http/...php:42 Class->method()", without arguments (they can hold passwords).
     */
    private function trace(Throwable $e): string
    {
        $lines = [];
        foreach (array_slice($e->getTrace(), 0, self::TRACE_FRAMES) as $i => $frame) {
            $where = isset($frame['file']) ? $this->relativePath($frame['file']).':'.($frame['line'] ?? '?') : '[internal]';
            $call = ($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? '').'()';
            $lines[] = "#{$i} {$where} {$call}";
        }

        $previous = $e->getPrevious();
        if ($previous !== null) {
            $lines[] = 'Caused by: '.$previous::class.' at '.$this->relativePath($previous->getFile()).':'.$previous->getLine();
        }

        return Str::limit(implode("\n", $lines), 20000);
    }

    private function relativePath(string $path): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/').'/';
        $path = str_replace('\\', '/', $path);

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }
}
