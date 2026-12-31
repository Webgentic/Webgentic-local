<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Agent\Sandbox;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\Stage;

/**
 * A large request as a list of steps.
 *
 * The AI proposes the list, the person agrees to it, and each step is then planned and made on
 * its own: one change, with its own review, publish and undo. The list is kept here, so it goes
 * on after the browser was closed. What became of a step is never stored: it is read from the
 * change the step made, which is the one place that knows.
 *
 * The AI may write the list as one plan in groups, the most important first (stepBlock()). The
 * groups are in its reply and are drawn by the browser: here a step of a group is a step that
 * needs no other one, and a group the person did not tick is its steps left out.
 *
 * Part of Handler.
 */
trait JobTools
{
    /** The most steps in one job. A longer list is a project, not a request. */
    public const JOB_STEPS_MAX = 10;

    /**
     * Keep a list of steps the person agreed to.
     *
     * A step left out before the start is kept in the list and never made: the owner sees what
     * was left out, and the AI is told. A position that is not in the list is refused, never
     * ignored, because ignoring it would make a step the owner did not want.
     *
     * @param array<string, mixed> $payload conversation_id, title, request, steps (a list of words),
     *                                      left_out (positions in steps, counted from 1), known_job
     *                                      (the unfinished list the person is shown, 0 for none), and
     *                                      two lists beside steps, in the same order: pages (the page
     *                                      a step is about) and after (the position of the step it
     *                                      needs, 0 for none, null for the one before it). The page
     *                                      of a product may end in "&like=12": the product whose
     *                                      description the owner chose as the example
     * @return array<string, mixed>
     */
    private function jobStart(array $payload): array
    {
        $conversation = $this->ownedConversation($payload);
        $given = is_array($payload['steps'] ?? null) ? array_values($payload['steps']) : [];
        $leftOut = $payload['left_out'] ?? [];
        $pages = is_array($payload['pages'] ?? null) ? array_values($payload['pages']) : [];
        $after = $payload['after'] ?? [];
        $after = is_array($after) ? array_values($after) : [-1];
        [$pages, $example] = $this->exampleOf($pages);
        // Where each step of the list as it was sent is in the list that is kept.
        $places = [0 => 0];
        $steps = [];
        $kept = 0;

        foreach (is_array($leftOut) ? $leftOut : [0] as $position) {
            if (!is_int($position) || $position < 1 || $position > count($given)) {
                throw new UserFacingException('A step to leave out is not in the list. Nothing was started.');
            }
        }

        foreach ($given as $index => $step) {
            $words = self::oneLine($step, 300);

            // Only a step before this one can be needed, so a list never waits for itself.
            $needs = $after[$index] ?? null;

            if ($needs !== null && (!is_int($needs) || !isset($places[$needs]))) {
                throw new UserFacingException('A step needs one that is not before it in the list. Nothing was started.');
            }

            if ($words !== '') {
                $out = in_array($index + 1, (array) $leftOut, true);
                $steps[] = [$words, $out ? 1 : 0, self::stepPage($pages[$index] ?? ''), $needs === null ? count($steps) : $places[$needs]];
                $places[$index + 1] = count($steps);
                $kept += $out ? 0 : 1;
            }
        }

        if (count($after) > count($given)) {
            throw new UserFacingException('There are more places than steps in the list. Nothing was started.');
        }

        if (count($steps) < 2 || count($steps) > self::JOB_STEPS_MAX) {
            throw new UserFacingException('A list has 2 to ' . self::JOB_STEPS_MAX . ' steps. Ask for a smaller part of the work.');
        }

        if ($kept === 0) {
            throw new UserFacingException('Every step is left out. Keep at least one to start.');
        }

        $request = trim(mb_strcut(is_string($payload['request'] ?? null) ? mb_scrub($payload['request'], 'UTF-8') : '', 0, 8000, 'UTF-8'));
        $title = self::oneLine($payload['title'] ?? null, 80);
        $conversationId = (int) $conversation['id'];

        $known = is_int($payload['known_job'] ?? null) ? $payload['known_job'] : 0;

        $this->db->transaction(function () use ($conversationId, $title, $request, $steps, $known, $example): void {
            // One list at a time in a conversation: the one the person is shown stops for this one.
            $this->db->execute('UPDATE jobs SET stopped_at = ? WHERE id = ? AND conversation_id = ? AND stopped_at IS NULL', [$this->clock->now(), $known, $conversationId]);

            // Another tab may have started this plan already: a second list would stop that one half
            // way. Read after the write above, which holds the database, so no request can begin
            // between this look and the new list; a refusal takes that write back.
            if ($this->db->selectOne("SELECT id FROM turns WHERE conversation_id = ? AND status IN ('queued', 'running') LIMIT 1", [$conversationId]) !== null) {
                throw new UserFacingException('Another request is running in this conversation. Wait for it, or press Stop first.');
            }

            // Any other list was started where this person did not see it, and its first step may
            // not have begun: it is never stopped unseen.
            if ($this->db->selectOne('SELECT id FROM jobs WHERE conversation_id = ? AND stopped_at IS NULL LIMIT 1', [$conversationId]) !== null) {
                throw new UserFacingException('Another list of steps was started in this conversation, perhaps in another tab. Look at it first. Start puts this one in its place.');
            }

            $this->db->execute(
                'INSERT INTO jobs (conversation_id, title, request, example, created_at) VALUES (?, ?, ?, ?, ?)',
                [$conversationId, $title !== '' ? $title : self::shortText($request, 60), $request, $example, $this->clock->now()]
            );
            $jobId = $this->db->lastInsertId();
            // A list that another one took the place of can never go on: its choice goes with it.
            $this->db->execute('UPDATE jobs SET example = 0 WHERE conversation_id = ? AND id <> ? AND example <> 0', [$conversationId, $jobId]);

            foreach ($steps as $index => [$words, $skipped, $page, $needs]) {
                $this->db->execute(
                    'INSERT INTO job_steps (job_id, position, title, skipped, page, after_position) VALUES (?, ?, ?, ?, ?, ?)',
                    [$jobId, $index + 1, $words, $skipped, $page, $needs]
                );
            }
        });

        return ['job' => $this->jobOf($conversationId)];
    }

