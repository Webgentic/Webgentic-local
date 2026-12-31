<?php

declare(strict_types=1);

namespace Webgentic\Local\Picture;

use RuntimeException;

/**
 * Asks OpenAI or Google for one picture, with the operator's own key.
 *
 * What is sent is the words the person typed for the picture and its shape. Nothing of the website, the
 * conversation or the person goes with them. The address is fixed here for each service, so a key can only
 * go to the service it belongs to, and redirects are not followed.
 */
final class Maker
{
    /** Each service, and the model asked when the operator names no other. */
    public const SERVICES = [
        'openai' => ['name' => 'OpenAI', 'host' => 'https://api.openai.com/v1', 'model' => 'gpt-image-2.6-flare'],
        'google' => ['name' => 'Google', 'host' => 'https://generativelanguage.googleapis.com/v1beta', 'model' => 'gemini-3-pro-image'],
    ];

    /** The three shapes a person chooses from, as each service wants to hear them. */
    public const SHAPES = [
        'wide' => ['openai' => '1536x1024', 'google' => '3:2'],
        'square' => ['openai' => '1024x1024', 'google' => '1:1'],
        'tall' => ['openai' => '1024x1536', 'google' => '2:3'],
    ];

    public const MAX_WORDS = 2000;

    /** A picture comes back as text, a third larger than it is: enough for one of 30 MB, and the words round it. */
    private const MAX_ANSWER = 42_991_616;

    private \Closure $transport;

    /** @param ?\Closure $transport (string $method, string $url, ?string $body, list<string> $headers) => array{status: int, body: string} */
    public function __construct(
        private readonly string $service,
        private readonly string $key,
        private readonly string $model,
        ?\Closure $transport = null,
        private readonly int $timeout = 180
    ) {
        if (!isset(self::SERVICES[$service])) {
            throw new RuntimeException('Pictures can be made with openai or google.');
        }

        $this->transport = $transport ?? $this->send(...);
    }

    /** Whether a model's name can be put in an address. */
    public static function isModel(string $model): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9.-]{1,80}$/D', $model) === 1;
    }

    /** A reason not to keep this key, or null. It asks the service about the model, which costs nothing. */
    public function refusesKey(): ?string
    {
        $answer = $this->call('GET', '/models/' . $this->model, null);
        $said = $this->said($answer['body']);

        return match (true) {
            $answer['status'] >= 200 && $answer['status'] < 300 => null,
            // A key that may only make images is not told about models. That is a good key.
            in_array($answer['status'], [401, 403], true) && stripos($said, 'missing scopes') !== false => null,
            $answer['status'] === 0 => $this->name() . ' did not answer. Check that this server may reach ' . (string) parse_url(self::SERVICES[$this->service]['host'], PHP_URL_HOST) . '.',
            $answer['status'] === 401, $this->badKey($answer['body']) => $this->name() . ' does not know this key.',
            $answer['status'] === 404 => $this->name() . ' has no model "' . $this->model . '" for this key. Name another with --model.',
            default => $this->name() . ' could not check the key (HTTP ' . $answer['status'] . ($said === '' ? '' : ': ' . $said) . '). Try again later.',
        };
    }

    /**
     * The picture's bytes. Whoever keeps them checks that they are a picture.
     *
     * @throws RuntimeException with a sentence for the person who asked.
     */
    public function make(string $words, string $shape): string
    {
        $size = self::SHAPES[$shape][$this->service] ?? throw new RuntimeException('Choose wide, square or tall.');
        $answer = $this->service === 'openai'
            ? $this->call('POST', '/images/generations', ['model' => $this->model, 'prompt' => $words, 'size' => $size, 'quality' => 'medium', 'output_format' => 'jpeg', 'n' => 1])
            : $this->call('POST', '/models/' . $this->model . ':generateContent', [
                'contents' => [['parts' => [['text' => $words]]]],
                'generationConfig' => ['responseModalities' => ['IMAGE'], 'imageConfig' => ['aspectRatio' => $size, 'imageSize' => '1K']],
            ]);

        if ($answer['status'] < 200 || $answer['status'] > 299) {
            throw new RuntimeException($this->why($answer['status'], $answer['body']));
        }

        $bytes = base64_decode($this->picture($answer['body']), true);

        if (!is_string($bytes) || $bytes === '') {
            throw new RuntimeException($this->name() . ' sent no picture. It may not want to draw this: say it another way.');
        }

        return $bytes;
    }

    /** @param array<mixed> $body */
    private function picture(array $body): string
    {
        if ($this->service === 'openai') {
            return is_string($body['data'][0]['b64_json'] ?? null) ? $body['data'][0]['b64_json'] : '';
        }

        $parts = $body['candidates'][0]['content']['parts'] ?? [];

        foreach (is_array($parts) ? $parts : [] as $part) {
            if (is_string($part['inlineData']['data'] ?? null)) {
                return $part['inlineData']['data'];
            }
        }

        return '';
    }

    /** @param array<mixed> $body */
    private function why(int $status, array $body): string
    {
        $said = $this->said($body);

        return match (true) {
            $status === 0 => $this->name() . ' did not answer in time. Try again.',
            $status === 401, $this->badKey($body) => $this->name() . ' does not accept the key any more. The owner can set a new one on the server: wgl images:connect ' . $this->service,
            $status === 429 => $this->name() . ' says there were too many requests, or the account has no credit left.',
            $status >= 500 => $this->name() . ' has a fault of its own at the moment. Try again later.',
            default => $this->name() . ' did not make it' . ($said === '' ? '.' : ': ' . $said),
        };
    }

    /**
     * What the service gives as the reason, on one line, never with the key in it. Taken out here, from the
     * read answer: in JSON the same key can be spelt in other ways.
     *
     * @param array<mixed> $body
     */
    private function said(array $body): string
    {
        $said = $body['error']['message'] ?? '';

        return is_string($said) ? mb_substr(trim((string) preg_replace('/[\s\p{C}]+/u', ' ', str_replace($this->key, '***', $said))), 0, 200) : '';
    }

    /**
     * Google answers 400 to a wrong key, and names the reason.
     *
     * @param array<mixed> $body
     */
    private function badKey(array $body): bool
    {
        return str_contains((string) json_encode($body['error']['details'] ?? ''), 'API_KEY_INVALID');
    }

    private function name(): string
    {
        return self::SERVICES[$this->service]['name'];
    }

    /** @param ?array<string, mixed> $data @return array{status: int, body: array<mixed>} */
    private function call(string $method, string $path, ?array $data): array
    {
        $answer = ($this->transport)(
            $method,
            self::SERVICES[$this->service]['host'] . $path,
            $data === null ? null : (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            [
                'Accept: application/json', 'User-Agent: Webgentic-Local', 'Content-Type: application/json',
                $this->service === 'openai' ? 'Authorization: Bearer ' . $this->key : 'x-goog-api-key: ' . $this->key,
            ]
        );
        $body = json_decode($answer['body'], true);

        return ['status' => $answer['status'], 'body' => is_array($body) ? $body : []];
    }

    /** @param list<string> $headers @return array{status: int, body: string} */
    private function send(string $method, string $url, ?string $body, array $headers): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => (string) $body,
            'timeout' => $this->timeout, 'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        $answer = @file_get_contents($url, false, $context, 0, self::MAX_ANSWER);
        $status = 0;

        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return ['status' => is_string($answer) ? $status : 0, 'body' => is_string($answer) ? $answer : ''];
    }
}
