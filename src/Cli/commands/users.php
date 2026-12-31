<?php

/**
 * Accounts and sign-in: the `user:` and `claim:` commands. No web route does what these do.
 *
 * Part of the command line: bin/wgl loads this file.
 */

declare(strict_types=1);

use Webgentic\Local\App;

// ----------------------------------------------------------------------------- users --

/** Said as an account is made: publishing is not kept for the owner. */
const MAY_PUBLISH = 'This person can publish changes, code included. Give an account only to someone you would give the site\'s files.';

/** @param array<string, string|bool> $options */
function cmdUserAdd(array $options, string $configPath): int
{
    $app = App::fromConfigFile($configPath);

    // A CMS account has no password here: it signs in through the site's own admin session.
    if (isset($options['cms'])) {
        $cmsEmail = is_string($options['cms']) ? $options['cms'] : (string) ($options[0] ?? ask('Email address of the CMS administrator'));
        $id = $app->users()->inviteCms($cmsEmail);
        line('Approved ' . $cmsEmail . ' (account ' . $id . ') to sign in through ' . $app->adapter()->label() . '.');
        line(MAY_PUBLISH);

        return 0;
    }

    $email = (string) ($options['email'] ?? ($options[0] ?? ask('Email address')));

    // The password is read from the terminal, never from argv: an argument lands in shell
    // history and in the process list, where any local user can read it.
    $password = promptSecret('Password (at least 12 characters)');
    $again = promptSecret('Again');

    if (!hash_equals($password, $again)) {
        throw new RuntimeException('Those did not match.');
    }

    $id = $app->users()->createLocal($email, $password, (string) ($options['name'] ?? ''));

    line('Created account ' . $id . ' for ' . $email . ' (' . (new \Webgentic\Local\Auth\PasswordHasher())->algorithm() . ').');
    line(MAY_PUBLISH);

    return 0;
}

function cmdUserList(string $configPath): int
{
    $app = App::fromConfigFile($configPath);
    $users = $app->users()->all();

    if ($users === []) {
        line('No accounts. The install has not been claimed yet, or they were all deleted.');

        return 0;
    }

    line(sprintf('%-4s %-34s %-7s %-6s %s', 'id', 'email', 'source', 'owner', 'last signed in'));

    foreach ($users as $user) {
        line(sprintf(
            '%-4d %-34s %-7s %-6s %s',
            (int) $user['id'],
            (string) $user['email'],
            (string) $user['source'],
            ((int) $user['is_owner']) === 1 ? 'yes' : '',
            $user['last_login_at'] === null ? 'never' : gmdate('Y-m-d H:i', (int) $user['last_login_at'])
        ));
    }

    return 0;
}

/** @param array<string, string|bool> $options */
function cmdUserReset(array $options, string $configPath): int
{
    $app = App::fromConfigFile($configPath);
    $email = (string) ($options['email'] ?? ($options[0] ?? ask('Email address')));

    $password = promptSecret('New password (at least 12 characters)');
    $again = promptSecret('Again');

    if (!hash_equals($password, $again)) {
        throw new RuntimeException('Those did not match.');
    }

    $app->users()->setPassword($email, $password);

    // Every existing session for that account is destroyed. A password reset that leaves old
    // sessions live is not a reset.
    $user = $app->users()->findByEmail($email);

    if ($user !== null) {
        $destroyed = $app->sessions()->destroyForUser((int) $user['id']);
        line('Password changed for ' . $email . '. ' . $destroyed . ' session(s) signed out.');
        line($app->users()->endKeysAndLinks((int) $user['id']));
    }

    return 0;
}

/** @param array<string, string|bool> $options */
function cmdUserDelete(array $options, string $configPath): int
{
    $app = App::fromConfigFile($configPath);

    $email = (string) ($options['email'] ?? ($options[0] ?? ask('Email address')));
    $ended = $app->users()->remove($email, isset($options['force']));

    if ($ended === false) {
        line($email . ' is the only owner, so nothing was deleted. Make another account the owner first:');
        line('  php bin/wgl user:owner <email>');
        line('To delete it anyway and leave nobody in charge: php bin/wgl user:delete ' . $email . ' --force');

        return 1;
    }

    line($ended === null
        ? 'No account for ' . $email . '.'
        : 'Deleted ' . $email . '. Their sessions stop working immediately. ' . $ended);

    return 0;
}

/** @param array<string, string|bool> $options */
function cmdUserOwner(array $options, string $configPath): int
{
    $app = App::fromConfigFile($configPath);
    $email = (string) ($options['email'] ?? ($options[0] ?? ask('Email address')));
    $before = $app->users()->makeOwner($email);

    line($email . ' is now the owner.');

    foreach ($before as $old) {
        line($old . ' is no longer the owner. The account stays.');
    }

    return 0;
}

/** @param array<string, string|bool> $options */
function cmdSignoutAll(array $options, string $configPath): int
{
    $app = App::fromConfigFile($configPath);
    $email = (string) ($options['email'] ?? ($options[0] ?? ''));
    // Only sign-ins, for "wgl address": a moved interface needs a new sign-in, not new keys.
    $keep = isset($options['sessions-only']);

    if ($email === '') {
        $count = 0;

        foreach ($app->users()->all() as $user) {
            $count += $app->sessions()->destroyForUser((int) $user['id']);
        }

        line($count . ' session(s) signed out, every account.');

        if (!$keep) {
            line($app->users()->endKeysAndLinks(null));
        }

        return 0;
    }

    $user = $app->users()->findByEmail($email);

    if ($user === null) {
        throw new RuntimeException('No account for ' . $email . '.');
    }

    line($app->sessions()->destroyForUser((int) $user['id']) . ' session(s) signed out for ' . $email . '.');

    if (!$keep) {
        line($app->users()->endKeysAndLinks((int) $user['id']));
    }

    return 0;
}

// ----------------------------------------------------------------------------- claim --

function cmdClaimNew(string $configPath, bool $quiet = false): int
{
    $app = App::fromConfigFile($configPath);

    if ($app->claim()->isClaimed()) {
        line('This install is already claimed, and a claim happens only once.');
        line('A lost password:  php bin/wgl user:reset <email>');
        line('A new owner:      php bin/wgl user:add <email>, then php bin/wgl user:owner <email>');
        line('The accounts:     php bin/wgl user:list');

        return 1;
    }

    $code = $app->claim()->issue();

    if ($quiet) {
        line('    ' . $code);

        return 0;
    }

    line('');
    $address = (string) $app->config()->get('base_url', '');

    if ($address === '') {
        line('New claim code, shown once:');
        line('');
        line('    ' . $code);
    } else {
        line('Open this link to make your account. It works once, for a day:');
        line('');
        line('    ' . claimAddress($address, $code));
    }

    line('');
    line('Any previous code no longer works.');

    return 0;
}

function cmdClaimState(string $configPath): int
{
    $app = App::fromConfigFile($configPath);
    $claim = $app->claim();

    line('Claimed:        ' . ($claim->isClaimed() ? 'yes' : 'no'));
    line('Code pending:   ' . ($claim->isPending() ? 'yes' : 'no'));
    line('Locked for:     ' . $claim->lockedFor() . ' seconds');
    line('CMS adapter:    ' . $app->adapter()->label());
    line('CMS sign-in:    ' . ($app->cms()->isAvailable($app->adapter()) ? 'available' : 'not available'));

    return 0;
}
