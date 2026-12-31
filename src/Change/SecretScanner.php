<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * Refuses a diff that contains a credential. See docs/threat-model.md, T2.
 *
 * A turn's only output is a diff that the owner approves. This class checks that diff for
 * secrets before it is shown or applied. A refused diff is neither displayed nor applied, and
 * is logged with the name of the rule that matched, never the matched text.
 *
 * This only catches accidents, such as a token pasted into a file or a careless prompt
 * injection. It does not stop a determined one: a secret can be split with concatenation,
 * encoded twice, spelled out or hidden in an image. What keeps the credential away from a turn
 * is that the turn runs as a different Unix user from the one that holds it.
 *
 * It is also not a scanner for the site's own code. wp-config.php holds database credentials
 * legitimately, and no adapter allows writes to it, so it cannot appear in a diff.
 */
final class SecretScanner
{
    /**
     * Each rule is a name and a pattern. The name is what gets logged and shown; the matched
     * bytes are never recorded anywhere, because recording them is the leak.
     *
     * @var array<string, string>
     */
    private const RULES = [
        // Anthropic API keys and OAuth tokens, old and new formats.
        'anthropic-api-key' => '/\bsk-ant-(?:api|sid)[0-9]{2}-[A-Za-z0-9_\-]{20,}/',
        'anthropic-oauth-token' => '/\b(?:sk-ant-oat|oat01-)[A-Za-z0-9_\-]{20,}/',
        'openai-key' => '/\bsk-(?:proj-)?[A-Za-z0-9]{32,}/',
        'google-api-key' => '/\bAIza[0-9A-Za-z_\-]{35}/',
        'aws-access-key' => '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/',
        'aws-secret-key' => '/aws_secret_access_key\s*[:=]\s*["\']?[A-Za-z0-9\/+]{40}/i',
        'github-token' => '/\b(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{20,})/',
        'slack-token' => '/\bxox[baprs]-[A-Za-z0-9\-]{10,}/',
        'stripe-key' => '/\b(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{20,}/',
        'private-key-block' => '/-----BEGIN (?:RSA |EC |OPENSSH |PGP |DSA |ENCRYPTED )?PRIVATE KEY(?: BLOCK)?-----/',
        'jwt' => '/\beyJ[A-Za-z0-9_\-]{10,}\.eyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}/',
        // A reference to a process's own environment or to the credential file is refused even
        // when no token is present, because that is how a token would be read out.
        'proc-environ-read' => '#/proc/(?:self|\d+)/environ#',
        'claude-credentials-path' => '/\.claude\/\.credentials\.json/',
    ];

    /** @var list<string> SHA-256 hashes of files whose literal content must never appear. */
    private array $forbiddenContentHashes = [];

    /** @var list<string> */
    private array $forbiddenLiterals = [];

    /**
     * Register the install's own credential file so its literal bytes are refused even if its
     * format changes and no pattern above matches it.
     *
     * The whole file is hashed. Long tokens from it are kept in memory so that a partial copy is
     * also caught.
     */
    public function addCredentialFile(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $content = (string) @file_get_contents($path);

        if (trim($content) === '') {
            return;
        }

        $this->forbiddenContentHashes[] = hash('sha256', trim($content));

        // Any run of 24+ non-trivial characters from the credential file is enough to match a
        // partial copy. Short fragments are skipped: a JSON brace is not a secret.
        foreach (preg_split('/["\s,{}:\[\]]+/', $content) ?: [] as $token) {
            if (strlen($token) >= 24) {
                $this->forbiddenLiterals[] = $token;
            }
        }
    }

    /** Register an extra literal (used by tests and by the doctor's self-check). */
    public function addForbiddenLiteral(string $literal): void
    {
        if (strlen($literal) >= 8) {
            $this->forbiddenLiterals[] = $literal;
        }
    }

