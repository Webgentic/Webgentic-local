<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * Tests for the three shapes the parts share: a step of a plan, a change of a job and a check.
 *
 * docs/shapes.md says what each one holds. The part that makes one and the part that shows it are
 * written apart, so a field that is missing, extra or of the wrong type is a fault here before it
 * is an empty line on somebody's screen.
 */

return static function (Harness $h): void {
    $words = static fn (mixed $v): bool => is_string($v) && trim($v) !== '';
    $whole = static fn (mixed $v): bool => is_int($v) && $v >= 0;
    $from1 = static fn (mixed $v): bool => is_int($v) && $v >= 1;
    $oneOf = static fn (array $list): Closure => static fn (mixed $v): bool => in_array($v, $list, true);

    // Each field, the rule for it, and the rule in words.
    $shapes = [
        'step' => [
            'id' => [$whole, 'a whole number, 0 before Start'],
            'title' => [
                static fn (mixed $v): bool => $words($v) && mb_strlen($v) <= 300 && preg_match('/[\r\n]/', $v) === 0,
                'words on one line, 300 characters at most',
            ],
            'state' => [
                $oneOf(['todo', 'making', 'review', 'live', 'undone', 'rejected', 'skipped']),
                'todo, making, review, live, undone, rejected or skipped',
            ],
            'change_id' => [$whole, 'a whole number, 0 for no draft'],
            'after' => [$whole, 'a whole number, 0 for a step that needs no other'],
        ],
        'change' => [
            'id' => [$from1, 'a whole number from 1'],
            'job' => [$from1, 'a whole number from 1'],
            'step' => [$from1, 'a whole number from 1'],
            'page' => [static fn (mixed $v): bool => $v === '' || (is_string($v) && str_starts_with($v, '/')), 'an address that starts with /, or ""'],
            'change_id' => [$from1, 'a whole number from 1'],
            'state' => [$oneOf(['waiting', 'kept', 'dropped', 'published', 'undone']), 'waiting, kept, dropped, published or undone'],
        ],
        'check' => [
            'path' => [is_string(...), 'a file, or "" for the whole draft'],
            'kind' => [$words, 'words'],
            'status' => [$oneOf(['passed', 'failed', 'skipped', 'caution']), 'passed, failed, skipped or caution'],
            'line' => [static fn (mixed $v): bool => $v === null || (is_int($v) && $v >= 1), 'a whole number from 1, or null'],
            'message' => [$words, 'words'],
        ],
    ];

    // What must hold between the fields of one example, once each field is right by itself.
    $between = [
        'step' => static function (array $one): array {
            $faults = [];

            if ($one['id'] === 0 && (!in_array($one['state'], ['todo', 'skipped'], true) || $one['change_id'] !== 0)) {
                $faults[] = '`id` is 0, so `state` is todo or skipped and `change_id` is 0';
            }

            if ($one['change_id'] === 0 && in_array($one['state'], ['review', 'live', 'undone', 'rejected'], true)) {
                $faults[] = '`change_id` is 0, but a step that is ' . $one['state'] . ' has a change';
            }

            return $faults;
        },
        'change' => static fn (array $one): array => [],
        'check' => static function (array $one): array {
            $faults = [];

            if ($one['path'] === '' && $one['status'] !== 'caution') {
                $faults[] = '`path` is empty, and only a caution may be about the whole draft';
            }

            if ($one['line'] !== null && in_array($one['status'], ['passed', 'skipped'], true)) {
                $faults[] = '`line` is null for a check that passed or did not run';
            }

            return $faults;
        },
    ];

    // Everything wrong with a list of examples, each line naming the example and the field.
    $faultsIn = static function (string $shape, mixed $list) use ($shapes, $between): array {
        if (!is_array($list) || !array_is_list($list) || $list === []) {
            return ['not a list with at least one ' . $shape . ' in it'];
        }

        $faults = [];
        $seen = [];

        foreach ($list as $index => $one) {
            $name = 'example ' . ($index + 1) . ': ';

            if (!is_array($one) || $one === [] || array_is_list($one)) {
                $faults[] = $name . 'not a ' . $shape . ' with named fields';

                continue;
            }

            $before = count($faults);

            foreach ($shapes[$shape] as $field => [$rule, $say]) {
                if (!array_key_exists($field, $one)) {
                    $faults[] = $name . '`' . $field . '` is missing';
                } elseif (!$rule($one[$field])) {
                    $faults[] = $name . '`' . $field . '` must be ' . $say;
                }
            }

            foreach (array_diff_key($one, $shapes[$shape]) as $field => $value) {
                $faults[] = $name . '`' . $field . '` is not in the shape';
            }

            if (count($faults) > $before) {
                continue;
            }

            foreach ($between[$shape]($one) as $fault) {
                $faults[] = $name . $fault;
            }

            // The changes of one job come in the order of its plan.
            if ($shape === 'change' && $index > 0 && ($list[$index - 1]['job'] ?? null) === $one['job'] && ($list[$index - 1]['step'] ?? 0) >= $one['step']) {
                $faults[] = $name . '`step` is not after the one before it';
            }

            // A step and its change are named by the step's id. A check that passed is the only thing that check
            // says about that file.
            $keys = match ($shape) {
                'step' => $one['id'] === 0 ? [] : [(string) $one['id']],
                'change' => [(string) $one['id']],
                default => [],
            };

            foreach ($keys as $key) {
                if (isset($seen[$key])) {
                    $faults[] = $name . '`id` was used before';
                }

                $seen[$key] = true;
            }

            if ($shape === 'check' && $one['status'] === 'passed') {
                $same = $one['kind'] === 'security' ? ['security', 'unsure', 'unread'] : [$one['kind']];

                foreach ($list as $at => $other) {
                    if ($at !== $index && is_array($other) && ($other['path'] ?? null) === $one['path'] && in_array($other['kind'] ?? null, $same, true)) {
                        $faults[] = $name . '`status` is passed, but example ' . ($at + 1) . ' says more about the same file';
                    }
                }
            }
        }

        return $faults;
    };

    $examples = static function (string $shape): mixed {
        return json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/shapes/' . $shape . '.json'), true, 32, JSON_THROW_ON_ERROR);
    };

    foreach (array_keys($shapes) as $shape) {
        $h->run('every example of a ' . $shape . ' has the fields docs/shapes.md names', function (Harness $h) use ($shape, $examples, $faultsIn): void {
            $list = $examples($shape);
            $h->assertSame('', implode('; ', $faultsIn($shape, $list)), $shape . '.json');
            $h->assertTrue(count($list) >= 4, $shape . '.json holds four examples or more.');
        });

        $h->run('a ' . $shape . ' with a field missing, wrong or extra is a fault', function (Harness $h) use ($shape, $shapes, $examples, $faultsIn): void {
            foreach (array_keys($shapes[$shape]) as $field) {
                $list = $examples($shape);
                unset($list[1][$field]);
                $h->assertContains('example 2: `' . $field . '` is missing', implode('; ', $faultsIn($shape, $list)));

                // No field of any shape is a list of lists.
                $list = $examples($shape);
                $list[1][$field] = [['wrong']];
                $h->assertContains('example 2: `' . $field . '` must be', implode('; ', $faultsIn($shape, $list)));
            }

            $list = $examples($shape);
            $list[1]['invented'] = 1;
            $h->assertContains('example 2: `invented` is not in the shape', implode('; ', $faultsIn($shape, $list)));
            $h->assertSame(1, count($faultsIn($shape, [])), 'An empty list proves nothing.');
        });
    }

    $h->run('a change of a job is named once, in the order of the plan, and the examples show all five states', function (Harness $h) use ($examples, $faultsIn): void {
        $list = $examples('change');
        $states = array_unique(array_column($list, 'state'));
        sort($states);
        $h->assertSame(['dropped', 'kept', 'published', 'undone', 'waiting'], $states);
        $h->assertContains('example 2: `step` is not after', implode('; ', $faultsIn('change', array_reverse($list))));

        $list[1]['id'] = $list[0]['id'];
        $h->assertContains('example 2: `id` was used before', implode('; ', $faultsIn('change', $list)));

        foreach (['page' => 'rooms.php', 'change_id' => 0, 'state' => 'review'] as $field => $wrong) {
            $list = $examples('change');
            $list[1][$field] = $wrong;
            $h->assertContains('example 2: `' . $field . '` must be', implode('; ', $faultsIn('change', $list)));
        }
    });

    $h->run('a check that did not run is told apart from one that passed', function (Harness $h) use ($examples, $faultsIn): void {
        $statuses = array_column($examples('check'), 'status');
        $h->assertTrue(in_array('passed', $statuses, true) && in_array('skipped', $statuses, true), 'The examples show both.');

        $row = ['path' => 'a.js', 'kind' => 'security', 'status' => 'passed', 'line' => null, 'message' => 'Nothing found.'];
        $unread = ['path' => 'a.js', 'kind' => 'unread', 'status' => 'caution', 'line' => 1, 'message' => 'Nobody read this.'];
        $h->assertSame([], $faultsIn('check', [$row]));
        $h->assertContains('`status` is passed, but example 2', implode('; ', $faultsIn('check', [$row, $unread])));
        $h->assertSame([], $faultsIn('check', [$row, ['path' => 'b.js'] + $unread]), 'Another file is another matter.');
    });
};