    /**
     * The one product a list is written like, taken off the pages of its steps: only its number is
     * kept, and only of a product that the website gives with words of its own. It is never one of
     * the products the list writes.
     *
     * @param list<mixed> $pages
     * @return array{0: list<mixed>, 1: int} the pages without it, and its number, 0 for none
     */
    private function exampleOf(array $pages): array
    {
        $found = [];
        $written = [];

        foreach ($pages as $index => $page) {
            if (is_string($page) && preg_match('~^([^#]*#product-(\d+))(?:&like=(.*))?$~Ds', $page, $m) === 1) {
                $pages[$index] = $m[1];
                $written[] = $m[2];
                $found[] = $m[3] ?? '';
            }
        }

        $found = array_values(array_unique($found));

        if ($found === [] || $found === ['']) {
            return [$pages, 0];
        }

        if (
            count($found) > 1 || preg_match('/^[1-9]\d{0,17}$/D', $found[0]) !== 1 || in_array($found[0], $written, true)
            || $this->exampleWords($this->contentBridge(), (int) $found[0]) === ''
        ) {
            throw new UserFacingException('The product to write them like was not found, has no description of its own, or is made with a page builder. Nothing was started. Choose another one, or No example.');
        }

        return [$pages, (int) $found[0]];
    }

    /** The page a step is about: an address on this site, else ''. Never cut and never guessed. */
    private static function stepPage(mixed $page): string
    {
        // A browser turns a backslash into a slash and takes "/." and "/.." away (%2e is a dot too),
        // and what is left may start with two slashes: another site.
        return is_string($page) && strlen($page) <= 2000
            && preg_match('~^/[^\\\\\x00-\x1F\x7F]*$~Du', $page) === 1
            && preg_match('~//|/(?:\.|%2e){1,2}(?:[/?#]|$)~Di', $page) === 0 ? $page : '';
    }

