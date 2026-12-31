<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

use RuntimeException;
use Throwable;
use Webgentic\Local\Cms\AdapterInterface;
use Webgentic\Local\Vcs\Git;

/**
 * Undoes an applied change without losing anyone's uncommitted work.
 *
 * `git revert <commit>` is not used. It overwrites working-tree files, so an edit made over
 * SFTP and not yet committed would be lost with no warning. Instead:
 *
 *   1. List the files that have uncommitted edits now.
 *   2. If any of them is in the change being undone, and the edit is not clear of the change's
 *      own lines, stop and name them (ConflictException). One that is clear of them stays in the
 *      file, and is committed on its own first, as Applier does.
 *   3. For each path in the change, and only those, write back the content from the change's
 *      parent revision, using the same atomic write as Applier. A path the change created is
 *      deleted.
 *   4. Commit the result as a new commit. History moves forward and nothing is rewritten.
 *
 * When a later change, or an edit on the server, touched the same file on other lines, only this
 * change's own lines are taken out and the rest of the file stays (see without()). When that is
 * not certain to be right, the undo stops and names the file.
 *
 * Step 3 uses the parent revision recorded when the change was applied, not `HEAD~1`. Later
 * changes move HEAD, and undoing an older change must restore that change's own parent content.
 */
final class Reverter
{
    public function __construct(
        private Git $git,
        private DenyList $denyList,
        private AdapterInterface $adapter
    ) {
        $this->denyList = $denyList->forUndo();
    }

