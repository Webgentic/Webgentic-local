<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

use RuntimeException;
use Webgentic\Local\Support\PlainFile;

/**
 * The staging copy: the only place the agent can write during a turn.
 *
 * The edit phase works on files in a staging directory (`<data_dir>-stage`), never on the live
 * site. The guard hook refuses a write anywhere else, so nothing reaches the live site until
 * the owner approves the diff and Applier writes it.
 *
 * Only the files a turn touches are copied in. Copying the whole site would take too long, and
 * a Magento install is large. `bin/wgl-guard` stages a live file the first time the agent opens
 * it, through add(), which checks the path with DenyList.
 *
 * Nothing in the stage is trusted. The agent can create links inside it, so every read uses
 * lstat, and a link, hard link or device refuses the whole change.
 */
final class Stage
{
    /** The most attached files one change may ask to have copied in. */
    private const MAX_PLACEMENTS = 200;

    /**
     * @param array<string, string> $under path => working folder of a waiting draft below this one
     *        (Bridge\PlanTools): such a file is taken from that draft and not from the site.
     */
    public function __construct(
        private string $dir,
        private string $appRoot,
        private DenyList $denyList,
        private array $under = []
    ) {
        $this->dir = rtrim($dir, '/\\');
        $this->appRoot = rtrim($appRoot, '/\\');
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function appRoot(): string
    {
        return $this->appRoot;
    }

    /** Create the staging directory. 0700: nothing but the agent user reads a proposal. */
    public function create(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new RuntimeException('Cannot create staging directory ' . $this->dir);
        }
    }

