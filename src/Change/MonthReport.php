<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

use Webgentic\Local\Agent\RecordedAnswers;

/**
 * A printable page for a client: what changed on their site in one month.
 *
 * The caller reads the rows from the database. This class only turns them into one HTML
 * document, so it can be tested with plain arrays and never touches the database or the network.
 * The page has no script and loads nothing from elsewhere, so it prints the same offline and
 * cannot leak a visit to a third party.
 *
 * Each row is an array with the keys id, title, status, created_at, decided_at, decided_by,
 * asked_by, note, summary, page, files, ai, recorded and undone_at.
 */
final class MonthReport
{
    private const MONTHS = [
        1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June',
        7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November',
        12 => 'December',
    ];

    private const MAX_FILES = 8;
    private const MAX_SUMMARY = 400;

    /**
     * @param list<array<string, mixed>> $changes
     */
    public static function html(
        string $siteName,
        string $siteUrl,
        string $month,
        array $changes,
        int $generatedAt
    ): string {
        [$start] = self::monthRange($month);
        $label = self::MONTHS[(int) gmdate('n', $start)] . ' ' . gmdate('Y', $start);

        $published = [];
        $notPublished = [];
        $waiting = 0;
        $undone = 0;

        foreach ($changes as $row) {
            $status = (string) ($row['status'] ?? '');

            if ($status === 'applied' || $status === 'reverted' || $status === 'revert_conflict') {
                $published[] = $row;

                if ($status === 'reverted') {
                    $undone++;
                }
            } elseif ($status === 'rejected' || $status === 'refused') {
                $notPublished[] = $row;
            } elseif ($status === 'proposed') {
                $waiting++;
            }
        }

        $newestFirst = static function (array $a, array $b): int {
            return [self::publishedAt($b), (int) ($b['id'] ?? 0)]
                <=> [self::publishedAt($a), (int) ($a['id'] ?? 0)];
        };
        usort($published, $newestFirst);
        usort($notPublished, $newestFirst);

        $site = self::e($siteName);
        $heading = 'Changes to ' . $site . ' in ' . self::e($label);

        $body = '<h1>' . $heading . '</h1>';

        if ($published === [] && $notPublished === [] && $waiting === 0) {
            $body .= '<p class="summary">Nothing was changed on ' . $site . ' in '
                . self::e($label) . '.</p>';
        } else {
            $body .= '<p class="summary">'
                . self::e(self::summaryLine(count($published), $undone, count($notPublished), $waiting))
                . '</p>';
        }

        foreach ($published as $row) {
            $body .= self::publishedCard($row, $siteUrl);
        }

        if ($notPublished !== []) {
            $body .= '<h2>Not published</h2><ul class="plain">';

            foreach ($notPublished as $row) {
                $body .= '<li>' . self::e((string) ($row['title'] ?? '')) . ' <span class="muted">('
                    . self::e(self::date(self::publishedAt($row))) . ')</span></li>';
            }

            $body .= '</ul>';
        }

        $footer = 'Made by Webgentic Local on ' . self::date($generatedAt)
            . ". Every change can be undone from the site's History.";

        return '<!DOCTYPE html>' . "\n"
            . '<html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex">'
            . '<title>' . $heading . '</title>'
            . '<style>' . self::css() . '</style></head><body><main>'
            . $body
            . '<footer>' . self::e($footer) . '</footer>'
            . '</main></body></html>' . "\n";
    }

    /**
     * The start of a month and the start of the next one, in UTC.
     *
     * @return array{0: int, 1: int}
     */
    public static function monthRange(string $month): array
    {
        $error = 'Give the month as YYYY-MM, for example 2026-11.';

        if (preg_match('/^(\d{4})-(\d{2})$/', $month, $m) !== 1) {
            throw new \InvalidArgumentException($error);
        }

        $year = (int) $m[1];
        $number = (int) $m[2];

        if ($year < 2000 || $number < 1 || $number > 12) {
            throw new \InvalidArgumentException($error);
        }

        // gmmktime rolls month 13 over to January of the next year, which is what December needs.
        return [gmmktime(0, 0, 0, $number, 1, $year), gmmktime(0, 0, 0, $number + 1, 1, $year)];
    }

    private static function summaryLine(int $published, int $undone, int $rejected, int $waiting): string
    {
        $parts = [];

        if ($published === 0) {
            $parts[] = 'No changes were published.';
        } else {
            $sentence = $published . ($published === 1 ? ' change was' : ' changes were') . ' published';

            if ($undone > 0) {
                $sentence .= ' and ' . $undone . ($undone === 1 ? ' was' : ' were') . ' undone';
            }

            $parts[] = $sentence . '.';
        }

        if ($rejected > 0) {
            $parts[] = $rejected . ($rejected === 1 ? ' was' : ' were') . ' not published.';
        }

        if ($waiting > 0) {
            $parts[] = $waiting . ($waiting === 1 ? ' is' : ' are') . ' waiting for review.';
        }

        return implode(' ', $parts);
    }