    /**
     * Stop a list where it is, carry on with it, leave one step out, or mark a step's draft to
     * publish later (keep) and take the mark off (unkeep). A mark publishes nothing.
     *
     * @param array<string, mixed> $payload job_id, do ('stop', 'go', 'skip', 'keep' or 'unkeep'), step_id for the last three,
     *                                      change_id for keep: the draft the person is looking at
     * @return array<string, mixed>
     */
    private function jobUpdate(array $payload): array
    {
        // The owner check is in the query: another person's list is not found.
        $job = $this->db->selectOne(
            'SELECT j.id, j.conversation_id FROM jobs j JOIN conversations c ON c.id = j.conversation_id WHERE j.id = ? AND c.user_id = ?',
            [(int) ($payload['job_id'] ?? 0), (int) ($payload['user_id'] ?? 0)]
        );

        if ($job === null) {
            throw new UserFacingException('That list of steps was not found.');
        }

        $do = $payload['do'] ?? '';

        if ((int) $this->db->selectOne('SELECT MAX(id) AS id FROM jobs WHERE conversation_id = ?', [(int) $job['conversation_id']])['id'] !== (int) $job['id']) {
            throw new UserFacingException('A newer list of steps took the place of that one.');
        }

        if ($do === 'skip') {
            $step = $this->db->selectOne('SELECT * FROM job_steps WHERE id = ? AND job_id = ?', [(int) ($payload['step_id'] ?? 0), (int) $job['id']]);
            $this->refuseStep($step === null ? null : $this->stepNow($step)[0]);
            $this->db->execute('UPDATE job_steps SET skipped = 1 WHERE id = ? AND job_id = ?', [(int) ($payload['step_id'] ?? 0), (int) $job['id']]);
        } elseif ($do === 'keep' || $do === 'unkeep') {
            $step = $this->db->selectOne('SELECT * FROM job_steps WHERE id = ? AND job_id = ?', [(int) ($payload['step_id'] ?? 0), (int) $job['id']]);

            if ($step === null) {
                throw new UserFacingException('That step was not found.');
            }

            [$state, $draft] = $this->stepNow($step);

            if ($state !== 'review') {
                throw new UserFacingException('That step has no draft waiting for you.');
            }

            // Only the draft that was looked at: a tab may still show the one before.
            if ($do === 'keep' && (int) ($payload['change_id'] ?? 0) !== $draft) {
                throw new UserFacingException('That is not the draft that waits for you now. Look at the newer one first.');
            }

            // And another one may take its place between the look above and this.
            $this->db->execute('UPDATE job_steps SET kept = ? WHERE id = ? AND change_id = ?', [$do === 'keep' ? 1 : 0, (int) $step['id'], (int) $step['change_id']]);
        } elseif ($do === 'stop' || $do === 'go') {
            $this->db->execute('UPDATE jobs SET stopped_at = ? WHERE id = ?', [$do === 'stop' ? $this->clock->now() : null, (int) $job['id']]);
        } else {
            throw new UserFacingException('Say what to do with the list: stop, go or skip, or keep or unkeep for a draft.');
        }

        return ['job' => $this->jobOf((int) $job['conversation_id'])];
    }

