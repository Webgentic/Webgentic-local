<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Change\FileDiff;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Change\SyntaxCheck;
use Webgentic\Local\Seo\AskFirst;
use Webgentic\Local\Seo\Audit;
use Webgentic\Local\Seo\Checks;
use Webgentic\Local\Seo\Draft;
use Webgentic\Local\Seo\Monitor;
use Webgentic\Local\Seo\Report;
use Webgentic\Local\Seo\SiteReader;

/**
 * Being found: in search engines and in the answers of AI assistants.
 *
 * An audit of the site and a check of one page are one reading (Seo\Audit), run from the
 * command line (`wgl seo`). Each one leaves a report in a folder of its own under
 * <data_dir>/seo. It fetches the site's own pages as a visitor would and changes nothing. A
 * draft that could take a page out of search also waits here for a yes before Publish.
 *
 * Part of Handler.
 */
trait SeoTools
{
    private ?\Closure $seoTransport = null;

    /** For tests: how a page is fetched. See Seo\SiteReader. */
    public function useSeoTransport(?\Closure $transport): void
    {
        $this->seoTransport = $transport;
    }

    private function seoRoot(): string
    {
        return rtrim((string) $this->config->get('data_dir', ''), '/\\') . '/seo';
    }

    /**
     * Read the site and write the report. Called by `wgl seo`.
     *
     * @param string $mode audit|page|monitor
     * @param string $page for a page check: its address on this site, or only the path
     * @param list<string> $main pages that matter most, beside the home page
     * @param ?\Closure $progress (int $done, int $total) => void
     * @param ?Draft $draft for a page check: the draft on that page
     * @param string $against for a monitor run: the folder of the report it is held against, '' for the newest whole one
     * @return array<string, mixed> as lastSeoReport() gives it
     */
    public function runSeo(string $mode, string $page = '', array $main = [], ?\Closure $progress = null, ?Draft $draft = null, string $against = ''): array
    {
        $site = $this->seoSite();
        $reader = new SiteReader($site, $this->seoTransport);
        $before = $mode !== 'monitor' || $against === '' ? null : Report::load($against);

        // One from before the website moved is no measure any more: an audit made since then is.
        if ($mode === 'monitor' && ($before === null || array_filter($before['main'], static fn (string $one): bool => !$reader->owns($one)) !== [])) {
            $before = Report::load(Report::latest($this->seoRoot()));
        }

        if ($mode === 'monitor' && $before === null) {
            // Nothing to hold it against yet: this one is what the next is held against.
            $mode = 'audit';
        }

        $pages = match (true) {
            $mode === 'page' => [$page],
            // The same pages as last time, or the two reports say nothing about each other.
            $before !== null && $before['main'] !== [] => $before['main'],
            default => array_merge([''], $main !== [] ? $main : $this->seoMainPages()),
        };
        $whole = [];

        foreach ($pages as $one) {
            $whole[] = $this->seoAddress((string) $one, $before !== null ? 'The website\'s address has changed since the last report. Make a new one first: wgl seo audit.' : '');
        }

        $report = (new Audit($reader, $site . '/', $draft))->run($mode, $whole, $this->clock->now(), $before, $progress);

        try {
            $folder = Report::save($report, $this->seoRoot());
        } catch (\RuntimeException $e) {
            $this->logger->error('An SEO report could not be saved', ['error' => $e->getMessage()]);

            throw new UserFacingException($e->getMessage());
        }

        $this->logger->info('SEO report written', ['mode' => $mode, 'pages' => $report['read'], 'findings' => count($report['findings'])]);

        return $this->seoReport($folder) ?? throw new UserFacingException('The report could not be read back from ' . $folder);
    }

    private function seoSite(): string
    {
        $site = rtrim((string) $this->config->get('site_url', ''), '/');

        if (preg_match('#^https?://[^/]#i', $site) !== 1) {
            throw new UserFacingException('The website\'s own address is not set, so it cannot be read. Set site_url in the configuration file on the server.');
        }

        return $site;
    }

    /** The whole address of a page of this site, from an address or only a path. Any other is refused, with $why. */
    private function seoAddress(string $one, string $why = ''): string
    {
        $one = trim($one);
        $site = $this->seoSite();
        $url = preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|\\\\)#i', $one) === 1 ? $one : $site . '/' . ltrim($one, '/');

