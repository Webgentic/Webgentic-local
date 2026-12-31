<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Vcs\TreeGuard;

/**
 * Tests for the rule that stops an undo discarding someone's uncommitted work.
 *
 * Git commands that rewrite the working tree would discard edits made over SSH or SFTP. This
 * test names every forbidden command, so removing one from the list fails the suite.
 */

return static function (Harness $h): void {
    $h->run('every tree-mutating verb is forbidden by name', function (Harness $h): void {
        foreach (
            [
                'checkout', 'switch', 'restore', 'reset', 'revert', 'stash', 'clean',
                'merge', 'rebase', 'cherry-pick', 'pull', 'apply', 'am',
                'filter-branch', 'worktree', 'rm', 'mv', 'read-tree', 'checkout-index',
            ] as $verb
        ) {
            $h->assertTrue(
                in_array($verb, TreeGuard::FORBIDDEN, true),
                'git ' . $verb . ' must stay in TreeGuard::FORBIDDEN.'
            );

            $h->assertThrows(
                static fn () => TreeGuard::assertAllowed([$verb]),
                'writes to the working tree',
                'git ' . $verb . ' must throw.'
            );
        }
    });

    $h->run('the commands the product needs are allowed', function (Harness $h): void {
        foreach (
            [
                ['status', '--porcelain'],
                ['diff', '--stat'],
                ['log', '-5'],
                ['show', 'HEAD:file.php'],
                ['rev-parse', 'HEAD'],
                ['ls-files', '-z'],
                ['add', '--', 'file.php'],
                ['commit', '-m', 'message'],
                ['update-index', '--force-remove', '--', 'file.php'],
                ['diff-tree', '--name-only', '-r', 'HEAD'],
                ['init', '--initial-branch=main'],
            ] as $argv
        ) {
            TreeGuard::assertAllowed($argv);
        }

        // Reaching the end without throwing is the assertion.
        $h->assertTrue(true);
    });

    $h->run('an unknown verb fails closed', function (Harness $h): void {
        // A command that is not on the allow-list is refused, so a new git command that
        // writes the tree is blocked before anyone adds it to FORBIDDEN.
        $h->assertThrows(
            static fn () => TreeGuard::assertAllowed(['some-future-verb']),
            'not in the allow-list'
        );
    });

    $h->run('the verb is found past global options', function (Harness $h): void {
        // `git -C /path checkout` and `git --no-pager reset` must resolve to the sub-command,
        // not to an option. A guard that read the option would not recognise the command.
        $h->assertSame('checkout', TreeGuard::verbOf(['-C', '/path', 'checkout']));
        $h->assertSame('reset', TreeGuard::verbOf(['--no-pager', 'reset', '--hard']));
        $h->assertSame('status', TreeGuard::verbOf(['-c', 'core.quotepath=false', 'status']));
        $h->assertSame('log', TreeGuard::verbOf(['--git-dir', '/x/.git', 'log']));

        $h->assertThrows(static fn () => TreeGuard::assertAllowed(['-C', '/path', 'checkout', '.']));
        $h->assertThrows(static fn () => TreeGuard::assertAllowed(['--no-pager', 'reset', '--hard']));
    });

    $h->run('a call with no sub-command is refused', function (Harness $h): void {
        $h->assertNull(TreeGuard::verbOf(['--version']));
        $h->assertThrows(static fn () => TreeGuard::assertAllowed([]), 'no sub-command');
    });
};
