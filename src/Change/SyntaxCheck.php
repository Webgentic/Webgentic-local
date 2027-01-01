<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

use Webgentic\Local\Cli\RootFacts;

/**
 * Checks that run on a proposed change before anyone can approve it.
 *
 * A PHP file that does not parse takes the whole site down the moment it goes live, and the
 * agent cannot run PHP to find out (it has no shell). So every staged PHP file goes through
 * `php -l`, which parses the file and runs none of it. JSON and XML files are parsed here,
 * because a broken theme.json or layout file breaks a page too.
 *
 * The results are kept with the change and shown next to the diff. Approve runs the checks
 * again on the bytes that are about to go live and refuses a file that fails.
 *
 * `php -l` runs with `-n`, so no php.ini is read: an auto_prepend_file or an extension in the
 * server's configuration cannot run while the check reads an agent-written file. It runs as
 * the daemon's own user, on the staging copy, with a time limit.
 */
final class SyntaxCheck
{
    public const PASSED = 'passed';
    public const FAILED = 'failed';
    public const SKIPPED = 'skipped';
    /** A hint, not a fault: shown next to the diff and never blocks Approve. */
    public const CAUTION = 'caution';

    /** Extensions PHP itself reads as PHP: Drupal keeps code in .module, .theme and others. */
    public const PHP = [...FileKind::PHP_ENDINGS, 'inc', 'module', 'theme', 'install', 'profile', 'engine'];

    private ?string $version = null;

    /**
     * @param string $phpBinary      The PHP to check with. The site's own version is best: a
     *                               file valid on 8.4 can fail on 8.1.
     * @param int    $timeoutSeconds How long one file may take before it counts as not checked.
     */
    public function __construct(
        private string $phpBinary,
        private int $timeoutSeconds = 20,
        private ?bool $root = null
    ) {
    }

    /** The file kinds this class checks, by extension, or null for a file it does not check. */
    public static function kindOf(string $path): ?string
    {
        $extension = FileKind::extension($path);

        if (in_array($extension, self::PHP, true)) {
            return 'php';
        }

        return match ($extension) {
            'json' => 'json',
            'xml' => 'xml',
            'css' => 'css',
            'js', 'mjs' => 'js',
            'twig' => 'twig',
            default => null,
        };
    }

    /**
     * Check every added or edited file of a change that has a checkable kind.
     *
     * @param list<FileDiff> $diffs
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    public function check(Stage $stage, array $diffs): array
    {
        $results = [];

        foreach ($diffs as $diff) {
            if ($diff->operation === FileDiff::DELETE || $diff->isBinary) {
                continue;
            }

            $kind = self::kindOf($diff->path);

            if ($kind !== null) {
                $results[] = match ($kind) {
                    'php' => $this->php($stage, $diff->path),
                    'json' => self::json($diff->path, $stage->readStaged($diff->path)),
                    'css' => self::css($diff->path, $stage->readStaged($diff->path)),
                    'js' => self::js($diff->path, $stage->readStaged($diff->path)),
                    'twig' => self::twig($diff->path, $stage->readStaged($diff->path)),
                    default => self::xml($diff->path, $stage->readStaged($diff->path)),
                };
            }

            if (MarkupAdvice::applies($diff->path)) {
                foreach (MarkupAdvice::cautions($diff, $stage->readStaged($diff->path)) as $caution) {
                    $results[] = $caution;
                }
            }
        }

        return $results;
    }

    /**
     * The files that failed, for the message that refuses an approval.
     *
     * @param list<array{path: string, kind: string, status: string, line: ?int, message: string}> $results
     * @return list<string>
     */
    public static function failures(array $results): array
    {
        $failed = [];

        foreach ($results as $result) {
            if ($result['status'] === self::FAILED) {
                $failed[] = $result['path'] . ($result['line'] !== null ? ', line ' . $result['line'] : '')
                    . ': ' . $result['message'];
            }
        }

        return $failed;
    }

