<?php

declare(strict_types=1);

namespace Webgentic\Local\Cli;

/**
 * Files inside the website, read and written by commands that run as root.
 *
 * Whoever can write the website, which includes anyone who broke into it, can swap a file or a
 * folder in it for a link at any moment. Root following one would overwrite, hand over or give
 * away a file that is nothing to do with the site. So:
 *
 * - root touches a folder itself only when nobody but root can change it or anything above it;
 * - everywhere else the work is done as the website's own user, whose name comes from Webgentic's
 *   settings and never from who owns a file in the website;
 * - a link is never written through;
 * - nothing here throws: the caller tells the owner what to do by hand and carries on.
 */
final class SiteFiles
{
    /** No file this class handles is near this size. */
    private const MAX_BYTES = 1048576;

    /** The website's user, or '' when Webgentic was not told one it can use. */
    private readonly string $user;

    /**
     * After a write that broke the file and could not put it back: the command that does, as the
     * user the write ran as and never with more rights. Otherwise ''. Only the last write counts.
     */
    public string $putBack = '';

    public function __construct(string $siteUser)
    {
        $info = $siteUser !== '' && function_exists('posix_getpwnam') ? @posix_getpwnam($siteUser) : false;
        $this->user = is_array($info) && $info['uid'] !== 0 ? $siteUser : '';
    }