    /**
     * Scan a set of diffs.
     *
     * Added and removed lines are scanned. A file that is binary by extension has no lines, so
     * its whole bytes are scanned. Context lines are not: a secret already in the live file is
     * the owner's existing problem, and refusing every diff of a file with an API key in it
     * would make the tool unusable on that site.
     *
     * The raw bytes are scanned, not the display text, so truncation or control-character
     * substitution in the diff cannot hide anything.
     *
     * @param list<FileDiff> $diffs
     * @return list<array{path: string, rule: string, side: string}> Empty means clean.
     */
    public function scanDiffs(array $diffs): array
    {
        $findings = [];

        foreach ($diffs as $diff) {
            $sides = ['added' => $diff->addedText, 'removed' => $diff->removedText];

            if ($diff->addedText === null && !$diff->isBinary) {
                // A diff built by hand, with no raw text: fall back to the display text.
                $addedOnly = '';

                foreach (explode("\n", $diff->unified) as $line) {
                    if ($line !== '' && $line[0] === '+') {
                        $addedOnly .= substr($line, 1) . "\n";
                    }
                }
                $sides['added'] = $addedOnly;
            }

            foreach ($sides as $side => $text) {
                foreach ($this->scanText((string) $text) as $rule) {
                    $findings[] = ['path' => $diff->path, 'rule' => $rule, 'side' => $side];
                }
            }
        }

        return $findings;
    }

    /**
     * Scan raw text.
     *
     * Three views of the same bytes are checked: the text as it is, the text with line breaks
     * removed (a token split across lines), and the decoded form of every long base64 or hex
     * run in it.
     *
     * @return list<string> Rule names that matched. Never the matched text.
     */
    public function scanText(string $text): array
    {
        if ($text === '') {
            return [];
        }

        // Also with its line breaks out: a key, or the base64 of one, is often wrapped.
        $views = strpbrk($text, "\r\n") === false ? [$text] : [$text, str_replace(["\r", "\n"], '', $text)];
        $matched = [];
        $unread = false;

        foreach ($views as $view) {
            $matched += array_flip($this->matchView($view));

            foreach ($this->decodedRuns($view, $unread) as $decoded) {
                $matched += array_flip($this->matchView($decoded));
            }
        }

        // What was not read cannot be called clean.
        if ($unread) {
            $matched['too-much-encoded-text-to-read'] = 0;
        }

        return array_keys($matched);
    }

    /** @return list<string> */
    private function matchView(string $text): array
    {
        $matched = [];

        foreach (self::RULES as $name => $pattern) {
            // A pattern that gave up on this text has not found it clean.
            if (preg_match($pattern, $text) !== 0) {
                $matched[] = $name;
            }
        }

        foreach ($this->forbiddenLiterals as $literal) {
            if (str_contains($text, $literal)) {
                $matched[] = 'install-credential-bytes';
                break;
            }
        }

        if ($this->forbiddenContentHashes !== []) {
            $hash = hash('sha256', trim($text));
            if (in_array($hash, $this->forbiddenContentHashes, true)) {
                $matched[] = 'install-credential-bytes';
            }
        }

        return $matched;
    }

    /**
     * Decoded bytes of every base64 and hex run of 32 or more characters.
     *
     * Bounded by the bytes decoded, not by the number of runs: a limit on the number would let
     * anyone hide a key behind enough harmless runs.
     *
     * @param bool $unread Set when there was more than the limit, or a run could not be read.
     *
     * @return list<string>
     */
    private function decodedRuns(string $text, bool &$unread): array
    {
        $decoded = [];
        $left = self::MOST_ENCODED;

        foreach (['/[A-Za-z0-9+\/_\-]{32,}={0,2}/', '/(?:[0-9a-fA-F]{2}){16,}/'] as $at => $pattern) {
            if (preg_match_all($pattern, $text, $runs) === false) {
                $unread = true;
                continue;
            }

            foreach ($runs[0] as $run) {
                $left -= strlen($run);

                if ($left < 0) {
                    $unread = true;

                    return $decoded;
                }

                $bytes = $at === 0 ? base64_decode(strtr($run, '-_', '+/'), false) : hex2bin($run);

                if (is_string($bytes) && $bytes !== '') {
                    $decoded[] = $bytes;
                }
            }
        }

        return $decoded;
    }
    /** The most encoded text one scan decodes, in bytes. */
    private const MOST_ENCODED = 8388608;

    /** The most files looked at, and the largest, when looking for a site's own passwords. */
    private const MOST_FILES = 5000;
    private const LARGEST = 262144;
    private const HOLDERS = [...SyntaxCheck::PHP, 'ini', 'yml', 'yaml', 'conf', 'cfg', 'config', 'json', 'xml', 'properties', 'toml', 'txt'];
    private const UNSEARCHED = ['vendor', 'cache', 'tmp'];
    private const CODE = SyntaxCheck::PHP;

