<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * Compare the stage against the live site, path by path.
 *
 * The diff is computed in PHP, not with `diff` or `git diff`. The host may have neither, and
 * `git diff` would need the staged copy placed in the index, which gets close to touching the
 * working tree. A longest-common-subsequence diff over lines is enough for these file sizes.
 *
 * Files are compared as bytes. Nothing here normalises line endings, trims whitespace or
 * re-encodes, so an untouched file never shows up as changed, and a file whose bytes match is
 * left out of the result. tests/Unit/DifferTest.php checks this with a CRLF file.
 */
final class Differ
{
    private const CONTEXT_LINES = 3;
    private const MAX_DIFF_BYTES = 262144;

    /**
     * Comparison cells for one change (compare) or one value (describeValue): about 1.5 s of
     * work. A file past what is left is shown as "delete all, add all", which is correct, only
     * not minimal. The daemon answers one request at a time, and without this limit twenty
     * rewritten files can hold it for 15 seconds.
     */
    private const CELLS_PER_CALL = 8000000;

    private static int $cellsLeft = self::CELLS_PER_CALL;

    /**
     * Compare the stage against the live site.
     *
     * Throws when the stage holds anything but plain files (see Stage::files()) or a live path
     * is a link or a directory, so a change is never shown with part of it missing.
     *
     * @return list<FileDiff> Only paths that actually differ.
     */
    public function compare(Stage $stage): array
    {
        self::$cellsLeft = self::CELLS_PER_CALL;
        $diffs = [];
        $deletions = $stage->deletions();

        foreach ($stage->files() as $relative) {
            $after = $stage->readStaged($relative);
            $before = $stage->readLive($relative);

            // The byte compare. No normalisation of any kind.
            if ($before !== null && $before === $after) {
                continue;
            }

            $diffs[] = $this->describe(
                $relative,
                $before,
                $after,
                $before === null ? FileDiff::ADD : FileDiff::MODIFY
            );
        }

        foreach ($deletions as $relative) {
            $before = $stage->readLive($relative);

            if ($before === null) {
                continue;
            }

            $diffs[] = $this->describe($relative, $before, null, FileDiff::DELETE);
        }

        usort($diffs, static fn (FileDiff $a, FileDiff $b): int => strcmp($a->path, $b->path));

        return $diffs;
    }

    /**
     * A fingerprint of what a person reviewed: path, operation and both hashes of every file.
     *
     * Store it when the proposal is shown and compare it again at approval, so a change that
     * moved in between (a staged file edited, a live file replaced) cannot be approved on the
     * strength of a diff the person never saw.
     *
     * @param list<FileDiff> $diffs
     */
    public static function fingerprint(array $diffs): string
    {
        return self::fingerprintOf(array_map(static fn (FileDiff $d): array => [
            'path' => $d->path, 'operation' => $d->operation, 'before_sha' => $d->beforeSha, 'after_sha' => $d->afterSha,
        ], $diffs));
    }

    /**
     * The same fingerprint from what was recorded of a review, without reading any file.
     *
     * @param array<array-key, array<string, mixed>> $records path, operation, before_sha and after_sha of each file
     */
    public static function fingerprintOf(array $records): string
    {
        $rows = [];

        foreach ($records as $record) {
            $rows[(string) $record['path']] = $record['path'] . "\t" . $record['operation'] . "\t"
                . ($record['before_sha'] ?? '-') . "\t" . ($record['after_sha'] ?? '-');
        }

        ksort($rows, SORT_STRING);

        return hash('sha256', implode("\n", $rows));
    }

    /**
     * A diff of two values that are not files in the staging copy (a CMS page's content), shown
     * beside the files of a change under the name $path.
     */
    public function describeValue(string $path, string $before, string $after): FileDiff
    {
        self::$cellsLeft = self::CELLS_PER_CALL;
        return $this->describe($path, $before, $after, FileDiff::MODIFY);
    }

