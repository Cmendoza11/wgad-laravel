<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Proposal;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

class Audit
{
    public static function log(string $action, ?string $details = null, ?Proposal $proposal = null, ?int $userId = null): void
    {
        $request = request();

        AuditLog::create([
            'user_id' => $userId ?? $request->user()?->id,
            'action' => $action,
            'proposal_id' => $proposal?->id,
            'details' => $details !== null ? Str::limit($details, 4000) : null,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            // Ties the entry to the request (X-Request-Id) and to any error that request logged.
            'request_id' => Context::get('request_id'),
        ]);
    }
}
