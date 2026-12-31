<?php

declare(strict_types=1);

namespace Webgentic\Local\Http;

/**
 * The scripts and styles this product serves, named once.
 *
 * public/index.php serves these names and refuses every other; View writes a tag for each file
 * the page loads, in this order. A new file goes in one of the lists here and in
 * server/nginx.conf, which cannot read PHP: tests/Integration/AssetsTest.php fails until both
 * and the folder agree.
 */
final class Assets
{
    /** The styles of every page, in the order they are loaded. */
    public const STYLES = ['app.css', 'site.css', 'improve.css'];

    /** The typeface of every page, named in app.css. Inter, under the SIL Open Font License (docs/licences). */
    public const FONTS = ['inter-latin.woff2'];

    /** The one script of the claim and sign-in pages. */
    public const GATE_SCRIPTS = ['app.js'];

    /**
     * The scripts of the signed-in page, in the order they run. plan.js, walk.js and words.js
     * come before app.js, which calls them; every other part uses what app.js hands out.
     */
    public const SCRIPTS = ['plan.js', 'walk.js', 'words.js', 'app.js', 'settings-more.js', 'tools.js', 'checks.js', 'proof.js', 'improve.js'];

    /** Fetched by one of the scripts above when what is in it is first used: the page has no tag for them. */
    public const LATER_SCRIPTS = ['dictate.js', 'weight.js'];

    /** Loaded by the website's own pages, never by ours. */
    public const SITE_SCRIPTS = ['dock.js'];

    /**
     * Every name that may be asked for under /assets/.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [...self::STYLES, ...self::FONTS, ...self::SCRIPTS, ...self::LATER_SCRIPTS, ...self::SITE_SCRIPTS];
    }

    /** The file's name when the path asks for one of them, or null: anything else is not served. */
    public static function named(string $path): ?string
    {
        $name = str_starts_with($path, '/assets/') ? substr($path, strlen('/assets/')) : '';

        return in_array($name, self::all(), true) ? $name : null;
    }
}
