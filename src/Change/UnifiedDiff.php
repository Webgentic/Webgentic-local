<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * Reads a patch file (git or plain `diff -u`) and applies one file of it to text.
 *
 * It is deliberately strict. A patch is code from outside the site, so anything that is not a
 * plain text edit of a named file inside the site is refused rather than guessed at. The product's
 * own "Download as a patch" output must import back, so that format is the reference.
 */
final class UnifiedDiff
{
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_FILES = 200;

    /** How far either side of the stated line a hunk may drift, as `patch` allows. */
    private const MAX_OFFSET = 100;

    /**
     * @return list<array{path: string, operation: 'add'|'modify'|'delete', hunks: list<array{old_start: int, old_len: int, new_start: int, new_len: int, lines: list<array{0: string, 1: string}>}>, old_eof_newline: bool, new_eof_newline: bool}>
     */
    public static function parse(string $patch): array
    {
        if (strlen($patch) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('This patch is over 2 MB, which is too large to import.');
        }

        $rows = explode("\n", $patch);

        foreach ($rows as $k => $row) {
            // CRLF patches come from Windows editors. The content of a line never keeps the \r.
            if ($row !== '' && $row[strlen($row) - 1] === "\r") {
                $rows[$k] = substr($row, 0, -1);
            }
        }

        $n = count($rows);
        /** @var list<array<string, mixed>> $files */
        $files = [];
        /** @var array<string, bool> $seen */
        $seen = [];
        /** @var array<string, mixed>|null $pending */
        $pending = null; // The git section being read, until its file entry exists.
        $current = null; // Index into $files of the file whose hunks are being read.

        $finish = static function () use (&$pending, &$files, &$seen): void {
            if ($pending === null) {
                return;
            }

            $p = $pending;
            $pending = null;

            if ($p['file'] === null) {
                if ($p['new'] || $p['del']) {
                    // An empty file has no ---/+++ lines and no hunks.
                    if ($p['path'] === null) {
                        throw new \InvalidArgumentException('This patch has a file section the importer cannot read.');
                    }
                    self::register($files, $seen, [
                        'path' => self::checkPath($p['path']),
                        'operation' => $p['new'] ? 'add' : 'delete',
                        'hunks' => [],
                        'old_eof_newline' => true,
                        'new_eof_newline' => true,
                    ]);
                } elseif ($p['mode']) {
                    throw new \InvalidArgumentException(
                        'This patch only changes file permissions' . ($p['path'] !== null ? ' of ' . self::show($p['path']) : '') . ', which cannot be imported.'
                    );
                }

                return;
            }

            if ($p['mode'] && !$p['new'] && !$p['del'] && $files[$p['file']]['hunks'] === []) {
                throw new \InvalidArgumentException(
                    'This patch only changes file permissions of ' . self::show((string) $files[$p['file']]['path']) . ', which cannot be imported.'
                );
            }
        };

        for ($i = 0; $i < $n; $i++) {
            $line = $rows[$i];

            if (str_starts_with($line, 'diff --git ')) {
                $finish();
                $current = null;
                $path = null;

                if (preg_match('#^diff --git a/(.+) b/\1$#', $line, $m) === 1) {
                    $path = $m[1];
                }

                $pending = ['path' => $path, 'new' => false, 'del' => false, 'mode' => false, 'file' => null];
                continue;
            }

            $where = self::sectionName($pending, $files, $current);

            if (
                str_starts_with($line, 'rename from ') || str_starts_with($line, 'rename to ')
                || str_starts_with($line, 'copy from ') || str_starts_with($line, 'copy to ')
                || str_starts_with($line, 'similarity index ') || str_starts_with($line, 'dissimilarity index ')
            ) {
                throw new \InvalidArgumentException('This patch renames or copies a file' . $where . ', which cannot be imported.');
            }

            if ($line === 'GIT binary patch' || (str_starts_with($line, 'Binary files ') && str_ends_with($line, ' differ'))) {
                throw new \InvalidArgumentException('This patch changes a binary file' . $where . ', which cannot be imported.');
            }

            if ($pending !== null && $pending['file'] === null) {
                if (str_starts_with($line, 'new file mode ')) {
                    $pending['new'] = true;
                    continue;
                }
                if (str_starts_with($line, 'deleted file mode ')) {
                    $pending['del'] = true;
                    continue;
                }
                if (str_starts_with($line, 'old mode ') || str_starts_with($line, 'new mode ')) {
                    $pending['mode'] = true;
                    continue;
                }
            }

            if (str_starts_with($line, '--- ') && $i + 1 < $n && str_starts_with($rows[$i + 1], '+++ ')) {
                $entry = self::fileEntry(self::headerPath($line), self::headerPath($rows[$i + 1]));
                $i++;

                if ($pending !== null && $pending['file'] === null) {
                    $current = self::register($files, $seen, $entry);
                    $pending['file'] = $current;
                } else {
                    $finish();
                    $current = self::register($files, $seen, $entry);
                }

                continue;
            }

            if (str_starts_with($line, '@@ ') && $current !== null) {
                $path = (string) $files[$current]['path'];

                if (preg_match('/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/', $line, $m) !== 1) {
                    throw new \InvalidArgumentException(self::show($path) . ': a part of the patch has a damaged @@ header.');
                }

                $oldStart = (int) $m[1];
                $oldLen = ($m[2] ?? '') === '' ? 1 : (int) $m[2];
                $newStart = (int) $m[3];
                $newLen = ($m[4] ?? '') === '' ? 1 : (int) $m[4];
                $oldLeft = $oldLen;
                $newLeft = $newLen;
                $lines = [];
                $damaged = self::show($path) . ': the patch is damaged. Its changed lines do not match the counts in an @@ header.';
                $i++;

                while ($oldLeft > 0 || $newLeft > 0) {
                    if ($i >= $n) {
                        throw new \InvalidArgumentException($damaged);
                    }

                    $row = $rows[$i];
                    $mark = $row === '' ? ' ' : $row[0];

                    if ($mark === '\\') {
                        self::applyMarker($files[$current], $lines);
                        $i++;
                        continue;
                    }

                    if ($mark === ' ' && $oldLeft > 0 && $newLeft > 0) {
                        $oldLeft--;
                        $newLeft--;
                    } elseif ($mark === '-' && $oldLeft > 0) {
                        $oldLeft--;
                    } elseif ($mark === '+' && $newLeft > 0) {
                        $newLeft--;
                    } else {
                        throw new \InvalidArgumentException($damaged);
                    }

                    $lines[] = [$mark, $row === '' ? '' : substr($row, 1)];
                    $i++;
                }

                while ($i < $n && str_starts_with($rows[$i], '\\')) {
                    self::applyMarker($files[$current], $lines);
                    $i++;
                }

                // Extra change lines mean the header counts are too small. A "-- " signature line
                // (git format-patch) and the next file's header are not change lines.
                if ($i < $n) {
                    $next = $rows[$i];
                    $extra = $next !== '' && (
                        ($next[0] === '+' && !str_starts_with($next, '+++ '))
                        || $next[0] === ' '
                        || ($next[0] === '-' && ($next[1] ?? '') !== '-')
                    );

                    if ($extra) {
                        throw new \InvalidArgumentException($damaged);
                    }
                }

                $files[$current]['hunks'][] = [
                    'old_start' => $oldStart,
                    'old_len' => $oldLen,
                    'new_start' => $newStart,
                    'new_len' => $newLen,
                    'lines' => $lines,
                ];
                $i--; // The for loop moves on.
            }
        }

        $finish();

        if ($files === []) {
            throw new \InvalidArgumentException('This is not a patch: no file changes were found.');
        }

        /** @var list<array{path: string, operation: 'add'|'modify'|'delete', hunks: list<array{old_start: int, old_len: int, new_start: int, new_len: int, lines: list<array{0: string, 1: string}>}>, old_eof_newline: bool, new_eof_newline: bool}> $files */
        return $files;
    }

