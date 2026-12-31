<?php

declare(strict_types=1);

namespace Webgentic\Local\Mcp;

use Webgentic\Local\Bridge\UserFacingException;

/**
 * The Model Context Protocol, as JSON-RPC 2.0 messages in and out.
 *
 * This class knows the protocol and nothing about the site. It answers `initialize`, `ping`,
 * `tools/list` and `tools/call`, and accepts the client's notifications. A tool call is handed
 * to the closure given to the constructor, which does the work (see Bridge\McpTools) and is
 * the only place that touches the site.
 *
 * The same object serves both transports: Streamable HTTP (POST /mcp, one message or a batch
 * per request, answered as JSON) and stdio (`wgl mcp`, one message per line).
 */
final class Server
{
    /** Protocol versions this server speaks, newest first. */
    public const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;

    /** The most messages in one batch: the daemon answers one request at a time. */
    public const BATCH_MAX = 10;

    /**
     * @param list<array<string, mixed>> $tools the tools this key may use, as tools/list shows them
     * @param \Closure(string, array<string, mixed>): string $call runs one tool and returns its
     *        answer as text; throws UserFacingException with words for the AI when it refuses
     * @param string $instructions what the AI app is told about this server when it connects
     * @param (\Closure(string, \Throwable): void)|null $onError told about a tool that failed, for the log
     */
    public function __construct(
        private array $tools,
        private \Closure $call,
        private string $version,
        private string $instructions,
        private ?\Closure $onError = null
    ) {
    }

    /**
     * Answer one message, or a batch of them.
     *
     * @param mixed $message the decoded JSON
     * @return array<mixed>|null the reply; null when nothing is owed (a notification, or a batch
     *         of notifications)
     */
    public function handle(mixed $message): ?array
    {
        if (is_array($message) && array_is_list($message)) {
            if ($message === []) {
                return self::error(null, self::INVALID_REQUEST, 'An empty batch.');
            }

            if (count($message) > self::BATCH_MAX) {
                return self::error(null, self::INVALID_REQUEST, 'A batch holds at most ' . self::BATCH_MAX . ' messages. Send the rest separately.');
            }

            $replies = array_values(array_filter(
                array_map(fn (mixed $one): ?array => $this->one($one), $message),
                static fn (?array $reply): bool => $reply !== null
            ));

            return $replies === [] ? null : $replies;
        }

        return $this->one($message);
    }

    /** @return array<string, mixed>|null */
    private function one(mixed $message): ?array
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
            return self::error(null, self::INVALID_REQUEST, 'Not a JSON-RPC 2.0 message.');
        }

        $hasId = array_key_exists('id', $message);
        $id = $message['id'] ?? null;

        if ($hasId && !is_string($id) && !is_int($id)) {
            return self::error(null, self::INVALID_REQUEST, 'The id must be a string or a number.');
        }

        // A reply from the client (to a request we never send) or a notification: nothing owed.
        if (!isset($message['method'])) {
            return null;
        }

        $method = $message['method'];

        if (!is_string($method)) {
            return $hasId ? self::error($id, self::INVALID_REQUEST, 'The method must be a string.') : null;
        }

        if (!$hasId) {
            // notifications/initialized, notifications/cancelled and the like need no answer.
            return null;
        }

        $params = $message['params'] ?? [];

        if (!is_array($params)) {
            return self::error($id, self::INVALID_PARAMS, 'The params must be an object.');
        }

        return match ($method) {
            'initialize' => self::result($id, $this->initialize($params)),
            'ping' => self::result($id, new \stdClass()),
            'tools/list' => self::result($id, ['tools' => $this->tools]),
            'tools/call' => $this->toolsCall($id, $params),
            // Asked for by some clients whatever the capabilities say: empty lists, not errors.
            'resources/list' => self::result($id, ['resources' => []]),
            'resources/templates/list' => self::result($id, ['resourceTemplates' => []]),
            'prompts/list' => self::result($id, ['prompts' => []]),
            default => self::error($id, self::METHOD_NOT_FOUND, 'Unknown method: ' . mb_substr($method, 0, 80)),
        };
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $asked = $params['protocolVersion'] ?? '';

        return [
            // The client's version when we speak it; otherwise our newest, and the client decides.
            'protocolVersion' => is_string($asked) && in_array($asked, self::VERSIONS, true) ? $asked : self::VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'webgentic-local', 'title' => 'Webgentic Local', 'version' => $this->version],
            'instructions' => $this->instructions,
        ];
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function toolsCall(string|int $id, array $params): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];

        if (!is_string($name) || !in_array($name, array_column($this->tools, 'name'), true)) {
            return self::error($id, self::INVALID_PARAMS, 'Unknown tool: ' . (is_string($name) ? mb_substr($name, 0, 80) : '(none)'));
        }

        if (!is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            return self::error($id, self::INVALID_PARAMS, 'The arguments must be an object.');
        }

        try {
            $text = ($this->call)($name, $arguments);
            $isError = false;
        } catch (UserFacingException $e) {
            // A refusal is the tool's answer, not a protocol error: the AI reads it and can adjust.
            $text = $e->getMessage();
            $isError = true;
        } catch (\Throwable $e) {
            // Never a stack trace or a server path: the reason goes to the Webgentic log.
            if ($this->onError !== null) {
                ($this->onError)($name, $e);
            }

            return self::error($id, self::INTERNAL_ERROR, 'The tool failed. The owner can find the reason in the Webgentic log.');
        }

        return self::result($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError]);
    }

    /** @return array<string, mixed> */
    private static function result(string|int $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    public static function error(string|int|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
