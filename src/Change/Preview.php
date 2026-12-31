<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

use RuntimeException;
use Webgentic\Local\Cms\AdapterInterface;
use Webgentic\Local\Support\PlainFile;

/**
 * A waiting change shown on the website before anyone approves it.
 *
 * Two ways, used together:
 *
 *  - In the browser, on any site: the drawer swaps a changed stylesheet in for the one the page
 *    linked, and replaces wording that changed in a template. Nothing is sent to the server.
 *  - On the server, where the CMS has a hook for it (WordPress): a private copy of the theme with
 *    the waiting files in it, which the site reads instead of its own theme for the owner's
 *    browser only. The copy is a folder under `preview_root` named after a random token. The
 *    drawer keeps the token in a cookie; the bridge plugin hashes it, finds the folder and
 *    checks the owner is a signed-in administrator. Files the change does not touch are links
 *    to the live ones, so a copy costs almost nothing, except block templates and settings
 *    (.html, .json), which are copied because WordPress 7.1 refuses a template whose real path
 *    is outside the theme folder.
 *
 * Either way a file is shown early only when PreviewSafety says showing it runs nothing new. A
 * copy lives for half an hour, and goes as soon as the change is approved or rejected.
 *
 * Folder layout: <preview_root>/<sha256 of token>/manifest.json and .../themes/<theme>/...
 * The preview root belongs to the agent user and the content group, mode 2750, so the site's
 * PHP (a member of the content group) can read it and nothing but the agent can write it.
 */
final class Preview
{
    public const TTL_SECONDS = 1800;

    /** More files than this in one theme and the copy is not made. */
    private const MAX_FILES = 8000;

    /** Folders a theme keeps that the site never reads. */
    private const SKIP = ['.git', '.svn', '.hg', 'node_modules'];

    public const SHOWN_PAGE = 'page';
    public const SHOWN_BROWSER = 'browser';
    public const SHOWN_PARTLY = 'partly';
    public const SHOWN_NO = 'no';

    /**
     * @param string $root     The preview folder.
     * @param string $docRoot  The website's document root, to work out a stylesheet's address.
     * @param string $sitePath The path part of the website's address ('' or '/blog').
     */
    public function __construct(
        private string $root,
        private Stage $stage,
        private AdapterInterface $adapter,
        private string $docRoot = '',
        private string $sitePath = ''
    ) {
        $this->root = rtrim($root, '/\\');
    }

    /**
     * The address path a file is served at, from the document root: web/modules/x/a.css on a
     * Drupal site whose document root is web/ is /modules/x/a.css. Null when the file is not
     * under the document root (a Magento theme's source, which is compiled).
     */
    public function addressOf(string $relative): ?string
    {
        $app = str_replace('\\', '/', rtrim($this->stage->appRoot(), '/\\'));
        $doc = str_replace('\\', '/', rtrim($this->docRoot, '/\\'));
        $file = $app . '/' . ltrim($relative, '/');

        if ($doc === '' || !str_starts_with($file, $doc . '/')) {
            return $doc === '' ? '/' . ltrim($relative, '/') : null;
        }

        return rtrim($this->sitePath, '/') . '/' . substr($file, strlen($doc) + 1);
    }

    /**
     * Why the preview folder cannot be used, or '' when it can: it must be a real folder, not a
     * link, and on Linux owned by this user and not writable by anyone else.
     */
    public static function rootProblem(string $root): string
    {
        if ($root === '') {
            return 'No preview folder is configured.';
        }

        $stat = @lstat($root);

        if ($stat === false) {
            return 'The preview folder ' . $root . ' does not exist. Run: sudo php bin/wgl upgrade';
        }

        if (($stat['mode'] & 0170000) !== 0040000) {
            return 'The preview folder ' . $root . ' is not a plain folder.';
        }

        if (DIRECTORY_SEPARATOR === '/' && function_exists('posix_geteuid')) {
            if ((int) $stat['uid'] !== posix_geteuid()) {
                return 'The preview folder ' . $root . ' does not belong to the agent user.';
            }

            if (($stat['mode'] & 0002) !== 0) {
                return 'Anyone can write in the preview folder ' . $root . '.';
            }
        }

        return '';
    }