    /**
     * Applies one parsed file to its current text. Returns the new text, or null when the patch
     * deletes the file.
     *
     * @param array<string, mixed> $file One entry from parse()
     */
    public static function apply(?string $original, array $file): ?string
    {
        $path = (string) $file['path'];
        $operation = (string) $file['operation'];
        /** @var list<array{old_start: int, old_len: int, new_start: int, new_len: int, lines: list<array{0: string, 1: string}>}> $hunks */
        $hunks = $file['hunks'];
        $newEof = (bool) ($file['new_eof_newline'] ?? true);
        $oldEof = (bool) ($file['old_eof_newline'] ?? true);

        if ($operation === 'add') {
            if ($original !== null) {
                throw new \RuntimeException(self::show($path) . ' already exists on the site, so the patch cannot add it.');
            }

            $out = [];

            foreach ($hunks as $hunk) {
                foreach ($hunk['lines'] as [$mark, $text]) {
                    if ($mark !== '+') {
                        throw new \RuntimeException(self::show($path) . ': the patch does not describe a new file.');
                    }
                    $out[] = $text;
                }
            }

            return $out === [] ? '' : implode("\n", $out) . ($newEof ? "\n" : '');
        }

        if ($original === null) {
            throw new \RuntimeException(self::show($path) . ' is not on the site, so the patch cannot change it.');
        }

        [$raw, $cmp, $crlf, $endsWithNewline] = self::split($original);
        $count = count($cmp);

        if ($operation === 'delete') {
            $removed = [];

            foreach ($hunks as $hunk) {
                foreach ($hunk['lines'] as [$mark, $text]) {
                    if ($mark !== '-') {
                        throw new \RuntimeException(self::show($path) . ': the patch does not describe a deleted file.');
                    }
                    $removed[] = $text;
                }
            }

            if ($removed !== $cmp || ($count > 0 && $oldEof !== $endsWithNewline)) {
                throw new \RuntimeException(self::show($path) . ' on the site is not the file this patch deletes.');
            }

            return null;
        }

        $result = [];
        $cursor = 0; // Next original line not yet copied.
        $offset = 0; // How far the previous hunks drifted from their stated lines.
        $reachedEnd = false;
        $eol = $crlf ? "\r" : '';

        foreach ($hunks as $hunk) {
            $expected = [];

            foreach ($hunk['lines'] as [$mark, $text]) {
                if ($mark !== '+') {
                    $expected[] = $text;
                }
            }

            $len = count($expected);
            // A hunk that removes nothing is stated as "after line N", so no minus one.
            $stated = ($hunk['old_len'] === 0 ? $hunk['old_start'] : $hunk['old_start'] - 1) + $offset;
            $lead = 0;

            foreach ($hunk['lines'] as [$mark]) {
                if ($mark !== ' ') {
                    break;
                }
                $lead++;
            }

            // The hunks the Differ writes can share context lines, so a hunk may start inside the
            // trailing context of the one before it. Those shared lines are already in the result.
            $at = self::locate($cmp, $expected, $stated, max(0, $cursor - $lead));

            if ($at === null) {
                throw new \RuntimeException(self::show($path) . ': the part at line ' . $hunk['old_start'] . ' does not match the file on the site.');
            }

            $offset = $at - ($stated - $offset);

            for ($k = $cursor; $k < $at; $k++) {
                $result[] = $raw[$k];
            }

            $pos = $at;
            $skip = max(0, $cursor - $at);

            foreach ($hunk['lines'] as [$mark, $text]) {
                if ($mark === ' ') {
                    if ($skip > 0) {
                        $skip--;
                    } else {
                        $result[] = $raw[$pos];
                    }
                    $pos++;
                } elseif ($mark === '-') {
                    $pos++;
                } else {
                    $result[] = $text . $eol;
                }
            }

            $cursor = $at + $len;
            $reachedEnd = $cursor === $count;

            if ($reachedEnd && $len > 0 && $oldEof !== $endsWithNewline) {
                throw new \RuntimeException(self::show($path) . ': the part at line ' . $hunk['old_start'] . ' does not match the file on the site.');
            }
        }

        for ($k = $cursor; $k < $count; $k++) {
            $result[] = $raw[$k];
        }

        if ($result === []) {
            return '';
        }

        $finalNewline = $reachedEnd && $hunks !== [] ? $newEof : $endsWithNewline;

        return implode("\n", $result) . ($finalNewline ? "\n" : '');
    }

