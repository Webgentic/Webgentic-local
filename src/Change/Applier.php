<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

use RuntimeException;
use Throwable;
use Webgentic\Local\Cms\AdapterInterface;
use Webgentic\Local\Vcs\Git;

/**
 * Writes an approved change to the live website. Everything else only proposes.
 *
 * Keeping the writes in one class means one place re-checks the deny-list after realpath and
 * one place knows how to write a file so that a half-written file is never served.
 *
 * Each file is written to a temporary file in the same directory as the target and then
 * renamed. A rename is atomic only within one filesystem, and the web server must never serve
 * a half-written PHP file. The permissions of an existing file are kept; its owner is kept only
 * when this runs as root, because no other account can give a file away.
 *
 * This class does not run the platform's follow-up commands (see AdapterInterface). They run
 * the site's own code, so they are returned for the caller to run as a suitable user.
 */
final class Applier
{
    public function __construct(
        private Stage $stage,
        private DenyList $denyList,
        private Git $git,
        private AdapterInterface $adapter
    ) {
    }

    /**
     * Apply a proposal to the live site and commit it.
     *
     * @param list<FileDiff>            $diffs            The diffs the user approved. Re-derived, not trusted.
     * @param string                    $message          The commit message, in plain English.
     * @param array<string, string|null> $expectedLiveSha Path => sha256 the live file had when the
     *                                                    person reviewed it; null means the file
     *                                                    must not exist. A path not listed falls
     *                                                    back to the diff's own "before" hash.
     * @return array{commit: string, parent: ?string, written: list<string>, after: list<list<string>>}
     *         `after` is the adapter's follow-up commands as argv arrays. They are NOT run here.
     * @throws ConflictException when a live file changed since review.
     * @throws RuntimeException before writing anything if any path fails its checks, and after
     *         restoring every file if a write or the commit fails part way.
     */
    public function apply(
        array $diffs,
        string $message,
        string $authorName,
        string $authorEmail,
        ?array $expectedLiveSha = null
    ): array {
        if ($diffs === []) {
            throw new RuntimeException('Nothing to apply.');
        }

        // Phase 1: dry run. Check every file before writing any, because a partly applied
        // change leaves the site in a state nobody reviewed.
        /** @var array<string, string> $content path => bytes to write */
        $content = [];
        /** @var array<string, ?string> $seen path => hash of the live file as it was checked */
        $seen = [];
        $conflicts = [];

        foreach ($diffs as $diff) {
            $path = Stage::cleanRelative($diff->path);

            if ($path === null || $path !== $diff->path) {
                throw new RuntimeException('Refused at apply time: invalid path ' . $diff->path);
            }

            if ($diff->truncated) {
                throw new RuntimeException(
                    $path . ' has a diff that was too long to show in full, so it could not be '
                    . 'reviewed. Nothing has been applied. Split the change into smaller steps.'
                );
            }

            $live = $this->stage->livePath($path);
            $verdict = $this->denyList->mayWrite($live);

            if (!$verdict->allowed) {
                throw new RuntimeException('Refused at apply time: ' . $verdict->reason);
            }

            // Throws for a link, a directory or anything that is not a plain file.
            $current = $this->stage->readLive($path);
            $currentSha = $current === null ? null : hash('sha256', $current);
            $seen[$path] = $currentSha;

            if ($diff->operation !== FileDiff::DELETE) {
                $bytes = $this->stage->readStaged($path);

                if ($diff->afterSha !== null && hash('sha256', $bytes) !== $diff->afterSha) {
                    throw new RuntimeException(
                        $path . ' changed in the staging area after it was reviewed. Nothing has '
                        . 'been applied.'
                    );
                }

                if (str_contains($bytes, "\0") && FileKind::isExecutable($path)) {
                    throw new RuntimeException(
                        $path . ' is code or server configuration and contains NUL bytes. It is '
                        . 'refused because it cannot be read properly in a review.'
                    );
                }

                $content[$path] = $bytes;
            }

            if ($expectedLiveSha !== null && array_key_exists($path, $expectedLiveSha)) {
                if ($currentSha !== $expectedLiveSha[$path]) {
                    $conflicts[] = $path;
                }
            } elseif ($diff->operation === FileDiff::MODIFY || $diff->operation === FileDiff::DELETE) {
                // The live file must still match what the diff was computed against. If someone
                // edited it over SFTP while the proposal waited for approval, applying would
                // overwrite their edit.
                if ($currentSha !== $diff->beforeSha) {
                    throw new RuntimeException(
                        $path . ' changed on the site after this was proposed. Nothing has '
                        . 'been applied. Discard it and ask again, so that the new draft starts from your site as it is now.'
                    );
                }
            } elseif ($current !== null) {
                throw new RuntimeException(
                    $path . ' was created on the site after this was proposed. Nothing has '
                    . 'been applied.'
                );
            }

            $this->assertWritable($path, $live);

            if ($this->git->isIgnored($path)) {
                throw new RuntimeException(
                    $path . ' is covered by an ignore rule, so it could not be committed. '
                    . 'Nothing has been applied.'
                );
            }
        }

        if ($conflicts !== []) {
            throw new ConflictException(array_values(array_unique($conflicts)), true);
        }

        // Undo puts back what the parent commit holds. A file edited or added over SFTP since
        // the last commit is not in it, so Undo would lose that work, or delete the file. Commit
        // those files as they are now, before anything is written.
        $paths = array_map(static fn (FileDiff $d): string => $d->path, $diffs);
        $outside = array_values(array_intersect($paths, array_map('strval', array_keys($this->git->dirtyPaths($paths)))));

        if ($outside !== []) {
            $this->git->commit(
                'Edits made outside Webgentic, kept before the next change',
                $authorName,
                $authorEmail,
                $outside
            );
        }

        // Phase 2: write. Keep the old bytes of every file touched, so a later failure (a full
        // disk on the fourth file, a failed commit) puts the site back.
        $parent = $this->git->hasCommits() ? $this->git->headCommit() : null;
        $written = [];
        /** @var array<string, array{bytes: ?string, mode: int}> $backup */
        $backup = [];
        /** @var list<string> $madeDirs */
        $madeDirs = [];
        $tracked = $this->trackedAmong($paths);

        try {
            foreach ($diffs as $diff) {
                $path = $diff->path;
                $live = $this->stage->livePath($path);
                $old = $this->stage->readLive($path);

                // Saved over SFTP since the check above: not ours to write over, and not in the
                // parent commit, so Undo could not bring it back.
                if (($old === null ? null : hash('sha256', $old)) !== $seen[$path]) {
                    throw new RuntimeException($path . ' was changed on the site while this was being published. Nothing has been applied.');
                }

                $backup[$path] = [
                    'bytes' => $old,
                    'mode' => $old === null ? 0644 : (@fileperms($live) & 0777),
                ];

                if ($diff->operation === FileDiff::DELETE) {
                    if ($old !== null && !@unlink($live)) {
                        throw new RuntimeException('Cannot delete ' . $path);
                    }
                    $written[] = $path;
                    continue;
                }

                foreach (self::missingDirs(dirname($live)) as $dir) {
                    $madeDirs[] = $dir;
                }

                self::writeAtomic($live, $content[$path]);
                $written[] = $path;
            }

            // Phase 3: commit the written paths and nothing else.
            $commit = $this->git->commit($message, $authorName, $authorEmail, $written);
        } catch (Throwable $failure) {
            $left = $this->rollback($backup, $madeDirs, $tracked);

            if ($left === []) {
                throw $failure;
            }

            throw LeftChangedException::after($failure, $left);
        }

        // Phase 4: hand back the platform's follow-up commands without running them. A write
        // may not show until the platform is told (on Magento a theme edit is invisible until
        // static content is rebuilt), but the commands run the site's own code, so the caller
        // decides which user runs them.
        return [
            'commit' => $commit,
            'parent' => $parent,
            'written' => $written,
            'after' => $this->adapter->afterApply($written),
        ];
    }

