<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;
use Webgentic\Local\Change\CheckRecord;
use Webgentic\Local\Change\CodeAdvice;
use Webgentic\Local\Change\DataRules;
use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\FileDiff;
use Webgentic\Local\Change\Preview;
use Webgentic\Local\Change\PreviewSafety;
use Webgentic\Local\Change\SecurityRules;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Change\SyntaxCheck;
use Webgentic\Local\Change\UnsafeStageException;
use Webgentic\Local\Seo\AskFirst;

/**
 * What a person is shown before publishing: the draft, its preview, its checks and its
 * cautions.
 *
 * Part of Handler; it uses the handler's database, clock and helpers.
 */
trait ReviewTools
{
    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function changeShow(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];

        $files = $this->db->select(
            'SELECT path, operation, lines_added, lines_removed FROM change_files
             WHERE change_id = ? ORDER BY path',
            [$changeId]
        );

        // The diff text is recomputed from the staging copy, not stored, so the person reads
        // what would be applied now.
        $diffs = [];

        $content = $this->contentOf($changeId);

        foreach ($files as $index => $file) {
            if (isset($content[(string) $file['path']])) {
                $files[$index]['label'] = $content[(string) $file['path']]['label'];
            }
        }

        if ($change['status'] === 'proposed') {
            try {
                $stage = $this->stageFor($changeId);
                $now = $this->diffsFor($changeId, $stage);
                $stops = $this->seoStops($changeId, $now, $stage);

                foreach ($now as $diff) {
                    $diffs[] = $diff->toArray() + (isset($content[$diff->path]) ? ['label' => $content[$diff->path]['label'], 'content' => true] : []);
                }
            } catch (UnsafeStageException) {
                throw new UserFacingException('This change cannot be shown: its working copy holds something that is not an ordinary file.');
            }
        }

        $checks = json_decode((string) ($change['checks'] ?? ''), true);
        // What Publish will ask or refuse now, not when the draft was made.
        $checks = array_merge(array_values(array_filter(is_array($checks) ? $checks : [], static fn (mixed $c): bool => $change['status'] !== 'proposed' || !AskFirst::isOne($c))), $stops ?? []);