    /**
     * @param string       $commit The commit to undo.
     * @param string       $parent The revision to restore content from (recorded at apply time).
     * @param list<string> $paths  The paths the change touched, relative to the repo root.
     * @param array<string, string|null> $expectedAfterSha Path => sha256 the live file had when the
     *        change was applied (null: the change deleted it). When omitted it is read from the
     *        commit itself, so the check always runs.
     * @param array<string, string> $beforeSha Path => sha256 of the file this change was made from. A
     *        saved copy that is not that file is never put back: work done on the server would be lost.
     * @param (callable(): void)|null $beforeWriting Called once, after every check and before the first file is written.
     * @return array{commit: string, restored: list<string>, deleted: list<string>, after: list<list<string>>, beside: array<string, array{string, string}>, from: ?string}
     *         `after` is the adapter's follow-up commands as argv arrays. They are NOT run here.
     *         `beside` is each file that kept a later change: its sha256 before this undo and now.
     *         `from` is the commit the site was at before this undo.
     * @throws ConflictException when an uncommitted edit, or a later change, overlaps the revert.
     */
    public function revert(
        string $commit,
        ?string $parent,
        array $paths,
        string $summary,
        string $authorName,
        string $authorEmail,
        ?array $expectedAfterSha = null,
        array $beforeSha = [],
        ?callable $beforeWriting = null
    ): array {
        if ($paths === []) {
            throw new RuntimeException('That change recorded no files, so there is nothing to revert.');
        }

        $clean = [];

        foreach ($paths as $path) {
            $normalised = Stage::cleanRelative((string) $path);

            if ($normalised === null) {
                throw new RuntimeException('Refused at revert time: invalid path ' . $path);
            }

            $clean[] = $normalised;
        }

        $paths = $clean;

        // Steps 1 and 2: conflict checks, before anything is written.
        $dirty = $this->git->dirtyPaths();
        $overlap = [];

        // The file must still be exactly what this change left. If a later change, or a hand
        // edit that was then committed, touched it, writing the old content back would
        // silently discard that work. Where the two are on different lines, only this change's
        // lines come out.
        $without = [];
        $beside = [];
        $seen = [];

        foreach ($paths as $path) {
            $expected = $expectedAfterSha !== null && array_key_exists($path, $expectedAfterSha)
                ? $expectedAfterSha[$path]
                : $this->shaAtCommit($commit, $path);
            $seen[$path] = $live = $this->liveSha($path);

            if ($live === $expected && !array_key_exists($path, $dirty)) {
                continue;
            }

            $bytes = $live === null || $expected === null || self::staged($dirty[$path] ?? '') ? null : $this->without($path, $live, $commit, $parent, $expected);

            if ($bytes === null) {
                $overlap[] = $path;
                continue;
            }

            $without[$path] = $bytes;
            $beside[$path] = [(string) $live, hash('sha256', $bytes)];
        }

        if ($overlap !== []) {
            throw new ConflictException($overlap);
        }

        // Read every previous version first: a git failure must stop the undo before the
        // first file is written, and must never read as "this change created the file".
        $previous = [];

        foreach ($paths as $path) {
            $live = $this->git->root() . '/' . $path;
            $verdict = $this->denyList->mayWrite($live);

            if (!$verdict->allowed) {
                throw new RuntimeException('Refused at revert time: ' . $verdict->reason);
            }

            $previous[$path] = $parent === null ? null : $this->git->fileAt($parent, $path);
        }

        foreach ($paths as $path) {
            if (isset($beforeSha[$path]) && !self::isCopyOf($previous[$path], $beforeSha[$path])) {
                throw new RuntimeException(
                    $path . ' was edited on the server before this change, and that version was not saved, so an '
                    . 'Undo would lose the edit. Nothing has been changed.'
                );
            }
        }

        $used = $this->usedSince($commit, array_replace($previous, $without), $parent);

        if ($used !== null) {
            throw new RuntimeException('Undo stopped: ' . $used[1] . '. Nothing has been changed. Undo the later change first.');
        }

        // Every check has passed and nothing is written yet. What else belongs to the same Undo (a
        // page's words in the CMS) goes first: when it throws, no file is touched.
        if ($beforeWriting !== null) {
            $beforeWriting();
        }

        // An edit made on the server that stays in the file goes into the history too.
        $outside = array_values(array_intersect(array_keys($without), array_map('strval', array_keys($dirty))));

        if ($outside !== []) {
            $this->git->commit('Edits made outside Webgentic, kept before the next change', $authorName, $authorEmail, $outside);
        }

        // Nobody may have written to them while this was worked out.
        foreach ($paths as $path) {
            if ($this->liveSha($path) !== $seen[$path]) {
                throw new ConflictException([$path]);
            }
        }

        // Step 3: write back, path by path.
        $restored = [];
        $deleted = [];
        /** @var list<array{string, ?string, int}> $was Each file as it was before this undo, and its mode. */
        $was = [];

        try {
            foreach ($paths as $path) {
                $live = $this->git->root() . '/' . $path;
                $bytes = is_file($live) ? @file_get_contents($live) : null;

                if ($bytes === false) {
                    throw new RuntimeException('Cannot read ' . $path);
                }

                $was[] = [$path, $bytes, $bytes === null ? 0644 : (@fileperms($live) & 0777)];

                if ($previous[$path] === null) {
                    // The change created this file, so undoing it means removing the file.
                    if ($bytes !== null && !@unlink($live)) {
                        throw new RuntimeException('Cannot delete ' . $path);
                    }
                    $deleted[] = $path;
                    continue;
                }

                Applier::writeAtomic($live, $without[$path] ?? $previous[$path]);
                $restored[] = $path;
            }

            // Step 4: a new commit. The undone commit stays in history, so the log reads "done,
            // then undone" with no gap.
            $touched = array_merge($restored, $deleted);
            $info = $this->git->commitInfo($commit);
            $message = 'Undo: ' . ($summary !== '' ? $summary : ($info['subject'] ?? $commit))
                . "\n\nReverts " . substr($commit, 0, 12) . '.';

            $from = $this->git->headCommit();
            $newCommit = $this->git->commit($message, $authorName, $authorEmail, $touched);
        } catch (Throwable $failure) {
            $left = $this->putBack($was);

            throw $left === [] ? $failure : LeftChangedException::after($failure, $left);
        }

        return [
            'commit' => $newCommit,
            'restored' => $restored,
            'deleted' => $deleted,
            'after' => $this->adapter->afterApply($touched),
            'beside' => $beside,
            'from' => $from,
        ];
    }

    /**
     * An undo that stopped half way leaves every file as it found it.
     *
     * @param list<array{string, ?string, int}> $was
     * @return list<string> the files that could not be put back
     */
    private function putBack(array $was): array
    {
        $left = [];

        foreach (array_reverse($was) as [$path, $bytes, $mode]) {
            $live = $this->git->root() . '/' . $path;

            try {
                if ($bytes !== null) {
                    Applier::writeAtomic($live, $bytes);
                    @chmod($live, $mode);
                } elseif (is_file($live) && !@unlink($live)) {
                    $left[] = $path;
                }

                $this->git->tryRun(['add', '-A', '--', $path]);
            } catch (Throwable $error) {
                $left[] = $path;
                error_log('Webgentic: could not put ' . $path . ' back: ' . $error->getMessage());
            }
        }

        return $left;
    }

