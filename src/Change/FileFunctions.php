<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * The functions a PHP file writes itself, for SecurityRules: where each stands, and, once it
 * has been read, what it gives back and where it puts its parameters. '@0' is the first of them.
 */
final class FileFunctions
{
    /** What is known of a function before it has been read. */
    public const NOTHING = ['gives' => [], 'puts' => []];

    /** So many functions deep one is read for the sake of another; then it has to wait. */
    private const DEEP = 150;

    /** How many times they are read when some of them call each other in a circle. */
    private const TIMES = 8;

    /**
     * By name, `trim_all` or `room::price`: every function of that name in the file.
     *
     * @var array<string, list<array{class: string, body: list<\PhpToken>, takes: array<int, array{name: string, number: bool}>, rest: ?int, number: bool}>>
     */
    public array $written = [];

    /** @var array<string, list<string>> The methods of each name, in whichever class. */
    public array $methods = [];

    /** @var array<int, string> The class that each `function` stands in, by the id of its token. */
    public array $classes = [];

    /** @var array<string, array{gives: array<string, true>, puts: array<string, array{string, string}>}|null> null: it cannot be told. */
    private array $known = [];
    /** @var array<string, array{gives: array<string, true>, puts: array<string, array{string, string}>}|null> */
    private array $before = [];
    /** @var array<string, true> */
    private array $busy = [];
    private bool $waits = false;

    /** @param \Closure(self, string): array{gives: array<string, true>, puts: array<string, array{string, string}>} $read */
    private function __construct(private \Closure $read)
    {
    }

    /**
     * @param list<\PhpToken> $all
     * @param \Closure(self, string): array{gives: array<string, true>, puts: array<string, array{string, string}>} $read
     */
    public static function of(array $all, \Closure $read): self
    {
        $file = new self($read);
        $file->find($all);

        for ($times = 0; $times < self::TIMES; $times++) {
            $file->before = $file->known;
            $file->known = [];
            $file->waits = false;
            $names = array_keys($file->written);

            // From the last to the first and back: a function most often calls its neighbours.
            foreach ($times % 2 === 0 ? array_reverse($names) : $names as $name) {
                $file->does((string) $name);
            }

            ksort($file->known);

            if (!$file->waits || $file->known === $file->before) {
                return $file;
            }
        }

        $file->known = array_fill_keys(array_keys($file->written), null);

        return $file;
    }

    /**
     * What a function does, read when it is first asked for. Null when that cannot be told.
     *
     * @phpstan-impure it sets $waits, which read() looks at afterwards
     * @return array{gives: array<string, true>, puts: array<string, array{string, string}>}|null
     */
    public function does(string $name): ?array
    {
        if (!isset($this->written[$name])) {
            return null;
        }

        if (array_key_exists($name, $this->known)) {
            return $this->known[$name];
        }

        if (isset($this->busy[$name]) || count($this->busy) >= self::DEEP) {
            $this->waits = true;

            return $this->before[$name] ?? self::NOTHING;
        }

        $this->busy[$name] = true;
        $does = ($this->read)($this, $name);
        ksort($does['gives']);
        ksort($does['puts']);
        unset($this->busy[$name]);

        return $this->known[$name] = $does;
    }

    /**
     * The arguments of a call by the place of the parameter that takes them. Null when they are
     * unpacked from a list, or have a name that no parameter has, so that it cannot be told.
     *
     * @param list<list<\PhpToken>> $arguments
     * @return array<int, list<list<\PhpToken>>>|null
     */
    public function places(string $name, array $arguments): ?array
    {
        $out = [];

        foreach ($arguments as $at => $argument) {
            if (($argument[0] ?? null)?->is(T_ELLIPSIS) === true) {
                return null;
            }

            $named = ($argument[1] ?? null)?->is(':') === true && preg_match('/^\w+$/', $argument[0]->text) === 1 ? '$' . $argument[0]->text : '';
            $value = $named === '' ? $argument : array_slice($argument, 2);

            foreach ($this->written[$name] as $one) {
                $place = $named === '' ? $at : array_search($named, array_column($one['takes'], 'name'), true);

                if ($one['rest'] !== null && ($place === false || $place > $one['rest'])) {
                    $place = $one['rest'];
                }

                if ($place === false) {
                    return null;
                }

                $out[$place][] = $value;
            }
        }

        return $out;
    }