    private function describe(string $path, ?string $before, ?string $after, string $operation): FileDiff
    {
        $beforeSha = $before === null ? null : hash('sha256', $before);
        $afterSha = $after === null ? null : hash('sha256', $after);

        // The name and the bytes must agree. A NUL byte in a .php file is not a reason to hide
        // it from the person approving it, and nor is a picture's name on a text.
        if (FileKind::isBinary($path, $after ?? $before)) {
            return new FileDiff(
                $path,
                $operation,
                $beforeSha,
                $afterSha,
                0,
                0,
                'Binary file. ' . ($before === null ? 'Added' : ($after === null ? 'Removed' : 'Replaced'))
                . ' (' . strlen((string) ($after ?? $before)) . ' bytes).',
                true,
                false,
                false,
                $after ?? '',
                $before ?? ''
            );
        }

        $hasNul = ($before !== null && str_contains($before, "\0"))
            || ($after !== null && str_contains($after, "\0"));

        $beforeLines = $before === null ? [] : self::splitKeepingEndings($before);
        $afterLines = $after === null ? [] : self::splitKeepingEndings($after);

        $hunks = self::unified($beforeLines, $afterLines);
        $text = $hunks['text'];
        $truncated = strlen($text) > self::MAX_DIFF_BYTES;

        if ($truncated) {
            $text = substr($text, 0, self::MAX_DIFF_BYTES)
                . "\n[This diff is too long to show in full. It cannot be applied.]\n";
        }

        return new FileDiff(
            $path,
            $operation,
            $beforeSha,
            $afterSha,
            $hunks['added'],
            $hunks['removed'],
            FileKind::makeVisible($text),
            false,
            $truncated,
            $hasNul,
            $hunks['addedText'],
            $hunks['removedText']
        );
    }
    /**
     * Split into lines, keeping each line's own terminator.
     *
     * A CRLF line and an LF line are different strings, so a file whose line endings were
     * rewritten shows up as a change, and joining the lines gives back the original bytes.
     *
     * @return list<string>
     */
    public static function splitKeepingEndings(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $matches = [];
        preg_match_all('/[^\r\n]*(?:\r\n|\r|\n|$)/', $text, $matches);
        $lines = array_values(array_filter($matches[0], static fn (string $l): bool => $l !== ''));

        return $lines;
    }

    /**
     * Unified diff with context, from a Myers-style LCS table.
     *
     * @param list<string> $before
     * @param list<string> $after
     * @return array{text: string, added: int, removed: int, addedText: string, removedText: string}
     */
    private static function unified(array $before, array $after): array
    {
        $ops = self::diffOps($before, $after);
        $added = 0;
        $removed = 0;
        $addedText = '';
        $removedText = '';

        // Raw bytes of every changed line, kept before the display text is cut or made
        // visible, so the secret scan sees what is really in the file.
        foreach ($ops as $op) {
            if ($op[0] === '+') {
                $added++;
                $addedText .= $op[1];
            } elseif ($op[0] === '-') {
                $removed++;
                $removedText .= $op[1];
            }
        }

        // Group changed regions with CONTEXT_LINES of surrounding context.
        $text = '';
        $count = count($ops);
        $i = 0;
        $beforeLine = 1;
        $afterLine = 1;
        $positions = [];

        foreach ($ops as $index => $op) {
            $positions[$index] = ['b' => $beforeLine, 'a' => $afterLine];
            if ($op[0] === ' ') {
                $beforeLine++;
                $afterLine++;
            } elseif ($op[0] === '-') {
                $beforeLine++;
            } else {
                $afterLine++;
            }
        }

        while ($i < $count) {
            if ($ops[$i][0] === ' ') {
                $i++;
                continue;
            }

            $start = max(0, $i - self::CONTEXT_LINES);
            $end = $i;

            while ($end < $count) {
                if ($ops[$end][0] !== ' ') {
                    $end++;
                    continue;
                }
                // Close the hunk after CONTEXT_LINES unchanged lines in a row.
                $run = 0;
                $look = $end;
                while ($look < $count && $ops[$look][0] === ' ' && $run <= self::CONTEXT_LINES) {
                    $run++;
                    $look++;
                }
                if ($run > self::CONTEXT_LINES) {
                    break;
                }
                $end = $look;
            }

            $end = min($count, $end + self::CONTEXT_LINES);

            $bCount = 0;
            $aCount = 0;
            for ($k = $start; $k < $end; $k++) {
                if ($ops[$k][0] !== '+') {
                    $bCount++;
                }
                if ($ops[$k][0] !== '-') {
                    $aCount++;
                }
            }

            $text .= '@@ -' . $positions[$start]['b'] . ',' . $bCount
                . ' +' . $positions[$start]['a'] . ',' . $aCount . " @@\n";

            for ($k = $start; $k < $end; $k++) {
                $line = rtrim($ops[$k][1], "\r\n");
                $text .= $ops[$k][0] . $line . "\n";
            }

            $i = $end;
        }

        return [
            'text' => $text,
            'added' => $added,
            'removed' => $removed,
            'addedText' => $addedText,
            'removedText' => $removedText,
        ];
    }

