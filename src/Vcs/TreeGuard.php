<?php

declare(strict_types=1);

namespace Webgentic\Local\Vcs;

use RuntimeException;

/**
 * Refuses every git command that could overwrite the working tree.
 *
 * The live site may hold edits made outside this tool, over SSH or SFTP for example. Commands
 * such as `checkout`, `reset`, `stash` and `revert` replace working-tree files and would
 * discard those edits without warning, so none of them is ever run.
 *
 * Working-tree writes happen only in Change\Applier, which writes a temporary file beside the
 * target and renames it. Git itself is limited to read-only commands, `add` and `commit`
 * (with explicit paths, except the baseline commit at install) and plumbing commands that
 * write to the object store or the index, not the tree.
 *
 * The rule is enforced in three places:
 *   - Git::tryRun() calls assertAllowed() for every git invocation;
 *   - tests/Unit/TreeGuardTest.php asserts the forbidden list by name;
 *   - tests/Arch/ArchitectureTest.php searches the source tree for the forbidden verbs.
 */
final class TreeGuard
{
    /**
     * Verbs that overwrite, delete or reorder files in the working tree.
     *
     * `apply` is here because `git apply` writes to the tree and a 3-way apply can silently
     * take either side of a conflict. `filter-branch` is here because it ends with a working
     * tree checkout unless the repository is bare.
     *
     * @var list<string>
     */
    public const FORBIDDEN = [
        'checkout',
        'switch',
        'restore',
        'reset',
        'revert',
        'stash',
        'clean',
        'merge',
        'rebase',
        'cherry-pick',
        'pull',
        'apply',
        'am',
        'filter-branch',
        'filter-repo',
        'worktree',
        'rm',
        'mv',
        'sparse-checkout',
        'read-tree',
        'checkout-index',
    ];

    /**
     * Verbs this tool may run. This is an allow-list as well as the block-list above, so a
     * verb added by a future git release is refused until someone adds it here.
     *
     * @var list<string>
     */
    public const ALLOWED = [
        // Read-only. diff-tree and diff-index are plumbing: they compare a commit against a
        // commit or against the index and write nothing anywhere.
        'status', 'diff', 'diff-tree', 'diff-index', 'log', 'show', 'rev-parse', 'rev-list',
        'ls-files', 'ls-tree', 'cat-file', 'symbolic-ref', 'describe', 'count-objects', 'var',
        'check-ignore',
        // Says which commit wrote each line (Cli\Blame). Reads only.
        'blame',
        // Writes to the object store or the index, never to the tree.
        'hash-object', 'add', 'commit', 'update-index', 'write-tree', 'commit-tree',
        // Repository creation, which happens once, at install, on an empty or adopted tree.
        'init',
    ];

    /**
     * @param list<string> $argv The git arguments, without the leading "git".
     * @throws RuntimeException naming the verb and the rule, so the message is diagnosable.
     */
    public static function assertAllowed(array $argv): void
    {
        $verb = self::verbOf($argv);

        if ($verb === null) {
            throw new RuntimeException('Refused a git call with no sub-command.');
        }

        if (in_array($verb, self::FORBIDDEN, true)) {
            throw new RuntimeException(
                'git ' . $verb . ' is never run by this product: it writes to the working tree '
                . 'and would discard uncommitted out-of-band edits. See src/Vcs/TreeGuard.php.'
            );
        }

        if (!in_array($verb, self::ALLOWED, true)) {
            throw new RuntimeException(
                'git ' . $verb . ' is not in the allow-list in src/Vcs/TreeGuard.php. Add it '
                . 'there, with a comment saying why it cannot touch the working tree.'
            );
        }
    }

    /**
     * The sub-command, skipping leading global options.
     *
     * `git -C /path status` and `git --no-pager log` both have to resolve to the verb and not
     * to the option, or the guard reads the wrong word and waves the call through.
     *
     * @param list<string> $argv
     */
    public static function verbOf(array $argv): ?string
    {
        $takesValue = ['-C', '-c', '--git-dir', '--work-tree', '--namespace', '--exec-path'];
        $skipNext = false;

        foreach ($argv as $word) {
            if ($skipNext) {
                $skipNext = false;
                continue;
            }

            if ($word === '') {
                continue;
            }

            if ($word[0] === '-') {
                if (in_array($word, $takesValue, true)) {
                    $skipNext = true;
                }
                continue;
            }

            return strtolower($word);
        }

        return null;
    }
}