    /**
     * The live file with this change's own lines taken out and everything later kept, or null
     * when that cannot be known to be right:
     *
     *  - both changed the same lines, or the change made or deleted the file;
     *  - it is not a kind of file whose names can be read here;
     *  - a name this change brought in (a function, a variable, a CSS variable) is still used, or
     *    a line that would come back uses a name a later change took away, or brings back one a
     *    later change has made again (a function declared twice stops the site);
     *  - it added, removed or changed how to call a function, or which files are included;
     *  - the result does not parse, or the security rules find something the live file has not.
     *
     * Other files are looked at in usedSince().
     */
    private function without(string $path, string $liveSha, string $commit, ?string $parent, string $afterSha): ?string
    {
        $kind = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'inc', 'php', 'phtml', 'phar', 'pht', 'phps', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8' => 'php',
            'html', 'htm' => 'html',
            'css' => 'css',
            'js', 'mjs' => 'js',
            'txt', 'md' => 'text',
            default => null,
        };

        if ($kind === null || $parent === null) {
            return null;
        }

        $before = $this->git->fileAt($parent, $path);
        $after = $this->git->fileAt($commit, $path);
        $live = @file_get_contents($this->git->root() . '/' . $path);

        if ($before === null || !self::isCopyOf($after, $afterSha) || $live === false || hash('sha256', $live) !== $liveSha) {
            return null;
        }

        $result = $this->git->combine($live, (string) $after, $before);

        if ($result === null || $result === $live) {
            return null;
        }

        [$was, $had, $now] = [self::names($kind, $before), self::names($kind, (string) $after), self::names($kind, $live)];
        $gone = array_diff_key($had, $was) + array_diff_key($had, $now);

        if (array_intersect_key(array_diff_key($was, $had), $now) !== [] || ($kind === 'php' && self::outside($before) !== self::outside((string) $after))) {
            return null;
        }

        foreach (array_keys($gone) as $name) {
            if (preg_match('/(?<!\w)' . preg_quote((string) $name, '/') . '(?!\w)/i', $result) === 1) {
                return null;
            }
        }

        $found = static fn (string $code): array => $kind === 'php' || $kind === 'js' ? SecurityRules::findings($path, $code) : [];

        if (array_filter(SecurityRules::added($found($result), $found($live), $kind === 'php'), static fn (array $one): bool => $one['new']) !== []) {
            return null;
        }

        try {
            $broken = match ($kind) {
                'php' => \PhpToken::tokenize($result, TOKEN_PARSE) === [],
                'css' => SyntaxCheck::css($path, $result)['status'] === SyntaxCheck::FAILED,
                'js' => SyntaxCheck::js($path, $result)['status'] === SyntaxCheck::FAILED,
                default => false,
            };
        } catch (\ParseError) {
            return null;
        }