    /**
     * @param list<string> $before
     * @param list<string> $after
     * @return list<array{0: string, 1: string}> Pairs of marker (' ', '-', '+') and line.
     */
    private static function diffOps(array $before, array $after): array
    {
        $n = count($before);
        $m = count($after);

        // Trim the common prefix and suffix first. On a real edit this shrinks the table from
        // the whole file to the changed region.
        $prefix = 0;
        while ($prefix < $n && $prefix < $m && $before[$prefix] === $after[$prefix]) {
            $prefix++;
        }

        $suffix = 0;
        while (
            $suffix < ($n - $prefix)
            && $suffix < ($m - $prefix)
            && $before[$n - 1 - $suffix] === $after[$m - 1 - $suffix]
        ) {
            $suffix++;
        }

        $midBefore = array_slice($before, $prefix, $n - $prefix - $suffix);
        $midAfter = array_slice($after, $prefix, $m - $prefix - $suffix);

        $ops = [];

        for ($i = 0; $i < $prefix; $i++) {
            $ops[] = [' ', $before[$i]];
        }

        foreach (self::lcsOps($midBefore, $midAfter) as $op) {
            $ops[] = $op;
        }

        for ($i = $n - $suffix; $i < $n; $i++) {
            $ops[] = [' ', $before[$i]];
        }

        return $ops;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<array{0: string, 1: string}>
     */
    private static function lcsOps(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);

        if ($n === 0 && $m === 0) {
            return [];
        }

        // The table needs O(n*m) memory. Above the cap, fall back to "delete all, add all"
        // instead of exhausting memory on a minified bundle. That is a correct diff, only
        // not a minimal one.
        if ($n * $m > 4000000 || $n * $m > self::$cellsLeft) {
            $ops = [];
            foreach ($a as $line) {
                $ops[] = ['-', $line];
            }
            foreach ($b as $line) {
                $ops[] = ['+', $line];
            }

            return $ops;
        }

        self::$cellsLeft -= $n * $m;

        /** @var list<list<int>> $table */
        $table = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $table[$i][$j] = $a[$i] === $b[$j]
                    ? $table[$i + 1][$j + 1] + 1
                    : max($table[$i + 1][$j], $table[$i][$j + 1]);
            }
        }

        $ops = [];
        $i = 0;
        $j = 0;

        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $ops[] = [' ', $a[$i]];
                $i++;
                $j++;
            } elseif ($table[$i + 1][$j] >= $table[$i][$j + 1]) {
                $ops[] = ['-', $a[$i]];
                $i++;
            } else {
                $ops[] = ['+', $b[$j]];
                $j++;
            }
        }

        while ($i < $n) {
            $ops[] = ['-', $a[$i]];
            $i++;
        }

        while ($j < $m) {
            $ops[] = ['+', $b[$j]];
            $j++;
        }

        return $ops;
    }
}