    /**
     * A name that a password or a key is kept under, once camelCase is split: any name that ends
     * in a password word, or in one of the names for a key.
     */
    private const SECRET_NAME = '/(?:^|[_.\-]|admin|user|root|site|my|db|database|smtp|mail|imap|mysql|ftp)pass$|(?:passwd|password|pwd)$'
        . '|(?:secret|secret_?key|api_?key|private_?key|auth_?key|access_?key|(?:api|auth|access)_?token)$/i';

    /**
     * Names that end that way and hold a function's or a field's name, or a form's label. A plain
     * variable called $newPassword is no label, so the second list is not asked of one.
     */
    private const NOT_SECRET_NAME = '/(?:^|[_.\-])(?:set|reset|check|verify|validate|change|update|forgot|forgotten|lost|show|hide|require|requires|generate|hash|get|retrieve|send|has|is|use|allow|protect|remember)[_.\-]?(?:pass|passwd|password|pwd)$/i';

    private const LABEL_NAME = '/(?:^|[_.\-])(?:confirm|new|old|current|repeat)[_.\-]?(?:pass|passwd|password|pwd)$/i';

    /** Where each call that connects takes its password, counted from nought. */
    private const CONNECTS = [
        'pdo' => 2, 'mysqli' => 2, 'mysqli_connect' => 2, 'mysql_connect' => 2, 'mysql_pconnect' => 2,
        'mysqli_real_connect' => 3, 'real_connect' => 2, 'ldap_bind' => 2, 'ftp_login' => 2,
    ];

    /** Folders the AI is refused anyway, so leaving them out leaves nothing unlooked at. */
    private const REFUSED = ['.git', '.svn', '.hg', 'node_modules'];

    /** @var array<string, array{string, bool}> What each file was last found to hold, by its times and size. */
    private static array $seen = [];

    /**
     * The files of a website that hold a password or a key, whatever they are called. For a plain
     * PHP site, where no file name says which that is. Nearest the top first, and bounded:
     * 'complete' is false when something was not looked at: too many files, one too large or
     * unreadable, or a folder left out. Files that are no kind of settings or code are not opened.
     *
     * @return array{files: list<string>, complete: bool} Paths from the root.
     */
    public static function credentialFiles(string $root): array
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $folders = [''];
        $scanner = new self();
        [$found, $looked, $complete] = [[], 0, true];

        // A long-running service would otherwise judge a changed file by what it was.
        clearstatcache();

        for ($at = 0; $at < count($folders); $at++) {
            $names = @scandir($root . '/' . $folders[$at]);

            if ($names === false) {
                $complete = false;
                continue;
            }

            foreach ($names as $name) {
                $relative = ltrim($folders[$at] . '/' . $name, '/');
                $path = $root . '/' . $relative;

                if ($name === '.' || $name === '..') {
                    continue;
                }

                if (is_dir($path)) {
                    if (in_array($name, self::REFUSED, true)) {
                        continue;
                    }

                    if (is_link($path) || in_array($name, self::UNSEARCHED, true)) {
                        $complete = false;
                    } else {
                        $folders[] = $relative;
                    }
                    continue;
                }

                $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

                if (!is_file($path) || !in_array($extension, self::HOLDERS, true)) {
                    continue;
                }

                $size = (int) @filesize($path);

                if ($looked >= self::MOST_FILES || $size > self::LARGEST) {
                    $complete = false;
                    continue;
                }

                $looked++;
                $times = [(int) @filemtime($path), (int) @filectime($path)];
                $mark = implode(' ', $times) . ' ' . $size;
                $was = self::$seen[$path] ?? null;

                if ($was === null || $was[0] !== $mark) {
                    $text = @file_get_contents($path);

                    // What cannot be read here is kept from the AI, and asked again next time.
                    if ($text === false) {
                        [$found[], $complete] = [$relative, false];
                        continue;
                    }

                    $was = [$mark, $scanner->holds($text, $extension)];

                    // Written this very moment, it could change again and look the same.
                    if (time() - max($times) > 2) {
                        self::$seen[$path] = $was;
                    }
                }

                if ($was[1]) {
                    $found[] = $relative;
                }
            }
        }