    /**
     * Work out what of a change can be shown early, and make the server copy if one is needed.
     *
     * @param list<FileDiff> $diffs The change as it would be applied now.
     * @return array{
     *     token: ?string,
     *     expires: int,
     *     server: bool,
     *     files: list<array{path: string, shown: string, reason: string}>,
     *     css: list<array{path: string, css: string, url: ?string}>,
     *     text: list<array{before: string, after: string}>,
     *     server_text: list<array{before: string, after: string}>,
     *     blocks: list<array{before: string, after: string}>,
     *     highlight: list<string>
     * }
     *   token:     for the cookie, when the site renders a copy; null otherwise.
     *   files:     each changed file and how it is shown (page, browser, partly, no) with why not.
     *   css:       stylesheets for the browser to swap in.
     *   text:      wording for the browser to replace, where the site does not render a copy.
     *              A pair may carry `in`, the kind of element its old words sit in (a tag name):
     *              the browser then changes them in that kind of element only.
     *   server_text: wording in the files the copy holds, for the browser to use if the site
     *              turns out not to render the copy (another browser, a cache, open_basedir).
     *   highlight: new wording to point the owner at on the page.
     * @param bool $aside a copy for a picture of the draft (Bridge\ProofTools), which leaves the
     *        owner's open preview alone and is left alone by the next one. drop() removes it.
     */
    public function build(int $changeId, array $diffs, int $now, array $pages = [], bool $aside = false): array
    {
        $rootProblem = self::rootProblem($this->root);
        $paths = array_map(static fn (FileDiff $d): string => $d->path, $diffs);
        $serverRoots = $rootProblem === '' ? $this->adapter->previewRoots($paths) : [];
        $files = [];
        $css = [];
        $text = [];
        $serverText = [];
        $blocks = [];
        $highlight = [];
        /** @var array<string, array{safe: bool, bytes: ?string}> $forCopy */
        $forCopy = [];
        // Page content is shown by the site itself, from a file beside the copy of the theme.
        $pages = $rootProblem === '' && $this->adapter->id() === 'wordpress' ? $pages : [];
        $needsCopy = $pages !== [];

        foreach ($diffs as $diff) {
            try {
                $before = $diff->operation === FileDiff::ADD ? null : $this->stage->readLive($diff->path);
                $after = $diff->operation === FileDiff::DELETE
                    ? null
                    : ($diff->isBinary ? "\0" : $this->stage->readStaged($diff->path));
            } catch (RuntimeException) {
                $files[] = ['path' => $diff->path, 'shown' => self::SHOWN_NO, 'reason' => 'It could not be read for a preview.'];
                continue;
            }

            $judged = PreviewSafety::judge($diff->path, $before, $after);
            $inCopy = self::under($diff->path, $serverRoots);

            if ($inCopy) {
                $forCopy[$diff->path] = ['safe' => $judged['safe'], 'bytes' => $after];
            }

            if (!$judged['safe']) {
                if ($judged['wording'] && $judged['text'] !== []) {
                    // A value inside PHP code: nothing runs early, the browser swaps the wording.
                    array_push($text, ...$judged['text']);

                    foreach ($judged['text'] as $pair) {
                        $highlight[] = $pair['after'];
                    }

                    $files[] = ['path' => $diff->path, 'shown' => self::SHOWN_PARTLY, 'reason' => $judged['reason']];
                    continue;
                }

                $files[] = ['path' => $diff->path, 'shown' => self::SHOWN_NO, 'reason' => $judged['reason']];
                continue;
            }

            foreach (array_merge(array_column($judged['text'], 'after'), $judged['marks']) as $words) {
                $highlight[] = $words;
            }

            if ($judged['css'] !== null) {
                // A stylesheet is linked by its live address even when the site renders a copy,
                // so the browser swaps it in either way.
                $css[] = ['path' => $diff->path, 'css' => $judged['css'], 'url' => $this->addressOf($diff->path)];
                $files[] = ['path' => $diff->path, 'shown' => $inCopy ? self::SHOWN_PAGE : self::SHOWN_BROWSER, 'reason' => ''];
                continue;
            }

            if ($inCopy) {
                $needsCopy = true;
                // Kept in case the site does not render the copy: the drawer then swaps the
                // wording in the browser instead.
                array_push($serverText, ...$judged['text']);
                $files[] = ['path' => $diff->path, 'shown' => self::SHOWN_PAGE, 'reason' => ''];
                continue;
            }

            if ($judged['text'] !== [] || $judged['blocks'] !== []) {
                array_push($text, ...$judged['text']);
                array_push($blocks, ...$judged['blocks']);
                $files[] = $judged['structural']
                    ? ['path' => $diff->path, 'shown' => self::SHOWN_PARTLY, 'reason' => 'The new wording is shown; the layout changes show after you approve.']
                    : ['path' => $diff->path, 'shown' => self::SHOWN_BROWSER, 'reason' => ''];
                continue;
            }

            $files[] = ['path' => $diff->path, 'shown' => self::SHOWN_NO, 'reason' => $this->notRendered($diff->path, $rootProblem)];
        }

        $token = null;

        if ($needsCopy) {
            $aside || $this->discard($changeId);

            try {
                $token = $this->makeCopy($changeId, $serverRoots, $forCopy, $now, $pages, $aside);
            } catch (RuntimeException $e) {
                $token = null;

                foreach ($files as $index => $file) {
                    if ($file['shown'] === self::SHOWN_PAGE && !str_ends_with(strtolower($file['path']), '.css')) {
                        $files[$index] = ['path' => $file['path'], 'shown' => self::SHOWN_NO, 'reason' => $e->getMessage()];
                    }
                }
            }
        }

        return [
            'token' => $token,
            'expires' => $now + self::TTL_SECONDS,
            'server' => $token !== null,
            'files' => $files,
            'css' => $css,
            'text' => array_slice($text, 0, 100),
            'server_text' => $token !== null ? array_slice($serverText, 0, 100) : [],
            // Whole elements to swap where the layout changed, where the site renders no copy.
            'blocks' => array_slice($blocks, 0, 40),
            'highlight' => array_values(array_unique(array_slice($highlight, 0, 50))),
        ];
    }

