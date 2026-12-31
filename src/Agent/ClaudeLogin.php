<?php

declare(strict_types=1);

namespace Webgentic\Local\Agent;

use Webgentic\Local\Bridge\UserFacingException;
use Webgentic\Local\Support\Json;

/**
 * Sign the agent in to Claude from the browser. Off unless the configuration turns it on
 * (agent.browser_sign_in): Anthropic's terms keep Claude sign-in inside its own program, so the
 * ordinary way is `wgl claude:login` on the server (ServerSignIn).
 *
 * The owner clicks "Sign in to Claude". The daemon starts `claude setup-token` for the agent
 * user on a pseudo-terminal (bin/wgl-claude-login), which prints a claude.com sign-in link.
 * The owner opens the link, signs in with their own Claude account and pastes the code it
 * shows back into the page. The helper types the code into the CLI, reads the long-lived
 * token the CLI prints, and saves it in a file only the agent user can read.
 *
 * The token never passes through the web tier: the browser only ever sees the link and sends
 * the one-time code, which is useless without the secret the CLI keeps for that sign-in.
 *
 * Every state file lives in one private directory, `<data_dir>/claude-login/`:
 *   url     the sign-in link, once the CLI has printed it
 *   code    the code the owner pasted, read once by the helper
 *   result  {"ok": true} or {"ok": false, "message": ...}, written by the helper
 *   pid     the helper's pid, so the sign-in can be cancelled
 *   started made when the owner pressed the button, before the helper is up
 */
final class ClaudeLogin
{
    /**
     * How long the helper waits for the owner to paste the code. Long enough for a sign-in that
     * needs a password reset or a second device; an idle helper costs one sleeping process, and
     * Cancel or a new start replaces it.
     */
    public const WAIT_SECONDS = 1800;

    /** How long a started helper may take to write its pid before it counts as gone. */
    private const START_SECONDS = 60;

    /**
     * @param string                       $stateDir   The private directory described above.
     * @param string                       $tokenFile  Where the token is kept (mode 0600).
     * @param string                       $claudeHome HOME for the CLI.
     * @param string                       $binary     Absolute path to claude.
     * @param callable(list<string>): bool $launch     Starts a detached process.
     * @param list<string>                 $helperArgv The helper command, without arguments.
     * @param bool                         $offered    Whether a new sign-in may be started here.
     */
    public function __construct(
        private string $stateDir,
        private string $tokenFile,
        private string $claudeHome,
        private string $binary,
        private $launch,
        private array $helperArgv,
        private bool $offered = false
    ) {
    }

    /** The saved token, or null. Used by the daemon when it starts a turn. */
    public function token(): ?string
    {
        if (!is_file($this->tokenFile)) {
            return null;
        }

        try {
            $saved = Json::decodeObject((string) file_get_contents($this->tokenFile));
        } catch (\JsonException) {
            return null;
        }

        $token = (string) ($saved['token'] ?? '');

        return $token !== '' ? $token : null;
    }

    /** @return array<string, mixed> What the Claude page shows. Never the token. */
    public function status(): array
    {
        $saved = $this->savedMeta();
        $cliLogin = ClaudeCheck::signedInOnServer($this->claudeHome);
        $pending = $this->offered && $this->pending();
        $result = $this->readJson($this->stateDir . '/result');

        return [
            'signed_in' => $saved !== null || $cliLogin,
            'method' => $saved !== null ? 'browser' : ($cliLogin ? 'server' : 'none'),
            'signed_in_at' => $saved['created_at'] ?? null,
            'expires_at' => $saved['expires_at'] ?? null,
            'browser_sign_in' => $this->offered && self::supported(),
            'pending' => $pending,
            'url' => $pending ? $this->readUrl() : null,
            'code_sent' => $pending && is_file($this->stateDir . '/code'),
            'last_error' => is_array($result) && ($result['ok'] ?? true) === false
                ? (string) ($result['message'] ?? 'The sign-in did not finish.')
                : null,
        ];
    }

