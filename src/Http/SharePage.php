<?php

declare(strict_types=1);

namespace Webgentic\Local\Http;

use Webgentic\Local\Agent\RecordedAnswers;

/**
 * The page a share link opens: a waiting change in words, for someone without an account, and
 * a form to say "Looks good" or "Needs changes".
 *
 * No script at all, so the page works with JavaScript off and nothing on it can act for the
 * visitor. Everything interpolated goes through View::e(). It never shows code, file names or
 * anyone's address: the daemon sends only the change's name, its plain lines and its words.
 */
final class SharePage
{
    /**
     * @param array<string, mixed> $view    What share.view returned.
     * @param string               $action  The form's address (this page's own path).
     * @param string               $message A line to show above the form, after an answer or a refusal.
     */
    public static function html(array $view, string $action, string $message = '', bool $isError = false): string
    {
        $e = static fn (mixed $v): string => View::e(is_scalar($v) ? (string) $v : '');
        $site = (string) ($view['site'] ?? 'the website');

        if (($view['found'] ?? false) !== true) {
            return self::frame(
                'This link has stopped working',
                '<h1>This link has stopped working</h1><p>It may have been stopped, or it is older than its time limit. '
                . 'Ask the person who sent it for a new one.</p>',
                $site
            );
        }

        $body = '<p class="lead">' . $e('A change to ' . $site . ' is waiting for a yes before it goes live. Only people with this link can see it.') . '</p>';
        $body .= '<h1>' . $e($view['title'] ?? '') . '</h1>';

        if (($view['recorded'] ?? 0) === 1) {
            $body .= '<p class="where">' . RecordedAnswers::MARK . '</p>';
        }

        $items = is_array($view['items'] ?? null) ? $view['items'] : [];

        if ($items !== []) {
            $body .= '<h2>What will change</h2><ul class="items">';

            foreach ($items as $item) {
                $text = is_array($item) ? (string) ($item['text'] ?? '') : (string) $item;
                $body .= '<li>' . $e(preg_replace('/\s*\[code\]\s*$/', '', $text)) . '</li>';
            }

            $body .= '</ul>';
        } elseif (trim((string) ($view['summary'] ?? '')) !== '') {
            $body .= '<h2>What will change</h2><p>' . $e($view['summary']) . '</p>';
        }

        $words = is_array($view['words'] ?? null) ? $view['words'] : [];

        if ($words !== []) {
            $body .= '<h2>The words, before and after</h2>';

            foreach ($words as $pair) {
                if (!is_array($pair)) {
                    continue;
                }

                $body .= '<div class="pair"><p class="before"><span class="tag">Now</span>' . $e($pair['before'] ?? '') . '</p>'
                    . '<p class="after"><span class="tag">New</span>' . $e($pair['after'] ?? '') . '</p></div>';
            }
        }

        $page = is_array($view['page'] ?? null) ? $view['page'] : null;
        $siteUrl = rtrim((string) ($view['site_url'] ?? ''), '/');

        if ($page !== null && $siteUrl !== '' && preg_match('#^https?://#i', $siteUrl) === 1 && str_starts_with((string) $page['path'], '/')) {
            $title = trim((string) ($page['title'] ?? ''));
            $body .= '<p class="where">On the page <a href="' . $e($siteUrl . $page['path']) . '" rel="noreferrer noopener" target="_blank">'
                . $e($title !== '' ? $title : $page['path']) . '</a> (it shows the site as it is now, before the change).</p>';
        }

        $status = (string) ($view['status'] ?? '');

        if ($status !== 'proposed') {
            $when = isset($view['decided_at']) && is_int($view['decided_at']) ? ' on ' . gmdate('j M Y', $view['decided_at']) : '';
            $body .= '<p class="done">' . $e(match ($status) {
                'applied', 'reverted', 'revert_conflict' => 'This change was published' . $when . '.',
                default => 'This change was not published.',
            }) . '</p>';
        }

        if ($message !== '') {
            $body .= '<p class="' . ($isError ? 'error' : 'thanks') . '" role="' . ($isError ? 'alert' : 'status') . '">' . $e($message) . '</p>';
        }

        if (($view['can_answer'] ?? false) === true) {
            $body .= '<form method="post" action="' . $e($action) . '" class="answer">'
                . '<h2>Your answer</h2>'
                . '<label for="name">Your name <span class="optional">optional</span></label>'
                . '<input id="name" name="name" type="text" maxlength="80" autocomplete="name">'
                . '<label for="comment">Comment <span class="optional">needed for "Needs changes"</span></label>'
                . '<textarea id="comment" name="comment" rows="4" maxlength="1000"></textarea>'
                . '<div class="buttons">'
                . '<button type="submit" name="verdict" value="yes" class="yes">Looks good</button>'
                . '<button type="submit" name="verdict" value="no" class="no">Needs changes</button>'
                . '</div></form>';
        }

        $expires = isset($view['expires_at']) && is_int($view['expires_at']) ? gmdate('j M Y', $view['expires_at']) : '';
        $body .= '<p class="small">' . $e('Nothing on this page changes the site. ' . ($expires !== '' ? 'The link works until ' . $expires . '.' : '')) . '</p>';

        return self::frame((string) ($view['title'] ?? 'A change'), $body, $site);
    }