    /** Remove every copy made for this change. */
    public function discard(int $changeId): void
    {
        foreach ($this->entries() as $entry) {
            $manifest = self::manifest($this->root . '/' . $entry);

            if ($manifest !== null && (int) ($manifest['change'] ?? 0) === $changeId && ($manifest['aside'] ?? false) !== true) {
                self::removeTree($this->root . '/' . $entry);
            }
        }
    }

    /** Remove the one copy a token stands for. */
    public function drop(string $token): void
    {
        $folder = $this->folderFor($token);
        is_dir($folder) && !is_link($folder) && self::removeTree($folder);
    }

    /** Remove copies past their time, and folders with no readable manifest. */
    public function prune(int $now): void
    {
        foreach ($this->entries() as $entry) {
            $path = $this->root . '/' . $entry;
            $manifest = self::manifest($path);
            $expired = $manifest === null
                ? (int) @filemtime($path) < $now - self::TTL_SECONDS
                : (int) ($manifest['expires'] ?? 0) < $now;

            if ($expired) {
                self::removeTree($path);
            }
        }
    }

    /** The path of the copy a token names, for tests and the doctor. */
    public function folderFor(string $token): string
    {
        return $this->root . '/' . hash('sha256', $token);
    }

    private function notRendered(string $path, string $rootProblem): string
    {
        if ($this->adapter->id() === 'wordpress') {
            if ($rootProblem !== '') {
                return 'It shows after you approve. ' . $rootProblem;
            }

            return str_starts_with($path, 'wp-content/themes/')
                ? 'It shows after you approve.'
                : 'Only theme files can be shown early; this one shows after you approve.';
        }

        return 'On ' . $this->adapter->label() . ' sites only stylesheets and wording can be shown early; this shows after you approve.';
    }