    /** @param array<string, mixed> $row */
    private static function publishedCard(array $row, string $siteUrl): string
    {
        $status = (string) ($row['status'] ?? '');
        $html = '<section class="change"><h2>' . self::e((string) ($row['title'] ?? '')) . '</h2>';

        $html .= '<p class="muted">' . self::e('Published ' . self::date(self::publishedAt($row))) . '</p>';

        if ($status === 'reverted') {
            $undoneAt = $row['undone_at'] ?? null;
            $text = is_int($undoneAt) ? 'Undone on ' . self::date($undoneAt) : 'Undone';
            $html .= '<p class="undone">' . self::e($text) . '</p>';
        } elseif ($status === 'revert_conflict') {
            $html .= '<p class="undone">An undo was tried but needs a person to check it.</p>';
        }

        $askedBy = trim((string) ($row['asked_by'] ?? ''));
        $decidedBy = trim((string) ($row['decided_by'] ?? ''));

        if ($askedBy !== '') {
            $html .= '<p>Asked by ' . self::e($askedBy) . '</p>';
        }

        if ($decidedBy !== '') {
            $html .= '<p>Published by ' . self::e($decidedBy) . '</p>';
        }

        $note = trim((string) ($row['note'] ?? ''));

        if ($note !== '') {
            $html .= '<p>Note: ' . self::e($note) . '</p>';
        }

        $summary = trim((string) ($row['summary'] ?? ''));

        if ($summary !== '') {
            if (mb_strlen($summary) > self::MAX_SUMMARY) {
                $summary = rtrim(mb_substr($summary, 0, self::MAX_SUMMARY)) . '...';
            }

            $html .= '<p>' . self::e($summary) . '</p>';
        }

        $page = trim((string) ($row['page'] ?? ''));

        if ($page !== '') {
            $link = self::pageLink($page, $siteUrl);
            $html .= '<p>On the page ' . ($link !== null
                ? '<a href="' . self::e($link) . '">' . self::e($page) . '</a>'
                : self::e($page)) . '</p>';
        }

        if (($row['recorded'] ?? 0) === 1) {
            $html .= '<p class="muted">' . RecordedAnswers::MARK . '</p>';
        } elseif (($row['ai'] ?? true) === false) {
            $html .= '<p class="muted">Made without AI</p>';
        }

        $files = array_values(array_map('strval', (array) ($row['files'] ?? [])));

        if ($files !== []) {
            $html .= '<ul class="files">';

            foreach (array_slice($files, 0, self::MAX_FILES) as $file) {
                $html .= '<li>' . self::e($file) . '</li>';
            }

            if (count($files) > self::MAX_FILES) {
                $html .= '<li>and ' . (count($files) - self::MAX_FILES) . ' more</li>';
            }

            $html .= '</ul>';
        }

        return $html . '</section>';
    }

    /**
     * Only http(s) addresses and site paths become links. Anything else (a javascript: address,
     * for one) is shown as text, so a stored value can never run when the page is opened.
     */
    private static function pageLink(string $page, string $siteUrl): ?string
    {
        if (preg_match('#^https?://#i', $page) === 1) {
            return $page;
        }

        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $page) === 1 || str_starts_with($page, '//')) {
            return null;
        }

        if (preg_match('#^https?://#i', $siteUrl) !== 1) {
            return null;
        }

        return rtrim($siteUrl, '/') . '/' . ltrim($page, '/');
    }

    /** @param array<string, mixed> $row */
    private static function publishedAt(array $row): int
    {
        $decided = $row['decided_at'] ?? null;

        return is_int($decided) ? $decided : (int) ($row['created_at'] ?? 0);
    }

    private static function date(int $timestamp): string
    {
        return gmdate('j M Y', $timestamp);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function css(): string
    {
        return 'body{margin:0;font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;'
            . 'color:#1a1a1a;background:#fff}'
            . 'main{max-width:46rem;margin:0 auto;padding:1rem}'
            . 'h1{font-size:1.5rem;line-height:1.25;margin:0 0 .75rem}'
            . 'h2{font-size:1.1rem;margin:0 0 .25rem}'
            . '.summary{font-size:1.05rem;margin:0 0 1.5rem}'
            . '.change{border-top:1px solid #ccc;padding:1rem 0;break-inside:avoid;overflow-wrap:anywhere}'
            . '.change p{margin:.25rem 0}'
            . '.muted{color:#555}.undone{font-weight:600}'
            . '.files,.plain{margin:.5rem 0;padding-left:1.25rem;font-size:.9rem}'
            . 'a{color:#0b4fb3}'
            . 'footer{border-top:1px solid #ccc;margin-top:1.5rem;padding-top:1rem;color:#555;font-size:.85rem}'
            . '@media print{@page{size:A4;margin:18mm}body{font-size:11pt}main{max-width:none;padding:0}'
            . 'a{color:#000;text-decoration:none}}';
    }
}