    /** "8.4" for the PHP the checks use, or null when it cannot be run. */
    public function version(): ?string
    {
        if ($this->version === null) {
            $run = $this->run([$this->phpBinary, '-n', '-r', 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;']);
            $this->version = $run !== null && $run['exit'] === 0 && preg_match('/^\d+\.\d+$/', trim($run['output'])) === 1
                ? trim($run['output'])
                : '';
        }

        return $this->version === '' ? null : $this->version;
    }

    /** @return array{path: string, kind: string, status: string, line: ?int, message: string} */
    private function php(Stage $stage, string $relative): array
    {
        $absolute = $stage->stagedPath($relative);
        // readStaged() refuses a link or a hard link; php -l must read the file the diff showed.
        $stage->readStaged($relative);

        $run = $this->run([
            $this->phpBinary, '-n',
            '-d', 'display_errors=1', '-d', 'display_startup_errors=0',
            '-d', 'log_errors=0', '-d', 'error_reporting=-1', '-d', 'html_errors=0',
            '-l', $absolute,
        ]);

        // 126 and 127 are not answers of PHP: the program named was not there, or may not be run. Some systems
        // say so only like this, after the start itself has seemed to work.
        if ($run === null || in_array($run['exit'], [126, 127], true)) {
            return self::result($relative, 'php', self::SKIPPED, null, 'PHP could not be started, so this file was not checked.');
        }

        if ($run['timed_out']) {
            return self::result($relative, 'php', self::SKIPPED, null, 'The check took too long, so this file was not checked.');
        }

        $version = $this->version();
        $with = $version !== null ? 'PHP ' . $version : 'PHP';

        if ($run['exit'] === 0) {
            return self::result($relative, 'php', self::PASSED, null, $with . ' reads it without errors.');
        }

        // "PHP Parse error:  syntax error, unexpected token "}" in /stage/a.php on line 12"
        $output = str_replace([$absolute, str_replace('\\', '/', $absolute)], $relative, $run['output']);
        $line = null;
        $message = 'It does not parse.';

        if (preg_match('/(?:Parse|Fatal) error:\s*(.+?) in \S+ on line (\d+)/', $output, $match) === 1) {
            $message = ucfirst(trim($match[1])) . '.';
            $line = (int) $match[2];
        }

        return self::result($relative, 'php', self::FAILED, $line, $with . ': ' . $message);
    }

    /** @return array{path: string, kind: string, status: string, line: ?int, message: string} */
    public static function json(string $relative, string $bytes): array
    {
        if (trim($bytes) === '') {
            return self::result($relative, 'json', self::FAILED, null, 'The file is empty, which is not JSON.');
        }

        try {
            json_decode($bytes, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return self::result($relative, 'json', self::FAILED, self::jsonLine($bytes), 'Not valid JSON: ' . lcfirst($e->getMessage()) . '.');
        }

        return self::result($relative, 'json', self::PASSED, null, 'Valid JSON.');
    }

    /** @return array{path: string, kind: string, status: string, line: ?int, message: string} */
    public static function xml(string $relative, string $bytes): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $document = new \DOMDocument();
        // LIBXML_NONET: never fetch a DTD or an entity from the network. No LIBXML_NOENT, so
        // entities are not expanded.
        $loaded = trim($bytes) !== '' && $document->loadXML($bytes, LIBXML_NONET);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded && $errors === []) {
            $root = $document->documentElement !== null ? $document->documentElement->nodeName : '';

            if (
                preg_match('#(^|/)layout/[^/]+\.xml$#i', str_replace('\\', '/', $relative)) === 1
                && $root !== 'page' && $root !== 'layout'
            ) {
                return self::result($relative, 'xml', self::FAILED, 1, 'A Magento layout file must start with <page> or <layout>; this one starts with <' . $root . '>.');
            }

            return self::result($relative, 'xml', self::PASSED, null, 'Valid XML.');
        }

        $first = $errors[0] ?? null;

        return self::result(
            $relative,
            'xml',
            self::FAILED,
            $first !== null ? (int) $first->line : null,
            'Not valid XML: ' . ($first !== null ? rtrim(trim($first->message), '.') . '.' : 'the file is empty.')
        );
    }

    /**
     * A file with a line over 1,000 characters is a build output, not something a person (or
     * Claude) edits by hand, and a simple bracket counter misreads its regular expressions. A
     * false failure would block a good change, so such a file is reported as not checked.
     */
    private static function minified(string $bytes): bool
    {
        foreach (explode(chr(10), $bytes) as $line) {
            if (strlen($line) > 1000) {
                return true;
            }
        }

        return false;
    }

    /** @return array{path: string, kind: string, status: string, line: ?int, message: string} */
    public static function css(string $relative, string $bytes): array
    {
        if (self::minified($bytes)) {
            return self::result($relative, 'css', self::SKIPPED, null, 'it looks minified (very long lines), so it was not checked line by line.');
        }

        $length = strlen($bytes);
        $line = 1;
        $open = [];

        for ($i = 0; $i < $length; $i++) {
            $c = $bytes[$i];

            if ($c === "\n") {
                $line++;
            } elseif ($c === '\\') {
                $i++;
            } elseif ($c === '/' && ($bytes[$i + 1] ?? '') === '*') {
                $end = strpos($bytes, '*/', $i + 2);

                if ($end === false) {
                    return self::result($relative, 'css', self::FAILED, $line, 'A comment opened on line ' . $line . ' is never closed.');
                }

                $line += substr_count($bytes, "\n", $i, $end - $i);
                $i = $end + 1;
            } elseif ($c === '"' || $c === "'") {
                $start = $line;
                $j = $i + 1;
                $closed = false;

                while ($j < $length) {
                    $d = $bytes[$j];

                    if ($d === '\\') {
                        if (($bytes[$j + 1] ?? '') === "\n") {
                            $line++;
                        } elseif (($bytes[$j + 1] ?? '') === "\r" && ($bytes[$j + 2] ?? '') === "\n") {
                            $line++;
                            $j++;
                        }

                        $j += 2;
                        continue;
                    }

                    if ($d === $c) {
                        $closed = true;

                        break;
                    }

                    if ($d === "\n" || $d === "\r") {
                        break;
                    }

                    $j++;
                }

                if (!$closed) {
                    return self::result($relative, 'css', self::FAILED, $start, 'A quote opened on line ' . $start . ' is never closed.');
                }

                $i = $j;
            } elseif ($c === '{') {
                $open[] = $line;
            } elseif ($c === '}') {
                if ($open === []) {
                    return self::result($relative, 'css', self::FAILED, $line, 'There is a } on line ' . $line . ' with no { before it.');
                }

                array_pop($open);
            }
        }

        if ($open !== []) {
            $at = (int) end($open);

            return self::result($relative, 'css', self::FAILED, $at, 'A { opened on line ' . $at . ' is never closed.');
        }

        return self::result($relative, 'css', self::PASSED, null, 'No unbalanced brackets or unclosed comments.');
    }

    /**
     * Brackets, comments, strings and template literals of a script, without running anything.
     * Where it cannot tell (a "/" that may start a pattern) it leans towards passing: a false
     * failure would stop a good file going live.
     *
     * @return array{path: string, kind: string, status: string, line: ?int, message: string}
     */
    public static function js(string $relative, string $bytes): array
    {
        if (self::minified($bytes)) {
            return self::result($relative, 'js', self::SKIPPED, null, 'it looks minified (very long lines), so it was not checked line by line.');
        }

        $fail = static fn (int $line, string $message): array => self::result($relative, 'js', self::FAILED, $line, $message);
        $length = strlen($bytes);
        $line = 1;
        $stack = [];
        $prev = null;
        $inTemplate = false;
        $templateLine = 0;
        $pairs = [')' => '(', ']' => '[', '}' => '{'];
        // After an operator a "/" can only start a pattern (`=> /x/`, `'a' + /x/.source`).
        // "++" and "--" count as a value, so `i++ / 2` stays a division.
        $patternBefore = ['(', ',', '=', ':', '[', '!', '&', '|', '?', '{', '}', ';', '+', '-', '*', '%', '<', '>', '~', '^'];
        $patternAfterWord = ['return', 'default', 'typeof', 'instanceof', 'in', 'of', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'yield', 'await'];
        $i = 0;

        if (str_starts_with($bytes, '#!')) {
            $i = (int) strcspn($bytes, "\n");
        }

        while ($i < $length) {
            $c = $bytes[$i];

            if ($inTemplate) {
                if ($c === '\\') {
                    if (($bytes[$i + 1] ?? '') === "\n") {
                        $line++;
                    }

                    $i += 2;
                } elseif ($c === "\n") {
                    $line++;
                    $i++;
                } elseif ($c === '`') {
                    $inTemplate = false;
                    $prev = 'val';
                    $i++;
                } elseif ($c === '$' && ($bytes[$i + 1] ?? '') === '{') {
                    $stack[] = ['c' => '{', 'line' => $line, 'tpl' => true];
                    $inTemplate = false;
                    $prev = '{';
                    $i += 2;
                } else {
                    $i++;
                }

                continue;
            }

            if ($c === "\n") {
                $line++;
                $i++;
                continue;
            }

            if (ctype_space($c)) {
                $i++;
                continue;
            }

            if ($c === '/') {
                $next = $bytes[$i + 1] ?? '';

                if ($next === '/') {
                    $i += (int) strcspn($bytes, "\n", $i);
                    continue;
                }

                if ($next === '*') {
                    $end = strpos($bytes, '*/', $i + 2);

                    if ($end === false) {
                        return $fail($line, 'A comment opened on line ' . $line . ' is never closed.');
                    }

                    $line += substr_count($bytes, "\n", $i, $end - $i);
                    $i = $end + 2;
                    continue;
                }

                if ($prev === null || in_array($prev, $patternBefore, true) || in_array($prev, $patternAfterWord, true)) {
                    $j = $i + 1;
                    $inClass = false;
                    $found = false;

                    while ($j < $length) {
                        $d = $bytes[$j];

                        if ($d === "\n" || $d === "\r") {
                            break;
                        }

                        if ($d === '\\') {
                            $j += 2;
                            continue;
                        }

                        if ($d === '[') {
                            $inClass = true;
                        } elseif ($d === ']') {
                            $inClass = false;
                        } elseif ($d === '/' && !$inClass) {
                            $found = true;

                            break;
                        }

                        $j++;
                    }

                    if ($found) {
                        $i = $j + 1;
                        $prev = 'val';
                        continue;
                    }
                }

                $prev = '/';
                $i++;
                continue;
            }

            if ($c === '"' || $c === "'") {
                $start = $line;
                $j = $i + 1;
                $closed = false;

                while ($j < $length) {
                    $d = $bytes[$j];

                    if ($d === '\\') {
                        if (($bytes[$j + 1] ?? '') === "\n") {
                            $line++;
                        } elseif (($bytes[$j + 1] ?? '') === "\r" && ($bytes[$j + 2] ?? '') === "\n") {
                            $line++;
                            $j++;
                        }

                        $j += 2;
                        continue;
                    }

                    if ($d === $c) {
                        $closed = true;

                        break;
                    }

                    if ($d === "\n" || $d === "\r") {
                        break;
                    }

                    $j++;
                }

                if (!$closed) {
                    return $fail($start, 'A quote opened on line ' . $start . ' is never closed.');
                }

                $i = $j + 1;
                $prev = 'val';
                continue;
            }

            if ($c === '`') {
                $inTemplate = true;
                $templateLine = $line;
                $i++;
                continue;
            }

            if ($c === '(' || $c === '[' || $c === '{') {
                $stack[] = ['c' => $c, 'line' => $line, 'tpl' => false];
                $prev = $c;
                $i++;
                continue;
            }

            if (isset($pairs[$c])) {
                if ($stack === []) {
                    return $fail($line, 'There is a ' . $c . ' on line ' . $line . ' with no ' . $pairs[$c] . ' before it.');
                }

                $top = array_pop($stack);

                if ($top['c'] !== $pairs[$c]) {
                    return $fail($line, 'The ' . $top['c'] . ' opened on line ' . $top['line'] . ' does not match the ' . $c . ' on line ' . $line . '.');
                }

                if ($top['tpl']) {
                    $inTemplate = true;
                } else {
                    $prev = $c;
                }

                $i++;
                continue;
            }

            if (preg_match('/\G[A-Za-z0-9_$\x80-\xff]+/', $bytes, $word, 0, $i) === 1) {
                $prev = $word[0];
                $i += strlen($word[0]);
                continue;
            }

            $prev = ($c === '+' || $c === '-') && $prev === $c ? 'val' : $c;
            $i++;
        }

        if ($inTemplate) {
            return $fail($templateLine, 'A template string opened on line ' . $templateLine . ' is never closed.');
        }

        if ($stack !== []) {
            $top = end($stack);

            return $fail($top['line'], 'A ' . $top['c'] . ' opened on line ' . $top['line'] . ' is never closed.');
        }

        return self::result($relative, 'js', self::PASSED, null, 'No unbalanced brackets or unclosed comments.');
    }

    /** @return array{path: string, kind: string, status: string, line: ?int, message: string} */
    public static function twig(string $relative, string $bytes): array
    {
        $fail = static fn (int $line, string $message): array => self::result($relative, 'twig', self::FAILED, $line, $message);
        $pairs = [];

        foreach (explode(' ', 'block if for macro embed apply set spaceless with autoescape sandbox') as $word) {
            $pairs[$word] = 'end' . $word;
        }

        $closers = array_flip($pairs);
        $length = strlen($bytes);
        $pos = 0;
        $line = 1;
        $stack = [];

        while (preg_match('/\{[{%#]/', $bytes, $m, PREG_OFFSET_CAPTURE, $pos) === 1) {
            $start = $m[0][1];
            $type = $m[0][0];
            $line += substr_count($bytes, "\n", $pos, $start - $pos);

            if ($type === '{#') {
                $end = strpos($bytes, '#}', $start + 2);

                if ($end === false) {
                    return $fail($line, 'A {# opened on line ' . $line . ' is never closed.');
                }

                $line += substr_count($bytes, "\n", $start, $end - $start);
                $pos = $end + 2;
                continue;
            }

            $depth = 0;
            $quote = null;
            $endAt = null;

            for ($j = $start + 2; $j < $length; $j++) {
                $d = $bytes[$j];

                if ($quote !== null) {
                    if ($d === '\\') {
                        $j++;
                    } elseif ($d === $quote) {
                        $quote = null;
                    }

                    continue;
                }

                if ($d === '"' || $d === "'") {
                    $quote = $d;
                } elseif ($type === '{{') {
                    if ($d === '{') {
                        $depth++;
                    } elseif ($d === '}') {
                        if ($depth === 0 && ($bytes[$j + 1] ?? '') === '}') {
                            $endAt = $j;

                            break;
                        }

                        if ($depth > 0) {
                            $depth--;
                        }
                    }
                } elseif ($d === '%' && ($bytes[$j + 1] ?? '') === '}') {
                    $endAt = $j;

                    break;
                }
            }

            if ($endAt === null) {
                return $fail($line, 'A ' . $type . ' opened on line ' . $line . ' is never closed.');
            }

            $tagLine = $line;
            $line += substr_count($bytes, "\n", $start, $endAt - $start);
            $pos = $endAt + 2;

            if ($type === '{{') {
                continue;
            }

            $content = trim((string) preg_replace(['/^[-~]/', '/[-~]$/'], '', substr($bytes, $start + 2, $endAt - $start - 2)));

            if (preg_match('/^([A-Za-z_]+)(.*)$/s', $content, $tag) !== 1) {
                continue;
            }

            $name = strtolower($tag[1]);
            $rest = trim($tag[2]);

            if ($name === 'verbatim') {
                if (preg_match('/\{%[-~]?\s*endverbatim\s*[-~]?%\}/', $bytes, $close, PREG_OFFSET_CAPTURE, $pos) !== 1) {
                    return $fail($tagLine, '{% verbatim %} on line ' . $tagLine . ' is never closed with {% endverbatim %}.');
                }

                $finish = $close[0][1] + strlen($close[0][0]);
                $line += substr_count($bytes, "\n", $pos, $finish - $pos);
                $pos = $finish;
                continue;
            }

            if ($name === 'else' || $name === 'elseif') {
                $top = $stack === [] ? null : end($stack)['name'];
                $allowed = $name === 'else' ? ($top === 'if' || $top === 'for') : $top === 'if';

                if (!$allowed) {
                    return $fail($tagLine, '{% ' . $name . ' %} on line ' . $tagLine . ' is not inside an {% if %}' . ($name === 'else' ? ' or {% for %}' : '') . '.');
                }

                continue;
            }

            if (isset($pairs[$name])) {
                $needsEnd = $name !== 'set' || !str_contains($rest, '=');
                // {% block title page_title %} is the short form and has no end tag.
                $isShort = $name === 'block' && count(preg_split('/\s+/', $rest, -1, PREG_SPLIT_NO_EMPTY) ?: []) > 1;

                if ($needsEnd && !$isShort) {
                    $stack[] = ['name' => $name, 'line' => $tagLine];
                }

                continue;
            }

            if (isset($closers[$name])) {
                $expected = $closers[$name];

                if ($stack === []) {
                    return $fail($tagLine, '{% ' . $name . ' %} on line ' . $tagLine . ' has no {% ' . $expected . ' %} before it.');
                }

                $top = array_pop($stack);

                if ($top['name'] !== $expected) {
                    return $fail($tagLine, '{% ' . $name . ' %} on line ' . $tagLine . ' does not match {% ' . $top['name'] . ' %} opened on line ' . $top['line'] . '.');
                }
            }
        }

        if ($stack !== []) {
            $top = end($stack);

            return $fail($top['line'], '{% ' . $top['name'] . ' %} on line ' . $top['line'] . ' is never closed with {% ' . $pairs[$top['name']] . ' %}.');
        }

        return self::result($relative, 'twig', self::PASSED, null, 'No unbalanced brackets or unclosed comments.');
    }

    /**
     * The line of the first JSON syntax error, found by a small scan: json_decode() names the
     * error but not where it is. Null when the scan cannot tell.
     */
    private static function jsonLine(string $bytes): ?int
    {
        $length = strlen($bytes);
        $line = 1;
        $inString = false;
        $depth = 0;
        $expectValue = true;

        for ($i = 0; $i < $length; $i++) {
            $c = $bytes[$i];

            if ($c === "\n") {
                if ($inString) {
                    return $line;
                }

                $line++;
                continue;
            }

            if ($inString) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === '"') {
                    $inString = false;
                    $expectValue = false;
                }

                continue;
            }

            if ($c === '"') {
                $inString = true;
            } elseif ($c === '{' || $c === '[') {
                $depth++;
                $expectValue = true;
            } elseif ($c === '}' || $c === ']') {
                if ($expectValue && $depth > 0 && $i > 0) {
                    // A comma straight before a closing bracket: "a": 1, }
                    $before = rtrim(substr($bytes, 0, $i));

                    if (str_ends_with($before, ',')) {
                        return $line;
                    }
                }

                $depth--;
                $expectValue = false;

                if ($depth < 0) {
                    return $line;
                }
            } elseif ($c === ',' || $c === ':') {
                $expectValue = true;
            } elseif (!ctype_space($c)) {
                if (!$expectValue && preg_match('/[A-Za-z0-9\-]/', $c) === 1) {
                    return $line;
                }

                $expectValue = false;
            }
        }

