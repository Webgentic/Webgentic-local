<?php

declare(strict_types=1);

namespace Webgentic\Local\Agent;

use Webgentic\Local\Change\Applier;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Change\UnifiedDiff;
use Webgentic\Local\Support\Clock;

/**
 * The answers `wgl demo --recorded` gives when no AI is signed in: words and patches a real AI
 * once wrote for the sample website, played back in the place of the `claude` command.
 *
 * Only the answer is recorded. The patch goes on the working copy like an edit of the AI's, and
 * everything after it (the checks, the review, Publish, Undo) is the real thing. A patch that no
 * longer fits its file is refused whole: nothing is written until every file of it has fitted.
 */
final class RecordedAnswers
{
    /** What every place that shows a recorded answer says beside it, as the drawer does. */
    public const MARK = 'Recorded answer';
    public const NOT_WRITTEN = 'The recorded answer could not be written to the working copy, so nothing was changed. Try again.';
    public const CHANGED = 'The page has changed since this answer was recorded. Undo your changes and try again.';

    /** @var array<string, array<string, array{text: string, patch: string}>>|null page => phase => answer */
    private ?array $answers = null;

    /** The instructions of the job the answers were given in, and each step's own words by its page. */
    private string $request = '';

    /** @var array<string, string> */
    private array $steps = [];

    /** @var \Closure(string, string): void puts a file's new content at a path */
    private readonly \Closure $write;

    /** @param (\Closure(string, string): void)|null $write for a test that makes a write fail */
    public function __construct(private readonly string $file, ?\Closure $write = null)
    {
        $this->write = $write ?? Applier::writeAtomic(...);
    }

    /** The recordings that come with the sample website. */
    public static function ofTheDemo(): self
    {
        return new self(dirname(__DIR__, 2) . '/demo/recorded/search.json');
    }

    /** Whether there is an answer for this page ('' for the step that makes the place) and phase. */
    public function has(string $page, string $phase): bool
    {
        return isset($this->all()[$page][$phase]);
    }

    /**
     * Whether a list, as the server stored it, is the job these answers were given in: its own
     * instructions, then nothing but lines that quote a page as it was read (job-search.js).
     */
    public function isOfJob(string $request): bool
    {
        $this->all();
        $now = '(?:: "[^"]*+"\.|: none\.| is too long to quote here: read it on the page\.)';

        return $this->request !== '' && str_starts_with($request, $this->request)
            && preg_match('~^(?: The page /\S*\. Title' . $now . ' Search description' . $now . ' Main heading' . $now . ')+$~Du', substr($request, strlen($this->request))) === 1;
    }

    /** The words of the step an answer was given to, or null when the page has none. */
    public function stepWords(string $page): ?string
    {
        $this->all();

        return $this->steps[$page] ?? null;
    }

    /** Whether a step differs from the recorded one in nothing but the heading it quotes. */
    public function isOtherHeading(string $page, string $words): bool
    {
        $bare = static fn (string $step): string => (string) preg_replace('~, about "[^"]*+"~u', '', $step);

        return $this->stepWords($page) !== null && $bare($words) === $bare((string) $this->stepWords($page));
    }

    /**
     * Whether an edit asks for the recorded plan, whole: its words with or without its list, as
     * the drawer sends them, its own files and no other title.
     *
     * @param array<array-key, mixed> $files
     */
    public function isPlan(string $page, string $plan, string $title, array $files): bool
    {
        $text = $this->all()[$page][Sandbox::PHASE_PLAN]['text'] ?? '';

        if (preg_match('~^TITLE: ([^\n]+)\n\nPLAN: (.+?)(\n\nCHANGES:\n.+?)\n\nFILES:\n(.+)$~Dsu', $text, $own) !== 1) {
            return false;
        }

        $flat = static fn (string $words): string => trim((string) preg_replace('/\s+/u', ' ', $words));

        return in_array($flat($plan), [$flat($own[2]), $flat($own[2] . $own[3])], true)
            && ($title === '' || $title === mb_substr($own[1], 0, 80))
            && array_values($files) === explode("\n", trim($own[4]));
    }