    /**
     * The newest list of steps in a conversation, each step with what became of it.
     *
     * next: the first step that can be made now, 0 when there is none, when one is being made, or
     * when the list is stopped. A draft that waits holds back only the steps that need it. ready:
     * every step it needs is live or was left out on purpose, and it was not tried before, so it may
     * start by itself; without it, only a person starts it. changes: the steps that have a draft, or
     * had one, each named by its step, because the draft becomes another one: see docs/shapes.md.
     * from: the position of the step Carry on makes first; 0 when the list is not stopped, or when
     * no step can be made until a draft is decided on.
     *
     * @return array{id: int, title: string, stopped: bool, next: int, ready: bool, from: int, steps: list<array{id: int, title: string, state: string, change_id: int, after: int}>, changes: list<array{id: int, job: int, step: int, page: string, change_id: int, state: string}>}|null
     */
    private function jobOf(int $conversationId): ?array
    {
        $job = $this->db->selectOne('SELECT * FROM jobs WHERE conversation_id = ? ORDER BY id DESC LIMIT 1', [$conversationId]);

        if ($job === null) {
            return null;
        }

        $steps = [];
        $changes = [];
        $now = [];
        $needs = [];
        $rows = $this->db->select('SELECT * FROM job_steps WHERE job_id = ? ORDER BY position', [(int) $job['id']]);

        foreach ($rows as $row) {
            [$state, $changeId] = $this->stepNow($row);
            $now[(int) $row['position']] = [$state, $changeId];
            $needs[(int) $row['position']] = (int) $row['after_position'];
            $steps[] = ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'state' => $state, 'change_id' => $changeId, 'after' => (int) $row['after_position']];
            $decided = match ($state) {
                'review' => (int) $row['kept'] === 1 ? 'kept' : 'waiting',
                'rejected' => 'dropped',
                'live' => 'published',
                'undone' => 'undone',
                // Not made yet, being made, or left out: not a change.
                default => null,
            };

            if ($decided !== null) {
                $changes[] = [
                    'id' => (int) $row['id'], 'job' => (int) $job['id'], 'step' => (int) $row['position'],
                    'page' => self::stepAddress((string) $row['page']), 'change_id' => $changeId, 'state' => $decided,
                ];
            }
        }

        $stopped = $job['stopped_at'] !== null;
        // The same rule finds both, so the step the button names is the one that is made.
        [$next, $ready] = in_array('making', array_column($now, 0), true) ? [0, false] : $this->nextStep((int) $job['id'], $rows, $now, $needs);
        $from = $stopped && $next !== 0 ? 1 + (int) array_search($next, array_column($steps, 'id'), true) : 0;