    /**
     * Can nobody but root change this folder, or swap it or a folder above it?
     *
     * The path is walked as it is written, one folder at a time. A link on the way is a no: the
     * website could have made it, to lead root to a folder of root's own.
     */
    public static function rootOnly(string $folder): bool
    {
        if (!str_starts_with($folder, '/') || in_array('..', explode('/', $folder), true)) {
            return false;
        }

        clearstatcache();
        $path = '';

        foreach (array_merge([''], array_filter(explode('/', $folder), static fn (string $part): bool => $part !== '')) as $part) {
            $path = $part === '' ? '' : $path . '/' . $part;
            $stat = @lstat($path === '' ? '/' : $path);

            // Group write counts too, and shows here for an access list as well.
            if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 || $stat['uid'] !== 0 || ($stat['mode'] & 0022) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * A content folder of the website, links resolved, when it is the website's to share.
     *
     * A linked folder is common. A planted link to a neighbour's website, or to one of the
     * server's own folders, looks the same, so outside the website only the owner decides.
     */
    public static function contentFolder(string $appRoot, string $path, string $siteUser): ?string
    {
        $path = trim((string) preg_replace('#^(\./)+|^\.$#', '', $path), '/');
        $root = realpath($appRoot);
        $real = realpath($appRoot . '/' . $path);

        if ($root === false || $real === false || !is_dir($real)) {
            return null;
        }

        if ($real === rtrim($root . '/' . $path, '/')) {
            return $real;
        }

        $info = $siteUser !== '' && function_exists('posix_getpwnam') ? @posix_getpwnam($siteUser) : false;

        return is_array($info) && $info['uid'] !== 0 && fileowner($real) === $info['uid'] ? $real : null;
    }

    /** What the file holds; null when it is missing, too big, or the website's user may not read it. */
    public function read(string $path): ?string
    {
        $content = $this->sh($path, '[ -f "$1" ] && head -c ' . (self::MAX_BYTES + 1) . ' -- "$1"');

        return $content === null || strlen($content) > self::MAX_BYTES ? null : $content;
    }

    /**
     * Let the content group write everything in a content folder.
     *
     * For root. A chmod by name follows a link the website swaps in between looking and
     * changing, so each file is opened first, and changed only when what is open is that file.
     *
     * @param list<string> $except Folders left as they are: the interface's own, which the agent must not write.
     * @return list<string> What is there and could not be changed. Links are left alone.
     */
    public static function shareWithGroup(string $folder, array $except = []): array
    {
        clearstatcache();

        return @filetype($folder) === 'dir' ? self::share($folder, $except) : [$folder];
    }

    /** @param list<string> $except @return list<string> */
    private static function share(string $path, array $except): array
    {
        // Nothing of git's: a group member who could write its settings could name programs
        // for the service to run.
        if (in_array($path, $except, true) || basename($path) === '.git') {
            return [];
        }

        // A cache may replace a file at any moment, so one miss proves nothing.
        for ($try = 1; !self::shareOne($path); $try++) {
            clearstatcache();

            if (!in_array(@filetype($path), ['file', 'dir'], true)) {
                return [];
            }

            if ($try === 3) {
                return [$path];
            }
        }

        if (@filetype($path) !== 'dir') {
            return [];
        }

        $names = @scandir($path);
        $left = $names === false && is_dir($path) ? [$path] : [];

        foreach (array_diff($names ?: [], ['.', '..']) as $name) {
            array_push($left, ...self::share($path . '/' . $name, $except));
        }

        return $left;
    }

    private static function shareOne(string $path): bool
    {
        return self::opened($path, static function (string $open, array $stat): bool {
            $mode = $stat['mode'];
            $folder = ($mode & 0170000) === 0040000;

            return @chmod($open, ($mode & 07777) | 0060 | ($folder ? 02010 : (($mode & 0111) !== 0 ? 0010 : 0)));
        });
    }

    /**
     * Open a file or folder and work on what is open, but only when that is the one at $path.
     *
     * @param callable(string, array<string, int>): bool $do Given a name for the open file, and its stat.
     */
    private static function opened(string $path, callable $do): bool
    {
        clearstatcache();

        // n: a pipe planted under this name must not hold root up.
        if (!in_array(@filetype($path), ['file', 'dir'], true) || ($file = @fopen($path, 'rn')) === false) {
            return false;
        }

        $done = false;

        foreach (@scandir('/proc/self/fd') ?: [] as $fd) {
            if (@readlink('/proc/self/fd/' . $fd) === $path) {
                $done = $do('/proc/self/fd/' . $fd, fstat($file) ?: ['mode' => 0, 'uid' => 0, 'gid' => 0]);

                break;
            }
        }

        fclose($file);

        return $done;
    }

    /** A path as the list holds it: the list is JSON, which has no way to write a name that is not UTF-8. */
    private static function listed(string $below): string
    {
        return preg_match('//u', $below) === 1 ? $below : 'base64:' . base64_encode($below);
    }

    /**
     * What a content folder is like before it is shared: every name in it with its mode and group.
     *
     * @return array<string, array{0: int, 1: int}> By path below the folder; the folder itself is ''.
     */
    public static function survey(string $folder, string $below = ''): array
    {
        $path = $below === '' ? $folder : $folder . '/' . $below;
        $stat = @lstat($path);

        if ($stat === false) {
            return [];
        }

        $found = [self::listed($below) => [$stat['mode'] & 07777, $stat['gid']]];

        if (($stat['mode'] & 0170000) === 0040000) {
            foreach (array_diff(@scandir($path) ?: [], ['.', '..']) as $name) {
                $found += self::survey($folder, $below === '' ? $name : $below . '/' . $name);
            }
        }

        return $found;
    }

    /**
     * Take the group's and everybody's write permission off a .git, which a second install of an
     * earlier version opened to the content group. Only when all of it is the service's or root's:
     * what anyone else put there is not made trusted by closing it.
     *
     * Links are not followed, and each name is opened before it is changed. The top goes first.
     *
     * @return int|null How many were closed; null when something is not the service's or could not
     *                  be changed. A link or a stranger's file means nothing at all is changed.
     */
    public static function closeHistory(string $git, int $uid): ?int
    {
        clearstatcache();
        $todo = [$git];
        $open = [];

        for ($next = 0; $next < count($todo); $next++) {
            $path = $todo[$next];
            $stat = @lstat($path);
            $kind = $stat === false ? 0 : $stat['mode'] & 0170000;

            if ($stat === false || ($stat['uid'] !== $uid && ($next === 0 || $stat['uid'] !== 0)) || ($kind !== 0040000 && $kind !== 0100000)) {
                return null;
            }

            if (($stat['mode'] & 0022) !== 0) {
                $open[] = $path;
            }

            if ($kind === 0040000) {
                $names = @scandir($path);

                if ($names === false) {
                    return null;
                }

                foreach (array_diff($names, ['.', '..']) as $name) {
                    $todo[] = $path . '/' . $name;
                }
            }
        }

        foreach ($open as $path) {
            $closed = self::opened($path, static fn (string $name, array $now): bool => $now['uid'] === $uid && @chmod($name, $now['mode'] & 07755));

            if (!$closed) {
                return null;
            }
        }

        return count($open);
    }

    /**
     * Make a folder in the website and give it to the service, empty. For root.
     *
     * False when anything is there already, or when what is open is not the empty folder root
     * has just made: the website's user can put something else under the name at any moment.
     */
    public static function emptyFolderFor(string $path, int $uid, int $gid): bool
    {
        if (!@mkdir($path, 0700)) {
            return false;
        }

        return self::opened($path, static fn (string $open, array $now): bool => ($now['mode'] & 0170000) === 0040000
            && $now['uid'] === 0 && @scandir($open) === ['.', '..'] && @chgrp($open, $gid) && @chown($open, $uid));
    }

    /**
     * Undo shareWithGroup() and the change of group before it. For root.
     *
     * Only what still belongs to the content group is touched, so nothing the website swaps in
     * under a name, and nothing its owner has changed since, is handed to anybody.
     *
     * @param array<string, array{0: int, 1: int}> $was From survey(). What is newer gets $group.
     * @param int $shared The content group. @param int $agent The service's user. @param int $owner The website's.
     * @return list<string> What could not be given back.
     */
    public static function giveBack(string $folder, array $was, int $group, int $shared, int $agent, int $owner, string $below = ''): array
    {
        $path = $below === '' ? $folder : $folder . '/' . $below;
        [$mode, $gid] = $was[self::listed($below)] ?? [null, $group];
        clearstatcache();
        $type = @filetype($path);

        if ($type === 'link') {
            $stat = @lstat($path);

            if ($stat !== false && $stat['gid'] === $shared) {
                @lchgrp($path, $gid);
            }

            if ($stat !== false && $stat['uid'] === $agent) {
                @lchown($path, $owner);
            }

            return [];
        }

        if ($type !== 'file' && $type !== 'dir') {
            return [];
        }

        $names = $type === 'dir' ? array_diff(@scandir($path) ?: [], ['.', '..']) : [];
        $left = [];

        foreach ($names as $name) {
            array_push($left, ...self::giveBack($folder, $was, $group, $shared, $agent, $owner, $below === '' ? $name : $below . '/' . $name));
        }

        $give = static function (string $open, array $stat) use ($mode, $gid, $shared, $agent, $owner): bool {
            if ($stat['gid'] !== $shared) {
                return $stat['uid'] !== $agent || @chown($open, $owner);
            }

            // Newer than the list: as it is, without what sharing added. A change of owner clears
            // some bits of the mode, so the mode comes last.
            $mode ??= $stat['mode'] & 07777 & ~02020;

            return ($stat['uid'] !== $agent || @chown($open, $owner)) && @chgrp($open, $gid) && @chmod($open, $mode);
        };

        for ($try = 1; !self::opened($path, $give); $try++) {
            clearstatcache();

            if (!in_array(@filetype($path), ['file', 'dir'], true)) {
                break;
            }

            if ($try === 3) {
                $left[] = $path;

                break;
            }
        }

        return $left;
    }

    /**
     * Make or replace a file. An existing one keeps its owner, group and mode.
     *
     * @param string $os Only a test says anything else than the system this runs on.
     */
    public function write(string $path, string $content, string $os = PHP_OS_FAMILY): bool
    {
        $this->putBack = '';

        // The script below needs Linux's own tools. Without them the owner does it by hand,
        // except on Windows, where nobody else is at work in the website.
        if ($os !== 'Linux') {
            $temp = $path . '.wgl-' . bin2hex(random_bytes(4));
            $done = $os === 'Windows' && @file_put_contents($temp, $content) === strlen($content) && @rename($temp, $path);

            if (!$done) {
                @unlink($temp);
            }

            return $done;
        }

        // The new content is complete, all $2 bytes of it, before the old is touched. Swapped in
        // when the folder allows it, otherwise written into the file that is there: earlier
        // versions made the mu-plugins folder as root and gave the website's user only the file.
        // A half-made wp-config.php ends in .php, so a web server runs it rather than sends it;
        // anything else must not, because WordPress loads every .php file in mu-plugins.
        // A file written in place has its old content in $o, named first and kept if all else fails.
        $script = <<<'SH'
            f=$1; d=$(dirname -- "$f"); t=; m=; o=; half=; s=
            case "$f" in */wp-config.php) s=.php ;; esac
            [ ! -L "$f" ] || exit 1
            n=$(mktemp) || exit 1
            trap '[ -z "$half" ] || cmp -s "$o" "$f" || cat "$o" > "$f" || { o=; m=; }; [ -z "$m" ] || chmod "$m" -- "$f"; rm -f -- "$n" ${t:+"$t"} ${o:+"$o"}' EXIT
            trap 'exit 1' HUP INT TERM
            cat > "$n" && [ "$(wc -c < "$n")" -eq "$2" ] || exit 1
            into() {
                o=$(mktemp) && cat "$f" > "$o" || return 1
                echo "$o"; half=1
                cat "$n" > "$f" && half=
            }
            if [ ! -e "$f" ]; then
                { [ -d "$d" ] || mkdir -p -- "$d"; } && t=$(mktemp -- "$d/.wgl-XXXXXXXX$s") && cat "$n" > "$t" && chmod 0644 "$t" && mv -fT -- "$t" "$f"
            elif [ ! -f "$f" ]; then
                exit 1
            elif [ -O "$f" ] && t=$(mktemp -- "$d/.wgl-XXXXXXXX$s") && chgrp --reference="$f" -- "$t"; then
                cat "$n" > "$t" && chmod --reference="$f" -- "$t" && mv -fT -- "$t" "$f"
            elif [ -O "$f" ]; then
                m=$(stat -c %a -- "$f") && chmod u+w -- "$f" && into
            else
                into
            fi
            SH;

        $said = '';

        if ($this->sh($path, $script, $content, $said) !== null) {
            return true;
        }

        // The website's user could have said anything: only a name mktemp makes is passed on, and
        // the command reads and writes with that user's rights.
        $copy = trim($said);

        if (preg_match('#^/tmp/tmp\.[A-Za-z0-9]{6,}$#D', $copy) === 1 && is_file($copy) && !is_link($copy)) {
            $as = posix_geteuid() !== 0 ? '' : (self::rootOnly(dirname($path)) ? 'sudo ' : 'sudo -u ' . $this->user . ' ');
            $this->putBack = $as . 'cp ' . $copy . ' ' . escapeshellarg($path);
        }

        return false;
    }

    /** Take a file away. True when it is gone, or was never there. */
    public function remove(string $path): bool
    {
        return $this->sh($path, '[ ! -e "$1" ] && [ ! -L "$1" ] || rm -f -- "$1"') !== null;
    }

    /** Take a folder away when nothing is in it. */
    public function removeEmptyFolder(string $path): bool
    {
        return $this->sh($path, 'rmdir -- "$1"') !== null;
    }

    /**
     * Move the copies of wp-config.php earlier versions left beside it to $dir, root's own.
     *
     * @return array{moved: list<string>, left: list<string>} Where they were.
     */
    public function moveCopiesOut(string $folder, string $dir): array
    {
        $result = ['moved' => [], 'left' => []];

        foreach (glob($folder . '/wp-config.php.bak-wgl-*') ?: [] as $path) {
            $content = is_link($path) || !is_file($path) ? null : $this->read($path);

            if ($content !== null) {
                Installer::keep(basename($path), $content, $dir);
            }

            // A link under this name is not a copy we made. It goes, and what it points at stays.
            if (($content !== null || is_link($path)) && $this->sh($path, 'rm -f -- "$1"') !== null) {
                if ($content !== null) {
                    $result['moved'][] = $path;
                }
            } else {
                $result['left'][] = $path;
            }
        }

        return $result;
    }

    /** Run a small script with the path as $1, as the right user; null when it fails. $said is what it printed either way. */
    private function sh(string $path, string $script, ?string $input = null, string &$said = ''): ?string
    {
        $folder = dirname($path);

        // Without this extension there is no telling whether we are root: do nothing.
        if (DIRECTORY_SEPARATOR === '/' && !function_exists('posix_geteuid')) {
            return null;
        }

        clearstatcache(true);

        while (!is_dir($folder) && $folder !== dirname($folder)) {
            $folder = dirname($folder);
        }

        $asRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
        $argv = [];

        if ($asRoot && !self::rootOnly($folder)) {
            if ($this->user === '') {
                return null;
            }

            // In a session of its own, so the website's user cannot reach root's terminal through
            // it, and with a time limit, so it cannot hold root up. TERM first: the script tidies up.
            $argv = ['setsid', '-w', 'timeout', '-k', '5', '30', 'runuser', '-u', $this->user, '--'];
        }

        $process = @proc_open(
            array_merge($argv, ['sh', '-c', $script, 'sh', $path, (string) strlen((string) $input)]),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            '/',
            // Not root's environment, which the website's user could read.
            ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL' => 'C']
        );

        if (!is_resource($process)) {
            return null;
        }

        @fwrite($pipes[0], (string) $input);
        fclose($pipes[0]);
        $said = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($process) === 0 ? $said : null;
    }
}