    /**
     * Fail in the dry run for what would fail in the real run: a directory where a file is
     * expected, a file where a directory is expected, or a folder that cannot be written to.
     */
    private function assertWritable(string $path, string $live): void
    {
        if (is_dir($live)) {
            throw new RuntimeException($path . ' is a directory on the site, not a file. Nothing has been applied.');
        }

        $ancestor = dirname($live);

        while (!file_exists($ancestor) && !is_link($ancestor)) {
            $next = dirname($ancestor);

            if ($next === $ancestor) {
                break;
            }
            $ancestor = $next;
        }

        if (!is_dir($ancestor)) {
            throw new RuntimeException(
                'A file is in the way of the folder for ' . $path . '. Nothing has been applied.'
            );
        }

        if (!is_writable($ancestor)) {
            throw new RuntimeException(
                'The folder for ' . $path . ' cannot be written to by this server. Nothing has been applied.'
            );
        }
    }

    /**
     * @param list<string> $paths
     * @return array<string, true> The paths git already tracks.
     */
    private function trackedAmong(array $paths): array
    {
        $out = [];

        foreach ($paths as $path) {
            $result = $this->git->tryRun(['ls-files', '-z', '--', $path]);

            if ($result['code'] === 0 && $result['stdout'] !== '') {
                $out[$path] = true;
            }
        }

        return $out;
    }

