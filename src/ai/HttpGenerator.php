<?php

namespace wedevstudios\quickseo\ai;

use Craft;
use craft\helpers\App;
use craft\helpers\Json;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;
use wedevstudios\quickseo\errors\AiException;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicHosts;
use wedevstudios\quickseo\models\Settings;

/**
 * Asks an AI service directly, with the site's own key. Craft 5 has no AI services of its own.
 *
 * Which models there are changes all the time, so the plugin has no list of them: it asks the service.
 */
final class HttpGenerator implements Generator
{
    public const OPENAI = 'openai';
    public const ANTHROPIC = 'anthropic';
    public const GEMINI = 'gemini';
    public const MISTRAL = 'mistral';

    /** Any other service that understands OpenAI's older API, at an address of the site's choice. */
    public const COMPATIBLE = 'compatible';

    public const PROVIDERS = [self::OPENAI, self::ANTHROPIC, self::GEMINI, self::MISTRAL, self::COMPATIBLE];

    private const ADDRESSES = [
        self::OPENAI => 'https://api.openai.com/v1',
        self::ANTHROPIC => 'https://api.anthropic.com/v1',
        self::GEMINI => 'https://generativelanguage.googleapis.com/v1beta',
        self::MISTRAL => 'https://api.mistral.ai/v1',
    ];
    private const ANTHROPIC_VERSION = '2026-10-21';

    /** Bytes of an answer that are read. */
    private const MAX_BYTES = 2_000_000;
    private const MAX_MODELS = 500;

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * @return array<string, string>
     */
    public static function names(): array
    {
        return [
            self::OPENAI => 'OpenAI',
            self::ANTHROPIC => 'Anthropic',
            self::GEMINI => 'Google Gemini',
            self::MISTRAL => 'Mistral',
            self::COMPATIBLE => Craft::t('quick-seo', 'Another service with an OpenAI-compatible API'),
        ];
    }

    public function name(): string
    {
        $provider = $this->settings->aiProvider;

        return $provider === self::COMPATIBLE ? (string)parse_url($this->settings->aiUrl, PHP_URL_HOST) : (self::names()[$provider] ?? '');
    }

    public function problem(): ?string
    {
        $isComplete = in_array($this->settings->aiProvider, self::PROVIDERS, true)
            && $this->settings->aiModel !== ''
            && $this->key() !== ''
            && ($this->settings->aiProvider !== self::COMPATIBLE || $this->settings->aiUrl !== '');

        return $isComplete ? null : AiException::SETUP;
    }

    public function generate(string $instructions, string $page, array $properties): Answer
    {
        $schema = [
            'type' => 'object',
            'properties' => array_fill_keys($properties, ['type' => 'array', 'items' => ['type' => 'string']]),
            'required' => array_values($properties),
            'additionalProperties' => false,
        ];
        $model = $this->settings->aiModel;

        return match ($this->settings->aiProvider) {
            self::OPENAI => $this->askOpenAi($model, $instructions, $page, $schema),
            self::ANTHROPIC => $this->askAnthropic($model, $instructions, $page, $schema),
            self::GEMINI => $this->askGemini($model, $instructions, $page, $schema),
            self::MISTRAL, self::COMPATIBLE => $this->askChat($model, $instructions, $page, $schema),
            default => throw new AiException(AiException::SETUP),
        };
    }

