<?php

declare(strict_types=1);

namespace Webgentic\Local\Agent;

/**
 * Build the argv and environment for one turn (one run of the `claude` CLI).
 *
 * Kept apart from the code that runs the process so tests can check the exact argv without
 * starting anything.
 *
 * Two details to know:
 *
 *  - Several CLI options take a list (`--tools`, `--add-dir`, `--disallowedTools`,
 *    `--mcp-config`) and keep consuming words until the next option. A prompt passed as a
 *    trailing argument would be swallowed into that list and nothing would warn. So the
 *    prompt goes on stdin, and no list is left open: tools are one comma-joined word, and
 *    each folder has its own `--add-dir`.
 *  - The argv is an array handed to proc_open, so no shell parses it.
 */
final class ClaudeInvocation
{
    /**
     * Variables passed through from the daemon's environment when set. Windows needs
     * SystemRoot for any network request; the others let the CLI find a temp directory and
     * executables. None of them can carry a credential.
     *
     * @var list<string>
     */
    public const PLATFORM_ENV = [
        'SystemRoot',
        'SystemDrive',
        'COMSPEC',
        'PATHEXT',
        'TEMP',
        'TMP',
        'WINDIR',
        'NUMBER_OF_PROCESSORS',
        'PROCESSOR_ARCHITECTURE',
    ];

    /**
     * @param string      $binary    Absolute path to the claude binary, checked at install.
     * @param string|null $sessionId Resume this CLI session, or null for a fresh one.
     */
    public function __construct(
        private string $binary,
        private Sandbox $sandbox,
        private string $settingsPath,
        private string $mcpPath,
        private ?string $sessionId = null,
        private ?string $model = null
    ) {
    }

    /** @return list<string> The argv array for proc_open. Never joined into a string. */
    public function argv(): array
    {
        $argv = [
            $this->binary,
            '--print',
            '--verbose',
            '--output-format', 'stream-json',
            // Text arrives a few words at a time, so the interface can show the reply as it is
            // written. TurnRunner keeps only the text of these partial events.
            '--include-partial-messages',
            '--input-format', 'stream-json',
            '--restricted',
            '--permission-mode', $this->sandbox->permissionMode(),
            '--tools', implode(',', $this->sandbox->tools()),
            '--settings', $this->settingsPath,
            '--strict-mcp-config',
            '--mcp-config', $this->mcpPath,
        ];

        // One directory per flag: --add-dir splits on spaces, not commas.
        foreach ($this->sandbox->addDirs() as $dir) {
            $argv[] = '--add-dir';
            $argv[] = $dir;
        }

        if ($this->model !== null && $this->model !== '') {
            $argv[] = '--model';
            $argv[] = $this->model;
        }

        if ($this->sessionId !== null && $this->sessionId !== '') {
            $argv[] = '--resume';
            $argv[] = $this->sessionId;
        }

        // Last, as one word.
        $argv[] = '--disallowedTools';
        $argv[] = implode(',', $this->sandbox->disallowedTools());

        return $argv;
    }

    /**
     * The child's environment: a closed list, never the daemon's environment plus changes.
     *
     * HOME is the agent's Claude home, where `claude auth login` keeps its credential. When the
     * owner signed in from the browser instead (an option, off by default), the long-lived token is passed as
     * CLAUDE_CODE_OAUTH_TOKEN. Only this process and root can read its environment.
     *
     * @param string      $claudeHome The agent user's Claude home directory.
     * @param string      $path       PATH for the child.
     * @param string|null $token      A token from `claude setup-token`, or null.
     * @return array<string, string>
     */
    public function env(string $claudeHome, string $path, ?string $token = null): array
    {
        $env = [
            'HOME' => $claudeHome,
            // Windows: the CLI reads USERPROFILE rather than HOME.
            'USERPROFILE' => $claudeHome,
            'PATH' => $path,
            'LC_ALL' => 'C.UTF-8',
            'LANG' => 'C.UTF-8',
            'TERM' => 'dumb',
            'ANTHROPIC_SMALL_FAST_MODEL' => 'claude-haiku-5-5',
            // Ask the CLI to turn off telemetry, error reports and self-updates.
            'DO_NOT_TRACK' => '1',
            'DISABLE_TELEMETRY' => '1',
            'DISABLE_ERROR_REPORTING' => '1',
            'CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC' => '1',
            'DISABLE_AUTOUPDATER' => '1',
        ];

        if ($token !== null && $token !== '') {
            $env['CLAUDE_CODE_OAUTH_TOKEN'] = $token;
        }

        foreach (self::PLATFORM_ENV as $key) {
            $value = getenv($key);

            if (is_string($value) && $value !== '' && !isset($env[$key])) {
                $env[$key] = $value;
            }
        }

        return $env;
    }

    /**
     * The one stream-json message written to stdin. The CLI accepts an object without
     * `message.role` and then does nothing, so the shape is fixed here and tested.
     *
     * @return array<string, mixed>
     */
    public static function userMessage(string $prompt): array
    {
        return [
            'type' => 'user',
            'message' => [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $prompt],
                ],
            ],
        ];
    }
}
