<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * The rows that say a safety check ran on a file and found nothing.
 *
 * SecurityRules and SecretScanner report only what they find, so without these rows a draft both
 * of them read looks the same as one neither did. The review says "Checked: safe" from these
 * rows, so a row is written only for a file the check read, whole, and had nothing to say about.
 */
final class CheckRecord
{
    public const SECRETS = 'secrets';

    /** What the security rules say about a file, in any of their three kinds. */
    private const RULES = [SecurityRules::KIND, SecurityRules::UNSURE, SecurityRules::UNREAD_KIND];

    /**
     * Call it only when the secret scan has read these same diffs and found nothing: a draft with
     * a secret in it is refused before it has any rows.
     *
     * A file that goes has no row. Its text was scanned, but nothing says the site is fine without it.
     *
     * @param list<FileDiff> $diffs  The files of the change and its page content.
     * @param list<array{path: string, kind: string, status: string, line: ?int, message: string}> $checks What the other checks said.
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    public static function passed(Stage $stage, array $diffs, array $checks): array
    {
        $spoken = [];

        foreach ($checks as $check) {
            // A file that does not parse cannot be followed either.
            if ($check['status'] === SyntaxCheck::FAILED || in_array($check['kind'], self::RULES, true)) {
                $spoken[$check['path']] = true;
            }
        }

        $rows = [];

        foreach ($diffs as $diff) {
            if ($diff->operation === FileDiff::DELETE || $diff->isBinary) {
                continue;
            }

            if (SecurityRules::reads($diff->path) && !isset($spoken[$diff->path]) && SecurityRules::clears($diff->path, $stage->readStaged($diff->path))) {
                $rows[] = self::row($diff->path, SecurityRules::KIND, 'The security rules found nothing.');
            }

            // The scan reads the lines that change, not the rest of the file.
            if (($diff->addedText ?? $diff->unified) . $diff->removedText !== '') {
                $rows[] = self::row($diff->path, self::SECRETS, 'No password or key in what changes.');
            }
        }

        return $rows;
    }

    /** @return array{path: string, kind: string, status: string, line: ?int, message: string} */
    private static function row(string $path, string $kind, string $message): array
    {
        return ['path' => $path, 'kind' => $kind, 'status' => SyntaxCheck::PASSED, 'line' => null, 'message' => $message];
    }
}
