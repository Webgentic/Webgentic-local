<?php

declare(strict_types=1);

namespace Webgentic\Local\Skill;

/**
 * The skills Improve can run: folders with a SKILL.md, the same shape Claude Code uses.
 *
 * Those in <product>/skills come with the product. A folder of the owner's own,
 * <data_dir>/skills, adds more, or replaces one of the same name. A skill is instructions for the
 * AI and nothing else: what the AI may read and that it can change nothing is decided by the
 * sandbox it runs in, whatever a skill says.
 */
final class Library
{
    /** What a skill may ask to be gathered for it before the AI starts. */
    public const NEEDS = ['look', 'measure', 'site', 'security', 'seo'];

    private const NAME = '/^[a-z][a-z0-9-]{1,30}$/';

    /** Longer instructions than this are cut: they are sent with every run. */
    private const BODY_MAX = 40000;

    private const REFERENCES_MAX = 12;

    public function __construct(private string $builtIn, private string $own = '')
    {
    }

    /**
     * Every skill, in the order they are shown.
     *
     * @return list<array{id: string, title: string, about: string, icon: string, order: int, scope: string, needs: list<string>, pages: int, minutes: int, own: bool, folder: string}>
     */
    public function all(): array
    {
        $found = [];

        foreach ([[$this->builtIn, false], [$this->own, true]] as [$root, $own]) {
            foreach ($root === '' ? [] : (glob(rtrim($root, '/\\') . '/*/SKILL.md') ?: []) as $file) {
                $skill = self::describe(dirname($file), $own);

                if ($skill !== null) {
                    $found[$skill['id']] = $skill;
                }
            }
        }

        usort($found, static fn (array $a, array $b): int => [$a['order'], $a['title']] <=> [$b['order'], $b['title']]);

        return $found;
    }

    /** @return ?array{id: string, title: string, about: string, icon: string, order: int, scope: string, needs: list<string>, pages: int, minutes: int, own: bool, folder: string} */
    public function get(string $id): ?array
    {
        foreach ($this->all() as $skill) {
            if ($skill['id'] === $id) {
                return $skill;
            }
        }

        return null;
    }

    /** The instructions themselves, without the lines that describe them. */
    public function instructions(string $id): string
    {
        $skill = $this->get($id);
        $text = $skill === null ? '' : self::read($skill['folder'] . '/SKILL.md');
        $body = preg_replace('/\A---\R.*?\R---\R/s', '', $text, 1);

        return trim(mb_strcut((string) $body, 0, self::BODY_MAX));
    }

    /**
     * Copy what a skill refers to into the folder the AI may read, because the product's own
     * folder is closed to it.
     *
     * @return list<string> the names of the copies
     */
    public function copyReferences(string $id, string $folder): array
    {
        $skill = $this->get($id);
        $names = [];

        foreach ($skill === null ? [] : array_slice(glob($skill['folder'] . '/references/*.md') ?: [], 0, self::REFERENCES_MAX) as $file) {
            $text = is_link($file) ? '' : self::read($file);

            if ($text === '') {
                continue;
            }

            if (!is_dir($folder . '/references')) {
                mkdir($folder . '/references', 0700, true);
            }

            file_put_contents($folder . '/references/' . basename($file), $text);
            $names[] = 'references/' . basename($file);
        }

        return $names;
    }

    /** @return ?array{id: string, title: string, about: string, icon: string, order: int, scope: string, needs: list<string>, pages: int, minutes: int, private: bool, own: bool, folder: string} */
    private static function describe(string $folder, bool $own): ?array
    {
        $id = basename($folder);
        $file = $folder . '/SKILL.md';

        if (preg_match(self::NAME, $id) !== 1 || is_link($file) || preg_match('/\A---\R(.*?)\R---\R/s', self::read($file), $m) !== 1) {
            return null;
        }

        $said = [];

        // Flat lines are enough for what is read here, so no YAML parser is brought in for it.
        foreach (preg_split('/\R/', $m[1]) ?: [] as $line) {
            if (preg_match('/^\s*([a-z_-]+):\s*(\S.*)$/i', $line, $pair) === 1) {
                $said[strtolower($pair[1])] ??= trim($pair[2], " \t\"'");
            }
        }

        $title = $said['title'] ?? ucfirst(str_replace('-', ' ', $id));
        $scope = $said['scope'] ?? 'both';
        $needs = array_map('trim', explode(',', $said['needs'] ?? 'look, site'));

        return [
            'id' => $id,
            'title' => mb_substr($title, 0, 40),
            'about' => mb_substr($said['about'] ?? $said['description'] ?? '', 0, 160),
            'icon' => preg_match(self::NAME, $said['icon'] ?? '') === 1 ? $said['icon'] : 'own',
            'order' => (int) ($said['order'] ?? 500),
            'scope' => in_array($scope, ['site', 'page', 'both'], true) ? $scope : 'both',
            'needs' => array_values(array_intersect(self::NEEDS, $needs)),
            'pages' => max(1, min(8, (int) ($said['pages'] ?? 4))),
            'minutes' => max(1, min(30, (int) ($said['minutes'] ?? 4))),
            // What it finds is for the owner of the install alone: how the website could be got into.
            'private' => in_array(strtolower($said['private'] ?? ''), ['yes', 'true'], true),
            'own' => $own,
            'folder' => $folder,
        ];
    }

    private static function read(string $file): string
    {
        return (string) @file_get_contents($file, false, null, 0, 200000);
    }
}
