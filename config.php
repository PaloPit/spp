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
        'host' => spp_env('SPP_DB_HOST', 'sql105.infinityfree.com'),
        'port' => spp_env('SPP_DB_PORT', '3306'),
        'name' => spp_env('SPP_DB_NAME', 'if0_43508888_spp'),
        'user' => spp_env('SPP_DB_USER', 'if0_43508888'),
        'pass' => spp_env('SPP_DB_PASS', 'workshop2spp'),
    ],

    // The semester students enroll into. Change it each semester (e.g. '2026/2').
    'default_semester' => '2026/1',

    // Used by the chatbot for "what time/date is it?".
    'timezone' => 'Asia/Kuala_Lumpur',

    // OPTIONAL: let the chatbot answer ANY general question with an LLM when its built-in knowledge has no answer.
    // Off while the key is empty. Only the question text is sent (never marks, names or IDs). Needs the PHP curl extension.
    //   Set the key here or in the SPP_LLM_API_KEY environment variable. Uses the Anthropic Messages API format.
    'chatbot_llm' => [
        // Supported providers: anthropic (default) or openai-compatible.
        'provider' => spp_env('SPP_LLM_PROVIDER', 'anthropic'),
        'api_key' => spp_env('SPP_LLM_API_KEY', ''),
        'model'   => spp_env('SPP_LLM_MODEL', 'claude-haiku-5-5'),
        'url'     => spp_env('SPP_LLM_URL', 'https://api.anthropic.com/v1/messages'),
    ],

    // Log users out after this many seconds without any activity.
    'session_idle_timeout' => 2 * 60 * 60,
];