    /**
     * Give the recorded answer: its words to the transcript, and for an edit its patch to the
     * working copy. The result has the shape TurnRunner::run() returns.
     *
     * @return array{status: string, exit_code: int, session_id: null, reason: ?string, text: string, last_text: string, usage: null}
     */
    public function play(string $page, string $phase, ?Stage $stage, StreamLog $log, Clock $clock): array
    {
        $log->create();
        $answer = $this->all()[$page][$phase] ?? null;
        $problem = match (true) {
            $answer === null => 'There is no recorded answer for this step.',
            $phase !== Sandbox::PHASE_EDIT => null,
            $stage === null => 'There is no working copy for this step.',
            default => $this->patch($stage, $answer['patch']),
        };

        if ($answer === null || $problem !== null) {
            $log->append(['kind' => 'error', 'at' => $clock->iso(), 'message' => (string) $problem]);

            return ['status' => TurnRunner::STATUS_FAILED, 'exit_code' => 1, 'session_id' => null, 'reason' => $problem, 'text' => '', 'last_text' => '', 'usage' => null];
        }

        // The line a real answer leaves, so the drawer and a reopened chat read it the same way.
        $log->append([
            'kind' => 'claude', 'at' => $clock->iso(), 'recorded' => true,
            'event' => ['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => $answer['text']]]]],
        ]);

        return ['status' => TurnRunner::STATUS_COMPLETE, 'exit_code' => 0, 'session_id' => null, 'reason' => null, 'text' => $answer['text'], 'last_text' => $answer['text'], 'usage' => null];
    }

    /** Put a patch on the working copy, all of it or nothing. Returns why not, or null. */
    private function patch(Stage $stage, string $patch): ?string
    {
        $new = [];
        $was = [];

        try {
            // Only files the agreed plan put in the working copy: one left out there stays out.
            $staged = array_flip($stage->files());

            foreach (UnifiedDiff::parse($patch) as $file) {
                $path = (string) $file['path'];

                // A second part for one file would be fitted to the file as it was before the first.
                if (!isset($staged[$path]) || isset($new[$path]) || $file['operation'] !== 'modify') {
                    return self::CHANGED;
                }

                $was[$path] = $stage->readStaged($path);
                $after = UnifiedDiff::apply($was[$path], $file);

                if ($after === null) {
                    return self::CHANGED;
                }

                $new[$path] = $after;
            }
        } catch (\RuntimeException | \InvalidArgumentException) {
            return self::CHANGED;
        }

        $written = [];

        try {
            foreach ($new as $path => $content) {
                $written[] = $path;
                ($this->write)($stage->stagedPath($path), $content);
            }
        } catch (\RuntimeException) {
            // Put back every file that was begun. A working copy that cannot be put back is
            // thrown away whole, so half an answer can never be reviewed or published.
            try {
                foreach ($written as $path) {
                    ($this->write)($stage->stagedPath($path), $was[$path]);
                }
            } catch (\RuntimeException) {
                $stage->destroy();
            }

            return self::NOT_WRITTEN;
        }

        return $new === [] ? self::CHANGED : null;
    }

    /** @return array<string, array<string, array{text: string, patch: string}>> */
    private function all(): array
    {
        if ($this->answers !== null) {
            return $this->answers;
        }

        $this->answers = [];
        // No file (''), or one that is not there: no answers. file_get_contents('') would throw.
        $data = is_file($this->file) ? json_decode((string) @file_get_contents($this->file), true) : null;

        $this->request = is_array($data) && is_string($data['request'] ?? null) ? $data['request'] : '';

        foreach (is_array($data) && is_array($data['steps'] ?? null) ? $data['steps'] : [] as $step) {
            if (is_string($step['page'] ?? null) && is_string($step['step'] ?? null)) {
                $this->steps[$step['page']] = $step['step'];
            }

            foreach ([Sandbox::PHASE_PLAN, Sandbox::PHASE_EDIT] as $phase) {
                $text = $step[$phase]['text'] ?? null;
                $patch = $step[$phase]['patch'] ?? '';

                if (is_string($step['page'] ?? null) && is_string($text) && $text !== '' && is_string($patch) && ($phase === Sandbox::PHASE_PLAN || $patch !== '')) {
                    $this->answers[$step['page']][$phase] = ['text' => $text, 'patch' => $patch];
                }
            }
        }

        return $this->answers;
    }
}
