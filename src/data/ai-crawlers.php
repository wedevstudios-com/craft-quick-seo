<?php

/**
 * What AI companies call their crawlers, from their own documentation, and the assistants that send visitors.
 *
 * - `training` collects pages for training models
 * - `search` collects them for answers and search results that link to them
 * - `user` opens a page because somebody asked an assistant about it. Some of these say that they don't follow
 *   robots.txt, as a browser doesn't
 *
 * With `onlyRules`, a name is for robots.txt and no crawler visits under it.
 */
return [
    'crawlers' => [
        'GPTBot' => ['kind' => 'training', 'operator' => 'OpenAI'],
        'ClaudeBot' => ['kind' => 'training', 'operator' => 'Anthropic'],
        'Google-Extended' => ['kind' => 'training', 'operator' => 'Google', 'onlyRules' => true],
        // Google said it will read this shared signal from early 2027.
        '__usage_ai-training' => ['kind' => 'training', 'operator' => 'Google', 'onlyRules' => true],
        'Applebot-Extended' => ['kind' => 'training', 'operator' => 'Apple', 'onlyRules' => true],
        'meta-externalagent' => ['kind' => 'training', 'operator' => 'Meta'],
        'Amazonbot' => ['kind' => 'training', 'operator' => 'Amazon'],
        'MistralAI-Training' => ['kind' => 'training', 'operator' => 'Mistral AI'],
        'CCBot' => ['kind' => 'training', 'operator' => 'Common Crawl'],
        'Bytespider' => ['kind' => 'training', 'operator' => 'ByteDance'],

        'OAI-SearchBot' => ['kind' => 'search', 'operator' => 'OpenAI'],
        'Claude-SearchBot' => ['kind' => 'search', 'operator' => 'Anthropic'],
        'PerplexityBot' => ['kind' => 'search', 'operator' => 'Perplexity'],
        'meta-webindexer' => ['kind' => 'search', 'operator' => 'Meta'],
        'Amzn-SearchBot' => ['kind' => 'search', 'operator' => 'Amazon'],
        'MistralAI-Index' => ['kind' => 'search', 'operator' => 'Mistral AI'],
        'DuckAssistBot' => ['kind' => 'search', 'operator' => 'DuckDuckGo'],

        'ChatGPT-User' => ['kind' => 'user', 'operator' => 'OpenAI'],
        'Claude-User' => ['kind' => 'user', 'operator' => 'Anthropic'],
        'Perplexity-User' => ['kind' => 'user', 'operator' => 'Perplexity'],
        'Google-Agent' => ['kind' => 'user', 'operator' => 'Google'],
        'Google-GeminiNotebook' => ['kind' => 'user', 'operator' => 'Google'],
        'Google-NotebookLM' => ['kind' => 'user', 'operator' => 'Google'],
        'meta-externalfetcher' => ['kind' => 'user', 'operator' => 'Meta'],
        'Amzn-User' => ['kind' => 'user', 'operator' => 'Amazon'],
        'MistralAI-User' => ['kind' => 'user', 'operator' => 'Mistral AI'],
    ],

    // The websites that visitors come from. ChatGPT also adds its name to the links it shows.
    'assistants' => [
        'ChatGPT' => ['chatgpt.com', 'chat.openai.com'],
        'Claude' => ['claude.ai'],
        'Copilot' => ['copilot.microsoft.com', 'copilot.com', 'm365.cloud.microsoft'],
        'DeepSeek' => ['chat.deepseek.com'],
        'Duck.ai' => ['duck.ai'],
        'Gemini' => ['gemini.google.com'],
        'Grok' => ['grok.com'],
        'Le Chat' => ['chat.mistral.ai'],
        'Meta AI' => ['meta.ai'],
        'NotebookLM' => ['notebooklm.google.com'],
        'Perplexity' => ['perplexity.ai'],
        'Poe' => ['poe.com'],
        'You.com' => ['you.com'],
    ],
];