    /** @return list<string> Directories from $dir upwards that do not exist yet, deepest first. */
    private static function missingDirs(string $dir): array
    {
        $missing = [];

        for ($i = 0; $i < 64 && !is_dir($dir); $i++) {
            $missing[] = $dir;
            $next = dirname($dir);

            if ($next === $dir) {
                break;
            }
            $dir = $next;
        }

        return $missing;
    }

    /**
     * Put every touched file back as it was, then put the git index back to match.
     *
     * Best effort by design: this runs while another failure is already being reported, and a
     * second exception here would hide the first.
     *
     * @param array<string, array{bytes: ?string, mode: int}> $backup
     * @param list<string>                                    $madeDirs
     * @param array<string, true>                             $tracked
     *
     * @return list<string> The files that could not be put back.
     */
    private function rollback(array $backup, array $madeDirs, array $tracked): array
    {
        $left = [];

        foreach (array_reverse($backup, true) as $path => $old) {
            // A file called "404" comes back from an array as a number.
            $path = (string) $path;

            try {
                $live = $this->stage->livePath($path);

                if ($old['bytes'] === null) {
                    if (is_file($live)) {
                        if (!@unlink($live)) {
                            $left[] = $path;
                            error_log('Webgentic: could not remove ' . $path . ' while putting a failed change back.');
                        }
                    }
                    continue;
                }

                if (!is_file($live) || (string) @file_get_contents($live) !== $old['bytes']) {
                    self::writeAtomic($live, $old['bytes']);
                    @chmod($live, $old['mode']);
                }
            } catch (Throwable $error) {
                // Keep going: restoring the other files matters more than this one's error.
                $left[] = $path;
                error_log('Webgentic: could not put ' . $path . ' back: ' . $error->getMessage());
            }
        }

        // The deepest first, whichever file they were made for.
        usort($madeDirs, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($madeDirs as $dir) {
            @rmdir($dir);
        }

        try {
            foreach (array_map('strval', array_keys($backup)) as $path) {
                if (isset($tracked[$path])) {
                    $this->git->tryRun(['add', '--', $path]);
                } else {
                    $this->git->tryRun(['update-index', '--force-remove', '--', $path]);
                }
            }
        } catch (Throwable) {
            // The files are back; a stale index entry is the lesser problem.
        }

        return $left;
    }

    /**
     * Write $content to $path atomically, preserving mode and ownership of an existing file.
     *
     * The temp file is created in the target's own directory so the rename stays within one
     * filesystem; a rename across filesystems is a copy and a delete, which is not atomic.
     */
    public static function writeAtomic(string $path, string $content): void
    {
        $dir = dirname($path);

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create directory ' . $dir);
        }

        $existed = is_file($path);
        $mode = $existed ? (fileperms($path) & 0777) : 0644;
        $owner = $existed ? @fileowner($path) : false;
        $group = $existed ? @filegroup($path) : false;

        $temp = $dir . '/.wgl-tmp-' . bin2hex(random_bytes(8));
        $handle = @fopen($temp, 'wb');

        if ($handle === false) {
            throw new RuntimeException('Cannot write to ' . $dir);
        }

        // Nobody reads it half written: it may hold code, and its name has no .php ending.
        @chmod($temp, 0600);
        $whole = false;

        try {
            // fsync so the bytes are on disk before the rename makes them visible. Without
            // it, a power loss between rename and flush can leave a zero-length file where a
            // template used to be.
            $whole = @fwrite($handle, $content) === strlen($content) && @fflush($handle) && @fsync($handle);
        } finally {
            @fclose($handle);

            if (!$whole) {
                @unlink($temp);
            }
        }

        if (!$whole) {
            throw new RuntimeException('Could not write all of ' . $path . '. Is the disk full?');
        }

        @chmod($temp, $mode);

        if (is_int($owner) && is_int($group) && function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($temp, $owner);
            @chgrp($temp, $group);
        }

        if (!@rename($temp, $path)) {
            @unlink($temp);
            throw new RuntimeException('Cannot replace ' . $path);
        }
    }
}