    /**
     * Finds where the hunk's old lines sit: the stated place first, then nearer-first either side.
     * Never fuzzy: every context and removed line must match.
     *
     * @param list<string> $cmp
     * @param list<string> $expected
     */
    private static function locate(array $cmp, array $expected, int $stated, int $cursor): ?int
    {
        $len = count($expected);
        $count = count($cmp);

        for ($d = 0; $d <= self::MAX_OFFSET; $d++) {
            foreach ($d === 0 ? [0] : [$d, -$d] as $shift) {
                $at = $stated + $shift;

                if ($at < $cursor || $at + $len > $count) {
                    continue;
                }

                if (array_slice($cmp, $at, $len) === $expected) {
                    return $at;
                }
            }
        }

        return null;
    }

    /**
     * @return array{0: list<string>, 1: list<string>, 2: bool, 3: bool} raw lines (with any \r), compared lines, CRLF file, ends with newline
     */
    private static function split(string $text): array
    {
        if ($text === '') {
            return [[], [], false, true];
        }

        $ends = str_ends_with($text, "\n");
        $raw = explode("\n", $ends ? substr($text, 0, -1) : $text);
        $cmp = [];

        foreach ($raw as $row) {
            $cmp[] = str_ends_with($row, "\r") ? substr($row, 0, -1) : $row;
        }

        // A file counts as CRLF when its first line ends that way. Mixed files keep their lines as they are.
        $crlf = str_ends_with($raw[0], "\r");

        return [$raw, $cmp, $crlf, $ends];
    }