    private static function frame(string $title, string $body, string $site): string
    {
        $e = static fn (string $v): string => View::e($v);

        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<meta name="referrer" content="no-referrer">'
            . '<title>' . $e($title . ' | ' . $site) . '</title>'
            . '<style>'
            . ':root{color-scheme:light dark;--fg:#1d2330;--muted:#5a6272;--line:#d9dde5;--bg:#fff;--soft:#f4f6f9;--ok:#17663a;--no:#9b2c1f;--accent:#1f4fd1}'
            . '@media (prefers-color-scheme:dark){:root{--fg:#e8ebf1;--muted:#a7afbf;--line:#394050;--bg:#14171d;--soft:#1d2129;--ok:#6fd39a;--no:#f19a8c;--accent:#8fb0ff}}'
            . 'body{margin:0;background:var(--bg);color:var(--fg);font:16px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}'
            . 'main{max-width:42rem;margin:0 auto;padding:2rem 1.25rem 3rem}'
            . 'h1{font-size:1.6rem;line-height:1.25;margin:.25rem 0 1.25rem}h2{font-size:1.05rem;margin:1.75rem 0 .5rem}'
            . '.lead,.small,.where{color:var(--muted)}.small{font-size:.875rem;margin-top:2rem}'
            . '.items{padding-left:1.25rem}.items li{margin:.25rem 0}'
            . '.pair{border:1px solid var(--line);border-radius:8px;margin:.5rem 0;overflow:hidden}'
            . '.pair p{margin:0;padding:.6rem .8rem}.pair .before{background:var(--soft);color:var(--muted)}'
            . '.tag{display:inline-block;min-width:2.75rem;font-size:.75rem;font-weight:600;text-transform:uppercase;color:var(--muted)}'
            . 'a{color:var(--accent)}a:focus-visible,button:focus-visible,input:focus-visible,textarea:focus-visible{outline:3px solid var(--accent);outline-offset:2px}'
            . 'label{display:block;font-weight:600;margin:.9rem 0 .3rem}.optional{font-weight:400;color:var(--muted);font-size:.875rem}'
            . 'input,textarea{box-sizing:border-box;width:100%;font:inherit;color:inherit;background:var(--bg);border:1px solid var(--line);border-radius:6px;padding:.6rem}'
            . '.buttons{display:flex;gap:.75rem;flex-wrap:wrap;margin-top:1rem}'
            . 'button{font:inherit;font-weight:600;min-height:44px;padding:.55rem 1.1rem;border-radius:6px;border:1px solid var(--line);background:var(--soft);color:var(--fg);cursor:pointer}'
            . 'button.yes{background:var(--ok);border-color:var(--ok);color:#fff}'
            . '@media (prefers-color-scheme:dark){button.yes{color:#0d1a12}}'
            . '.thanks{color:var(--ok);font-weight:600}.error{color:var(--no);font-weight:600}.done{font-weight:600}'
            . '</style></head><body><main>' . $body . '</main></body></html>';
    }
}