    /**
     * The models the service has for this key, which also shows whether the key works.
     *
     * @return string[]
     * @throws AiException
     */
    public function models(): array
    {
        $path = match ($this->settings->aiProvider) {
            self::ANTHROPIC => 'models?limit=1000',
            self::GEMINI => 'models?pageSize=1000',
            default => 'models',
        };
        $data = $this->request('GET', $path);
        $names = [];
        foreach ((array)($data['data'] ?? $data['models'] ?? []) as $model) {
            $name = is_array($model) ? $model['id'] ?? $model['name'] ?? null : null;
            if (is_string($name) && $name !== '' && mb_strlen($name) <= 200) {
                $names[] = (string)preg_replace('#^models/#', '', $name);
            }
        }
        $names = array_slice(array_values(array_unique($names)), 0, self::MAX_MODELS);
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function askOpenAi(string $model, string $instructions, string $page, array $schema): Answer
    {
        $data = $this->request('POST', 'responses', [
            'model' => $model,
            'instructions' => $instructions,
            'input' => $page,
            'max_output_tokens' => self::MAX_TOKENS,
            // The service doesn't keep the text.
            'store' => false,
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'texts', 'schema' => $schema, 'strict' => true]],
        ]);
        $text = '';
        foreach ((array)($data['output'] ?? []) as $item) {
            foreach (($item['type'] ?? '') === 'message' ? (array)($item['content'] ?? []) : [] as $part) {
                if (($part['type'] ?? '') === 'refusal') {
                    throw new AiException(AiException::REFUSED);
                }
                $text .= ($part['type'] ?? '') === 'output_text' ? (string)($part['text'] ?? '') : '';
            }
        }

        return self::answer($text, ($data['status'] ?? '') === 'completed', $data['usage'] ?? null, 'input_tokens', 'output_tokens');
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function askAnthropic(string $model, string $instructions, string $page, array $schema): Answer
    {
        $data = $this->request('POST', 'messages', [
            'model' => $model,
            'max_tokens' => self::MAX_TOKENS,
            'system' => $instructions,
            'messages' => [['role' => 'user', 'content' => $page]],
            'output_config' => ['format' => ['type' => 'json_schema', 'schema' => $schema]],
        ]);
        $reason = $data['stop_reason'] ?? '';
        if ($reason === 'refusal') {
            throw new AiException(AiException::REFUSED);
        }
        $text = '';
        foreach ((array)($data['content'] ?? []) as $block) {
            $text .= ($block['type'] ?? '') === 'text' ? (string)($block['text'] ?? '') : '';
        }

        return self::answer($text, $reason === 'end_turn', $data['usage'] ?? null, 'input_tokens', 'output_tokens');
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function askGemini(string $model, string $instructions, string $page, array $schema): Answer
    {
        $data = $this->request('POST', 'interactions', [
            'model' => $model,
            'system_instruction' => $instructions,
            'input' => $page,
            'store' => false,
            'response_format' => ['type' => 'text', 'mime_type' => 'application/json', 'schema' => $schema],
            'generation_config' => ['max_output_tokens' => self::MAX_TOKENS],
        ]);
        $text = '';
        foreach ((array)($data['steps'] ?? []) as $step) {
            foreach (($step['type'] ?? '') === 'model_output' ? (array)($step['content'] ?? []) : [] as $part) {
                $text .= (string)($part['text'] ?? '');
            }
        }

        return self::answer($text, ($data['status'] ?? '') === 'completed', $data['usage'] ?? null, 'total_input_tokens', 'total_output_tokens');
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function askChat(string $model, string $instructions, string $page, array $schema): Answer
    {
        $data = $this->request('POST', 'chat/completions', [
            'model' => $model,
            'messages' => [['role' => 'system', 'content' => $instructions], ['role' => 'user', 'content' => $page]],
            'max_tokens' => self::MAX_TOKENS,
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'texts', 'schema' => $schema, 'strict' => true]],
        ]);
        $choice = $data['choices'][0] ?? [];
        if (!empty($choice['message']['refusal']) || ($choice['finish_reason'] ?? '') === 'content_filter') {
            throw new AiException(AiException::REFUSED);
        }
        $content = $choice['message']['content'] ?? '';
        if (is_array($content)) {
            $content = implode('', array_map(static fn(mixed $part): string => is_array($part) && ($part['type'] ?? '') === 'text' ? (string)($part['text'] ?? '') : '', $content));
        }

        return self::answer((string)$content, ($choice['finish_reason'] ?? 'stop') === 'stop', $data['usage'] ?? null, 'prompt_tokens', 'completion_tokens');
    }