        return [
            'publish_paused' => $this->setting('publish_paused') === '1',
            'pause_reason' => $this->setting('pause_reason'),
            'previous' => $this->previousVersion($change),
            // The page it was asked on, so a review opened elsewhere can say where to see it.
            'page' => $this->changePage($change),
            'change' => [
                'id' => $changeId,
                'conversation_id' => (int) $change['conversation_id'],
                'title' => (string) ($change['title'] ?? ''),
                'summary' => (string) $change['summary'],
                'plan' => (string) $change['plan'],
                // 1 when the demo's recordings made it, not an AI: see RecordedAnswers.
                'recorded' => $this->isRecorded($change['turn_id'] ?? null) ? 1 : 0,
                // What it does, one plain line per thing a visitor will notice ([] when the agent
                // gave no list, and for a text fix or an edit on the page).
                'items' => self::storedItems($change['items'] ?? null),
                'checks' => $checks,
                // Which draft this is: sent back with a yes to what it asks, so that the yes is to this one.
                'print' => (string) ($change['diff_fingerprint'] ?? ''),
                // Whether the drawer can ask the site to render this change before approval.
                'preview' => $change['status'] === 'proposed' && $this->config->get('preview.enabled', true) !== false,
                'status' => (string) $change['status'],
                'refused_reason' => $change['refused_reason'],
                // A note kept on the change (who agreed it), so the review can show and edit it.
                'note' => (string) ($change['note'] ?? ''),
                'commit_hash' => $change['commit_hash'],
                'created_at' => (int) $change['created_at'],
                'decided_at' => $change['decided_at'] === null ? null : (int) $change['decided_at'],
                // Timed publish and undo, a trial, and a change handed over for publishing.
                ...$this->scheduleOf($changeId),
                'mine' => (int) $this->conversationOwner((int) $change['conversation_id']) === (int) ($payload['user_id'] ?? 0),
                'asked_by' => $this->personName($this->conversationOwner((int) $change['conversation_id'])),
                'handed_name' => $change['handed_to'] === null ? '' : $this->personName((int) $change['handed_to']),
            ],
            // Whether this person may hand a change over (they are not the owner), and whether a
            // share link can be made (the interface has a public address).
            'can_hand_over' => !$this->isOwner((int) ($payload['user_id'] ?? 0)),
            'can_share' => $this->interfaceUrl() !== '',
            // Its pull request, when the project's repository is connected.
            'pull_request' => $this->pullState($changeId),
            'files' => $files,
            'diffs' => $diffs,
            // The pictures it puts on the site, with their descriptions.
            'pictures' => $change['status'] === 'proposed' ? $this->newPictures($changeId) : [],
            // One this website could not keep private until Publish: see ContentBridge::addPicture().
            'pictures_open' => $change['status'] === 'proposed' && $this->db->selectOne("SELECT 1 AS yes FROM change_media WHERE change_id = ? AND kept = ''", [$changeId]) !== null,
            // Page content in the change (edits made on the page): path => its name and address.
            'content' => array_map(
                // Once published, the owner may have put it live by hand: only what Publish did is said.
                static fn (string $path, array $item): array => ['path' => $path, 'label' => $item['label'] . ($item['made'] !== 'keep' ? ''
                        : ($change['status'] === 'proposed' ? ' (saved as a draft, not shown to visitors)' : ' (saved as a draft at Publish)')),
                    'url' => $item['url'], 'new' => $item['made'] === 'publish' || $item['made'] === 'keep'],
                array_keys($content),
                array_values($content)
            ),
        ];
    }

    /**
     * For a version made through "Ask for a change": the version it replaced, as that version's
     * diff was when it was replaced (its working copy is gone), so the reviewer can see what
     * is different this time. Null for a first version, or one replaced before snapshots.
     *
     * @param array<string, mixed> $change
     * @return array{id: int, title: string, files: list<mixed>}|null
     */
    private function previousVersion(array $change): ?array
    {
        $old = (int) ($change['replaces'] ?? 0);

        if ($old <= 0) {
            return null;
        }

        $row = $this->db->selectOne('SELECT id, title, diff_snapshot FROM changes WHERE id = ?', [$old]);
        $files = json_decode((string) ($row['diff_snapshot'] ?? ''), true);

        if (!is_array($files)) {
            return null;
        }

        return ['id' => $old, 'title' => (string) ($row['title'] ?? ''), 'files' => array_values($files)];
    }

    /**
     * The diff of a version that is about to be replaced, kept small: each file's unified diff
     * up to 64 KB and 256 KB in all, marked truncated where cut.
     *
     * @param list<FileDiff> $diffs
     */
    public static function diffSnapshot(array $diffs): string
    {
        $files = [];
        $budget = 262144;

        foreach ($diffs as $diff) {
            $text = $diff->isBinary ? '' : $diff->unified;
            $room = max(0, min(65536, $budget));
            $cut = strlen($text) > $room;

            if ($cut) {
                $text = mb_strcut($text, 0, $room);
            }

            $budget -= strlen($text);
            $files[] = ['path' => $diff->path, 'unified' => $text, 'truncated' => $cut || $diff->truncated];
        }

        return (string) json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Show a waiting change on the website before approval: what the drawer can swap in the
     * browser (stylesheets, wording), and, where the CMS has a hook, a private copy of the theme
     * the site renders for the owner's browser only. See Change\Preview and Change\PreviewSafety.
     *
     * The preview is made from exactly what was reviewed: a staging copy that changed since
     * the proposal is refused here as it is at Approve.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function changePreview(array $payload): array
    {
        $change = $this->ownedChange($payload);
        $changeId = (int) $change['id'];

        if ($change['status'] !== 'proposed') {
            throw new UserFacingException('That change has already been ' . $change['status'] . ', so there is nothing to preview.');
        }

        if ($this->config->get('preview.enabled', true) === false) {
            throw new UserFacingException('Previews are switched off on this install (preview.enabled).');
        }

        $stage = $this->stageFor($changeId);

        try {
            $diffs = $this->diffsFor($changeId, $stage);
        } catch (UnsafeStageException) {
            throw new UserFacingException('This change cannot be shown: its working copy holds something that is not an ordinary file.');
        }

        $reviewed = (string) ($change['diff_fingerprint'] ?? '');

        if ($diffs === [] || $reviewed === '' || !hash_equals($reviewed, Differ::fingerprint($diffs))) {
            throw new UserFacingException('This change is different from the one that was reviewed, so it is not shown. Discard it and ask again.');
        }

        // Edits made on the page: the words as the page showed them, swapped in the browser. Any
        // other change to page content is shown by the site itself, in its theme.
        $pageText = json_decode((string) ($change['page_text'] ?? ''), true);
        $pages = $pageText === null ? $this->previewPages($changeId) : [];
        $plan = $this->preview($stage)->build($changeId, self::fileDiffs($diffs), $this->clock->now(), $pages);

        // An edit made in a file has two pairs: the file's own, and the page's (the words as the
        // page showed them). Where the file's pair has the same words and names the kind of
        // element they sit in, that pair is the one to show: the page's names no element, and
        // would change those words wherever the page reads them (a menu link that reads like
        // the heading), which publishing does not. An edit kept in the CMS keeps its pair: no
        // file pair stands for it, even when another edit changed the same words in a file.
        $named = [];

        foreach (array_merge($plan['text'], $plan['server_text']) as $pair) {
            if (isset($pair['in'])) {
                $named[$pair['before'] . "\0" . $pair['after']] = true;
            }
        }

        foreach (is_array($pageText) ? $pageText : [] as $pair) {
            if (is_array($pair) && is_string($pair['before'] ?? null) && is_string($pair['after'] ?? null)) {
                $inFiles = ($pair['where'] ?? '') === 'file';
                // The pair itself, or the whole text this shorter pair is a part of.
                $stoodFor = isset($named[$pair['before'] . "\0" . $pair['after']])
                    || (is_string($pair['whole_before'] ?? null) && is_string($pair['whole_after'] ?? null)
                        && isset($named[$pair['whole_before'] . "\0" . $pair['whole_after']]));

                if (!$inFiles || !$stoodFor) {
                    $plan['text'][] = ['before' => $pair['before'], 'after' => $pair['after']];
                }

                $plan['highlight'][] = $pair['after'];
            }
        }

        // Page content the site shows itself (a product's name and description by the AI): its
        // new words are pointed at too. Only what the preview shows: the name and the words of a
        // page that is there already, never a search title, which no page prints.
        if ($pages !== [] && $plan['token'] !== null) {
            foreach ($this->contentRowsOf($changeId) as $row) {
                if ((string) $row['made'] === '' && in_array(explode('/', (string) $row['ref'])[2] ?? '', ['title', 'content'], true)) {
                    array_push($plan['highlight'], ...PreviewSafety::newWords((string) $row['before_value'], (string) $row['after_value']));
                }
            }
        }

        $plan['text'] = array_slice($plan['text'], 0, 100);
        $plan['highlight'] = array_values(array_unique(array_slice($plan['highlight'], 0, 50)));

        foreach ($this->contentOf($changeId) as $path => $item) {
            $plan['files'][] = $pageText === null && ($pages === [] || $plan['token'] === null || $item['made'] !== '')
                ? ['path' => $path, 'label' => $item['label'], 'shown' => Preview::SHOWN_NO, 'reason' => match ($item['made']) {
                    'publish' => 'It is a page of its own: press "See the new page".',
                    'keep' => 'It stays a draft, not shown to visitors, when you publish. You find it in ' . $this->adapter->label() . ' with your other drafts.',
                    default => 'It shows after you approve.',
                }]
                : ['path' => $path, 'label' => $item['label'], 'shown' => $pages === [] ? Preview::SHOWN_BROWSER : Preview::SHOWN_PAGE, 'reason' => ''];
        }
        $shown = count(array_filter($plan['files'], static fn (array $f): bool => $f['shown'] !== Preview::SHOWN_NO));
        $this->logger->info('Preview made', ['change' => $changeId, 'shown' => $shown, 'server' => $plan['server']]);

        return ['change_id' => $changeId, 'title' => (string) ($change['title'] ?? '')] + $plan;
    }

    /**
     * The checks that can stop Publish: does it parse, do the fixed security rules allow it, and
     * would it write a shop's records when it runs.
     *
     * @param list<FileDiff> $diffs
     * @param (\Closure(string): void)|null $starts Told the name of each check as it starts, when it has a file to read.
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    private function codeChecks(Stage $stage, array $diffs, ?\Closure $starts = null): array
    {
        $read = array_filter($diffs, static fn (FileDiff $d): bool => $d->operation !== FileDiff::DELETE && !$d->isBinary);

        if (array_filter($read, static fn (FileDiff $d): bool => SyntaxCheck::kindOf($d->path) !== null) !== []) {
            $starts?->__invoke('code');
        }

        $errors = $this->syntaxCheck()->check($stage, $diffs);

        if (array_filter($read, static fn (FileDiff $d): bool => SecurityRules::reads($d->path)) !== []) {
            $starts?->__invoke(SecurityRules::KIND);
        }

        return array_merge($errors, SecurityRules::check($stage, $diffs), DataRules::check($stage, $diffs));
    }

    /**
     * Every row kept with a draft, the ones that matter first and the safety checks that found
     * nothing last. Call it after the secret scan has passed these diffs: see CheckRecord.
     *
     * @param list<FileDiff> $diffs
     * @param (\Closure(string): void)|null $starts Told the name of each check as it starts.
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    private function draftChecks(Stage $stage, array $diffs, ?\Closure $starts = null): array
    {
        $files = self::fileDiffs($diffs);
        $checks = array_merge(
            $this->codeChecks($stage, $files, $starts),
            $this->updateCautions($files),
            $this->reviewCautions($stage, $files)
        );

        return array_merge($checks, CheckRecord::passed($stage, $diffs, $checks));
    }

    /** The checks before Approve, with the PHP named in checks.php_binary or the daemon's own. */
    private function syntaxCheck(): SyntaxCheck
    {
        $binary = trim((string) $this->config->get('checks.php_binary', ''));

        return new SyntaxCheck($binary !== '' ? $binary : PHP_BINARY);
    }

    /**
     * Cautions for files a platform update would overwrite: a WordPress theme or plugin that is
     * distributed (it has a readme.txt) or is the parent of a child theme, and a Drupal
     * contributed theme or module. They never block Approve; they say where the change is safer.
     *
     * @param list<FileDiff> $diffs
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    private function updateCautions(array $diffs): array
    {
        $appRoot = $this->config->requireString('site_app_root');
        $cautions = [];
        $seen = [];

        foreach ($diffs as $diff) {
            $message = self::updateCaution($this->adapter->id(), $appRoot, $diff->path);

            if ($message === null || isset($seen[$message])) {
                continue;
            }

            $seen[$message] = true;
            $cautions[] = [
                'path' => $diff->path,
                'kind' => 'update',
                'status' => 'caution',
                'line' => null,
                'message' => $message,
            ];
        }

        return $cautions;
    }

    /**
     * The update caution for one path, or null.
     *
     * @param string $cms     The adapter id: wordpress, drupal, magento2 or plainphp.
     * @param string $appRoot The application root the path is relative to.
     * @param string $path    A changed path, relative to the application root.
     */
    public static function updateCaution(string $cms, string $appRoot, string $path): ?string
    {
        if ($cms === 'drupal' && preg_match('#(^|/)(themes|modules)/contrib/([^/]+)/#', $path, $m) === 1) {
            return 'The ' . ($m[2] === 'themes' ? 'theme' : 'module') . ' "' . $m[3] . '" comes from drupal.org: '
                . 'updating it with Composer replaces this file and the change is lost. A custom sub-theme or module keeps it.';
        }

        if ($cms !== 'wordpress' || preg_match('#^wp-content/(themes|plugins)/([^/]+)/#', $path, $m) !== 1) {
            return null;
        }

        $folder = $appRoot . '/wp-content/' . $m[1] . '/' . $m[2];

        if ($m[1] === 'plugins') {
            return is_file($folder . '/readme.txt')
                ? 'The plugin "' . $m[2] . '" is a distributed plugin: its next update replaces this file and the change is lost.'
                : null;
        }

        $header = (string) @file_get_contents($folder . '/style.css', false, null, 0, 8192);

        if (preg_match('/^[ \t\/*#@]*Template:\s*\S/mi', $header) === 1) {
            // A child theme: the safe place for changes.
            return null;
        }

        foreach (glob($appRoot . '/wp-content/themes/*/style.css') ?: [] as $style) {
            $child = (string) @file_get_contents($style, false, null, 0, 8192);

            if (preg_match('/^[ \t\/*#@]*Template:\s*' . preg_quote($m[2], '/') . '\s*$/mi', $child) === 1) {
                return 'This is the parent of the child theme "' . basename(dirname($style)) . '": a theme update replaces '
                    . 'this file. The change is safer in the child theme.';
            }
        }

        if (is_file($folder . '/readme.txt') || str_starts_with($m[2], 'twenty')) {
            return 'The theme "' . $m[2] . '" gets updates from its maker: the next update replaces this file and the '
                . 'change is lost. A child theme keeps changes through updates.';
        }

        return null;
    }

    /**
     * Code, size and missing-file cautions for a proposal. See Change\CodeAdvice.
     *
     * @param list<FileDiff> $diffs
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    private function reviewCautions(Stage $stage, array $diffs): array
    {
        $hosts = $this->siteHosts();
        $appRoot = rtrim($this->config->requireString('site_app_root'), '/\\');
        $docRoot = rtrim((string) $this->config->get('site_doc_root', ''), '/\\');
        $docRoot = $docRoot === '' ? $appRoot : $docRoot;
        $inChange = [];

        foreach ($diffs as $diff) {
            if ($diff->operation !== FileDiff::DELETE) {
                $inChange[$diff->path] = true;
            }
        }

        // The prefix of the document root inside the application root ("pub/" on Magento),
        // so a root-relative address can be matched to a file in the change.
        $docPrefix = '';

        if ($docRoot !== $appRoot && str_starts_with($docRoot . '/', $appRoot . '/')) {
            $docPrefix = trim(substr($docRoot, strlen($appRoot)), '/\\') . '/';
        }

        $exists = static function (string $relative, bool $fromDoc) use ($appRoot, $docRoot, $docPrefix, $inChange): bool {
            $inApp = $fromDoc ? $docPrefix . $relative : $relative;

            return isset($inChange[$inApp]) || is_file(($fromDoc ? $docRoot : $appRoot) . '/' . $relative);
        };

        $results = [];
        $cms = $this->adapter->id();

        foreach ($diffs as $diff) {
            $impact = CodeAdvice::impact($cms, $diff->path);

            if ($impact !== null) {
                $results[] = [
                    'path' => $diff->path,
                    'kind' => CodeAdvice::KIND_IMPACT,
                    'status' => SyntaxCheck::CAUTION,
                    'line' => null,
                    'message' => $impact,
                ];
            }

            if ($diff->operation === FileDiff::DELETE) {
                continue;
            }

            if ($diff->isBinary) {
                $heavy = CodeAdvice::heavyPicture($diff, strlen($stage->readStaged($diff->path)));

                if ($heavy !== null) {
                    $results[] = $heavy;
                }

                continue;
            }

            $bytes = $stage->readStaged($diff->path);

            foreach (CodeAdvice::code($diff, $bytes, $hosts) as $caution) {
                $results[] = $caution;
            }

            // Magento finds a stylesheet's pictures through its theme fallback, not beside it.
            foreach (CodeAdvice::missing($diff, $bytes, $exists, $this->adapter->id() !== 'magento2') as $caution) {
                $results[] = $caution;
            }
        }

        return array_merge($results, CodeAdvice::size($diffs, $this->liveLines($stage)));
    }

    /** @return callable(string): ?int */
    private function liveLines(Stage $stage): callable
    {
        return static function (string $path) use ($stage): ?int {
            try {
                $bytes = $stage->readLive($path);
            } catch (RuntimeException) {
                return null;
            }

            if ($bytes === null || $bytes === '') {
                return null;
            }

            return substr_count($bytes, "\n") + (str_ends_with($bytes, "\n") ? 0 : 1);
        };
    }

    /** @return list<string> The site's own host names, from site_url and the dock's origins. */
    private function siteHosts(): array
    {
        $hosts = [];
        $extra = $this->config->get('dock', []);
        $urls = [(string) $this->config->get('site_url', ''), (string) $this->config->get('base_url', '')];

        if (is_array($extra) && is_array($extra['extra_origins'] ?? null)) {
            foreach ($extra['extra_origins'] as $origin) {
                $urls[] = (string) $origin;
            }
        }

        foreach ($urls as $url) {
            $host = parse_url($url, PHP_URL_HOST);

            if (is_string($host) && $host !== '') {
                $hosts[] = strtolower($host);
            }
        }

        return array_values(array_unique($hosts));
    }
}