    /**
     * A path relative to the application root, cleaned, or null when it is not acceptable.
     *
     * Rejects a path that climbs out ('..'), has an empty segment, a NUL byte, a drive letter,
     * or a segment git would read as an option or a pathspec magic prefix ('-', ':'). One
     * leading slash is tolerated; the path is still read as relative.
     */
    public static function cleanRelative(string $relative): ?string
    {
        $relative = str_replace('\\', '/', $relative);

        if ($relative !== '' && $relative[0] === '/') {
            $relative = substr($relative, 1);
        }

        if ($relative === '' || str_contains($relative, "\0")) {
            return null;
        }

        $clean = [];

        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '..') {
                return null;
            }
            if ($segment === '.') {
                continue;
            }
            if ($segment[0] === '-' || $segment[0] === ':') {
                return null;
            }
            // On Windows a colon is a drive letter or an alternate data stream.
            if (DIRECTORY_SEPARATOR === '\\' && str_contains($segment, ':')) {
                return null;
            }
            $clean[] = $segment;
        }

        return $clean === [] ? null : implode('/', $clean);
    }

    /**
     * Copy a live file into the stage so the agent can edit it.
     *
     * @param string $relative Path relative to the application root.
     * @return Verdict Allowed when the file is now in the stage, refused with a reason when
     *                 the path is outside the allow-list or could not be read.
     */
    public function add(string $relative): Verdict
    {
        $clean = self::cleanRelative($relative);

        if ($clean === null) {
            return Verdict::refuse('Empty or invalid path.');
        }

        $relative = $clean;
        $live = $this->appRoot . '/' . $relative;

        // Check write access, not read access. A file the agent may read but not write must
        // not be staged, because a staged file can be applied.
        $verdict = $this->denyList->mayWrite($live);

        if (!$verdict->allowed) {
            return $verdict;
        }

        $target = $this->dir . '/' . $relative;

        // As a second check after cleanRelative(), the resolved target (symlinked parents
        // followed) must still be inside the stage.
        $resolvedTarget = DenyList::resolve($target);
        $resolvedDir = DenyList::resolve($this->dir);

        if ($resolvedTarget === null || $resolvedDir === null || !self::isInside($resolvedTarget, $resolvedDir)) {
            return Verdict::refuse('That path would land outside the staging directory.');
        }

        $liveStat = @lstat($live);

        if ($liveStat !== false && !self::isRegular($liveStat)) {
            return Verdict::refuse($relative . ' is not a regular file on the site, so it is not staged.');
        }

        $targetDir = dirname($target);

        if (!is_dir($targetDir) && !@mkdir($targetDir, 0700, true) && !is_dir($targetDir)) {
            return Verdict::refuse('Cannot create staging directory for ' . $relative);
        }

        $targetStat = @lstat($target);

        if ($targetStat !== false && !self::isRegular($targetStat)) {
            return Verdict::refuse($relative . ' already exists in the stage as something other than a file.');
        }

        if ($liveStat === false) {
            // A new file the agent intends to create. Stage an empty placeholder so Edit has
            // something to open, and record it so the differ reports an addition.
            if (@file_put_contents($target, '') === false) {
                return Verdict::refuse('Cannot create staged file ' . $relative);
            }
            @chmod($target, 0600);

            return Verdict::allow();
        }

        // Through readLive(), never a copy by name: what is staged is read by the AI. An earlier
        // draft's file that is gone must not be staged as an empty one.
        try {
            $bytes = $this->readLive($relative);
        } catch (RuntimeException $e) {
            return Verdict::refuse($e->getMessage());
        }

        if ($bytes === null || @file_put_contents($target, $bytes) === false) {
            return Verdict::refuse('Cannot read live file ' . $relative);
        }

        @chmod($target, 0600);

        return Verdict::allow();
    }

    /**
     * Every file currently in the stage, relative to the stage root.
     *
     * Walks with lstat and refuses anything but plain directories and plain files with one name.
     * A symbolic link or hard link could make the apply step copy a file from outside the
     * stage, such as the daemon's credentials, into the live site.
     *
     * @return list<string>
     * @throws UnsafeStageException on the first entry that is not safe.
     */
    public function files(): array
    {
        if (!is_dir($this->dir)) {
            return [];
        }

        $found = [];
        $this->walk($this->dir, '', $found);
        sort($found);

        return $found;
    }

    /** @param list<string> $found */
    private function walk(string $absolute, string $relative, array &$found): void
    {
        $names = @scandir($absolute);

        if ($names === false) {
            throw new UnsafeStageException('Cannot read the staging directory ' . ($relative === '' ? '.' : $relative));
        }

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = $absolute . '/' . $name;
            $rel = $relative === '' ? $name : $relative . '/' . $name;
            $stat = @lstat($path);

            if ($stat === false) {
                throw new UnsafeStageException('Cannot inspect ' . $rel . ' in the staged change.');
            }

            $type = $stat['mode'] & 0170000;

            if ($type === 0040000) {
                $this->assertInside($path, $rel);
                $this->walk($path, $rel, $found);
                continue;
            }

            if ($type === 0120000) {
                throw new UnsafeStageException(
                    $rel . ' is a symbolic link. The change was stopped; links are never applied.'
                );
            }

            if ($type !== 0100000) {
                throw new UnsafeStageException($rel . ' is not a regular file. The change was stopped.');
            }

            if (($stat['nlink'] ?? 1) > 1) {
                throw new UnsafeStageException(
                    $rel . ' is a hard link to another file. The change was stopped.'
                );
            }

            $this->assertInside($path, $rel);

            // The marker files the runner writes are bookkeeping, not a proposed change.
            if (!str_starts_with($rel, '.wgl/')) {
                $found[] = $rel;
            }
        }
    }

    private function assertInside(string $path, string $rel): void
    {
        $real = @realpath($path);
        $root = @realpath($this->dir);

        if (
            $real === false || $root === false
            || !self::isInside(DenyList::normalise($real), DenyList::normalise($root))
        ) {
            throw new UnsafeStageException($rel . ' resolves to a place outside the staging directory.');
        }
    }

    /**
     * The bytes of one staged file, read only after it passes the same checks as files().
     *
     * @throws RuntimeException when the file is missing or unsafe.
     */
    public function readStaged(string $relative): string
    {
        $clean = self::cleanRelative($relative);

        if ($clean === null) {
            throw new UnsafeStageException('Invalid path in the staged change: ' . $relative);
        }

        $path = $this->dir . '/' . $clean;
        $stat = @lstat($path);

        if ($stat === false) {
            throw new RuntimeException('Staged file is missing: ' . $clean);
        }

        if (!self::isRegular($stat)) {
            throw new UnsafeStageException($clean . ' in the staged change is not a plain file.');
        }

        if (($stat['nlink'] ?? 1) > 1) {
            throw new UnsafeStageException($clean . ' is a hard link to another file. The change was stopped.');
        }

        $this->assertInside($path, $clean);
        $bytes = @file_get_contents($path);

        if ($bytes === false) {
            throw new RuntimeException('Cannot read staged file ' . $clean);
        }

        return $bytes;
    }

    /** A page's copy in the working copy's own folder, or null when it is not there. */
    public function readPage(string $relative): ?string
    {
        if (@lstat($this->dir . '/' . $relative) === false) {
            return null;
        }

        $bytes = $this->readStaged($relative);

        if (strlen($bytes) > 2_000_000) {
            throw new RuntimeException('A page in the change is too long.');
        }

        return $bytes;
    }

    /**
     * The bytes of a live file, or null when it does not exist.
     *
     * @throws RuntimeException when the path is a link, a directory or anything but a file.
     */
    public function readLive(string $relative): ?string
    {
        $clean = self::cleanRelative($relative);

        if ($clean === null) {
            throw new RuntimeException('Invalid path in the change: ' . $relative);
        }

        $path = $this->appRoot . '/' . $clean;
        $stat = @lstat($path);

        if ($stat === false) {
            return null;
        }

        if (!self::isRegular($stat)) {
            throw new RuntimeException(
                $clean . ' is a link, a directory or not a plain file on the site, so it cannot be changed here.'
            );
        }

        // The site's own path has passed the rules above; the words may be a waiting draft's.
        if (isset($this->under[$clean])) {
            $verdict = $this->denyList->mayWrite($path);

            if (!$verdict->allowed) {
                throw new RuntimeException($verdict->reason);
            }

            return (new self($this->under[$clean], $this->appRoot, $this->denyList))->readStaged($clean);
        }

        // The website can change between the look above and the read, so the open file is judged,
        // and its folder has to be where it was.
        $folder = PlainFile::folder(dirname($path));
        $handle = PlainFile::open($path);
        $bytes = $handle === null ? false : stream_get_contents($handle);

        if ($handle !== null) {
            fclose($handle);
        }

        if ($bytes === false || $folder === null || PlainFile::folder(dirname($path)) !== $folder) {
            throw new RuntimeException('Cannot read ' . $clean . ' on the site.');
        }

        return $bytes;
    }

    /** @param array<int|string, int> $stat */
    private static function isRegular(array $stat): bool
    {
        return ($stat['mode'] & 0170000) === 0100000;
    }

    private static function isInside(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }

    public function stagedPath(string $relative): string
    {
        return $this->dir . '/' . ltrim(str_replace('\\', '/', $relative), '/');
    }

    public function livePath(string $relative): string
    {
        return $this->appRoot . '/' . ltrim(str_replace('\\', '/', $relative), '/');
    }

    /**
     * Record that a staged path is intended as a deletion.
     *
     * An empty staged file could be a new empty file or a file the agent wants gone. Deletions
     * are therefore listed explicitly in one file the agent writes, so "truncate this file"
     * can still be expressed.
     */
    public function markDeleted(string $relative): void
    {
        $markerDir = $this->dir . '/.wgl';

        if (!is_dir($markerDir)) {
            @mkdir($markerDir, 0700, true);
        }

        @file_put_contents(
            $markerDir . '/deletions',
            ltrim(str_replace('\\', '/', $relative), '/') . "\n",
            FILE_APPEND
        );
    }

    /**
     * The deletions the agent asked for, after every line has been checked.
     *
     * The agent writes the list, so each line is untrusted. A line such as
     * "../../wp-config.php" or "/etc/passwd" must not reach the live site. Lines that fail the
     * checks are dropped and reported by rejectedDeletions().
     *
     * @return list<string>
     */
    public function deletions(): array
    {
        return $this->parseDeletions()['accepted'];
    }

    /**
     * Lines of the deletions list that were refused, with the reason, for the person to see.
     *
     * @return list<array{line: string, reason: string}>
     */
    public function rejectedDeletions(): array
    {
        return $this->parseDeletions()['rejected'];
    }

    /** @return array{accepted: list<string>, rejected: list<array{line: string, reason: string}>} */
    private function parseDeletions(): array
    {
        $accepted = [];
        $rejected = [];
        $file = $this->dir . '/.wgl/deletions';
        $stat = @lstat($file);

        if ($stat === false) {
            return ['accepted' => [], 'rejected' => []];
        }

        if (!self::isRegular($stat) || ($stat['nlink'] ?? 1) > 1) {
            throw new UnsafeStageException('The list of deletions is not a plain file. The change was stopped.');
        }

        $this->assertInside($file, '.wgl/deletions');
        $content = (string) @file_get_contents($file);

        foreach (array_unique(array_filter(array_map('trim', explode("\n", $content)))) as $line) {
            $normalised = str_replace('\\', '/', $line);

            if ($normalised[0] === '/' || preg_match('#^[A-Za-z]:#', $normalised) === 1) {
                $rejected[] = ['line' => $line, 'reason' => 'Absolute paths are not allowed.'];
                continue;
            }

            $clean = self::cleanRelative($normalised);

            if ($clean === null) {
                $rejected[] = ['line' => $line, 'reason' => 'Not a path inside the site.'];
                continue;
            }

            $verdict = $this->denyList->mayWrite($this->appRoot . '/' . $clean);

            if (!$verdict->allowed) {
                $rejected[] = ['line' => $line, 'reason' => $verdict->reason];
                continue;
            }

            $accepted[] = $clean;
        }

        return ['accepted' => array_values(array_unique($accepted)), 'rejected' => $rejected];
    }

    /**
     * The attached files the agent asked to have copied into this change, after every line has
     * been checked.
     *
     * The agent writes `.wgl/attachments`: one line for each file, a reference such as `A1`, a
     * space and a path relative to the website. The agent writes the list, so each line is
     * untrusted. A line is accepted only when its path is a clean relative path, is not in the
     * staging area's own `.wgl` folder, and is one the adapter allows to be written. Lines that
     * fail are dropped and returned in `rejected` with the reason. Whether the reference names
     * a file of this conversation, and whether the path ends in the right extension, is for the
     * caller to decide: this class knows paths, not conversations.
     *
     * @return array{
     *     accepted: list<array{ref: string, path: string}>,
     *     rejected: list<array{line: string, reason: string}>
     * }
     * @throws UnsafeStageException when the list is not a plain file.
     */
    public function requestedPlacements(): array
    {
        $accepted = [];
        $rejected = [];
        $file = $this->dir . '/.wgl/attachments';
        $stat = @lstat($file);

        if ($stat === false) {
            return ['accepted' => [], 'rejected' => []];
        }

        if (!self::isRegular($stat) || ($stat['nlink'] ?? 1) > 1) {
            throw new UnsafeStageException(
                'The list of attached files to place is not a plain file. The change was stopped.'
            );
        }

        $this->assertInside($file, '.wgl/attachments');
        // A list is a few short lines. Reading a bounded amount keeps a huge file from filling
        // memory.
        $content = (string) @file_get_contents($file, false, null, 0, 65536);

        foreach (array_unique(array_filter(array_map('trim', explode("\n", $content)))) as $line) {
            if (preg_match('/^(A[1-9][0-9]{0,5})[ \t]+(\S.*)$/', $line, $match) !== 1) {
                $rejected[] = ['line' => $line, 'reason' => 'Write the reference, a space, then the path.'];
                continue;
            }

            $normalised = str_replace('\\', '/', $match[2]);

            if ($normalised[0] === '/' || preg_match('#^[A-Za-z]:#', $normalised) === 1) {
                $rejected[] = ['line' => $line, 'reason' => 'Absolute paths are not allowed.'];
                continue;
            }

            $clean = self::cleanRelative($normalised);

            if ($clean === null || strtolower(explode('/', $clean)[0]) === '.wgl') {
                $rejected[] = ['line' => $line, 'reason' => 'Not a path inside the site.'];
                continue;
            }

            $verdict = $this->denyList->mayWrite($this->appRoot . '/' . $clean);

            if (!$verdict->allowed) {
                $rejected[] = ['line' => $line, 'reason' => $verdict->reason];
                continue;
            }

            if (count($accepted) >= self::MAX_PLACEMENTS) {
                $rejected[] = ['line' => $line, 'reason' => 'Too many files in one change.'];
                continue;
            }

            $accepted[] = ['ref' => $match[1], 'path' => $clean];
        }

        return ['accepted' => $accepted, 'rejected' => $rejected];
    }

    /**
     * Copy a file into the stage at a path, as the agent asked for an attached file to be.
     *
     * Every folder on the way must be a real folder inside the stage. A link anywhere on the
     * path refuses it, because the agent can make links in the stage, and writing through one
     * would put the file somewhere else. The bytes go to a temporary name first and are renamed
     * over the target, so an existing file at the target is replaced and never written through,
     * whatever it is linked to.
     *
     * @param string $relative Path relative to the application root, already checked with
     *                         DenyList by the caller (see requestedPlacements()).
     * @param string $source   The file to copy. It must be a plain file.
     */
    public function place(string $relative, string $source): Verdict
    {
        $clean = self::cleanRelative($relative);

        if ($clean === null) {
            return Verdict::refuse('Empty or invalid path.');
        }

        $sourceStat = @lstat($source);

        if ($sourceStat === false || !self::isRegular($sourceStat)) {
            return Verdict::refuse('The attached file is not on the server any more.');
        }

        $segments = explode('/', $clean);
        $name = array_pop($segments);
        $folder = $this->dir;

        foreach ($segments as $segment) {
            $folder .= '/' . $segment;
            $folderStat = @lstat($folder);

            if ($folderStat === false) {
                if (!@mkdir($folder, 0700) && !is_dir($folder)) {
                    return Verdict::refuse('Cannot create the folder for ' . $clean . '.');
                }

                continue;
            }

            if (($folderStat['mode'] & 0170000) !== 0040000) {
                return Verdict::refuse($clean . ' would go under something that is not an ordinary folder.');
            }
        }

        $realFolder = @realpath($folder);
        $realStage = @realpath($this->dir);

        if (
            $realFolder === false || $realStage === false
            || !self::isInside(DenyList::normalise($realFolder), DenyList::normalise($realStage))
        ) {
            return Verdict::refuse('That path would land outside the staging directory.');
        }

        $target = $folder . '/' . $name;
        $targetStat = @lstat($target);

        if ($targetStat !== false && !self::isRegular($targetStat)) {
            return Verdict::refuse($clean . ' already exists in the stage as something other than a file.');
        }

        $temporary = $folder . '/.wgl-placing-' . bin2hex(random_bytes(6));

        if (!@copy($source, $temporary)) {
            @unlink($temporary);

            return Verdict::refuse('Cannot copy the attached file to ' . $clean . '.');
        }

        @chmod($temporary, 0600);

        if (!@rename($temporary, $target)) {
            @unlink($temporary);

            return Verdict::refuse('Cannot write ' . $clean . ' in the stage.');
        }

        return Verdict::allow();
    }

    /** Discard the whole proposal. The live site was never touched, so nothing else is undone. */
    public function destroy(): void
    {
        self::removeTree($this->dir);
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }

        $names = @scandir($dir);

        foreach ($names === false ? [] : $names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            // A link to a directory is removed as a link, never followed.
            if (is_link($path) || !is_dir($path)) {
                @unlink($path) || @rmdir($path);
            } else {
                self::removeTree($path);
            }
        }

        @rmdir($dir);
    }
}