    /** @param list<\PhpToken> $all */
    private function find(array $all): void
    {
        /** @var list<string> $open The class around each open bracket. */
        $open = [];
        /** @var array<int, array{string, int, int}> $starts Where a function's body starts, and of which one. */
        $starts = $stack = [];
        $class = $next = '';

        foreach ($all as $at => $token) {
            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $open[] = $class;
                $stack[] = $starts[$at] ?? null;

                if ($next !== '' && $token->is('{') && !isset($starts[$at])) {
                    [$class, $next] = [$next, ''];
                }
            } elseif ($token->is('}') && $open !== []) {
                $class = array_pop($open);
                $own = array_pop($stack);

                if ($own !== null) {
                    $this->written[$own[0]][$own[1]]['body'] = array_slice($all, $own[2], $at - $own[2]);
                }
            } elseif ($token->is([T_CLASS, T_TRAIT, T_ENUM, T_INTERFACE]) && ($all[$at - 1] ?? null)?->is(T_DOUBLE_COLON) !== true) {
                $next = ($all[$at + 1] ?? null)?->is(T_STRING) === true ? strtolower($all[$at + 1]->text) : 'class at ' . $at;
            } elseif ($token->is(T_FUNCTION)) {
                $this->classes[spl_object_id($token)] = $class;
                $name = $at + (($all[$at + 1] ?? null)?->text === '&' ? 2 : 1);

                if (($all[$name + 1] ?? null)?->is('(') === true && !$all[$name]->is('(')) {
                    $key = ($class === '' ? '' : $class . '::') . strtolower($all[$name]->text);
                    $about = $this->signature($all, $name + 1);

                    if ($about['at'] !== null) {
                        $this->written[$key][] = ['class' => $class, 'body' => [], 'takes' => $about['takes'], 'rest' => $about['rest'], 'number' => $about['number']];

                        if ($class !== '') {
                            $this->methods[strtolower($all[$name]->text)][] = $key;
                        }

                        $starts[$about['at']] = [$key, count($this->written[$key]) - 1, $about['at'] + 1];
                    }
                }
            }
        }
    }

    /**
     * What a function takes, whether it can only give a number, and where its body opens.
     *
     * @param list<\PhpToken> $all
     * @return array{takes: array<int, array{name: string, number: bool}>, rest: ?int, number: bool, at: ?int}
     */
    private function signature(array $all, int $open): array
    {
        $takes = $type = [];
        $rest = null;
        $depth = 0;

        for ($at = $open, $count = count($all); $at < $count; $at++) {
            $token = $all[$at];
            $depth += $token->is(['(', '[', T_ATTRIBUTE]) ? 1 : ($token->is([')', ']']) ? -1 : 0);

            if ($depth === 0) {
                break;
            }

            if ($depth === 1 && $token->is(T_ELLIPSIS)) {
                $rest = count($takes);
            } elseif ($depth === 1 && $token->is(T_VARIABLE)) {
                $takes[] = ['name' => $token->text, 'number' => self::number($type)];
            } elseif ($depth === 1) {
                $type = $token->is([',', '(']) ? [] : [...$type, $token];
            }
        }

        for ($type = [], $at++; $at < $count && !$all[$at]->is(['{', ';']); $at++) {
            $type[] = $all[$at];
        }

        return ['takes' => $takes, 'rest' => $rest, 'number' => self::number($type), 'at' => ($all[$at] ?? null)?->is('{') === true ? $at : null];
    }

    /** Whether a type lets nothing through but a number, a yes or no, or nothing. */
    private static function number(array $type): bool
    {
        $names = array_filter(array_map(static fn (\PhpToken $t): string => strtolower(ltrim($t->text, '\\')), $type), static fn (string $one): bool => preg_match('/^[a-z]/', $one) === 1);
        $names = array_diff($names, ['public', 'private', 'protected', 'readonly', 'static']);

        return $names !== [] && array_diff($names, ['int', 'float', 'bool', 'null', 'void', 'never', 'false', 'true']) === [];
    }
}