        return $broken ? null : $result;
    }

    /**
     * Whether a file that changed after this one has come to use a function, a class, a constant or
     * a CSS variable that the undo would take away. A file of the change itself is read as the undo
     * would leave it, with the later edits it keeps.
     *
     * @param array<string, string|null> $becomes What each file of the change would be; null for none.
     * @return array{string, string}|null the file of the change, and what uses it in words
     */
    private function usedSince(string $commit, array $becomes, ?string $parent): ?array
    {
        $brought = $stays = $gone = [];

        foreach ($becomes as $path => $bytes) {
            $brought += array_fill_keys(array_keys(self::brings((string) $path, (string) $this->git->fileAt($commit, (string) $path))), (string) $path);
            $stays += self::brings((string) $path, (string) $bytes);
        }

        foreach (array_diff_key($brought, $stays) as $name => $path) {
            $gone[self::word((string) $name)] = [(string) $name, $path];
        }

        foreach ($gone === [] ? [] : $this->git->changedSince($commit) as $other) {
            $live = $this->git->root() . '/' . $other;
            $own = array_key_exists($other, $becomes);

            if (preg_match('/\.(?:php|phtml|inc|css|html?|twig)$/i', $other) !== 1 || (!$own && (!is_file($live) || is_link($live)))) {
                continue;
            }

            $code = $own ? (string) $becomes[$other] : @file_get_contents($live);

            if ($code === false) {
                [$name, $path] = $gone[array_key_first($gone)];

                return [$path, basename($other) . ' cannot be read, and may use ' . $name . ', which this change brought in'];
            }

            $uses = self::uses($other, $code, $gone);
            $before = $uses === [] ? [] : self::uses($other, (string) $this->git->fileAt($own ? (string) $parent : $commit, $other), $gone);

            foreach ($uses as $name => $lines) {
                // A file that used it on the same lines before the change does not depend on it.
                if ($lines !== ($before[$name] ?? [])) {
                    return [$gone[$name][1], basename($other) . ' uses ' . $gone[$name][0] . ', which this change brought in'];
                }
            }
        }

        return null;
    }

    /** A name as it is compared: one of PHP in small letters and without its namespace, one of CSS as it is. */
    private static function word(string $name): string
    {
        return str_starts_with($name, '--') ? $name : strtolower(substr($name, (int) strrpos('\\' . $name, '\\')));
    }

    /**
     * The lines of a file that use each of these names. A comment is no use, nor is a method of
     * that name, nor a word a visitor reads.
     *
     * @param array<string, mixed> $names by word()
     * @return array<string, list<string>>
     */
    private static function uses(string $path, string $code, array $names): array
    {
        // Most files hold none of them, and are not read any further.
        $low = strtolower($code);
        $names = array_filter($names, static fn (int|string $name): bool => str_contains($low, strtolower((string) $name)), ARRAY_FILTER_USE_KEY);

        if ($names === []) {
            return [];
        }

        $kind = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $php = !in_array($kind, ['css', 'twig'], true) && str_contains($code, '<?');
        // Read token by token, a file this long would take too much memory, and PHP that does not
        // know `<?` would see no code there.
        $whole = $php && (strlen($code) > 2000000 || (!ini_get('short_open_tag') && preg_match('/<\?(?!php\b|=|xml\b)/i', $code) === 1));
        $text = match ($kind) {
            'css' => preg_replace('~/\*.*?\*/~s', '', $code) ?? $code,
            'twig' => preg_replace('~\{#.*?#\}~s', '', $code) ?? $code,
            default => $code,
        };
        $uses = [];

        if ($whole) {
            // What is a comment there is not known: any change to a file that speaks of the name counts.
            foreach (array_keys($names) as $name) {
                if (preg_match('/(?<![\w\x80-\xff])' . preg_quote((string) $name, '/') . '(?![\w\x80-\xff])/i', $code) === 1) {
                    $uses[$name] = [hash('sha256', $code)];
                }
            }
        } elseif ($php) {
            $all = \PhpToken::tokenize($code);
            $text = implode('', array_map(static fn (\PhpToken $t): string => $t->is([T_COMMENT, T_DOC_COMMENT]) ? "\n" : $t->text, $all));
            $tokens = array_values(array_filter($all, static fn (\PhpToken $t): bool => !$t->isIgnorable()));
            $lines = preg_split('/\r\n|\r|\n/', $code) ?: [];

            foreach ($tokens as $at => $token) {
                [$last, $next] = [$tokens[$at - 1] ?? null, $tokens[$at + 1] ?? null];
                // Its own function or constant of that name; `use function demo as other` is a use.
                $made = ($last?->is(T_FUNCTION) === true && $next?->is('(') === true) || ($last?->is(T_CONST) === true && $next?->is('=') === true);
                $name = !$made && $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])
                    && $last?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) !== true ? $token->text : '';

                // 'my_filter' and 'Shop::price' name what is to be called; a sentence in quotes does not.
                if ($token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/^[\'"]([\w\x80-\xff\\\\]+)(?:::\w+)?[\'"]$/', $token->text, $quoted) === 1) {
                    $name = $quoted[1];
                }

                if (isset($names[self::word($name)])) {
                    $uses[self::word($name)][] = trim($lines[$token->line - 1] ?? '');
                }
            }
        }

        // `--brand: red` gives it a value and is no use of it.
        $pattern = '/(?<![\w-])--[\w-]++(?!\s*:)' . ($kind === 'twig' ? '|[\w\x80-\xff]+' : '') . '/';

        foreach (preg_split('/[;{}\n]+/', $text) ?: [] as $piece) {
            preg_match_all($pattern, $piece, $found);

            foreach (array_intersect_key($names, array_flip(array_map(self::word(...), $found[0]))) as $name => $one) {
                $uses[$name][] = trim($piece);
            }
        }

        return $uses;
    }

    /**
     * What a file has that others can use by name. Not its methods: which object one is called on
     * is not known here.
     *
     * @return array<string, true>
     */
    private static function brings(string $path, string $code): array
    {
        $names = [];

        if (preg_match('/\.css$/i', $path) === 1) {
            preg_match_all('/(--[\w-]+)\s*:/', $code, $found);

            return array_fill_keys($found[1], true);
        }

        if (preg_match('/\.(?:php|phtml|inc)$/i', $path) !== 1) {
            return [];
        }

        $tokens = array_values(array_filter(\PhpToken::tokenize($code), static fn (\PhpToken $t): bool => !$t->isIgnorable()));
        // How deep the brackets are, and at which depths a class is open.
        [$depth, $classes, $class] = [0, [], false];

        foreach ($tokens as $at => $token) {
            $next = $tokens[$at + 1] ?? null;

            if ($token->is(['{', T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;

                if ($class) {
                    [$classes[], $class] = [$depth, false];
                }
            } elseif ($token->is('}')) {
                if (end($classes) === $depth) {
                    array_pop($classes);
                }

                $depth--;
            } elseif ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && ($tokens[$at - 1] ?? null)?->is(T_DOUBLE_COLON) !== true) {
                $class = true;

                if ($next?->is(T_STRING) === true) {
                    $names[$next->text] = true;
                }
            } elseif ($token->is([T_FUNCTION, T_CONST]) && $classes === []) {
                $next = $next?->is('&') === true ? $tokens[$at + 2] ?? null : $next;

                if ($next?->is(T_STRING) === true) {
                    $names[$next->text] = true;
                }
            } elseif ($token->is(T_STRING) && strtolower($token->text) === 'define' && ($tokens[$at + 2] ?? null)?->is(T_CONSTANT_ENCAPSED_STRING) === true) {
                $names[trim($tokens[$at + 2]->text, '\'"')] = true;
            }
        }

        unset($names['']);

        return $names;
    }

    /** Whether git has been told to record something else than the file holds, by hand. */
    private static function staged(string $code): bool
    {
        return $code !== '' && !in_array($code[0], [' ', '?'], true);
    }

    /**
     * What other lines rely on without a name of their own to look for: how each function of the
     * file is called, what its classes build on, and the files it includes.
     *
     * @return array<string, list<string>>
     */
    private static function outside(string $code): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), static fn (\PhpToken $t): bool => !$t->isIgnorable()));
        $out = [];

        foreach ($tokens as $at => $token) {
            $included = $token->is([T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE]);

            if (!$included && !$token->is([T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_EXTENDS, T_IMPLEMENTS, T_USE])) {
                continue;
            }

            for ($text = '', $i = $at; isset($tokens[$i]) && !$tokens[$i]->is(['{', ';', T_CLOSE_TAG]); $i++) {
                $text .= ' ' . $tokens[$i]->text;
            }

            // One more function, or one fewer, counts too: another file may call it.
            $named = $token->is(T_FUNCTION) && ($tokens[$at + 1] ?? null)?->is(T_STRING) === true ? 'function ' . strtolower($tokens[$at + 1]->text) : '';
            $out[$included ? 'include' : ($named !== '' ? $named : 'other')][] = $text;
        }

        ksort($out);

        return $out;
    }

    /**
     * The names in a file that another line could depend on. Words a visitor reads are not names.
     *
     * @return array<string, true>
     */
    private static function names(string $kind, string $bytes): array
    {
        if ($kind === 'text') {
            return [];
        }

        $code = $kind === 'js' ? $bytes : '';

        if ($kind === 'php') {
            foreach (\PhpToken::tokenize($bytes) as $token) {
                if ($token->is([T_STRING, T_VARIABLE, T_STRING_VARNAME, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_CONSTANT_ENCAPSED_STRING])) {
                    // A name can be passed in quotes ('my_filter'); a sentence in quotes is not one.
                    $code .= ' ' . (preg_match('/^[\'"]?[$\w\\\\:-]+[\'"]?$/', $token->text) === 1 ? $token->text : '');
                }
            }
        }

        if ($kind === 'php' || $kind === 'html') {
            preg_match_all('/<script\b.*?(?:<\/script>|\z)/is', $bytes, $scripts);
            $code .= ' ' . implode(' ', $scripts[0]);
        }

        preg_match_all('/[A-Za-z_\x80-\xff][\w\x80-\xff]*/', $code, $words);
        preg_match_all('/--[\w-]+|(?<=@keyframes )\s*[\w-]+|(?<=@layer )\s*[\w-]+/', $kind === 'js' ? '' : $bytes, $styles);

        return array_fill_keys(array_map('trim', array_merge($words[0], $styles[0])), true);
    }

    /**
     * Whether saved bytes are the file with this hash. Git may have kept a file with the other
     * kind of line endings (a site's own .gitattributes), which is still the same file.
     */
    private static function isCopyOf(?string $bytes, string $sha): bool
    {
        if ($bytes === null) {
            return false;
        }

        $unix = str_replace("\r\n", "\n", $bytes);

        return in_array($sha, [hash('sha256', $bytes), hash('sha256', $unix), hash('sha256', str_replace("\n", "\r\n", $unix))], true);
    }

    /**
     * The files of a change whose state before it was never saved (edited on the server first).
     *
     * @param array<string, string> $beforeSha As for revert().
     * @return list<string>
     */
    public function unsavedBefore(?string $parent, array $beforeSha): array
    {
        return array_values(array_filter(
            array_map('strval', array_keys($beforeSha)),
            fn (string $path): bool => !self::isCopyOf($parent === null ? null : $this->git->fileAt($parent, $path), $beforeSha[$path])
        ));
    }

    /**
     * What an undo would do to each file, without writing anything: the same checks revert()
     * makes before its first write, one answer per file.
     *
     *  - ready:   the file is exactly what the change left, so it can be put back. With
     *             `beside`, a later change or edit is on other lines of it, and that one stays.
     *  - unsaved: the file was edited on the server, on this change's own lines or near them.
     *  - changed: a later change, or a saved edit, touched the file since.
     *  - used:    another file that changed since uses something this change brought in (`why`).
     *  - refused: the site no longer allows Webgentic to write this file.
     *
     * @param list<string>               $paths
     * @param array<string, string|null> $expectedAfterSha As for revert().
     * @return list<array{path: string, state: string, beside?: true, why?: string}>
     */
    public function check(string $commit, array $paths, ?array $expectedAfterSha = null, ?string $parent = null): array
    {
        $dirty = $this->git->dirtyPaths();
        $result = $becomes = [];

        foreach ($paths as $path) {
            $normalised = Stage::cleanRelative((string) $path);

            if ($normalised === null) {
                $result[] = ['path' => (string) $path, 'state' => 'refused'];
                continue;
            }

            $expected = $expectedAfterSha !== null && array_key_exists($normalised, $expectedAfterSha)
                ? $expectedAfterSha[$normalised]
                : $this->shaAtCommit($commit, $normalised);

            $live = $this->liveSha($normalised);
            $without = $live !== null && $expected !== null && !self::staged($dirty[$normalised] ?? '') && ($live !== $expected || array_key_exists($normalised, $dirty))
                ? $this->without($normalised, $live, $commit, $parent, $expected) : null;
            $beside = $without !== null;
            $becomes[$normalised] = $without ?? ($parent === null ? null : $this->git->fileAt($parent, $normalised));

            $state = match (true) {
                array_key_exists($normalised, $dirty) && !$beside => 'unsaved',
                $live !== $expected && !$beside => 'changed',
                !$this->denyList->mayWrite($this->git->root() . '/' . $normalised)->allowed => 'refused',
                default => 'ready',
            };

            $result[] = ['path' => $normalised, 'state' => $state] + ($beside && $state === 'ready' ? ['beside' => true] : []);
        }

        $used = array_unique(array_column($result, 'state')) === ['ready'] ? $this->usedSince($commit, $becomes, $parent) : null;

        foreach ($used === null ? [] : $result as $at => $file) {
            if ($file['path'] === $used[0]) {
                $result[$at] = ['path' => $file['path'], 'state' => 'used', 'why' => $used[1]];
            }
        }

        return $result;
    }

    private function shaAtCommit(string $commit, string $path): ?string
    {
        $bytes = $this->git->fileAt($commit, $path);

        return $bytes === null ? null : hash('sha256', $bytes);
    }

    /** sha256 of the live file, null when absent. A link or directory is refused. */
    private function liveSha(string $path): ?string
    {
        $live = $this->git->root() . '/' . $path;
        $stat = @lstat($live);

        if ($stat === false) {
            return null;
        }

        if (($stat['mode'] & 0170000) !== 0100000) {
            throw new RuntimeException($path . ' is a link or a directory on the site, so it cannot be restored here.');
        }

        $bytes = @file_get_contents($live);

        if ($bytes === false) {
            throw new RuntimeException('Cannot read ' . $path . ' on the site.');
        }

        return hash('sha256', $bytes);
    }
}