        return [
            'id' => (int) $job['id'], 'title' => (string) $job['title'], 'stopped' => $stopped, 'next' => $stopped ? 0 : $next,
            'ready' => !$stopped && $ready, 'from' => $from, 'steps' => $steps, 'changes' => $changes,
        ];
    }

    /**
     * The conversation a person is brought back to in a browser that remembers none: the last one
     * they used, when a draft of its list waits for Publish or Discard, or its list was stopped, or
     * its browser was closed, with steps still to make. Else 0: one that is at work needs nobody, and
     * an older list is found in History.
     */
    private function listToCarryOn(int $userId): int
    {
        $last = $this->db->selectOne('SELECT id, archived_at FROM conversations WHERE user_id = ? ORDER BY updated_at DESC, id DESC LIMIT 1', [$userId]);
        $job = $last === null || $last['archived_at'] !== null ? null : $this->jobOf((int) $last['id']);
        $states = array_column($job['steps'] ?? [], 'state');

        if ($job === null || in_array('making', $states, true)) {
            return 0;
        }

        return in_array('review', $states, true) || (in_array('todo', $states, true)
            && ($job['stopped'] || $job['ready'] || $this->planWaits((int) $last['id'], $job['steps']))) ? (int) $last['id'] : 0;
    }

    /**
     * True when the last thing said in a conversation is the plan of a step that can still be made:
     * its browser was closed while the step was planned. That step was tried, so the list is not
     * "ready" when no other one can start.
     *
     * @param list<array<string, mixed>> $steps as jobOf() gives them
     */
    private function planWaits(int $conversationId, array $steps): bool
    {
        $turn = $this->db->selectOne('SELECT phase, status, step_id, stream_path FROM turns WHERE conversation_id = ? ORDER BY id DESC LIMIT 1', [$conversationId]);
        $at = array_search((int) ($turn['step_id'] ?? 0), array_column($steps, 'id'), true);

        if ($turn === null || $at === false || $turn['phase'] !== Sandbox::PHASE_PLAN || $turn['status'] !== 'complete' || $steps[$at]['state'] !== 'todo') {
            return false;
        }

        $needs = array_combine(range(1, count($steps)), array_column($steps, 'after'));
        $before = array_map(static fn (int $position): string => $steps[$position - 1]['state'] ?? '', self::stepsBefore($at + 1, $needs));

        return array_intersect($before, ['todo', 'review', 'making', 'rejected', 'undone']) === []
            && $this->plansFiles($this->turnReply((string) $turn['stream_path']));
    }

    /**
     * Whether a plan names something to change that this site has. The entries are found as
     * parsePlan() in app.js finds them: words on the FILES line, then one on each line below it,
     * until a line with a space in it. What an entry is worth is not read from its words: "None" and
     * "a.css, b.css" are no file of the site, so they do not count.
     */
    private function plansFiles(string $reply): bool
    {
        $inFiles = false;

        foreach (array_map(trim(...), explode("\n", $reply)) as $line) {
            if (!$inFiles && preg_match('~^FILES\s*(?::\s*(.*))?$~iD', $line, $found) === 1) {
                $inFiles = true;
                $line = $found[1] ?? '';
            }

            // Possibly bulleted, or in backticks.
            $entry = $inFiles ? trim(ltrim($line, "-* \t"), "` \t") : '';

            // A sentence ends the list, on the line of FILES as on the lines below it.
            if (preg_match('~\s~', $entry) === 1) {
                return false;
            }

            if ($entry !== '' && $this->knowsEntry($entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * True for a page as a plan names one ("wordpress:page/5/content", or a new one), and for a file
     * that is there now, inside the site's own folder. A file still to be made is not known.
     */
    private function knowsEntry(string $entry): bool
    {
        [, $refs, $new] = $this->planPages([$entry]);

        if ($refs !== [] || $new !== []) {
            return true;
        }

        // The path is read as the edit reads it, so a way out of the site's folder is none.
        $path = Stage::cleanRelative($entry);
        $root = rtrim((string) DenyList::resolve($this->config->requireString('site_app_root')), '/');
        $file = $path === null ? null : DenyList::resolve($root . '/' . $path);

        return $root !== '' && $file !== null && str_starts_with($file, $root . '/') && is_file($file);
    }

    /**
     * The step to make now, and whether it may start by itself. One that may is chosen before one
     * that needs a press, so a step that asked something does not hold up those that do not need it.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, array{0: string, 1: int}> $now what became of each step, by its position
     * @param array<int, int> $needs the position each step needs, by its own
     * @return array{0: int, 1: bool}
     */
    private function nextStep(int $jobId, array $rows, array $now, array $needs): array
    {
        $press = 0;
        $last = $this->db->selectOne('SELECT t.status FROM turns t JOIN job_steps s ON s.id = t.step_id WHERE s.job_id = ? ORDER BY t.id DESC LIMIT 1', [$jobId]);
        // The AI failed, or the day's limit was reached: the next step would most likely end the same way.
        $failed = in_array($last['status'] ?? '', ['failed', 'limit_reached'], true);

        foreach ($rows as $row) {
            $position = (int) $row['position'];
            $before = array_map(static fn (int $at): string => $now[$at][0] ?? '', self::stepsBefore($position, $needs));

            if ($now[$position][0] !== 'todo' || array_intersect($before, ['todo', 'review', 'making']) !== []) {
                continue;
            }

            if (!$failed && array_intersect($before, ['rejected', 'undone']) === [] && !$this->stepTried((int) $row['id'], $now[$needs[$position]][1] ?? 0)) {
                return [(int) $row['id'], true];
            }

            $press = $press === 0 ? (int) $row['id'] : $press;
        }

        return [$press, false];
    }

    /**
     * The positions a step builds on: the one it needs, the one that needs, and so on.
     *
     * @param array<int, int> $needs
     * @return list<int>
     */
    private static function stepsBefore(int $position, array $needs): array
    {
        $before = [];

        for ($at = $needs[$position] ?? 0; $at > 0 && $at !== $position && !in_array($at, $before, true); $at = $needs[$at] ?? 0) {
            $before[] = $at;
        }

        return $before;
    }

    /**
     * True when a step without a draft was asked for already: the AI answered with a question, or
     * found nothing to change. It would be asked again for ever, and each time costs a request.
     * Not one that was stopped, and not when the step it needs was decided on since then.
     */
    private function stepTried(int $stepId, int $neededChange): bool
    {
        $turn = $this->db->selectOne('SELECT status, started_at FROM turns WHERE step_id = ? ORDER BY id DESC LIMIT 1', [$stepId]);

        if ($turn === null || $turn['status'] === 'interrupted') {
            return false;
        }

        $needed = $this->db->selectOne('SELECT decided_at FROM changes WHERE id = ?', [$neededChange]);

        return (int) ($needed['decided_at'] ?? 0) <= (int) $turn['started_at'];
    }

    /**
     * Refuse a step that would change a file, or a page, of a draft of this list that still waits.
     * Every draft is a copy of the live file, so only one of the two could be published. The step
     * needs that draft from now on, unless that would drop the step it needed before: there is room
     * for one. It keeps that one then, and only a person starts it again.
     *
     * A correction of a draft names the draft, not its step. What that draft holds already is not in
     * its way, and a refusal leaves the step as it was: its draft still waits and is a good one.
     *
     * @param int $stepId the step to make, 0 for none
     * @param int $reviseOf the draft to correct, 0 for none
     * @param list<string> $files
     * @param list<string> $refs pages the CMS keeps ("page/5/content")
     * @param list<string> $new new pages ("new-page-hours.html")
     */
    private function refuseSharedFile(int $stepId, int $reviseOf, array $files, array $refs, array $new): void
    {
        $plain = static fn (string $path): string => strtolower(ltrim(str_replace('\\', '/', $path), './'));
        $filesOf = fn (int $changeId): array => array_map($plain, array_column($this->db->select('SELECT path FROM change_files WHERE change_id = ?', [$changeId]), 'path'));
        $files = array_map($plain, $files);

        if ($reviseOf > 0) {
            $stepId = (int) ($this->db->selectOne('SELECT id FROM job_steps WHERE change_id = ?', [$reviseOf])['id'] ?? 0);
            $files = array_diff($files, $filesOf($reviseOf));
            $refs = array_diff($refs, array_column($this->db->select('SELECT ref FROM change_content WHERE change_id = ?', [$reviseOf]), 'ref'));
            $new = array_diff($new, $this->newPagesOf($reviseOf));
        }

        $rows = $this->db->select('SELECT * FROM job_steps WHERE job_id = (SELECT job_id FROM job_steps WHERE id = ?) ORDER BY position', [$stepId]);
        $needs = array_map(intval(...), array_column($rows, 'after_position', 'position'));
        $needed = (int) (array_column($rows, 'after_position', 'id')[$stepId] ?? 0);

        foreach ($rows as $other) {
            [$state, $changeId] = $this->stepNow($other);

            if ((int) $other['id'] === $stepId || $state !== 'review') {
                continue;
            }

            $same = array_intersect($files, $filesOf($changeId)) !== [] ? 'file' : '';

            foreach ($this->db->select('SELECT ref, made FROM change_content WHERE change_id = ?', [$changeId]) as $page) {
                $mine = (string) $page['made'] !== '' ? array_intersect($new, $this->newPagesOf($changeId)) !== [] : in_array((string) $page['ref'], $refs, true);
                $same = $mine ? 'page' : $same;
            }

            if ($same !== '') {
                if ($reviseOf === 0 && ($needed === 0 || in_array($needed, self::stepsBefore((int) $other['position'], $needs), true))) {
                    $this->db->execute('UPDATE job_steps SET after_position = ? WHERE id = ?', [(int) $other['position'], $stepId]);
                }

                throw new UserFacingException('This step changes the same ' . $same . ' as step ' . $other['position'] . '. Publish or discard that one first.');
            }
        }
    }

    /**
     * The new pages a draft makes, by the names their plan gave them. The CMS knows such a page by a
     * number, and so does a newer version of the draft: the name is in the version it replaces.
     *
     * @return list<string> ("new-page-hours.html")
     */
    private function newPagesOf(int $changeId): array
    {
        $names = [];

        while ($changeId > 0) {
            $change = $this->db->selectOne('SELECT page_plan, replaces FROM changes WHERE id = ?', [$changeId]);
            $names = [...$names, ...explode("\n", (string) ($change['page_plan'] ?? ''))];
            $before = (int) ($change['replaces'] ?? 0);
            // A version replaces an older one, so this always ends.
            $changeId = $before < $changeId ? $before : 0;
        }

        return $names;
    }

    /**
     * todo, making, review, live, undone, rejected or skipped, and the change that says so: after
     * "Publish again" that is the newer one, which is the one Undo takes back.
     *
     * @param array<string, mixed> $step
     * @return array{0: string, 1: int}
     */
    private function stepNow(array $step): array
    {
        $changeId = (int) $step['change_id'];

        if ($this->db->selectOne("SELECT id FROM turns WHERE step_id = ? AND status IN ('queued', 'running') LIMIT 1", [(int) $step['id']]) !== null) {
            return ['making', $changeId];
        }

        if ((int) $step['skipped'] === 1) {
            return ['skipped', $changeId];
        }

        $change = $step['change_id'] === null ? null
            : $this->db->selectOne('SELECT status, reverted_by FROM changes WHERE id = ?', [(int) $step['change_id']]);
        $live = true;

        // Undone, and that Undo undone again ("Publish again"): live.
        for ($i = 0; $change !== null && $change['status'] === 'reverted' && $change['reverted_by'] !== null && $i < 50; $i++) {
            $live = !$live;
            $changeId = (int) $change['reverted_by'];
            $change = $this->db->selectOne('SELECT status, reverted_by FROM changes WHERE id = ?', [$changeId]);
        }

        return [match ($change['status'] ?? '') {
            'proposed' => 'review',
            'applied' => $live ? 'live' : 'undone',
            'reverted' => 'undone',
            'rejected' => 'rejected',
            // Not made yet, or an attempt that came to nothing.
            default => 'todo',
        }, $changeId];
    }

    /** Refuse unless the step is one that can be made, or left out, now. */
    private function refuseStep(?string $state): void
    {
        $why = match ($state) {
            'todo', 'rejected', 'undone' => null,
            null => 'That step was not found.',
            'making' => 'That step is being made. Wait for it, or stop it first.',
            'review' => 'That step is waiting for review. Publish or discard it first.',
            'live' => 'That step is on your site already. Undo it first.',
            default => 'That step was left out.',
        };

        if ($why !== null) {
            throw new UserFacingException($why);
        }
    }

    /**
     * The step a turn is for, checked: in a list of this conversation that is not stopped.
     *
     * @param array<string, mixed> $payload
     */
    private function stepOfTurn(int $conversationId, array $payload): ?int
    {
        $id = (int) ($payload['step_id'] ?? 0);

        if ($id === 0) {
            return null;
        }

        $row = $this->db->selectOne(
            'SELECT s.*, j.stopped_at FROM job_steps s JOIN jobs j ON j.id = s.job_id
             WHERE s.id = ? AND j.id = (SELECT MAX(id) FROM jobs WHERE conversation_id = ?)',
            [$id, $conversationId]
        );

        if ($row === null) {
            throw new UserFacingException('That step was not found.');
        }

        if ($row['stopped_at'] !== null) {
            throw new UserFacingException('That list of steps was stopped. Press "Carry on" to go on with it.');
        }

        $this->refuseStep($this->stepNow($row)[0]);

        // One step is made at a time. Of steps that build on one another, one draft at a time too:
        // a copy of the site without the draft that waits would be the wrong start.
        $rows = $this->db->select('SELECT * FROM job_steps WHERE job_id = ? ORDER BY position', [(int) $row['job_id']]);
        $needs = array_map(intval(...), array_column($rows, 'after_position', 'position'));
        $before = self::stepsBefore((int) $row['position'], $needs);

        foreach ($rows as $other) {
            $at = (int) $other['position'];
            $state = (int) $other['id'] === $id ? '' : $this->stepNow($other)[0];

            if ($state === 'making') {
                throw new UserFacingException('Another step is being made.');
            }

            if ($state === 'review' && (in_array($at, $before, true) || in_array((int) $row['position'], self::stepsBefore($at, $needs), true))) {
                throw new UserFacingException('Another step is waiting for review. Publish or discard it first.');
            }

            if ($state === 'todo' && in_array($at, $before, true)) {
                throw new UserFacingException('This step needs step ' . $at . ', which is not made yet.');
            }
        }

        return $id;
    }

    /**
     * Put away what a stopped step had made so far; true when there was such a step.
     *
     * Stop stops the list first and the turn second, so an edit that ends unfinished in a stopped
     * list was stopped by the person. So was an interrupted one, whatever became of its list: Stop
     * pressed from another conversation reaches the turn only. Half of a step is not a draft: it is never offered, and
     * Carry on makes the whole step again. An edit that had finished is a draft like any other.
     */
    private function dropStoppedStep(int $turnId, int $changeId, bool $finished): bool
    {
        $turn = $this->db->selectOne(
            'SELECT t.status, j.stopped_at FROM turns t JOIN job_steps s ON s.id = t.step_id JOIN jobs j ON j.id = s.job_id WHERE t.id = ?',
            [$turnId]
        );

        if ($turn === null || ($turn['status'] !== 'interrupted' && ($turn['stopped_at'] === null || $finished))) {
            return false;
        }

        $this->dropMade($changeId);
        $this->stageFor($changeId)->destroy();
        $this->db->execute(
            'UPDATE changes SET status = \'refused\', refused_reason = ?, decided_at = ? WHERE id = ?',
            ['Stopped at your request.', $this->clock->now(), $changeId]
        );

        return true;
    }

    /** What the AI is told about the job a turn belongs to, or about making one. */
    private function stepBlock(string $phase, int $turnId): string
    {
        $row = $this->db->selectOne(
            'SELECT s.id, s.position, s.job_id, j.request FROM turns t JOIN job_steps s ON s.id = t.step_id JOIN jobs j ON j.id = s.job_id WHERE t.id = ?',
            [$turnId]
        );

        if ($row === null) {
            return $phase !== Sandbox::PHASE_PLAN ? '' : "If the request is large and its parts build on one another (each needs the ones "
                . "before it), do not plan it in one go. Answer with TITLE and PLAN, then STEPS: and a numbered list of 2 to "
                . self::JOB_STEPS_MAX . " steps in the order to make them, one line each, in plain words. Each step must leave the site "
                . "working when it and the ones before it are published and the later ones are not. Then stop: no CHANGES and no "
                . "FILES. The owner agrees to the list and each step is planned when it is reached. A small request never gets steps, and "
                . "separate things to put right are a plan in groups, never steps.\n\n";
        }

        $states = ['review' => 'a draft, not on the site: do not build on it', 'live' => 'published, on the site now', 'undone' => 'undone', 'rejected' => 'rejected by the owner', 'skipped' => 'left out by the owner'];
        $lines = '';
        $count = 0;

        foreach ($this->db->select('SELECT * FROM job_steps WHERE job_id = ? ORDER BY position', [(int) $row['job_id']]) as $step) {
            $count++;
            $lines .= $step['position'] . '. ' . $step['title'] . ' ('
                . ((int) $step['id'] === (int) $row['id'] ? 'THIS STEP' : ($states[$this->stepNow($step)[0]] ?? 'later, not now')) . ")\n";
        }

        return 'This is step ' . $row['position'] . ' of ' . $count . " of a larger job. The owner agreed to these steps:\n" . $lines
            . "The whole job, in the owner's words: " . str_replace("\n", ' ', (string) $row['request']) . "\n"
            . ($phase === Sandbox::PHASE_PLAN
                ? "Plan this step only, on top of the site as it is now. Answer with TITLE, PLAN, CHANGES and FILES, never with STEPS. "
                    . "If the site has it already, say so and list no files.\n\n"
                : "Make this step only.\n\n");
    }
}
