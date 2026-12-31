<?php

declare(strict_types=1);

namespace Webgentic\Local\Cli;

use InvalidArgumentException;
use RuntimeException;
use Webgentic\Local\Support\Config;

/**
 * The folder in the website that puts the interface at /webgentic without touching any virtual
 * host: two files, .htaccess and an index.php that only holds the place, owned by root.
 *
 * The website's user can write the folder above it, so that user can rename or replace the folder,
 * as it can any of the site's own pages. Root therefore writes and deletes only from inside the
 * folder, after checking that it stands where it meant to.
 */
final class WebFolder
{
    private const NAMES = ['.htaccess', 'index.php'];

    private readonly string $dir;

    public function __construct(string $docRoot, private readonly string $path)
    {
        $real = realpath($docRoot);
        $this->dir = rtrim(str_replace('\\', '/', $real !== false ? $real : $docRoot), '/') . self::word($path);
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** Where the folder is for this install: '' when the interface has an address of its own. */
    public static function inSite(Config $config): string
    {
        $path = trim((string) $config->get('base_path', ''), '/');
        $docRoot = rtrim(str_replace('\\', '/', (string) $config->get('site_doc_root', '')), '/');
        $own = (string) parse_url((string) $config->get('base_url', ''), PHP_URL_HOST);
        $site = (string) parse_url((string) $config->get('site_url', ''), PHP_URL_HOST);

        if ($path === '' || $docRoot === '' || ($own !== '' && $site !== '' && strcasecmp($own, $site) !== 0)) {
            return '';
        }

        return $docRoot . '/' . $path;
    }

    /**
     * The folder as a line for the history's ignore list, from the application root.
     *
     * @return list<string> Empty when there is no folder, or it is outside what git sees.
     */
    public static function ignored(Config $config): array
    {
        $dir = self::inSite($config);
        $app = rtrim(str_replace('\\', '/', (string) $config->get('site_app_root', '')), '/');

        return $dir !== '' && $app !== '' && str_starts_with($dir, $app . '/') ? [substr($dir, strlen($app) + 1) . '/'] : [];
    }

    /**
     * The two files, filled in.
     *
     * @return array{'.htaccess': string, 'index.php': string}
     */
    public static function files(string $repoRoot, string $path, string $fpmSocket, string $siteUrl): array
    {
        $path = self::word($path);

        if (preg_match('#^(https?)://([A-Za-z0-9.-]+(?::[0-9]{1,5})?)/?$#D', $siteUrl, $m) !== 1) {
            throw new InvalidArgumentException('The website\'s address must be plain, for example https://www.example.com.');
        }

        [, $scheme, $host] = $m;
        $redirects = '';
        $entry = str_replace('\\', '/', $repoRoot) . '/public/index.php';

        // It is written into a rule of Apache's, where a quote or a % would mean something.
        if (preg_match('#^[\w./: ~@+-]+$#Du', $entry) !== 1) {
            throw new InvalidArgumentException('Webgentic is installed in a folder whose name Apache cannot be given: ' . $repoRoot);
        }

        if (strtolower($scheme) === 'https') {
            // A password must not travel in the clear, and the session cookie belongs to one host.
            // The forwarded header is for a server behind a proxy that takes the https itself.
            $redirects = "    RewriteCond %{HTTPS} !=on\n"
                . "    RewriteCond %{HTTP:X-Forwarded-Proto} !https [NC]\n"
                . '    RewriteRule ^ https://' . $host . "%{REQUEST_URI} [R=307,L]\n"
                . '    RewriteCond %{HTTP_HOST} !^' . str_replace('.', '\.', (string) strtok($host, ':')) . '(:' . (parse_url($siteUrl, PHP_URL_PORT) ?: 443) . ")?$ [NC]\n"
                . '    RewriteRule ^ https://' . $host . "%{REQUEST_URI} [R=307,L]\n";
        }

        $rules = strtr((string) file_get_contents($repoRoot . '/server/webgentic-folder.htaccess'), [
            '{{path}}' => $path,
            '{{fpm_socket}}' => $fpmSocket,
            '{{entry}}' => $entry,
            '{{redirects}}' => $redirects,
            "\r\n" => "\n",
        ]);
        $stub = "<?php\n\n// Webgentic Local: the interface of this website. The .htaccess beside this file runs the installed\n"
            . "// copy instead of this one. \"wgl uninstall\" takes this folder out.\nhttp_response_code(404);\n";

        return ['.htaccess' => $rules, 'index.php' => $stub];
    }

    /**
     * What is at the folder's place: 'none', 'ours' (the two files and nothing else, as written
     * now or as recorded at install) or 'other'.
     *
     * @param array<string, string> $files The files as they would be written.
     * @param array<string, string> $recorded SHA-256 by name, of what was written before.
     */
    public function state(array $files, array $recorded = []): string
    {
        clearstatcache();

        if (!file_exists($this->dir) && !is_link($this->dir)) {
            return 'none';
        }

        if (is_link($this->dir) || !is_dir($this->dir)) {
            return 'other';
        }

        $there = array_values(array_diff((array) @scandir($this->dir), ['.', '..']));
        sort($there);

        if ($there !== self::NAMES) {
            return 'other';
        }

        foreach (self::NAMES as $name) {
            $file = $this->dir . '/' . $name;
            $hash = is_link($file) || !is_file($file) ? '' : (string) hash_file('sha256', $file);

            $now = isset($files[$name]) ? hash('sha256', $files[$name]) : null;

            if ($hash === '' || ($hash !== ($recorded[$name] ?? null) && $hash !== $now)) {
                return 'other';
            }
        }

        return 'ours';
    }

    /** The sentence that stops a set-up, with the way on. */
    public function taken(): string
    {
        return 'There is something called ' . trim($this->path, '/') . ' in the website already, at ' . $this->dir
            . ', which Webgentic did not make, so nothing was changed: move or rename it and run this again, or give the interface an address of its own.';
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $recorded
     * @return array<string, string> SHA-256 by name, to keep for uninstall.
     */
    public function write(array $files, array $recorded = []): array
    {
        if ($this->state($files, $recorded) === 'other') {
            throw new RuntimeException($this->taken());
        }

        if (PHP_OS_FAMILY === 'Linux') {
            // Standing in the folder, so a folder swapped for a link meanwhile leads nowhere.
            // One that stops half way, on a full disk for example, leaves no folder nobody made.
            $script = 'd=$1; n=; [ ! -L "$d" ] && { [ -d "$d" ] || { mkdir -m 755 -- "$d" && n=1; }; } && cd -P -- "$d" && [ "$(pwd -P)" = "$d" ] '
                . '&& [ "$(stat -c %u .)" = "$(id -u)" ] && chmod 755 . || exit 1; '
                . 'put() { t=$(mktemp ./.wgl-XXXXXXXX) && printf %s "$2" > "$t" && chmod 644 "$t" && mv -fT -- "$t" "./$1"; }; '
                . 'put .htaccess "$2" && put index.php "$3" && exit 0; '
                . 'rm -f -- ./.wgl-????????; [ -z "$n" ] || { rm -f -- ./.htaccess ./index.php; cd .. && rmdir -- "$d"; }; exit 1';
            $this->sh($script, [$files['.htaccess'], $files['index.php']]);
        } else {
            if (!is_dir($this->dir) && !@mkdir($this->dir, 0755)) {
                throw new RuntimeException('Cannot create ' . $this->dir);
            }

            foreach (self::NAMES as $name) {
                if (file_put_contents($this->dir . '/' . $name, $files[$name]) !== strlen($files[$name])) {
                    throw new RuntimeException('Cannot write ' . $this->dir . '/' . $name);
                }
            }
        }

        return array_map(static fn (string $content): string => hash('sha256', $content), $files);
    }

    /**
     * Take the folder out, only while both files are the ones written.
     *
     * @param array<string, string> $recorded
     * @return bool False when it was changed since, and left alone.
     */
    public function remove(array $recorded): bool
    {
        $state = $this->state([], $recorded);

        if ($state !== 'ours') {
            return $state === 'none';
        }

        if (PHP_OS_FAMILY === 'Linux') {
            // Looked at again from inside: the website's user could have put another folder here since.
            $same = '[ ! -L "./$1" ] && [ "$(sha256sum < "./$1" | cut -c1-64)" = "$2" ]';
            $this->sh(
                'same() { ' . $same . '; }; cd -P -- "$1" && [ "$(pwd -P)" = "$1" ] && [ "$(stat -c %u .)" = "$(id -u)" ] '
                . '&& same .htaccess "$2" && same index.php "$3" && rm -f -- ./.htaccess ./index.php && cd .. && rmdir -- "$1"',
                [$recorded['.htaccess'], $recorded['index.php']]
            );
        } else {
            foreach (self::NAMES as $name) {
                @unlink($this->dir . '/' . $name);
            }

            @rmdir($this->dir);
        }

        return !file_exists($this->dir);
    }

    /**
     * Does the web server read .htaccess in this website? A file under a random name is asked for,
     * then again with a rule that refuses it, and both are removed.
     *
     * @param callable(string): array{0: int, 1: string} $fetch Status (0 for no answer) and body.
     * @param ?SiteFiles $as The website's user as the writer. A command run as root must give it: that
     *                       user can write the folder above, and swap what root is writing for a link.
     * @return ?string Null when it does, else why not, for a person.
     */
    public static function probe(string $docRoot, string $siteUrl, callable $fetch, ?SiteFiles $as = null): ?string
    {
        $name = 'wgl-probe-' . bin2hex(random_bytes(8));
        $dir = rtrim($docRoot, '/\\') . '/' . $name;
        $url = rtrim($siteUrl, '/') . '/' . $name . '/probe.txt';
        $put = static function (string $file, string $content) use ($dir, $as): bool {
            if ($as !== null) {
                return $as->write($dir . '/' . $file, $content);
            }

            if (!is_dir($dir) && !@mkdir($dir, 0755)) {
                return false;
            }

            @chmod($dir, 0755);
            $written = @file_put_contents($dir . '/' . $file, $content) === strlen($content);
            @chmod($dir . '/' . $file, 0644);

            return $written;
        };
        // A hardened root umask would make a folder the web server cannot read.
        $umask = umask(0022);

        try {
            if (!$put('probe.txt', $name)) {
                return 'a test file could not be made in the website.';
            }

            [$status, $body] = $fetch($url);

            if ($status !== 200 || trim($body) !== $name) {
                return 'a test file in the website could not be read at ' . $url . '.';
            }

            if (!$put('.htaccess', "Require all denied\n")) {
                return 'a test file could not be made in the website.';
            }

            [$status] = $fetch($url);

            return $status === 403 ? null : 'the web server does not read .htaccess files in the website.';
        } finally {
            umask($umask);

            if ($as !== null) {
                $as->remove($dir . '/.htaccess');
                $as->remove($dir . '/probe.txt');
                $as->removeEmptyFolder($dir);
            } else {
                @unlink($dir . '/.htaccess');
                @unlink($dir . '/probe.txt');
                @rmdir($dir);
            }
        }
    }

    /** @param list<string> $arguments */
    private function sh(string $script, array $arguments): void
    {
        $process = proc_open(array_merge(['sh', '-c', $script, 'sh', $this->dir], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $said = '';

        if (is_resource($process)) {
            $said = (string) stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        }

        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new RuntimeException('Could not write or remove ' . $this->dir . '. ' . trim($said));
        }
    }

    private static function word(string $path): string
    {
        $path = '/' . trim($path, '/');

        if (preg_match('#^/[A-Za-z0-9_-]{1,40}$#D', $path) !== 1) {
            throw new InvalidArgumentException('The interface path must be one word, for example /webgentic.');
        }

        return $path;
    }
}