        return ['files' => $found, 'complete' => $complete];
    }

    /** Whether a file's words hold a password or a key that is written out. */
    private function holds(string $text, string $extension): bool
    {
        if (preg_match('/pass|pwd|secret|key|token|mysql|pdo|_connect|ldap_bind|ftp_login|:\/\/|sk[-_]|AKIA|BEGIN|eyJ|AIza|gh[pousr]_|xox/i', $text) !== 1) {
            return false;
        }

        // The two rules about where a token is kept are no password of this site's.
        if (array_diff($this->matchView($text), ['proc-environ-read', 'claude-credentials-path']) !== []) {
            return true;
        }

        // Every address with a user and a password, not only the first: an example often leads.
        preg_match_all('~\b(?:mysql|mysqli|pgsql|postgres|postgresql|smtps?|ftps?|sftp|rediss?|mongodb(?:\+srv)?|amqps?)://[^\s:/\'"]*:([^\s@/\'"${}]{3,})@~i', $text, $addresses);

        foreach ($addresses[1] as $password) {
            if (preg_match('/^(?:pass|password|secret|x+|\*+)$/i', $password) !== 1) {
                return true;
            }
        }

        // <?xml is no PHP. A settings file may carry a PHP line that stops it being served, so it
        // is read both ways.
        $php = preg_match('/<\?(?!xml\b)/i', $text) === 1;

        if (self::onOneLine($text)) {
            return true;
        }

        if ((!in_array($extension, self::CODE, true) || !$php || str_starts_with(ltrim($text), ';')) && self::settings($text, $extension)) {
            return true;
        }

        return $php && self::code($text, $extension);
    }

    /** "Server=db;User=shop;Password=x", as PDO, ASP.NET and others write it. A query asks with ":x". */
    private static function onOneLine(string $text): bool
    {
        $line = '~\b(?:host|server|data source|user id|username|user|uid|dbname|database)\s*=[^\n"\'&()]{0,300}?'
            . '\b(?:password|pwd)\s*=\s*([^;:,\s"\'<>()${}&%?][^;,\s"\'<>()]{2,}+)(?!\([^;\n]*\))~i';
        $query = '/\bselect\b.*\bfrom\b|\binsert\s+into\b|\bupdate\b.*\bset\b|\bwhere\s+[\w.`]+\s*=/i';
        preg_match_all($line, $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($found as [, [$value, $at]]) {
            // Only what stands before the password, with no quote or ";" between, says that it is a query.
            $before = substr($text, max(0, $at - 600), min($at, 600));
            $before = substr($before, strlen($before) - strcspn(strrev($before), "\n\"';"));

            // A question to a database, a word for "no value", or a constant kept elsewhere.
            if (
                preg_match($query, $before) !== 1
                && preg_match('/^(?:pass|password|secret|null|none|nil|undefined|false|true|x+|\*+)$|^(?-i:[A-Z][A-Z_]+)$/i', $value) !== 1
            ) {
                return true;
            }
        }

        return false;
    }

    /** Settings written as name = value, name: value, <name>value or JSON. */
    private static function settings(string $text, string $extension): bool
    {
        $pairs = [];
        $json = $extension === 'json' ? json_decode($text, true) : null;

        if (is_array($json)) {
            array_walk_recursive($json, static function (mixed $value, int|string $name) use (&$pairs): void {
                if (is_string($value)) {
                    $pairs[] = [(string) $name, $value];
                }
            });
        }

        $quoted = '(?:"((?:[^"\\\\\n]|\\\\.){3,200})"|\'([^\'\n]{3,200})\'';

        foreach (
            [
            // One on a line: a quoted value of any characters, or any run without a space.
            '/^[ \t]*(?:export[ \t]+)?["\']?([\w.\-]+)["\']?[ \t]*[:=][ \t]*' . $quoted . '|((?:[^\s"\'\[{]|[\[{](?![^\n]*[\]}][ \t]*,?[ \t]*\r?$))\S{2,199}?))[ \t]*,?[ \t]*(?:[ \t][#;].*)?\r?$/m',
            // Several on a line: {"password": "x"}.
            '/[{,][ \t]*["\']?([\w.\-]+)["\']?[ \t]*:[ \t]*' . $quoted . ')/',
            '/<(?:[\w\-]+:)?([\w.\-]+)[^<>]{0,200}>\s*(?:<!\[CDATA\[([^\n]{3,200}?)\]\]>|([^<>\n]{3,200}?))\s*<\//',
            ] as $pattern
        ) {
            preg_match_all($pattern, $text, $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                $pairs[] = [$match[1], implode('', array_slice($match, 2))];
            }
        }

        // <add key="SmtpPassword" value="x"/> and <connection password="x"/>
        if ($extension === 'xml' || $extension === 'config') {
            preg_match_all('/\b([\w.\-]+)\s*=\s*"([^"\n]{3,200})"/', $text, $said, PREG_SET_ORDER);
            preg_match_all('/\b(?:name|key)\s*=\s*"([\w.\-]+)"\s+value\s*=\s*"([^"\n]{3,200})"/i', $text, $named, PREG_SET_ORDER);

            foreach ([...$said, ...$named] as [, $name, $value]) {
                $pairs[] = [$name, $value];
            }
        }

        foreach ($pairs as [$name, $value]) {
            if (self::secret($name, $value)) {
                return true;
            }
        }

        return false;
    }

    /** A password written out in PHP. */
    private static function code(string $text, string $extension): bool
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($text), static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])));
        $word = static fn (?\PhpToken $t): string => $t === null ? '' : trim(ltrim($t->text, '$'), '\'"');

        foreach ($tokens as $i => $token) {
            // Settings below a line of PHP that only stops the file being served.
            if ($token->is(T_INLINE_HTML) && !str_contains($token->text, '<') && self::settings($token->text, $extension)) {
                return true;
            }

            $called = strtolower(ltrim($token->text, '\\'));

            // mysqli_connect(host, user, 'password') and its like.
            if (($tokens[$i + 1] ?? null)?->is('(') === true && (isset(self::CONNECTS[$called]) || $called === 'pg_connect' || $called === 'pg_pconnect')) {
                for ($j = $i + 2, $depth = 0, $argument = 0; isset($tokens[$j]) && $depth >= 0; $j++) {
                    $depth += $tokens[$j]->is(['(', '[']) ? 1 : ($tokens[$j]->is([')', ']']) ? -1 : 0);
                    $argument += $depth === 0 && $tokens[$j]->is(',') ? 1 : 0;

                    if (!$tokens[$j]->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                        continue;
                    }

                    if (isset(self::CONNECTS[$called])) {
                        if ($depth === 0 && $argument === self::CONNECTS[$called] && $tokens[$j]->is(T_CONSTANT_ENCAPSED_STRING) && strlen($tokens[$j]->text) > 2) {
                            return true;
                        }
                    } elseif (preg_match('/\bpassword\s*=\s*\\\\?\'?([^\s\'"$\\\\]{3,})/i', $tokens[$j]->text) === 1) {
                        return true;
                    }
                }
            }

            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && self::secret(self::nameFor($tokens, $i, $word), substr($token->text, 1, -1), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The name a written value is given to: $db['password'] = 'x', define('DB_PASSWORD', 'x'),
     * env('DB_PASSWORD', 'x'), setPassword('x'), password: 'x', either side of a choice, and what
     * a password is compared with. A plain variable keeps its "$".
     *
     * @param list<\PhpToken> $tokens
     * @param \Closure(?\PhpToken): string $word
     */
    private static function nameFor(array $tokens, int $at, \Closure $word): string
    {
        $before = $tokens[$at - 1] ?? null;
        $named = static function (int $sign) use ($tokens, $word): string {
            $name = $tokens[$sign - 1] ?? null;

            if ($name?->is(T_VARIABLE) === true) {
                return $name->text;
            }

            return $word($name?->is(']') === true ? ($tokens[$sign - 2] ?? null) : $name);
        };

        if ($before?->is(['=', T_DOUBLE_ARROW, T_COALESCE_EQUAL]) === true) {
            return $named($at - 1);
        }

        if ($before?->is(',') === true && in_array(strtolower(ltrim($word($tokens[$at - 4] ?? null), '\\')), ['define', 'env'], true)) {
            return $word($tokens[$at - 2] ?? null);
        }

        $compares = [T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL];

        // if ($_POST['password'] === 'x'), either way round.
        if ($before?->is($compares) === true) {
            return ltrim($named($at - 1), '$');
        }

        if (($tokens[$at + 1] ?? null)?->is($compares) === true) {
            return $word(($tokens[$at + 3] ?? null)?->is('[') === true ? ($tokens[$at + 4] ?? null) : ($tokens[$at + 2] ?? null));
        }

        // $mail->setPassword('x')
        if (
            $before?->is('(') === true && ($tokens[$at - 2] ?? null)?->is(T_STRING) === true
            && preg_match('/^set_?(\w+)$/i', $tokens[$at - 2]->text, $sets) === 1
        ) {
            return lcfirst($sets[1]);
        }

        // connect(password: 'x')
        if ($before?->is(':') === true && ($tokens[$at - 2] ?? null)?->is(T_STRING) === true && ($tokens[$at - 3] ?? null)?->is(['(', ',']) === true) {
            return $tokens[$at - 2]->text;
        }

        // $a ? 'x' : 'y', getenv('X') ?: 'x' and $_ENV['X'] ?? 'x': back to what is being given a value.
        if ($before?->is([T_COALESCE, '?', ':']) !== true) {
            return '';
        }

        for ($i = $at - 2, $depth = 0; $i >= 0 && $i > $at - 40; $i--) {
            if ($tokens[$i]->is([';', '{', '}'])) {
                break;
            }

            if ($tokens[$i]->is([')', ']'])) {
                $depth++;
            } elseif ($tokens[$i]->is(['(', '['])) {
                if ($depth === 0 && strtolower($word($tokens[$i - 1] ?? null)) === 'define') {
                    return $word($tokens[$i + 1] ?? null);
                }
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && $tokens[$i]->is(['=', T_DOUBLE_ARROW])) {
                return $named($i);
            }
        }

        return '';
    }

    /**
     * Whether a name and what it is given look like a password, not a label or a rule about one.
     * In PHP, words in quotes are what they say: "$x" there stands for nothing.
     */
    private static function secret(string $name, string $value, bool $php = false): bool
    {
        $variable = str_starts_with($name, '$');
        $name = ltrim($name, '$');
        $plain = static fn (string $s): string => strtolower((string) preg_replace('/[^a-z0-9]/i', '', $s));
        $split = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $name);

        return preg_match(self::SECRET_NAME, $split) === 1
            && preg_match(self::NOT_SECRET_NAME, $split) !== 1
            && ($variable || preg_match(self::LABEL_NAME, $split) !== 1)
            && strlen($value) >= 3
            // Words with spaces are a label, unless they hold a figure and a sign no label has.
            && (preg_match('/\s/', $value) !== 1
                || (preg_match('/\d/', $value) === 1 && preg_match('/[$^&*{}\[\]@#=+|~\\\\]|%(?![\dsd])/', $value) === 1))
            // A service handed over by name, or a note in brackets.
            && preg_match('/^(?:@[a-z_]+(?:\\.[a-z_]+)*|\\([a-z]+\\))$/i', $value) !== 1
            // A whole value that stands for one kept elsewhere.
            && ($php || preg_match('/^\$(?:[A-Z][A-Z0-9_]*|[a-z]+(?:_[a-z]+)*)$/', $value) !== 1)
            && preg_match('/^(?:\$\{[^}]*\}|%[\w().:\-]+%|\{\{.*\}\}|<[^>]*>|env\(.*\)|ENV\[.*\])$/', $value) !== 1
            && preg_match('/^(?:[#.][a-z_\-]+|(?:required|nullable|string|hidden)\b.*|password|passwd|pass|pwd|secret|token|key|true|false|null|n\/a|\*+|x+|\[?[\-*_.]+\]?|(?:api|access|auth|private|secret)_?(?:key|token|secret))$/i', $value) !== 1
            // The name of a field or a setting, such as 'smtp_password', handed on by a list.
            && ($variable || preg_match('/^[a-z]+(?:_[a-z]+)*_(?:pass|passwd|password|pwd|key|secret|token)$/', $value) !== 1)
            // The name of a constant, such as 'FTP_PASS'.
            && preg_match('/^[A-Z]+(?:_[A-Z]+)*_(?:PASS|PASSWD|PASSWORD|PWD|KEY|PRIKEY|SECRET|TOKEN)$/', $value) !== 1
            && $plain($value) !== $plain($name);
    }

    /** @return list<string> Rule names, for the doctor and the documentation to print. */
    public static function ruleNames(): array
    {
        return array_keys(self::RULES);
    }
}
