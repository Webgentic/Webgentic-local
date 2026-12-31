<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;
use Webgentic\Local\Auth\UserStore;
use Webgentic\Local\Cli\Installer;

/**
 * Who is asking: sessions, passwords, the first claim of an install and the CMS sign-in.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 */
trait SignInTools
{
    // ------------------------------------------------------------------ auth --

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function sessionResolve(array $payload): array
    {
        $resolved = $this->sessions->resolve((string) ($payload['token'] ?? ''));

        if ($resolved === null) {
            return ['authenticated' => false];
        }

        return [
            'authenticated' => true,
            'user' => $this->publicUser($resolved['user']),
            'csrf' => (string) $resolved['session']['csrf_token'],
            // For the owner's page alone: the command that adds a person names this install, where a server has several.
            ...((bool) $resolved['user']['is_owner'] ? $this->installNamed() : []),
            // The service that makes images here, by its name alone. The page has the button only where there is one.
            'images' => $this->imageService()['name'] ?? '',
        ];
    }

    /**
     * What a command on the server needs to find this install: its name, and its config file where
     * that is not the file the name leads to (a demo, an install made with --config). Nothing where
     * neither can be given: a command without them would act on the install in /etc. sudo says
     * whether a command that names the file needs it.
     *
     * @return array{instance?: string, config?: string, sudo?: bool}
     */
    private function installNamed(): array
    {
        $instance = (string) $this->config->get('instance', '');
        $path = (string) $this->config->get('config_path', '');

        try {
            $usual = Installer::names($instance)['config_dir'] . '/config.php';
        } catch (RuntimeException) {
            // No --instance leads to a name the installer would not take.
            $usual = null;
        }

        if ($usual !== null && ($path === '' || $path === $usual)) {
            return ['instance' => $instance];
        }

        // A whole path, in letters a page can show and the answer can carry: no line break, no
        // hidden or control character, no byte that is not UTF-8.
        if (preg_match('#^(?:/|[A-Za-z]:[\\\\/])[^\p{Cc}\p{Cf}\p{Zl}\p{Zp}]*$#Du', $path) !== 1) {
            return [];
        }

        // Windows parts folders with either stroke, and its command prompt reads no single quotes.
        // On Linux a backslash is a letter of a folder's name.
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = str_replace('\\', '/', $path);
        }

        // An installed service runs as the install's own account, and a person reaches its file
        // with sudo. A demo runs as the person: no sudo, and root never reads a file a person can write.
        $me = DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid') && function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : null;
        $agent = (string) $this->config->get('agent_user', Installer::AGENT_USER);

        return [
            'instance' => $usual === null ? '' : $instance,
            'config' => $path,
            'sudo' => DIRECTORY_SEPARATOR === '/' && ($me === null || (is_array($me) && $me['name'] === $agent)),
        ];
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function sessionDestroy(array $payload): array
    {
        $this->sessions->destroy((string) ($payload['token'] ?? ''));

        return ['destroyed' => true];
    }

    /**
     * Password sign-in.
     *
     * The throttle is checked before the password, so a locked-out pair costs no hashing work.
     * "No such account" and "wrong password" give the same reply, so a stranger cannot tell
     * which addresses exist.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function authLogin(array $payload): array
    {
        $email = UserStore::normaliseEmail(substr((string) ($payload['email'] ?? ''), 0, 254));
        $password = (string) ($payload['password'] ?? '');
        $ip = substr((string) ($payload['ip'] ?? ''), 0, 64);

        // The audit log records which account was tried. If the text is not an email address,
        // it logs a short hash instead, because a password typed into the email box would
        // otherwise be stored in clear.
        $subject = filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            ? $email
            : 'invalid address, sha256 ' . substr(hash('sha256', $email), 0, 12);

        if (!$this->claim->isClaimed()) {
            // No account exists until the install is claimed.
            throw new UserFacingException('This install has not been claimed yet.');
        }

        // Refused before any password work: this address has failed too often over all emails, or
        // this email from this address has.
        $retryAfter = max($this->throttle->addressRetryAfter($ip), $this->throttle->pairRetryAfter($email, $ip));

        if ($retryAfter > 0) {
            return ['authenticated' => false, 'retry_after' => $retryAfter];
        }

        // Past the account ceiling every wrong guess gets the same answer after the same work,
        // whether or not anybody has signed in to the address. Only an unused one is shut to the
        // right password too.
        $ceiling = $this->throttle->ceilingRetryAfter($email);
        $shut = $this->throttle->retryAfter($email, $ip) > 0;
        $user = $this->users->verifyPassword($shut ? '' : $email, $password);

        if ($user === null) {
            $this->throttle->recordFailure($email, $ip, $ceiling === 0);
            $this->throttle->recordAddressFailure($ip);
            $this->audit('anonymous', 'login.failed', $subject, '', $ip);

            return ['authenticated' => false, 'retry_after' => $ceiling];
        }

        $this->throttle->recordSuccess($email, $ip);
        $session = $this->sessions->create((int) $user['id'], (string) ($payload['user_agent'] ?? ''));
        $this->audit((string) $user['email'], 'login.password', '', '', $ip);

        return [
            'authenticated' => true,
            'user' => $this->publicUser($user),
            'session' => $session,
        ];
    }

    /** @return array<string, mixed> */
    private function authClaimState(array $payload = []): array
    {
        return [
            'claimed' => $this->claim->isClaimed(),
            'pending' => $this->claim->isPending(),
            'locked_for' => $this->claim->lockedFor((string) ($payload['ip'] ?? '')),
            'cms' => $this->adapter->id(),
            'cms_label' => $this->adapter->label(),
            'cms_route' => $this->cms->isAvailable($this->adapter),
        ];
    }