    /**
     * @param array<string, mixed> $file
     * @param list<array{0: string, 1: string}> $lines
     */
    private static function applyMarker(array &$file, array $lines): void
    {
        $last = $lines === [] ? ' ' : $lines[count($lines) - 1][0];

        if ($last === '-' || $last === ' ') {
            $file['old_eof_newline'] = false;
        }

        if ($last === '+' || $last === ' ') {
            $file['new_eof_newline'] = false;
        }
    }

    /**
     * @param list<array<string, mixed>> $files
     * @param array<string, bool> $seen
     * @param array<string, mixed> $entry
     */
    private static function register(array &$files, array &$seen, array $entry): int
    {
        $path = (string) $entry['path'];

        if (isset($seen[$path])) {
            throw new \InvalidArgumentException(self::show($path) . ' appears twice in this patch.');
        }

        if (count($files) >= self::MAX_FILES) {
            throw new \InvalidArgumentException('This patch changes more than 200 files, which is too many to import.');
        }

        $seen[$path] = true;
        $files[] = $entry;

        return count($files) - 1;
    }

    /**
     * @return array<string, mixed>
     */
    private static function fileEntry(string $old, string $new): array
    {
        $oldNull = $old === '/dev/null';
        $newNull = $new === '/dev/null';

        if ($oldNull && $newNull) {
            throw new \InvalidArgumentException('This patch has a file section with no file name.');
        }

        // Only strip when both sides carry git's prefixes, so a real folder called "a" survives.
        if (($oldNull || str_starts_with($old, 'a/')) && ($newNull || str_starts_with($new, 'b/'))) {
            $old = $oldNull ? $old : substr($old, 2);
            $new = $newNull ? $new : substr($new, 2);
        }

        if (!$oldNull && !$newNull && $old !== $new) {
            throw new \InvalidArgumentException('This patch renames a file (' . self::show($old) . '), which cannot be imported.');
        }

        return [
            'path' => self::checkPath($oldNull ? $new : $old),
            'operation' => $oldNull ? 'add' : ($newNull ? 'delete' : 'modify'),
            'hunks' => [],
            'old_eof_newline' => true,
            'new_eof_newline' => true,
        ];
    }

    private static function headerPath(string $line): string
    {
        $path = substr($line, 4);
        $tab = strpos($path, "\t");

        return $tab === false ? rtrim($path) : substr($path, 0, $tab);
    }

    private static function checkPath(string $path): string
    {
        $bad = $path === ''
            || $path[0] === '/' || $path[0] === '~'
            || preg_match('/^[A-Za-z]:/', $path) === 1
            || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
            || in_array('..', explode('/', $path), true);

        if ($bad) {
            throw new \InvalidArgumentException(
                $path === ''
                    ? 'This patch has a file with no name.'
                    : 'This patch uses a file path that is not allowed: ' . self::show($path) . '.'
            );
        }

        return $path;
    }

    /** A path made safe to print inside a message. */
    private static function show(string $path): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $path);
    }

    /**
     * @param array<string, mixed>|null $pending
     * @param list<array<string, mixed>> $files
     */
    private static function sectionName(?array $pending, array $files, ?int $current): string
    {
        $path = $pending['path'] ?? ($current !== null ? (string) $files[$current]['path'] : null);

        return $path === null ? '' : ' (' . self::show((string) $path) . ')';
    }
}
