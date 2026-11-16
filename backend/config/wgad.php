<?php

return [

    /*
    | Maximum number of active GAD scorers. Enforced when an admin activates a scorer account.
    */
    'max_active_scorers' => (int) env('WGAD_MAX_ACTIVE_SCORERS', 3),

    /*
    | Maximum proposal upload size in kilobytes.
    */
    'max_upload_kb' => (int) env('WGAD_MAX_UPLOAD_KB', 10240),

    /*
    | HGDG budget attribution: the share of a project's budget that may be counted toward the GAD budget,
    | by total GAD score (PCW HGDG; used for the GAD Plan and Budget). The highest band whose minimum the
    | score reaches applies.
    */
    'budget_attribution' => [
        ['min' => 20, 'percent' => 100],
        ['min' => 15, 'percent' => 75],
        ['min' => 8, 'percent' => 50],
        ['min' => 4, 'percent' => 25],
        ['min' => 0, 'percent' => 0],
    ],

    /*
    | Also e-mail workflow notifications (account approved, proposal assigned, proposal returned, ...).
    | Needs a working MAIL_* configuration and a queue worker; in-app notifications are always on.
    */
    'mail_notifications' => (bool) env('WGAD_MAIL_NOTIFICATIONS', false),

    /*
    | Shared web hosting cannot keep a queue worker running. When true, the scheduler (a cron entry calling
    | `php artisan schedule:run` every minute) also works through the queue each minute: AI scoring and e-mails
    | then start within about a minute. Leave false where a real worker runs (Supervisor, `composer dev`).
    */
    'queue_via_scheduler' => (bool) env('WGAD_QUEUE_VIA_SCHEDULER', false),

    /*
    | The built React app (`npm run build` in ../frontend writes it here). When it exists, Laravel serves it for
    | every non-API path, so the app and the API share one origin in production.
    */
    'spa_index' => env('WGAD_SPA_INDEX', public_path('spa/index.html')),

    /*
    | AI-assisted scoring. Providers:
    | - "gemini": Google's Gemini API (free tier with an AI Studio key, https://aistudio.google.com/apikey). Fast: the
    |   whole checklist is scored in one request. The proposal text is sent to Google, and on the free tier Google may
    |   use it to improve its products.
    | - "groq": Groq's API (free tier with a key from https://console.groq.com/keys). Very fast, but the free tier's
    |   token-per-minute cap is too small for long proposals.
    | - "openai": any other OpenAI-compatible chat completions API (OpenRouter, a campus vLLM server, ...):
    |   set WGAD_AI_BASE_URL, WGAD_AI_API_KEY and WGAD_AI_MODEL.
    | - "claude": the Anthropic API (paid). The key lives in config/services.php (ANTHROPIC_API_KEY) and never leaves
    |   the server. The proposal text is sent to Anthropic.
    | - "ollama": an open-weight model run by Ollama (https://ollama.com) on this server or the campus network. Free,
    |   and the proposal never leaves the university, but scores are less reliable and need a capable machine.
    */
    'ai' => [
        'enabled' => (bool) env('WGAD_AI_ENABLED', true),
        'provider' => env('WGAD_AI_PROVIDER', 'claude'),
        // The model of the chosen provider: a Claude model id, or an Ollama model name (`ollama pull <name>` first).
        // An empty WGAD_AI_MODEL= line also falls back to the provider's default.
        'model' => env('WGAD_AI_MODEL') ?: match (env('WGAD_AI_PROVIDER', 'claude')) {
            'ollama' => 'qwen3:4b',
            'gemini' => 'gemini-3.5-flash-lite',
            'groq' => 'openai/gpt-oss-120b',
            'openai' => null,
            default => 'claude-opus-5-5',
        },
        // Claude only: how much the model reasons before answering (low, medium, high, xhigh, max).
        'effort' => env('WGAD_AI_EFFORT', 'medium'),
        // Attempts per criterion before it is marked failed (invalid answers, timeouts, server errors).
        'max_attempts' => (int) env('WGAD_AI_MAX_ATTEMPTS', 3),
        // Seconds per request. Keep it below the worker's job timeout (queue:listen/queue:work --timeout, default 60)
        // and the queue's retry_after (DB_QUEUE_RETRY_AFTER, default 90). A timed-out request is retried.
        'timeout' => (float) env('WGAD_AI_TIMEOUT', 50),
        // Documents longer than this are rejected instead of being silently truncated.
        'max_document_chars' => (int) env('WGAD_AI_MAX_DOCUMENT_CHARS', 400000),
        // gemini, groq and openai: the API key and the chat completions base URL (preset for gemini and groq).
        'api' => [
            'key' => env('WGAD_AI_API_KEY'),
            'url' => env('WGAD_AI_BASE_URL') ?: match (env('WGAD_AI_PROVIDER')) {
                'gemini' => 'https://generativelanguage.googleapis.com/v1beta/openai',
                'groq' => 'https://api.groq.com/openai/v1',
                default => null,
            },
            // Score every checklist item in one request instead of one request per item: about 17x fewer requests,
            // which is what keeps a free tier's per-minute and per-day limits from being hit.
            'batch' => (bool) env('WGAD_AI_BATCH', true),
        ],
        'ollama' => [
            'url' => env('WGAD_OLLAMA_URL', 'http://127.0.0.1:11434'),
            // Tokens the model reads at once (prompt + proposal + answer). Larger fits longer proposals but needs more
            // GPU memory: 8192 fits a 4B model on a 4 GB graphics card. Longer proposals are refused, not cut.
            'context' => (int) env('WGAD_OLLAMA_CONTEXT', 8192),
            // Layers to put on the GPU (99 = all). Empty lets Ollama decide, which can be cautious and leave part of
            // the model in system RAM: about 3x slower, and on an 8 GB laptop enough paging to freeze the machine.
            // If forcing it runs out of graphics memory, the scorer falls back to Ollama's choice for that request.
            'gpu_layers' => filled(env('WGAD_OLLAMA_GPU_LAYERS')) ? (int) env('WGAD_OLLAMA_GPU_LAYERS') : null,
        ],
    ],

];
