<?php

declare(strict_types=1);

namespace Webgentic\Local\Vcs;

/**
 * Whether the website's .git may be given to git.
 *
 * A repository's own settings can name programs for git to run (filters, textconv, merge
 * drivers, ssh and more), and git runs as the service, which holds the Claude token. The
 * website's user owns the folder .git sits in, so it can put its own there. git is therefore
 * used only on a real folder that the service owns and nobody else can write, whose settings
 * are all ordinary ones. This is an allow-list: a setting nobody listed here is refused.
 */
final class RepositoryTrust
{
    private const MOVE = DIRECTORY_SEPARATOR === '\\' ? 'move' : 'sudo mv';

    /** Files git follows out of the repository. Each must be an ordinary file of the service's. */
    private const FILES = ['config', 'config.worktree', 'info/attributes', 'info/exclude', 'objects/info/alternates'];

    /** Folders those files sit in. A link here would lead to somebody else's. */
    private const FOLDERS = ['info', 'objects', 'objects/info', 'refs'];

    /** No website's history comes near this many names outside its loose objects. */
    private const MOST = 100000;

    /** @var list<string> Patterns for `git config --list` names, which are in small letters. */
    private const ORDINARY = [
        // hookspath, fsmonitor and pager are overridden on every call (Git::tryRun).
        'core\.(repositoryformatversion|filemode|bare|logallrefupdates|ignorecase|precomposeunicode|symlinks|autocrlf|eol|safecrlf|protecthfs|protectntfs|sharedrepository|quotepath|compression|loosecompression|untrackedcache|preloadindex|fscache|longpaths|trustctime|checkstat|abbrev|fsync|fsyncmethod|fsyncobjectfiles|commitgraph|multipackindex|bigfilethreshold|packedgitwindowsize|packedgitlimit|deltabasecachelimit|hookspath|fsmonitor|pager)',
        'user\.(name|email|signingkey)',
        'advice\..+',
        'color\..+',
        'gitflow\..+',
        'gc\.(auto|autopacklimit|autodetach|pruneexpire)',
        'maintenance\.(auto|strategy)',
        'pack\.(threads|windowmemory|packsizelimit)',
        'index\.(version|sparse|threads)',
        'init\.defaultbranch',
        'pull\.(rebase|ff)',
        'push\.(default|autosetupremote|followtags)',
        'fetch\.(prune|prunetags)',
        'merge\.(ff|conflictstyle)',
        'rebase\.(autostash|autosquash)',
        '(commit|tag)\.gpgsign',
        'status\.showuntrackedfiles',
        'log\.(date|decorate)',
        'diff\.(renames|algorithm)',
        'i18n\.(commitencoding|logoutputencoding)',
        'feature\.manyfiles',
        'receive\.(denynonfastforwards|denycurrentbranch)',
        'lfs\.repositoryformatversion',
        // Written by the ordinary tools an owner may have used here.
        'core\.(sparsecheckout|sparsecheckoutcone|hidedotfiles)',
        'gui\.(wmstate|geometry)',
        'http\.(postbuffer|version)',
        'windows\.appendatomically',
        'extensions\.(objectformat|refstorage|worktreeconfig)',
        // A remote's address runs nothing here: this repository is never fetched or pushed, and
        // the settings that would make git fetch by itself (promisor, partialclone) are not listed.
        'remote\..+\.(url|pushurl|fetch|push|tagopt|prune|gh-resolved|skipfetchall|mirror)',
        'branch\..+\.(remote|merge|rebase|pushremote|description|vscode-merge-base|github-pr-owner-number)',
        'submodule\.active',
        'submodule\..+\.(url|active|branch)',
    ];

    /**
     * One file or folder, from its lstat. Null is fine; else 'kind', 'owner' or 'writable'.
     *
     * @param array{mode: int, uid: int} $stat
     * @param int|null                   $owner Who must own it, or null where owners cannot be
     *                                          compared (Windows); then only its kind is checked.
     */
    public static function fault(array $stat, bool $folder, ?int $owner): ?string
    {
        if (($stat['mode'] & 0170000) !== ($folder ? 0040000 : 0100000)) {
            return 'kind';
        }

        if ($owner === null) {
            return null;
        }

        if ($stat['uid'] !== $owner) {
            return 'owner';
        }

        return ($stat['mode'] & 0022) !== 0 ? 'writable' : null;
    }

    /**
     * The same for something inside .git. Root's own files count as the service's: root needs no
     * trick, and a git command run as root can leave the index as root's.
     *
     * @param array{mode: int, uid: int} $stat
     */
    public static function inside(array $stat, bool $folder, ?int $owner): ?string
    {
        return self::fault($stat, $folder, $owner !== null && $stat['uid'] === 0 ? 0 : $owner);
    }

    /** Is this setting one that can neither name a program nor point git somewhere else? */
    public static function ordinary(string $key): bool
    {
        return preg_match('/^(?:' . implode('|', self::ORDINARY) . ')$/sD', $key) === 1;
    }

