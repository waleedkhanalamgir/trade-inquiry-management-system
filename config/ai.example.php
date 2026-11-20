<?php
/**
 * AI assistant settings.
 *
 * Any provider with an OpenAI-compatible "chat completions" API works here;
 * switching provider means changing these three values only.
 *
 *   Google Gemini (free tier):  https://generativelanguage.googleapis.com/v1beta/openai
 *   Groq (free tier):           https://api.groq.com/openai/v1
 *   OpenAI (paid):              https://api.openai.com/v1
 *
 * Keep the key secret: never commit it, email it or paste it in a chat.
 * While AI_API_KEY is empty the chat button is hidden.
 *
 * Copy this file to ai.php and add your own key to enable the assistant.
 */
define('AI_API_URL', 'https://api.groq.com/openai/v1');
define('AI_API_KEY', '');
define('AI_MODEL',   'openai/gpt-oss-120b');

// Google Gemini (alternative setup).
// define('AI_API_URL', 'https://generativelanguage.googleapis.com/v1beta/openai');
// define('AI_API_KEY', 'your_gemini_api_key');
// define('AI_MODEL',   'gemini-3.8-flash');