    /** @return array<string, mixed> */
    public function start(): array
    {
        $this->refuseWhenOff();

        if (!self::supported()) {
            throw new UserFacingException(
                'Signing in from the browser needs the script command (util-linux) on this server. '
                . 'Sign in on the server instead: php bin/wgl claude:login'
            );
        }

        if ($this->pending()) {
            return $this->status();
        }

        $this->reset();
        $old = umask(0077);

        try {
            if (!is_dir($this->stateDir) && !@mkdir($this->stateDir, 0700, true) && !is_dir($this->stateDir)) {
                throw new UserFacingException('The sign-in could not be started. The server log has the detail.');
            }
        } finally {
            umask($old);
        }

        $argv = array_merge($this->helperArgv, [
            '--state', $this->stateDir,
            '--token-file', $this->tokenFile,
            '--home', $this->claudeHome,
            '--binary', $this->binary,
            '--wait', (string) self::WAIT_SECONDS,
        ]);

        // The helper takes a moment to write its pid, longer on a busy server. Without this the
        // answer says no sign-in is under way, and the page stops checking for the link. The
        // helper stops at once when it is gone: the person pressed Cancel in between.
        touch($this->stateDir . '/started');

        if (!($this->launch)($argv)) {
            $this->reset();

            throw new UserFacingException('The sign-in could not be started. The server log has the detail.');
        }

        // The link appears within a few seconds; the page polls status until it does.
        return $this->status() + ['started' => true];
    }

    /** @return array<string, mixed> */
    public function finish(string $code): array
    {
        $this->refuseWhenOff();
        $code = trim($code);

        if (!$this->pending()) {
            throw new UserFacingException('There is no sign-in waiting for a code. Start again.');
        }

        // The code the sign-in page shows is a few hundred printable characters with no spaces.
        if ($code === '' || strlen($code) > 2048 || preg_match('/^[\x21-\x7e]+$/D', $code) !== 1) {
            throw new UserFacingException('That does not look like the code from the Claude sign-in page.');
        }

        $old = umask(0077);

        try {
            $temp = $this->stateDir . '/code.tmp';
            file_put_contents($temp, $code);
            rename($temp, $this->stateDir . '/code');
        } finally {
            umask($old);
        }

        return $this->status();
    }

    /** @return array<string, mixed> */
    public function cancel(): array
    {
        $pid = (int) trim((string) @file_get_contents($this->stateDir . '/pid'));

        if ($pid > 0) {
            TurnRunner::stopProcessGroup($pid);
        }

        $this->reset();

        return $this->status();
    }

    /** @return array<string, mixed> */
    public function signOut(): array
    {
        if (is_file($this->tokenFile)) {
            @unlink($this->tokenFile);
        }

        $status = $this->status();
        $status['note'] = $status['method'] === 'server'
            ? 'The claude command on the server has its own login. To remove it, run claude auth logout as the agent user.'
            : null;

        return $status;
    }

    /** Whether the browser sign-in can run here: it needs util-linux `script` (or BSD script). */
    public static function supported(): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return false;
        }

        foreach (['/usr/bin/script', '/bin/script'] as $script) {
            if (is_executable($script)) {
                return true;
            }
        }

        return false;
    }

    private function refuseWhenOff(): void
    {
        if (!$this->offered) {
            throw new UserFacingException(
                'Signing in from the browser is off on this server. Sign in on the server instead: php bin/wgl claude:login'
            );
        }
    }

    private function pending(): bool
    {
        $pid = (int) trim((string) @file_get_contents($this->stateDir . '/pid'));

        if (is_file($this->stateDir . '/result')) {
            return false;
        }

        if ($pid <= 0) {
            clearstatcache(true, $this->stateDir . '/started');

            return time() - (int) @filemtime($this->stateDir . '/started') < self::START_SECONDS;
        }

        // A pid file older than the wait window belongs to a helper that is gone.
        return time() - (int) @filemtime($this->stateDir . '/pid') < self::WAIT_SECONDS + 60;
    }

    private function readUrl(): ?string
    {
        $url = trim((string) @file_get_contents($this->stateDir . '/url'));

        return preg_match('#^https://[A-Za-z0-9.-]+/\S+$#D', $url) === 1 ? $url : null;
    }

    /** @return array<string, mixed>|null */
    private function savedMeta(): ?array
    {
        $saved = $this->readJson($this->tokenFile);

        if ($saved === null || (string) ($saved['token'] ?? '') === '') {
            return null;
        }

        unset($saved['token']);

        return $saved;
    }

    /** @return array<string, mixed>|null */
    private function readJson(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        try {
            return Json::decodeObject((string) file_get_contents($path));
        } catch (\JsonException) {
            return null;
        }
    }

    private function reset(): void
    {
        foreach (['url', 'code', 'code.tmp', 'result', 'pid', 'started'] as $name) {
            @unlink($this->stateDir . '/' . $name);
        }
    }
}