    /**
     * @param list<string>                                     $roots
     * @param array<string, array{safe: bool, bytes: ?string}> $changed
     * @param array<int, array<string, string>>                 $pages   Page id => title and/or content.
     */
    private function makeCopy(int $changeId, array $roots, array $changed, int $now, array $pages = [], bool $aside = false): string
    {
        $token = bin2hex(random_bytes(32));
        $folder = $this->folderFor($token);
        self::makeDir($folder);
        $themes = [];

        try {
            $count = 0;

            foreach ($roots as $root) {
                $name = basename($root);
                $live = $this->stage->livePath($root);

                if (!is_dir($live) || is_link($live)) {
                    continue;
                }

                $target = $folder . '/themes/' . $name;
                self::makeDir($folder . '/themes');
                self::makeDir($target);
                $this->mirror($live, $target, $root, $changed, $count);

                // Files the change adds have no live original to walk past.
                foreach ($changed as $path => $file) {
                    if (
                        str_starts_with($path, $root . '/') && $file['safe'] && $file['bytes'] !== null
                        && !is_file($this->stage->livePath($path))
                    ) {
                        $this->writeFile($target . '/' . substr($path, strlen($root) + 1), $file['bytes']);
                    }
                }

                $themes[] = $name;
            }

            foreach ($pages as $id => $fields) {
                $this->writeFile($folder . '/page-' . $id . '.json', (string) json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            }

            if ($themes === [] && $pages === []) {
                throw new RuntimeException('The theme folder was not found, so the page cannot show it early.');
            }

            $manifest = json_encode([
                'change' => $changeId,
                'created' => $now,
                'expires' => $now + self::TTL_SECONDS,
                'themes' => $themes,
                'pages' => array_keys($pages),
                'aside' => $aside,
            ], JSON_UNESCAPED_SLASHES);
            $this->writeFile($folder . '/manifest.json', (string) $manifest);
        } catch (RuntimeException $e) {
            self::removeTree($folder);

            throw $e;
        }

        return $token;
    }

    /**
     * Copy a live folder as links to its files, putting the waiting version of each changed file
     * in place of its link. A changed file that is not safe to show keeps its live version; a
     * deleted file is left out.
     *
     * @param array<string, array{safe: bool, bytes: ?string}> $changed
     * @param ?string $folder Where the folder really is, when its parent has been listed.
     */
    private function mirror(string $live, string $target, string $relative, array $changed, int &$count, ?string $folder = null): void
    {
        // Where the folder really is has to be its parent's place and its own name, before and
        // after it is listed: otherwise it is a link, or has just become one.
        $parent = $folder === null ? PlainFile::folder(dirname($live)) : null;
        $folder ??= $parent === null ? null : $parent . DIRECTORY_SEPARATOR . basename($live);
        $names = $folder !== null && PlainFile::folder($live) === $folder ? @scandir($live) : false;

        if ($names === false || PlainFile::folder($live) !== $folder) {
            throw new RuntimeException('The theme could not be read, so the page cannot show it early.');
        }

        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || in_array($name, self::SKIP, true)) {
                continue;
            }

            $from = $live . '/' . $name;
            $to = $target . '/' . $name;
            $rel = $relative . '/' . $name;
            $stat = @lstat($from);

            if ($stat === false) {
                continue;
            }

            $type = $stat['mode'] & 0170000;

            if ($type === 0040000) {
                self::makeDir($to);
                $this->mirror($from, $to, $rel, $changed, $count, $folder . DIRECTORY_SEPARATOR . $name);
                continue;
            }

            if ($type !== 0100000) {
                // Links inside a live theme are left out rather than followed.
                continue;
            }

            if (++$count > self::MAX_FILES) {
                throw new RuntimeException('The theme has too many files to copy for a preview.');
            }

            if (isset($changed[$rel])) {
                if ($changed[$rel]['safe'] && $changed[$rel]['bytes'] === null) {
                    continue;
                }

                if ($changed[$rel]['safe'] && $changed[$rel]['bytes'] !== null) {
                    $this->writeFile($to, $changed[$rel]['bytes']);
                    continue;
                }
            }

            // Block templates and template parts are copied, not linked: WordPress 7.1 resolves
            // each one with realpath() and refuses a file whose real path is outside the theme
            // folder it was found in, which a link back to the live file is. PHP files stay
            // links, so a theme that builds addresses from __DIR__ still finds its assets, and
            // pictures and fonts stay links because the page loads them from the live theme.
            if (self::copiedNotLinked($rel, (int) $stat['size']) || !@symlink($from, $to)) {
                self::copyFile($from, $to, $folder);
            }
        }
    }

    /**
     * A real copy of a live file, taken from the open file once it and its folder have been
     * judged. A name can become a link to one of the service's own secrets after it was listed.
     *
     * @param string $folder Where the file's folder was when it was listed.
     */
    private static function copyFile(string $from, string $to, string $folder): void
    {
        $in = PlainFile::open($from);
        $out = $in !== null && PlainFile::folder(dirname($from)) === $folder ? @fopen($to, 'xb') : false;
        $copied = $in !== null && $out !== false && @stream_copy_to_stream($in, $out) !== false;

        foreach ([$in, $out] as $handle) {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        if (!$copied) {
            throw new RuntimeException('The theme could not be copied for a preview.');
        }

        @chmod($to, 0640);
    }

    /**
     * Whether a file of the copy is a real copy rather than a link: block-theme markup (.html)
     * and settings (.json), small enough that copying costs nothing.
     */
    private static function copiedNotLinked(string $relative, int $size): bool
    {
        return $size <= 2097152 && in_array(FileKind::extension($relative), ['html', 'json'], true);
    }

    private function writeFile(string $path, string $bytes): void
    {
        self::makeDir(dirname($path));
        $temporary = $path . '.wgl-' . bin2hex(random_bytes(4));

        if (@file_put_contents($temporary, $bytes) === false || !@rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException('The preview copy could not be written.');
        }

        @chmod($path, 0640);
    }

    /** A folder the site's PHP can read, made when it is not there. */
    public static function makeDir(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            return;
        }

        if (!@mkdir($path, 0750, true) && !is_dir($path)) {
            throw new RuntimeException('The preview copy could not be made.');
        }

        // Group read, so the site's PHP can read it; the set-group-id bit keeps the content group
        // on everything made inside.
        @chmod($path, 02750);
    }

    /** @param list<string> $roots */
    private static function under(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            if (str_starts_with($path, $root . '/')) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> Folder names in the preview root that look like one of ours. */
    private function entries(): array
    {
        if (self::rootProblem($this->root) !== '') {
            return [];
        }

        $names = @scandir($this->root);

        return array_values(array_filter(
            $names === false ? [] : $names,
            static fn (string $name): bool => preg_match('/^[0-9a-f]{64}$/D', $name) === 1
        ));
    }

    /** @return array<string, mixed>|null */
    private static function manifest(string $folder): ?array
    {
        $file = $folder . '/manifest.json';
        $stat = @lstat($file);

        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($file, false, null, 0, 65536), true);

        return is_array($data) ? $data : null;
    }

    /** Delete a folder and what is in it. A link is removed as a link and never followed. */
    private static function removeTree(string $path): void
    {
        $stat = @lstat($path);

        if ($stat === false) {
            return;
        }

        if (($stat['mode'] & 0170000) !== 0040000) {
            @unlink($path);

            return;
        }

        foreach (@scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($path . '/' . $name);
            }
        }

        @rmdir($path);
    }
}
