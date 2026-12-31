<?php

declare(strict_types=1);

namespace Webgentic\Local\Support;

/**
 * One append-only text log, written by the daemon and by the CLI.
 *
 * Two rules:
 *
 *  1. A log line states only what the code checked. A message that asserts an unverified
 *     fact will be believed later.
 *  2. Secrets are scrubbed before anything is written. A prompt or a diff that reaches the log
 *     could otherwise carry a token into a file.
 */
final class Logger
{
    /** @var list<string> Patterns replaced before anything is written. */
    private const SCRUB = [
        '/sk-ant-[A-Za-z0-9_\-]{10,}/',
        '/oat01-[A-Za-z0-9_\-]{10,}/',
        '/sk-[A-Za-z0-9]{32,}/',
        '/(password|passwd|secret|token|api[_-]?key)(["\']?\s*[:=]\s*["\']?)([^"\'\s,}]{6,})/i',
    ];

    public function __construct(
        private string $path,
        private Clock $clock
    ) {
    }

    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    public function warn(string $message, array $context = []): void
    {
        $this->write('WARN', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    /** A security-relevant event: a refused diff, a lockout, a denied path. */
    public function security(string $message, array $context = []): void
    {
        $this->write('SECURITY', $message, $context);
    }

    /** @param array<string, mixed> $context */
    private function write(string $level, string $message, array $context): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        $line = $this->clock->iso() . "\t" . $level . "\t" . self::scrub($message);

        if ($context !== []) {
            try {
                $line .= "\t" . self::scrub(Json::encode($context));
            } catch (\JsonException) {
                $line .= "\t[context not encodable]";
            }
        }

        // A refusal nobody can read is as good as none, so a line that will not go in goes to PHP's log.
        if (@file_put_contents($this->path, $line . "\n", FILE_APPEND | LOCK_EX) !== strlen($line) + 1) {
            error_log('Webgentic Local could not write ' . $this->path . ': ' . $line);

            return;
        }

        @chmod($this->path, 0640);
    }

    /** Public so the diff presenter and the CLI can reuse exactly these patterns. */
    public static function scrub(string $text): string
    {
        foreach (self::SCRUB as $pattern) {
            $replacement = str_contains($pattern, '(password') ? '$1$2[redacted]' : '[redacted]';
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return $text;
    }
}
