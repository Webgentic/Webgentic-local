<?php

declare(strict_types=1);

use Webgentic\Local\Seo\AskFirst;
use Webgentic\Local\Seo\Guide;
use Webgentic\Local\Tests\Harness;

/** The SEO skill in skills/seo: what of it goes to the AI, with which requests, and that it can be published. */

return static function (Harness $h): void {
    $root = dirname(__DIR__, 2);
    $folder = $root . '/skills/seo';

    $h->run('SEO GUIDE: a request about being found gets the rules, and any other stays as short as it was', function (Harness $h) use ($folder): void {
        foreach (
            [
            'Do the SEO for this page', 'We do not rank for boilers', 'Write a better page title', 'Put this right so search engines and AI assistants can find the site: x',
            'Add a redirect from /old to /new', 'Can ChatGPT find us?', 'Why is Google not showing us?', 'Add alt text to the pictures',
            ] as $request
        ) {
            $h->assertTrue(Guide::isAbout($request), $request);
        }

        foreach (['Make the header darker', 'Add a Google Maps box', 'Change the phone number', 'Add a search box', 'Put Google Analytics in', 'The frank words on the home page', str_repeat('x ', 3000) . 'seo'] as $request) {
            $h->assertSame('', Guide::block($request, 'wordpress', $folder), substr($request, 0, 60));
        }
    });

    $h->run('SEO GUIDE: the rules, the reference that fits and the platform\'s own part, and not the whole skill', function (Harness $h) use ($folder): void {
        $has = static fn (string $request, string $cms = 'wordpress'): string => Guide::block($request, $cms, $folder);
        $block = $has('Fix the structured data');

        foreach (['ask for it in the planning', '## 7. Changing things: what needs a yes', '**Never invent a fact.**', '## 8. The MUSTs for any public page', '## 9. Never do these', '# Structured data and entity signals', '## WordPress'] as $part) {
            $h->assertContains($part, $block);
        }

        foreach (['## 6. The scorecard', '## 10. ', '## Magento', '# Technical checks'] as $part) {
            $h->assertNotContains($part, $block);
        }

        $h->assertContains('# Technical checks', $has('Take the noindex out'));
        $h->assertContains('# Content', $has('Write a better page title'));
        $h->assertContains('## Magento', $has('seo', 'magento2'));
        $h->assertContains('## Static', $has('seo', 'plainphp'));
        $h->assertContains('## Any platform', $has('seo', 'drupal'));
        $h->assertTrue(strlen($block) < 24_000, (string) strlen($block));
        $h->assertContains('Never make up a fact', Guide::block('seo', 'wordpress', $folder . '/gone'), 'The hard words are not in a file that can be missing.');
    });

    $h->run('SEO GUIDE: the skill is whole, and holds nothing of anybody\'s own tools', function (Harness $h) use ($folder, $root): void {
        $all = '';

        foreach (glob($folder . '/{SKILL.md,references/*.md}', GLOB_BRACE) as $file) {
            $text = (string) file_get_contents($file);
            $all .= $text;
            $h->assertNotContains('.mjs', $text, basename($file));
        }

        preg_match_all('#`(?:references/)?([a-z-]+\.md)`#', $all, $m);

        // The report is a file the check writes.
        foreach (array_diff(array_unique($m[1]), ['report.md']) as $name) {
            $h->assertTrue(is_file($folder . '/references/' . $name), $name . ' is named, so it is there.');
        }

        $h->assertContains('https://developers.google.com/search/docs', (string) file_get_contents($folder . '/references/sources.md'));
        $h->assertContains('skills/seo/references/sources.md', (string) file_get_contents($root . '/docs/seo.md'), 'The docs say which public sources it draws on.');
    });

    $h->run('SEO GUIDE: the card has words for every yes the server asks', function (Harness $h) use ($root): void {
        $app = (string) file_get_contents($root . '/public/assets/app.js');

        foreach (AskFirst::kinds() as $kind) {
            $h->assertContains("'" . $kind . "': 'Yes, ", $app);
        }
    });
};
