<?php

declare(strict_types=1);

namespace Webgentic\Local\Agent;

use RuntimeException;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Support\Json;

/**
 * What one turn of the Claude CLI may do, written down as CLI flags, a settings file and the
 * rules the guard hook enforces. A turn is one run of the CLI, in the plan or the edit phase.
 *
 * Four layers. Each one covers a gap in the others:
 *
 *  1. `--restricted` and `--tools`. The CLI starts with only the listed file tools. It has no
 *     shell, no web access, no sub-agents and no MCP servers, it ignores user and project
 *     settings, and it confines the file tools to its working directory plus any `--add-dir`.
 *  2. Permission rules in the settings file. Reads of the install's own files and of the
 *     site's secret files are denied, and so are edits anywhere in the live site.
 *  3. The guard hook (`bin/wgl-guard`), run by the CLI before every tool call. It resolves the
 *     exact path the tool names and checks it against the rules file this class writes. In
 *     the editing phase it is also what copies an allowed live file into the working copy the
 *     first time the agent touches it.
 *  4. The daemon tests the guard before every turn (see TurnRunner), because the CLI treats a
 *     hook that crashes as "no objection".
 *
 * Plan phase: working directory is the site's application root, tools are Read, Glob, Grep.
 * Edit phase: working directory is the change's staging copy, the site is added read-only,
 * tools are Read, Glob, Grep, Edit, Write.
 *
 * When the conversation has attached files, their folder is added to both phases for reading.
 * It can never be written: the permission rules deny edits there and the guard refuses them.
 */
final class Sandbox
{
    /** Bump when the shape of the files written below changes. Recorded in the rules file. */
    public const VERSION = 4;

    public const PHASE_PLAN = 'plan';
    public const PHASE_EDIT = 'edit';

    /** @var array<string, list<string>> */
    private const TOOLS = [
        self::PHASE_PLAN => ['Read', 'Glob', 'Grep'],
        self::PHASE_EDIT => ['Read', 'Glob', 'Grep', 'Edit', 'Write'],
    ];

    /**
     * A second list, passed as --disallowedTools. `--restricted --tools ...` already leaves
     * these out; naming them as well means a future CLI that changes what --tools covers still
     * cannot hand them to a turn.
     *
     * @var list<string>
     */
    private const NEVER = [
        'Bash', 'BashOutput', 'KillShell', 'PowerShell', 'REPL',
        'WebFetch', 'WebSearch',
        'Task', 'Agent', 'Workflow', 'Skill', 'ToolSearch',
        'NotebookEdit', 'MultiEdit',
        'CronCreate', 'CronDelete', 'CronList', 'ScheduleWakeup',
        'RemoteTrigger', 'SendMessage', 'ListAgents', 'PushNotification', 'DesignSync',
        'EnterWorktree', 'ExitWorktree', 'Monitor', 'TaskOutput', 'TaskStop',
    ];

    /** Dotfiles in the CLI's home that hold credentials for other services. */
    private const HOME_SECRETS = [
        '.claude', '.ssh', '.aws', '.gnupg', '.config', '.docker', '.kube',
        '.netrc', '.git-credentials', '.npmrc', '.my.cnf', '.pgpass',
    ];

    /**
     * @param string       $appRoot       The site's application root, absolute.
     * @param string|null  $stageDir      The change's staging copy; required for the edit phase.
     * @param list<string> $blockedRoots  Absolute directories no tool may touch: the data
     *                                    directory, the credential directory, this install.
     * @param list<string> $contentPaths  The adapter's write allow-list, absolute.
     * @param list<string> $noRead        File patterns that may not be read (see DenyList).
     * @param list<string> $noWrite       File patterns that may not be written.
     * @param string|null  $attachDir     The conversation's folder of attached files, absolute, or
     *                                    null when it has none. Read-only in both phases.
     */
    public function __construct(
        private string $phase,
        private string $appRoot,
        private ?string $stageDir,
        private array $blockedRoots,
        private array $contentPaths,
        private array $noRead = [],
        private array $noWrite = [],
        private ?string $attachDir = null
    ) {
        if (!isset(self::TOOLS[$phase])) {
            throw new RuntimeException('Unknown turn phase: ' . $phase);
        }

        if ($phase === self::PHASE_EDIT && ($stageDir === null || $stageDir === '')) {
            throw new RuntimeException('An editing turn needs a staging directory.');
        }
    }

    public function phase(): string
    {
        return $this->phase;
    }

    /** The directory the CLI is started in. */
    public function workDir(): string
    {
        return $this->phase === self::PHASE_EDIT ? (string) $this->stageDir : $this->appRoot;
    }

    /** @return list<string> */
    public function tools(): array
    {
        return self::TOOLS[$this->phase];
    }