    /**
     * Claim the install with the one-time code the installer printed.
     *
     * The owner account is created in the same transaction that marks the install claimed and
     * deletes the code. If creating the account fails, the code still works and nobody is
     * locked out.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function authClaim(array $payload): array
    {
        $code = (string) ($payload['code'] ?? '');
        $ip = (string) ($payload['ip'] ?? '');

        try {
            $verified = $this->claim->verify($code, $ip);
        } catch (RuntimeException $e) {
            throw UserFacingException::from($e, []);
        }

        if (!$verified) {
            $this->audit('anonymous', 'claim.failed', '', '', $ip);

            throw new UserFacingException('That code is not correct.');
        }

        $email = UserStore::normaliseEmail((string) ($payload['email'] ?? ''));
        $password = (string) ($payload['password'] ?? '');
        $users = $this->users;

        try {
            $userId = $this->claim->consume(static function () use ($users, $email, $password): int {
                return $users->createLocal($email, $password, '', true);
            });
        } catch (RuntimeException $e) {
            // These messages are written for the person filling in the form.
            throw UserFacingException::from($e, []);
        }

        // The claim is a sign-in. An account nobody has signed in to can be locked from anywhere.
        $this->users->markSignedIn($userId);
        $this->audit($email, 'claim.consumed', '', 'owner account created', $ip);
        $this->logger->security('Install claimed', ['email' => $email, 'ip' => $ip]);

        $user = $this->users->findById($userId);

        return [
            'claimed' => true,
            'user' => $user === null ? [] : $this->publicUser($user),
            'session' => $this->sessions->create($userId, (string) ($payload['user_agent'] ?? '')),
        ];
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function cmsStart(array $payload): array
    {
        if ($this->throttle->addressRetryAfter(substr((string) ($payload['ip'] ?? ''), 0, 64)) > 0) {
            throw new UserFacingException('Too many refused sign-ins from this address. Try again later.');
        }

        if (!$this->claim->isClaimed()) {
            throw new UserFacingException('This install has not been claimed yet. Use the claim code from the installer.');
        }

        // The site's admin is on the website's own address; the interface may be elsewhere.
        $siteUrl = (string) $this->config->get('site_url', '');
        $siteUrl = $siteUrl !== '' ? $siteUrl : (string) $this->config->get('base_url', '');
        $binding = null;
        $url = $this->cms->start($this->adapter, $siteUrl, $binding);

        if ($url === null) {
            throw new UserFacingException(
                'This site has no admin session to sign in with. Use a local account: '
                . 'php bin/wgl user:add you@example.com'
            );
        }

        return ['url' => $url, 'binding' => (string) $binding];
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function cmsComplete(array $payload): array
    {
        /** @var array<string, string> $query */
        $query = is_array($payload['query'] ?? null) ? $payload['query'] : [];
        $ip = substr((string) ($payload['ip'] ?? ''), 0, 64);

        // A CMS sign-in cannot claim an install. The owner is whoever used the claim code.
        if (!$this->claim->isClaimed()) {
            return ['authenticated' => false];
        }

        $binding = (string) ($payload['binding'] ?? '');

        // Anyone can ask for the callback, and another website can make a visitor's browser ask.
        // With no ticket or cookie nothing is written, or counted against that visitor.
        if (
            $binding === '' || !is_string($query['ticket'] ?? null) || $query['ticket'] === ''
            || $this->throttle->addressRetryAfter($ip) > 0
        ) {
            return ['authenticated' => false];
        }

        $identity = $this->cms->complete($this->adapter, $query, $binding);

        if ($identity === null) {
            $this->throttle->recordAddressFailure($ip);
            $this->audit('anonymous', 'cms_signin.refused', 'ticket', '', $ip);

            return ['authenticated' => false];
        }

        // Only an address the owner approved with `php bin/wgl user:add --cms <email>` may sign
        // in this way, and never onto an account that has a password.
        $userId = $this->users->resolveCmsUser($identity);

        if ($userId === null) {
            $this->throttle->recordAddressFailure($ip);
            $this->audit('anonymous', 'cms_signin.refused', 'not approved: sha256 ' . substr(hash('sha256', $identity->email), 0, 12), '', $ip);

            return ['authenticated' => false];
        }

        $user = $this->users->findById($userId);

        $this->audit($identity->email, 'login.cms', $this->adapter->id(), '', (string) ($payload['ip'] ?? ''));

        return [
            'authenticated' => true,
            'user' => $user === null ? [] : $this->publicUser($user),
            'session' => $this->sessions->create($userId, (string) ($payload['user_agent'] ?? '')),
        ];
    }

    // -------------------------------------- sessions, saved requests and health --

    /** How many other sign-ins this person has, for "Sign out other sessions". */
    private function otherSessions(array $payload): int
    {
        return (int) ($this->db->selectOne(
            'SELECT COUNT(*) AS c FROM sessions WHERE user_id = ? AND id <> ? AND expires_at > ?',
            [(int) ($payload['user_id'] ?? 0), (int) ($payload['session_id'] ?? 0), $this->clock->now()]
        )['c'] ?? 0);
    }

    /**
     * Sign this person out everywhere except here. The session that asked is kept; every other
     * session row for the same user is deleted, so those browsers are signed out at their next
     * request.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sessionEndOthers(array $payload): array
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $sessionId = (int) ($payload['session_id'] ?? 0);

        if ($userId < 1 || $sessionId < 1) {
            throw new UserFacingException('That request was refused.');
        }

        $ended = $this->db->execute('DELETE FROM sessions WHERE user_id = ? AND id <> ?', [$userId, $sessionId]);
        $this->audit('user:' . $userId, 'session.end_others', '', (string) $ended, (string) ($payload['ip'] ?? ''));

        return ['ended' => $ended];
    }
}