    private static function answer(string $text, bool $isComplete, mixed $usage, string $input, string $output): Answer
    {
        // Some services put code marks around JSON.
        $json = (string)preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/i', '', $text);
        $texts = $isComplete ? json_decode($json, true) : null;
        $usage = is_array($usage) ? $usage : [];

        return new Answer(is_array($texts) ? $texts : [], max(0, (int)($usage[$input] ?? 0)), max(0, (int)($usage[$output] ?? 0)));
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array<string, mixed>
     * @throws AiException
     */
    private function request(string $method, string $path, ?array $json = null): array
    {
        $key = $this->key();
        $provider = $this->settings->aiProvider;
        $base = self::ADDRESSES[$provider] ?? rtrim($this->settings->aiUrl, '/');
        if ($key === '' || $base === '') {
            throw new AiException(AiException::SETUP);
        }
        $options = [];
        if ($provider === self::COMPATIBLE) {
            // Somebody typed this one, so it could lead into the server's own network.
            $addresses = str_starts_with(strtolower($base), 'https://') ? PublicHosts::resolve($base) : null;
            if ($addresses === null || $addresses === []) {
                throw new AiException(AiException::SETUP, 'The address of the AI service isn’t on the public internet.');
            }
            $host = strtolower((string)parse_url($base, PHP_URL_HOST));
            $options['curl'] = [CURLOPT_RESOLVE => ["$host:443:" . implode(',', array_map(static fn(string $ip): string => str_contains($ip, ':') ? "[$ip]" : $ip, $addresses))]];
        }
        try {
            $response = Compat::httpClient()->request($method, "$base/$path", $options + array_filter([
                RequestOptions::HEADERS => match ($provider) {
                    self::ANTHROPIC => ['x-api-key' => $key, 'anthropic-version' => self::ANTHROPIC_VERSION],
                    self::GEMINI => ['x-goog-api-key' => $key],
                    default => ['Authorization' => "Bearer $key"],
                } + ['Accept' => 'application/json'],
                RequestOptions::JSON => $json,
                RequestOptions::TIMEOUT => $json !== null ? self::TIMEOUT : 15,
                RequestOptions::CONNECT_TIMEOUT => 5,
            ]) + [RequestOptions::HTTP_ERRORS => false, RequestOptions::ALLOW_REDIRECTS => false]);
        } catch (GuzzleException $e) {
            // The message can have the address and headers, so only its kind is kept.
            Craft::warning('The AI service couldn’t be reached: ' . $e::class, 'quick-seo');
            throw new AiException(AiException::BUSY, previous: $e);
        }

        return self::read($response);
    }

    /**
     * @return array<string, mixed>
     * @throws AiException
     */
    private static function read(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        $data = Json::decodeIfJson(substr((string)$response->getBody(), 0, self::MAX_BYTES));
        $data = is_array($data) ? $data : [];
        if ($status >= 200 && $status < 300) {
            return $data;
        }
        $error = is_array($data['error'] ?? null) ? $data['error'] : [];
        $code = implode(' ', array_filter([$error['type'] ?? null, $error['code'] ?? null, $error['status'] ?? null], is_scalar(...)));
        // What services say can have parts of the key in it, so only their codes are logged.
        Craft::warning("The AI service answered with status $status ($code).", 'quick-seo');

        throw new AiException(match (true) {
            str_contains($code, 'insufficient_quota'), str_contains($code, 'billing'), $status === 402 => AiException::QUOTA,
            in_array($status, [401, 403], true), str_contains($code, 'API_KEY') => AiException::KEY,
            $status === 404, $status === 400, $status === 422 => AiException::MODEL,
            $status === 408, $status === 429, $status >= 500 => AiException::BUSY,
            default => AiException::OTHER,
        });
    }

    private function key(): string
    {
        $name = $this->settings->aiKey;
        if (!preg_match('/^\$\w+$/', $name)) {
            return '';
        }
        $key = App::parseEnv($name);

        // An environment variable that isn't there comes back as its name.
        return is_string($key) && $key !== $name ? trim($key) : '';
    }
}