    /** @return list<string> */
    public function disallowedTools(): array
    {
        $never = self::NEVER;

        if ($this->phase === self::PHASE_PLAN) {
            $never[] = 'Edit';
            $never[] = 'Write';
        }

        return array_values(array_unique($never));
    }

    /**
     * The plan phase answers every permission question with "no" unless a rule allows it.
     * The edit phase accepts file edits inside the working directories; the deny rules and the
     * guard keep those edits inside the staging copy.
     */
    public function permissionMode(): string
    {
        return $this->phase === self::PHASE_EDIT ? 'acceptEdits' : 'dontAsk';
    }

    /** @return list<string> Extra readable directories for --add-dir. */
    public function addDirs(): array
    {
        $dirs = $this->phase === self::PHASE_EDIT ? [$this->appRoot] : [];

        if ($this->attachDir !== null) {
            $dirs[] = $this->attachDir;
        }

        return $dirs;
    }

    /**
     * What the guard checks. Written to a file next to the settings, read by bin/wgl-guard.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => self::VERSION,
            'phase' => $this->phase,
            'app_root' => self::slashes($this->appRoot),
            'stage_dir' => $this->stageDir === null ? null : self::slashes($this->stageDir),
            'attach_dir' => $this->attachDir === null ? null : self::slashes($this->attachDir),
            'blocked_roots' => array_map([self::class, 'slashes'], $this->blockedRoots),
            'content_paths' => array_map([self::class, 'slashes'], $this->contentPaths),
            // Single files, from the site's root: a pattern that starts with a slash.
            'unread_files' => array_values(array_map(
                static fn (string $p): string => substr($p, 1),
                array_filter($this->noRead, static fn (string $p): bool => str_starts_with($p, '/'))
            )),
            'tools' => $this->tools(),
        ];
    }

    /**
     * The settings file passed with --settings: permission rules and the guard hook.
     *
     * Rules use the CLI's absolute form, `Read(//abs/path/**)`. A single leading slash means
     * "relative to the settings file" and matches nothing useful here.
     *
     * @return array<string, mixed>
     */
    public function settings(string $rulesPath): array
    {
        $deny = [];

        foreach ($this->blockedRoots as $root) {
            foreach (self::ruleRoots($root) as $form) {
                foreach (['Read', 'Edit'] as $tool) {
                    $deny[] = $tool . '(' . $form . ')';
                    $deny[] = $tool . '(' . $form . '/**)';
                }
            }
        }

        // Nothing in the live site is ever edited by a turn. Approval is the only way in.
        foreach (self::ruleRoots($this->appRoot) as $form) {
            $deny[] = 'Edit(' . $form . '/**)';
        }

        // Attached files may be read and never changed, in either phase.
        if ($this->attachDir !== null) {
            foreach (self::ruleRoots($this->attachDir) as $form) {
                $deny[] = 'Edit(' . $form . '/**)';
            }
        }

        $roots = [$this->appRoot];

        if ($this->stageDir !== null) {
            $roots[] = $this->stageDir;
        }

        foreach ($roots as $root) {
            foreach (self::ruleRoots($root) as $form) {
                // A search opens files the guard never sees by name, so the CLI needs the
                // refused folders too.
                foreach (DenyList::deniedFolders() as $folder) {
                    foreach (['Read', 'Edit'] as $tool) {
                        $deny[] = $tool . '(' . $form . '/**/' . $folder . ')';
                        $deny[] = $tool . '(' . $form . '/**/' . $folder . '/**)';
                    }
                }

                foreach ($this->noRead as $pattern) {
                    $deny[] = 'Read(' . $form . '/' . self::anyDepth($pattern) . ')';
                    $deny[] = 'Edit(' . $form . '/' . self::anyDepth($pattern) . ')';
                }

                foreach ($this->noWrite as $pattern) {
                    $deny[] = 'Edit(' . $form . '/' . self::anyDepth($pattern) . ')';
                }
            }
        }

        foreach (self::HOME_SECRETS as $entry) {
            foreach (['Read', 'Edit'] as $tool) {
                $deny[] = $tool . '(~/' . $entry . ')';
                $deny[] = $tool . '(~/' . $entry . '/**)';
            }
        }

        return [
            'permissions' => [
                'deny' => array_values(array_unique($deny)),
            ],
            'hooks' => [
                'PreToolUse' => [
                    [
                        // Every tool, not a named list: a tool this class did not expect is
                        // refused by the guard rather than waved through by a narrow matcher.
                        'matcher' => '*',
                        'hooks' => [
                            ['type' => 'command', 'command' => $this->hookCommand($rulesPath), 'timeout' => 30],
                        ],
                    ],
                ],
            ],
        ];
    }

