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
    | The built React app (`npm run build` in ../frontend writes it here). When it exists, Laravel serves it for
    | every non-API path, so the app and the API share one origin in production.
    */
    'spa_index' => env('WGAD_SPA_INDEX', public_path('spa/index.html')),

    /*
    | AI-assisted scoring. Two providers:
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
        'model' => env('WGAD_AI_MODEL') ?: (env('WGAD_AI_PROVIDER') === 'ollama' ? 'qwen3:4b' : 'claude-opus-5-5'),
        // Claude only: how much the model reasons before answering (low, medium, high, xhigh, max).
        'effort' => env('WGAD_AI_EFFORT', 'medium'),
        // Attempts per criterion before it is marked failed (invalid answers, timeouts, server errors).
        'max_attempts' => (int) env('WGAD_AI_MAX_ATTEMPTS', 3),
        // Seconds per request. Keep it below the worker's job timeout (queue:listen/queue:work --timeout, default 60)
        // and the queue's retry_after (DB_QUEUE_RETRY_AFTER, default 90). A timed-out request is retried.
        'timeout' => (float) env('WGAD_AI_TIMEOUT', 50),
        // Documents longer than this are rejected instead of being silently truncated.
        'max_document_chars' => (int) env('WGAD_AI_MAX_DOCUMENT_CHARS', 400000),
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
