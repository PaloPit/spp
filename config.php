<?php
/**
 * Database and application settings for InfinityFree Cloud Hosting.
 *
 * Enter your MySQL credentials from your InfinityFree Control Panel (MySQL Databases).
 * Note: On InfinityFree, use the MySQL hostname shown in your Control Panel (e.g. 'sql105.infinityfree.com').
 */
function spp_env(string $key, string $default): string
{
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : $v;
}

return [
    'db' => [
        'host' => spp_env('SPP_DB_HOST', 'YOUR_DB_HOST'),
        'port' => spp_env('SPP_DB_PORT', '3306'),
        'name' => spp_env('SPP_DB_NAME', 'YOUR_DB_NAME'),
        'user' => spp_env('SPP_DB_USER', 'YOUR_DB_USER'),
        'pass' => spp_env('SPP_DB_PASS', 'YOUR_DB_PASSWORD'),
    ],

    // The semester students enroll into. Change it each semester (e.g. '2026/2').
    'default_semester' => '2026/1',

    // Used by the chatbot for "what time/date is it?".
    'timezone' => 'Asia/Kuala_Lumpur',

    // OPTIONAL: let the chatbot answer ANY general question with an LLM when its built-in knowledge has no answer.
    // Off while the key is empty. Only the question and previous general-knowledge
    // turns are sent (never marks, names, IDs or student-specific answers). Needs PHP curl.
    //   Set SPP_LLM_API_KEY on the server. OpenRouter is the default OpenAI-compatible provider.
    'chatbot_llm' => [
        // Supported providers: openai-compatible (default) or anthropic.
        'provider' => spp_env('SPP_LLM_PROVIDER', 'openai-compatible'),
        'api_key'  => spp_env('SPP_LLM_API_KEY', ''),
        'model'    => spp_env('SPP_LLM_MODEL', 'openrouter/auto'),
        'url'      => spp_env('SPP_LLM_URL', 'https://openrouter.ai/api/v1/chat/completions'),
        'referer'  => spp_env('SPP_LLM_REFERER', ''),
    ],

    // Log users out after this many seconds without any activity.
    'session_idle_timeout' => 2 * 60 * 60,
];