        if (!(new SiteReader($site, $this->seoTransport))->owns($url)) {
            throw new UserFacingException($why !== '' ? $why : $one . ' is not a page of this website.');
        }

        return explode('#', $url, 2)[0];
    }

    /**
     * The newest report of the site (an audit or a monthly check, not the check of one page).
     *
     * @return ?array<string, mixed> as Audit told it, its findings as lists, with `folder`
     */
    public function lastSeoReport(): ?array
    {
        return $this->seoReport(Report::latest($this->seoRoot(), false));
    }

    /** @return ?array<string, mixed> */
    private function seoReport(string $folder): ?array
    {
        $report = $folder === '' ? null : json_decode((string) @file_get_contents($folder . '/evidence/report.json'), true);

        return is_array($report) ? ['folder' => $folder] + $report : null;
    }

    /**
     * The pages the owner already named as the ones to look after: those the site watch reads and
     * a publish checks (at most CHECK_PATHS_MAX). No other list is kept for this.
     *
     * @return list<string>
     */
    private function seoMainPages(): array
    {
        return self::storedCheckPaths($this->setting('check_paths'));
    }

    // --------------------------------------------------- what waits for a yes --

    /** Files a fact of the site may stand in, besides its markup. */
    private const SEO_FACTS = ['md', 'markdown', 'yml', 'yaml', 'json', 'neon', 'xml', 'txt', 'js', 'ts', 'jsx', 'tsx', 'vue', 'astro'];

    /**
     * What a draft changes that is not published without the person's yes to exactly that, and what
     * in it is not finished. See Seo\AskFirst. Worked out from the draft as it is each time: on the
     * card, and again when Publish is pressed or its time comes.
     *
     * @param list<FileDiff> $diffs what would be published
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    private function seoStops(int $changeId, array $diffs, Stage $stage): array
    {
        $files = [];
        $content = [];
        $texts = [];
        $paths = [];

        foreach ($diffs as $diff) {
            $paths[$diff->path] = true;

            if (!$diff->isBinary && !self::isContentPath($diff->path)) {
                $files[] = [
                    'path' => $diff->path,
                    'before' => $diff->operation === FileDiff::ADD ? null : $stage->readLive($diff->path),
                    'after' => $diff->operation === FileDiff::DELETE ? null : $stage->readStaged($diff->path),
                ];
            }
        }

        foreach ($this->contentRowsOf($changeId) as $row) {
            if (isset($paths[(string) $row['path']])) {
                [$kind, $item, $field] = explode('/', (string) $row['ref']) + ['', '', ''];
                $url = trim((string) $row['url']);
                [$was, $is] = $this->wordsPair((string) $row['ref'], (string) $row['before_value'], (string) $row['after_value']);
                $content[] = [
                    'path' => (string) $row['path'], 'page' => $url === '' ? $kind . ' ' . $item : Audit::path($url), 'field' => $field,
                    'before' => $was,
                    'after' => $is,
                ];
                $texts[] = ['path' => (string) $row['path'], 'before' => (string) $row['before_value'], 'after' => (string) $row['after_value']];
            }
        }

        $change = $this->db->selectOne('SELECT turn_id, conversation_id, diff_fingerprint FROM changes WHERE id = ?', [$changeId]) ?? [];
        // Read only when a fact has to be looked for: what the person asked for, in their own words, and the files of the site.
        $site = function () use ($change): \Generator {
            foreach ($this->db->select("SELECT prompt FROM turns WHERE conversation_id = ? AND phase = 'plan'", [(int) ($change['conversation_id'] ?? 0)]) as $row) {
                yield (string) $row['prompt'];
            }

            foreach ($this->textFiles([...self::MARKUP, ...self::SEO_FACTS]) as $full) {
                yield (string) @file_get_contents($full);
            }
        };
        // A plan's draft has no turn and is the AI's all the same.
        $byAi = ($change['turn_id'] ?? null) !== null || $this->db->selectOne('SELECT 1 AS yes FROM plan_items WHERE change_id = ?', [$changeId]) !== null;
        $asks = AskFirst::of($files, $content, $byAi, $site);
        $seen = json_decode($this->setting('seo_seen'), true)[$changeId] ?? null;

        // The check of this very draft read the page as the website shows it, which says more than its files.
        foreach (is_array($seen) && ($change['diff_fingerprint'] ?? '') === $seen['print'] ? $seen['pages'] : [] as $some) {
            foreach ($some as $about => $says) {
                $asks[] = AskFirst::about($about, '', $says);
            }
        }

        return array_merge(AskFirst::unfinished(array_merge($files, $texts)), $asks);
    }

    /**
     * Stop a draft that is not finished, or that changes something the person was not asked about.
     *
     * @param list<FileDiff> $diffs what would be published
     * @param mixed $yes the kinds the person said yes to
     * @param mixed $print the draft they saw when they did: a yes is to that one, and not to what it says since
     * @return list<string> those of them that this draft asks
     */
    private function refuseWithoutYes(int $changeId, array $diffs, Stage $stage, mixed $yes, mixed $print): array
    {
        $yes = is_array($yes) ? array_values(array_filter($yes, 'is_string')) : [];
        $now = $this->db->selectOne('SELECT diff_fingerprint FROM changes WHERE id = ?', [$changeId])['diff_fingerprint'] ?? null;
        $changed = $yes !== [] && ($now === null || $print !== $now);
        $yes = $changed ? [] : $yes;
        $stops = $this->seoStops($changeId, $diffs, $stage);
        $unfinished = array_column(array_filter($stops, static fn (array $s): bool => $s['status'] === SyntaxCheck::FAILED), 'message');

        if ($unfinished !== []) {
            throw new UserFacingException('Not published: the draft is not finished. ' . implode(' ', array_slice($unfinished, 0, 3)));
        }

        $open = AskFirst::open($stops, $yes);

        if ($open !== []) {
            throw new UserFacingException(
                'Not published yet: this needs your yes first. ' . ($changed ? 'The draft was changed after you said yes. ' : '') . implode(' ', array_slice($open, 0, 3)) . ' Open the draft, tick it there, then press Publish again.',
                $changed ? UserFacingException::ANOTHER_DRAFT : 0
            );
        }

        return array_values(array_intersect(array_unique(array_column($stops, 'kind')), $yes));
    }

    /**
     * What the check of a draft saw on the page itself, and its files may not show: a search engine
     * told not to list it, or another canonical address. Publish asks about it.
     *
     * @param string $page the page that was checked
     * @param array<string, mixed> $report
     */
    private function keepSeen(int $changeId, string $print, string $page, array $report): void
    {
        // One that was edited while the check read it was not what was checked.
        if ($changeId === 0 || $print === '' || $print !== ($this->db->selectOne('SELECT diff_fingerprint FROM changes WHERE id = ?', [$changeId])['diff_fingerprint'] ?? '')) {
            return;
        }

        $all = json_decode($this->setting('seo_seen'), true);
        $all = is_array($all) ? $all : [];
        // What was seen on its other pages stays, as long as it is the same draft.
        $pages = ($all[$changeId]['print'] ?? '') === $print ? $all[$changeId]['pages'] : [];
        unset($pages[$page]);

        foreach ($report['changes'] as $one) {
            $about = Monitor::ASKED[$one['field']] ?? null;

            if ($about !== null) {
                $pages[$page][$about] = (isset($pages[$page][$about]) ? $pages[$page][$about] . ' ' : '') . 'On ' . Audit::path((string) $one['url']) . ' it goes from "' . Checks::cut($one['before'], 80) . '" to "' . Checks::cut($one['after'], 80) . '".';
            }
        }

        $all[$changeId] = ['print' => $print, 'pages' => $pages];
        // Only drafts that still wait have anything to ask.
        $waiting = array_flip(array_column($this->db->select("SELECT id FROM changes WHERE status = 'proposed'"), 'id'));
        $all = array_filter($all, static fn (array $one, int $id): bool => $one['pages'] !== [] && isset($waiting[$id]), ARRAY_FILTER_USE_BOTH);
        $this->putSetting('seo_seen', $all === [] ? '' : (string) json_encode($all, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