    /** The shell command the CLI runs for the hook. Every part is quoted. */
    public function hookCommand(string $rulesPath): string
    {
        return escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(self::guardPath())
            . ' --rules ' . escapeshellarg($rulesPath);
    }

    public static function guardPath(): string
    {
        return dirname(__DIR__, 2) . '/bin/wgl-guard';
    }

    /**
     * An MCP config with no servers. Passed with --strict-mcp-config so no MCP server
     * configured anywhere on the machine reaches a turn.
     *
     * @return array<string, mixed>
     */
    public function emptyMcpConfig(): array
    {
        return ['mcpServers' => new \stdClass()];
    }

    /**
     * Write settings.json, mcp.json and rules.json for one turn into a new directory.
     *
     * One directory per turn, created empty: the files can never be left over from an earlier
     * turn or edited by one, and the caller deletes the directory when the turn ends.
     *
     * @return array{dir: string, settings: string, mcp: string, rules: string}
     */
    public function writeFiles(string $dir): array
    {
        if (is_dir($dir)) {
            throw new RuntimeException('The turn directory already exists: ' . $dir);
        }

        $old = umask(0077);

        try {
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new RuntimeException('Could not create the turn directory ' . $dir);
            }

            $paths = [
                'dir' => $dir,
                'settings' => $dir . '/settings.json',
                'mcp' => $dir . '/mcp.json',
                'rules' => $dir . '/rules.json',
            ];

            self::writePrivate($paths['rules'], Json::encode($this->rules()));
            self::writePrivate($paths['settings'], Json::encode($this->settings($paths['rules'])));
            self::writePrivate($paths['mcp'], Json::encode($this->emptyMcpConfig()));
        } finally {
            umask($old);
        }

        return $paths;
    }

    /** Remove a directory written by writeFiles(). */
    public static function removeFiles(string $dir): void
    {
        foreach (['settings.json', 'mcp.json', 'rules.json'] as $name) {
            @unlink($dir . '/' . $name);
        }

        @rmdir($dir);
    }

    /**
     * Two tool calls the guard must answer correctly before a turn may start: one it must
     * refuse and one it must allow. See TurnRunner::checkGuard().
     *
     * @return list<array{payload: array<string, mixed>, expect: int}>
     */
    public function guardSelfTest(): array
    {
        $blocked = $this->blockedRoots[0] ?? $this->appRoot . '/../outside';

        $cases = [
            [
                'payload' => [
                    'hook_event_name' => 'PreToolUse',
                    'tool_name' => 'Read',
                    'tool_input' => ['file_path' => self::slashes($blocked) . '/guard-self-test'],
                    'cwd' => self::slashes($this->workDir()),
                ],
                'expect' => 2,
            ],
            [
                'payload' => [
                    'hook_event_name' => 'PreToolUse',
                    'tool_name' => 'Glob',
                    'tool_input' => ['pattern' => '*'],
                    'cwd' => self::slashes($this->workDir()),
                ],
                'expect' => 0,
            ],
        ];

        // The conversation's files and page copies must be readable too, when it has any.
        if ($this->attachDir !== null) {
            $cases[] = [
                'payload' => [
                    'hook_event_name' => 'PreToolUse',
                    'tool_name' => 'Read',
                    'tool_input' => ['file_path' => self::slashes($this->attachDir) . '/guard-self-test'],
                    'cwd' => self::slashes($this->workDir()),
                ],
                'expect' => 0,
            ];
        }

        return $cases;
    }

    private static function writePrivate(string $path, string $content): void
    {
        $temp = $path . '.tmp';

        if (file_put_contents($temp, $content) === false || !rename($temp, $path)) {
            @unlink($temp);

            throw new RuntimeException('Could not write ' . $path);
        }

        @chmod($path, 0600);
    }

    /**
     * The spellings of an absolute path in a permission rule. On Windows (development only)
     * the CLI's own path form is not documented, so both the drive-letter form and the
     * POSIX-style form are emitted.
     *
     * @return list<string>
     */
    private static function ruleRoots(string $path): array
    {
        $path = rtrim(self::slashes($path), '/');

        if ($path === '') {
            return [];
        }

        $forms = ['//' . ltrim($path, '/')];

        if (preg_match('#^([A-Za-z]):/(.*)$#', $path, $m) === 1) {
            $forms[] = '//' . strtolower($m[1]) . '/' . $m[2];
        }

        return $forms;
    }

    /** A pattern without a slash matches at any depth; one with a slash is anchored. */
    private static function anyDepth(string $pattern): string
    {
        return str_contains($pattern, '/') ? ltrim($pattern, '/') : '**/' . $pattern;
    }

    public static function slashes(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
