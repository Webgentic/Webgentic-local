<?php

declare(strict_types=1);

use Webgentic\Local\Skill\Library;
use Webgentic\Local\Skill\Report;
use Webgentic\Local\Tests\Harness;

/**
 * The library of skills, and what is kept of an AI's answer. The answer is a stranger's text: the
 * shape, the lengths, the pictures and the numbers are decided here and not by it.
 */

return static function (Harness $h): void {
    $finding = static fn (array $more = []): array => $more + [
        'key' => 'slow-photo', 'title' => 'The kitchen photo keeps guests waiting', 'why' => 'They leave before they see a room.', 'severity' => 'high', 'effort' => 'small',
        'area' => 'Pictures', 'page' => '/', 'facts' => [['label' => 'Main photo appears', 'value' => '6.0 s', 'target' => '2.5 s']], 'evidence' => 'hero.jpg',
        'picture' => 'home-phone.jpg', 'sure' => 'seen', 'fix' => 'Use the 800 pixel copy.', 'who' => 'ai', 'request' => 'On the home page, use the 800 pixel copy of the kitchen photo.', 'steps' => [],
    ];

    $h->run('SKILLS: every skill that comes with the product is described in full', function (Harness $h): void {
        $all = (new Library(dirname(__DIR__, 2) . '/skills'))->all();
        $ids = array_column($all, 'id');

        foreach (['discovery', 'whole', 'page', 'seo', 'speed', 'security', 'conversion', 'usability'] as $id) {
            $h->assertTrue(in_array($id, $ids, true), $id . ' is there.');
        }

        $h->assertSame('discovery', $ids[0], 'What the business is comes first.');

        foreach ($all as $skill) {
            $h->assertTrue($skill['title'] !== '' && $skill['about'] !== '' && $skill['needs'] !== [], $skill['id'] . ' says what it is and what it needs.');
            $h->assertTrue(mb_strlen($skill['about']) <= 120, $skill['id'] . ' is described in a line.');
            $h->assertFalse(preg_match('/[\x{2013}\x{2014}\x{2026}]/u', $skill['title'] . $skill['about']) === 1, $skill['id'] . ' has no dash a machine would write.');
        }
    });

    $h->run('SKILLS: the owner can add one, or put their own in place of ours', function (Harness $h): void {
        $own = $h->tempDir('wgl-skills');
        $h->writeFile($own . '/speed/SKILL.md', "---\nname: speed\nmetadata:\n  title: Our speed check\n  about: Ours.\n---\n\n# Ours\n");
        $h->writeFile($own . '/menus/SKILL.md', "---\r\nname: menus\r\ndescription: Checks the menus.\r\n---\r\n\r\nRead the menus.\r\n");
        $h->writeFile($own . '/broken/SKILL.md', 'No lines that describe it.');
        $h->writeFile($own . '/Bad Name/SKILL.md', "---\nname: x\n---\n\nx\n");
        $library = new Library(dirname(__DIR__, 2) . '/skills', $own);
        $h->assertSame('Our speed check', $library->get('speed')['title']);
        $h->assertTrue($library->get('speed')['own']);
        $h->assertSame('Checks the menus.', $library->get('menus')['about']);
        $h->assertSame('Read the menus.', $library->instructions('menus'));
        $h->assertNull($library->get('broken'));
        $h->assertNull($library->get('Bad Name'));
        $h->assertNull($library->get('../seo'));
        $h->assertContains('# SEO and AI search', $library->instructions('seo'));
        $h->assertNotContains('version: 1.0.0', $library->instructions('seo'), 'What describes the skill is not part of the instructions.');
        $to = $h->tempDir('wgl-evidence');
        $h->assertTrue(in_array('references/technical.md', $library->copyReferences('seo', $to), true));
        $h->assertTrue(is_file($to . '/references/technical.md'));
    });

    $h->run('REPORT: the object is found with words and a code fence around it', function (Harness $h): void {
        $h->assertSame(['headline' => 'x'], Report::find("Here it is:\n```json\n{\"headline\": \"x\"}\n```\nDone."));
        $h->assertNull(Report::find('I could not do it.'));
        $h->assertNull(Report::find('{"headline": '));
        $h->assertNull(Report::find('[1, 2]'));
    });

    $h->run('REPORT: a text that is too long ends with a whole sentence, or else a whole word', function (Harness $h): void {
        $text = 'We light old buildings well. We work from the first idea to the hand over on site.';
        $h->assertSame($text, Report::sentences($text, 200));
        $h->assertSame('We light old buildings well.', Report::sentences($text, 60));
        $h->assertSame('We light old', Report::sentences($text, 15));
    });

    $h->run('REPORT: only what was measured is called measured', function (Harness $h) use ($finding): void {
        $numbers = Report::numbers(['looks' => [['load' => ['lcp' => 6012, 'cls' => 0.31], 'weight' => ['bytes' => 1992294]]]]);
        $h->assertTrue(Report::isIn('6.0 s', $numbers));
        $h->assertTrue(Report::isIn('1.9 MB', $numbers));
        $h->assertTrue(Report::isIn('0.31', $numbers));
        $h->assertFalse(Report::isIn('7.2 s', $numbers));
        $h->assertFalse(Report::isIn('slow', $numbers));
        $h->assertFalse(Report::isIn('6 broken links', $numbers), 'A time is no number of links.');
        $h->assertFalse(Report::isIn('2 pictures', $numbers));
        $h->assertFalse(Report::isIn('6 MB', $numbers), 'Nor a size.');
        $shown = Report::numbers(['images' => [['shown' => [1440, 16]]], 'weight' => ['requests' => 84, 'by_type' => ['image' => 2097152]], 'says' => 'It took 3 s.']);
        $h->assertTrue(Report::isIn('1440px wide', $shown) && Report::isIn('16px', $shown) && Report::isIn('84 requests', $shown) && Report::isIn('2 MB', $shown) && Report::isIn('3 seconds', $shown));
        // The unit in the words counts: a time is no size, a number of nothing is neither, and a per cent is its own thing.
        foreach (['3 MB', '3 KB', '3 ms', '3%', '3000 MB', '3 links', '3000 links', '3072 requests'] as $other) {
            $h->assertFalse(Report::isIn($other, $shown), $other . ' is not in "It took 3 s."');
        }
        $h->assertTrue(Report::isIn('3000 ms', $shown), 'The same time in another unit.');
        $said = Report::numbers(['a' => 'A photo of 1,946 KB, 12 links, 40% wider, max-age=3600']);
        $h->assertTrue(Report::isIn('1.9 MB', $said) && Report::isIn('1,946 KB', $said) && Report::isIn('12 links', $said) && Report::isIn('40 percent', $said) && Report::isIn('3600', $said));
        foreach (['946 KB', '12 s', '12%', '40 links', '40 MB', '3600 KB'] as $other) {
            $h->assertFalse(Report::isIn($other, $said), $other);
        }
        $comma = Report::numbers(['a' => 'Es dauert 1,5 s, und 1,240 Bilder.']);
        $h->assertTrue(Report::isIn('1.5 s', $comma) && Report::isIn('1,5 s', $comma) && Report::isIn('1500 ms', $comma) && Report::isIn('1240 pictures', $comma));
        $h->assertFalse(Report::isIn('5 s', $comma) || Report::isIn('1 picture', $comma), 'Half of a number is not a number.');
        $h->assertFalse(Report::isIn('84 requests', Report::numbers(['ttfb' => 84])), 'A measured time is not a count.');
        $h->assertFalse(Report::isIn('10px', $shown) || Report::isIn('144px', $shown) || Report::isIn('1.4 seconds', $shown) || Report::isIn('84 s', $shown));
        $h->assertTrue(Report::isIn('1,946 KB', Report::numbers(['bytes' => 1992294])) && Report::isIn('6012 ms', $numbers) && Report::isIn('31%', $numbers));
        $report = Report::clean(['headline' => 'Guests wait', 'findings' => [
            $finding(), $finding(['key' => 'made-up', 'facts' => [['label' => 'Bounce rate', 'value' => '53%', 'target' => '']]]),
        ]], ['home-phone.jpg'], $numbers);
        $h->assertSame('measured', $report['findings'][0]['sure']);
        $h->assertSame('seen', $report['findings'][1]['sure'], 'A number that was never measured does not make a finding measured.');
        $h->assertFalse($report['findings'][1]['facts'][0]['measured']);
    });

    $h->run('REPORT: every field has its shape, whatever was answered', function (Harness $h) use ($finding): void {
        $report = Report::clean([
            'headline' => "Guests wait\nsix seconds \u{2014} on a phone\u{2026}", 'summary' => ['no'], 'good' => 'One thing', 'unknowns' => [1, ['x'], 'Visits'],
            'findings' => [
                $finding(['severity' => 'low', 'key' => 'Same Key!', 'title' => 'Low one']),
                $finding(['severity' => 'critical', 'effort' => 9, 'key' => 'same-key', 'title' => '**Bold** title', 'picture' => '../../etc/passwd', 'page' => 'https://acme.test/rooms/?x=1', 'who' => 'someone']),
                $finding(['who' => 'you', 'steps' => ['1. Open Plugins', '- Press Update', ''], 'severity' => 'HIGH', 'key' => '']),
                'not a finding', ['title' => ''],
            ],
            'google' => 'x', 'profile' => ['name' => 'Acme', 'hack' => 'x', 'goals' => ['Book', 'Call']], 'ideas' => [['title' => 'A', 'request' => 'Do A.'], ['title' => 'B']],
        ], ['home-phone.jpg'], []);
        $h->assertSame('Guests wait six seconds, on a phone.', $report['headline']);
        $h->assertSame('', $report['summary']);
        $h->assertSame(['One thing'], $report['good']);
        $h->assertSame(['1', 'Visits'], $report['unknowns']);
        $h->assertSame(['high', 'high', 'low'], array_column($report['findings'], 'severity'), 'The most serious first.');
        $h->assertSame(['same-key-2', 'the-kitchen-photo-keeps-guests-waiting', 'same-key'], array_column($report['findings'], 'key'));
        $odd = $report['findings'][0];
        $h->assertSame(['Bold title', 'medium', '', '/rooms/?x=1', 'ai'], [$odd['title'], $odd['effort'], $odd['picture'], $odd['page'], $odd['who']]);
        $h->assertSame(['Open Plugins', 'Press Update'], $report['findings'][1]['steps']);
        $h->assertSame('', $report['findings'][1]['request'], 'What only a person can do has no request for the AI.');
        $h->assertSame(['name' => 'Acme', 'goals' => "- Book\n- Call"], $report['profile']);
        $h->assertCount(1, $report['ideas']);
    });

    $h->run('REPORT: what is quoted from the website is kept as it stands there', function (Harness $h) use ($finding): void {
        $report = Report::clean(['headline' => "Open Monday \u{2013} Friday", 'findings' => [$finding(['request' => "Change \"Boilers \u{2013} Acme\" to \"Our boilers\u{2026}\""])], 'profile' => ['voice' => "\u{2013} Warm\n\u{2013} Short"]], [], []);
        $h->assertSame("Change \"Boilers \u{2013} Acme\" to \"Our boilers\u{2026}\"", $report['findings'][0]['request']);
        $h->assertSame('Open Monday, Friday', $report['headline']);
        $h->assertSame("- Warm\n- Short", $report['profile']['voice'], 'A list stays a list.');

        foreach (['https://x.test//evil.test/a' => '', '/\\evil.test' => '', '/?page_id=12' => '/?page_id=12', 'https://x.test/a/b/' => '/a/b/', 'a/b' => ''] as $page => $kept) {
            $h->assertSame($kept, Report::clean(['findings' => [$finding(['page' => $page])]], [], [])['findings'][0]['page'], $page);
        }
    });

    $h->run('REPORT: held against the last one', function (Harness $h) use ($finding): void {
        $report = Report::clean(['headline' => 'x', 'findings' => [$finding(), $finding(['key' => 'new-one'])], 'fixed' => ['old-one', 'slow-photo', 'never-there']], [], []);
        $held = Report::compare($report, [['key' => 'slow-photo', 'title' => 'Slow'], ['key' => 'old-one', 'title' => 'Old']]);
        $h->assertSame(['still', 'new'], array_column($held['findings'], 'since'));
        $h->assertSame([['key' => 'old-one', 'title' => 'Old']], $held['fixed'], 'Only what was in the last report and is not in this one.');
        $h->assertSame('', Report::compare($report, [])['findings'][0]['since'], 'Nothing is new in a first report.');
    });

    $h->run('REPORT: an answer that is no report says what it lacks', function (Harness $h) use ($finding): void {
        $h->assertContains('headline', Report::missing(Report::clean([], [], []), false));
        $h->assertContains('findings', Report::missing(Report::clean(['headline' => 'x'], [], []), false));
        $h->assertContains('profile', Report::missing(Report::clean(['headline' => 'x', 'findings' => [$finding()]], [], []), true));
        $h->assertSame('', Report::missing(Report::clean(['headline' => 'x', 'good' => ['All of it']], [], []), false), 'Nothing wrong is a report too.');
    });

    $h->run('REPORT: loads are shown against the published limits', function (Harness $h): void {
        $rows = Report::measures([['url' => 'https://acme.test/', 'view' => 'phone', 'facts' => ['load' => ['lcp' => 6012, 'cls' => 0.05, 'tbt' => 420, 'fcp' => null], 'weight' => ['bytes' => 2097152]]], ['url' => 'https://acme.test/x', 'view' => 'phone', 'facts' => []]]);
        $h->assertCount(1, $rows);
        $h->assertSame('2.0 MB', $rows[0]['weight']);
        $near = Report::measures([['url' => 'https://acme.test/', 'view' => 'phone', 'facts' => ['load' => ['cls' => 0.1001, 'tbt' => 200.4, 'lcp' => 2501]]]])[0]['rows'];
        $h->assertSame(['2.51 s', '201 ms', '0.101'], array_column($near, 'value'), 'A miss never reads as the target.');
        $h->assertSame([['6 s', '2.5 s', 'poor'], ['420 ms', '200 ms', 'fair'], ['0.05', '0.1', 'good']], array_map(static fn (array $r): array => [$r['value'], $r['target'], $r['state']], $rows[0]['rows']));
    });
};