    /**
     * What is wrong with the files of the repository at $git, or null.
     *
     * All of it is walked, without following a link: git follows a link when it writes (the
     * index, a ref, a log, a message), so one anywhere would lead it to a file of the service.
     * The one thing not looked at one by one is the files in objects/xx. There are thousands,
     * and git makes each under a new name and gives it its final name, never writing into what
     * is already there; a link among them could only be read, and would not read as an object.
     *
     * Nothing is remembered from one call to the next. Once the top folder is the service's and
     * closed to others, only the service can change what is inside.
     *
     * @param string $git   The .git folder, by a name that leads to the folder that was checked.
     * @param string $shown The name a person knows it by.
     * @param string $who   The account that should own it.
     */
    public static function problem(string $git, string $shown, ?int $owner, string $who): ?string
    {
        clearstatcache();

        // A main repository has no commondir. One would move the settings git reads elsewhere.
        if (@lstat($git . '/commondir') !== false) {
            return self::say($shown . '/commondir should not be there, and it would make git read its settings from another folder.', self::MOVE, [$shown . '/commondir', dirname($shown, 2) . '/git-commondir-kept']);
        }

        // Kept until the end: a name that is not ours at all says more, and is put right otherwise.
        $top = @stat($git);
        $writable = $top !== false && self::fault($top, true, $owner) === 'writable' ? self::explain('writable', $shown, true, $shown, $who) : null;
        $left = [''];
        $seen = 0;

        while ($left !== []) {
            $below = array_pop($left);
            $names = @scandir($git . $below);

            if ($names === false) {
                // git removes its own temporary folders while others look.
                if (@lstat($git . $below) === false) {
                    continue;
                }

                return self::explain('kind', $shown . $below, true, $shown, $who);
            }

            foreach (array_diff($names, ['.', '..']) as $name) {
                $path = $below . '/' . $name;

                if (++$seen > self::MOST) {
                    return self::aside($shown . ' holds too many files to be checked.', $shown);
                }

                $stat = @lstat($git . $path);

                // A lock file git has just removed.
                if ($stat === false) {
                    continue;
                }

                $key = substr($path, 1);
                $folder = in_array($key, self::FOLDERS, true)
                    || (!in_array($key, self::FILES, true) && ($stat['mode'] & 0170000) === 0040000);
                $fault = self::inside($stat, $folder, $owner);

                // Outside objects/ git never gives a file a second name, and it writes into logs
                // and messages as they are.
                if ($fault === null && !$folder && $owner !== null && $stat['nlink'] > 1 && !str_starts_with($path, '/objects/')) {
                    $fault = 'kind';
                }

                if ($fault === 'writable') {
                    $writable ??= self::explain($fault, $shown . $path, $folder, $shown, $who);
                } elseif ($fault !== null) {
                    return self::explain($fault, $shown . $path, $folder, $shown, $who);
                }

                if ($folder && $fault !== 'kind' && preg_match('#^/objects/[0-9a-f]{2}$#D', $path) !== 1) {
                    $left[] = $path;
                }
            }
        }

        return $writable;
    }

    /**
     * The words for one fault, and the command that puts it right.
     *
     * Never a chown of the whole folder: a .git another user filled stays theirs in all but name,
     * links and settings included. It is moved away and a new history started.
     */
    public static function explain(string $fault, string $path, bool $folder, string $git, string $who): string
    {
        if ($fault === 'kind') {
            return self::aside($path . ' is a link or not ' . ($folder ? 'a folder' : 'an ordinary file') . '.', $git);
        }

        if ($fault === 'owner') {
            return self::aside($path . ' belongs to another user than ' . $who . '.', $git);
        }

        // All ours, only too open: the upgrade closes it, following no links.
        return self::say($path . ' can be written by other users. The upgrade takes that away (chmod go-w).', ...self::upgrade());
    }

    /** Why, and how to move the whole .git out of the website and start a new history. */
    public static function aside(string $why, string $git): string
    {
        $site = dirname($git);
        // On a server, root's own folder: no website serves it.
        $kept = (DIRECTORY_SEPARATOR === '/' && is_dir('/root') ? '/root' : dirname($site)) . '/' . basename($site) . '-git-kept';
        $said = self::say($why, self::MOVE, [$git, $kept]);

        if (!str_contains($said, ' To put it right, run: ')) {
            return $said;
        }

        [$command, $arguments] = self::upgrade();

        return $said . ' and then: ' . $command . ' ' . implode(' ', array_map(self::quote(...), $arguments))
            . ' (this starts a new history; what was published before can no longer be undone).';
    }

    /** @return array{string, list<string>} The installer's step that makes or mends the history. */
    private static function upgrade(): array
    {
        $arguments = [dirname(__DIR__, 2) . '/bin/wgl', 'upgrade'];
        $config = getenv('WGL_CONFIG');

        if (is_string($config) && $config !== '' && preg_match('/[\x00-\x1F\x7F]/', $config) !== 1) {
            array_push($arguments, '--config', $config);
        }

        return [DIRECTORY_SEPARATOR === '\\' ? 'php' : 'sudo php', $arguments];
    }

    /** @param list<string> $arguments The command's arguments, quoted here for a shell. */
    public static function say(string $why, string $command, array $arguments): string
    {
        $text = 'Git history is switched off for safety and nothing was run. ' . $why;

        // A name with a line break or a control character is not one to paste into a terminal.
        if (preg_match('/[\x00-\x1F\x7F]/', $text . implode('', $arguments)) === 1) {
            return (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $text);
        }

        return $text . ' To put it right, run: ' . $command . ' ' . implode(' ', array_map(self::quote(...), $arguments));
    }

    private static function quote(string $argument): string
    {
        // A Windows command prompt reads no single quotes.
        return DIRECTORY_SEPARATOR === '\\'
            ? '"' . str_replace('"', '', $argument) . '"'
            : "'" . str_replace("'", "'\\''", $argument) . "'";
    }
}