        return $inString || $depth > 0 ? $line : null;
    }

    /** @return array{path: string, kind: string, status: string, line: ?int, message: string} */
    private static function result(string $path, string $kind, string $status, ?int $line, string $message): array
    {
        return ['path' => $path, 'kind' => $kind, 'status' => $status, 'line' => $line, 'message' => $message];
    }

    /**
     * Run a command with its output in a temporary file, not a pipe: on Windows a pipe handle
     * is inherited down the process tree, and reading it to the end can wait on the wrong
     * process.
     *
     * @param list<string> $argv
     * @return array{exit: ?int, output: string, timed_out: bool}|null
     */
    private function run(array $argv): ?array
    {
        // A PHP named by the settings is not started by root. The one already running is.
        if ($argv[0] !== PHP_BINARY && ($this->root ?? RootFacts::isRoot())) {
            return null;
        }

        $out = tempnam(sys_get_temp_dir(), 'wgl-lint-');

        if ($out === false) {
            return null;
        }

        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = @proc_open($argv, [0 => ['file', $null, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']], $pipes);

        if (!is_resource($process)) {
            @unlink($out);

            return null;
        }

        $deadline = microtime(true) + $this->timeoutSeconds;
        $exit = null;
        $timedOut = false;

        while (true) {
            $status = proc_get_status($process);

            if (!$status['running']) {
                $exit = (int) $status['exitcode'];

                break;
            }

            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                $timedOut = true;

                break;
            }

            usleep(20000);
        }

        $closed = proc_close($process);

        if ($exit === -1 || $exit === null) {
            $exit = $closed;
        }

        $output = (string) @file_get_contents($out, false, null, 0, 65536);
        @unlink($out);

        return ['exit' => $exit, 'output' => $output, 'timed_out' => $timedOut];
    }
}
