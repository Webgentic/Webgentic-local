<?php

declare(strict_types=1);

use Webgentic\Local\Change\TextLocator;
use Webgentic\Local\Tests\Harness;

/**
 * Finding words a person changed on the page in the source that printed them, and writing the
 * new words there safely. Pure functions: no files, no network.
 */

return static function (Harness $h): void {
    $locate = static function (string $before, string $after, array $sources): array {
        $split = TextLocator::split($before, $after);

        return $split === null ? ['status' => 'unchanged'] : TextLocator::locate($split, $sources);
    };

    $swap = static function (string $before, string $after, string $source, string $ext = 'html'): string {
        $split = TextLocator::split($before, $after);
        $found = TextLocator::locate($split, ['f' => $source]);

        if ($found['status'] !== 'one') {
            return 'NOT FOUND: ' . $found['status'];
        }

        $region = TextLocator::regionAt($source, $found['offset']);
        $new = TextLocator::encode(TextLocator::text($split['new']), 'html', $region, $ext);

        return substr_replace($source, $new, $found['offset'], $found['length']);
    };

    $h->run('text locator: only the changed words are the change, the rest is context', function (Harness $h): void {
        $s = TextLocator::split('Two guests, a window on the harbour.', 'Two guests, a big window on the harbour.');
        $h->assertSame('Two guests, a', TextLocator::text($s['prefix']));
        $h->assertSame('window', TextLocator::text($s['old']));
        $h->assertSame('big window', TextLocator::text($s['new']));
        $h->assertSame('on the harbour.', TextLocator::text($s['suffix']));
        $s = TextLocator::split('on the harbour.', 'on the harbour!');
        $h->assertSame('.', TextLocator::text($s['old']));
    });

    $h->run('text locator: removed words take one neighbour with them, so no double space is left', function (Harness $h): void {
        $s = TextLocator::split('Open every day', 'Open day');
        $h->assertSame('every day', TextLocator::text($s['old']));
        $h->assertSame('day', TextLocator::text($s['new']));
    });

    $h->run('text locator: nothing changed, or the text emptied, is not an edit', function (Harness $h): void {
        $h->assertNull(TextLocator::split('Same words', "Same   words\n"));
        $h->assertNull(TextLocator::split('Some words', '   '));
    });

    $h->run('text locator: line breaks, indentation and inline tags between words still match', function (Harness $h) use ($swap): void {
        $source = "<p>Two guests, a window\n      on the <strong>harbour</strong>.</p>";
        $h->assertSame(
            "<p>Two guests, a window\n      on the <strong>quay</strong>.</p>",
            $swap('Two guests, a window on the harbour.', 'Two guests, a window on the quay.', $source)
        );
    });

    $h->run('text locator: a short edit lands in the right sentence when the word is used twice', function (Harness $h) use ($swap): void {
        $source = "<h2>Sea View Double</h2>\n<p>A double room with a sea view.</p>";
        $h->assertSame(
            "<h2>Sea View Double</h2>\n<p>A large room with a sea view.</p>",
            $swap('A double room with a sea view.', 'A large room with a sea view.', $source)
        );
    });

    $h->run('text locator: words in several places even with all their context are "many"', function (Harness $h) use ($locate): void {
        $found = $locate('Book now', 'Book today', ['a.php' => '<a>Book now</a>', 'b.php' => '<button>Book now</button>']);
        $h->assertSame('many', $found['status']);
        $h->assertSame(2, $found['count']);
    });

    $h->run('text locator: words that are nowhere are "none"', function (Harness $h) use ($locate): void {
        $h->assertSame('none', $locate('Welcome home', 'Welcome back', ['a.php' => '<h1>Hello</h1>'])['status']);
    });

    $h->run('text locator: an attribute or a comment with the same words is never changed', function (Harness $h) use ($locate, $swap): void {
        $h->assertSame('none', $locate('Harbour View', 'Harbour Lights', ['a.php' => '<img alt="Harbour View" src="x.jpg">'])['status']);
        $h->assertSame('none', $locate('Harbour View', 'Harbour Lights', ['a.html' => '<!-- wp:heading {"title":"Harbour View"} -->'])['status']);
        $h->assertSame(
            '<img alt="Harbour View"><h1>Harbour Lights</h1>',
            $swap('Harbour View', 'Harbour Lights', '<img alt="Harbour View"><h1>Harbour View</h1>')
        );
    });

    $h->run('text locator: part of a longer word or a PHP variable is not a match', function (Harness $h) use ($locate): void {
        $h->assertSame('none', $locate('View', 'Look', ['a.php' => '<p>Preview</p>'])['status']);
        $h->assertSame('none', $locate('title', 'name', ['a.php' => '<?php echo $title; ?>'])['status']);
    });

    $h->run('text locator: entities and the curly quotes and dashes WordPress prints all match', function (Harness $h) use ($swap): void {
        $h->assertSame('<p>Rooms &amp; Gardens</p>', $swap('Rooms & Suites', 'Rooms & Gardens', '<p>Rooms &amp; Suites</p>'));
        // The page shows ’ and – where the source has ' and -.
        $h->assertSame(
            "<p>It's open - all day</p>",
            $swap('It’s open – every day', 'It’s open – all day', "<p>It's open - every day</p>")
        );
        $h->assertSame('<p>Open&nbsp;late</p>', $swap('Open daily', 'Open late', '<p>Open&nbsp;daily</p>'));
    });

    $h->run('text locator: new words can never become markup', function (Harness $h) use ($swap): void {
        $h->assertSame(
            '<p>Hi &lt;script&gt;alert(1)&lt;/script&gt;</p>',
            $swap('Hi there', 'Hi <script>alert(1)</script>', '<p>Hi there</p>')
        );
    });

    $h->run('text locator: inside a PHP string, quotes, dollars and backslashes cannot break out', function (Harness $h) use ($swap): void {
        $out = $swap('Book now', "Book it's \$5 \\ go", "<?php echo esc_html__('Book now', 'theme'); ?>", 'php');
        $h->assertSame("<?php echo esc_html__('Book it&apos;s &#36;5 &#92; go', 'theme'); ?>", $out);
        // Plain page text in the same file keeps its quote as typed.
        $h->assertSame("<?php ?>\n<p>Guest's room</p>", $swap('Guest room', "Guest's room", "<?php ?>\n<p>Guest room</p>", 'php'));
    });

    $h->run('text locator: Twig braces and WordPress shortcode brackets are written as entities', function (Harness $h): void {
        $h->assertSame('&#123;&#123; x &#125;&#125;', TextLocator::encode('{{ x }}', 'html', 'markup', 'twig'));
        $h->assertSame('&#91;gallery&#93;', TextLocator::encode('[gallery]', 'html', 'markup', 'wordpress'));
        $h->assertSame('a & b', TextLocator::encode('a & b', 'text', 'markup', 'md'));
    });

    $h->run('text locator: words only added take a neighbour so there is something to find', function (Harness $h) use ($swap): void {
        $h->assertSame('<p>Open every day</p>', $swap('Open day', 'Open every day', '<p>Open day</p>'));
        $h->assertSame('<p>Open today now</p>', $swap('Open today', 'Open today now', '<p>Open today</p>'));
        $h->assertSame("<p>Open
  day</p>", $swap('Open every day', 'Open day', "<p>Open
  every day</p>"));
    });

    $h->run('text locator: the keyword narrows files by the longest plain run', function (Harness $h): void {
        $h->assertSame('harbour', TextLocator::keyword(TextLocator::split('on the harbour.', 'on the quay.')));
        $h->assertSame('harbour', TextLocator::keyword(TextLocator::split('on the harbour.', 'on the harbour!')));
    });

    $h->run('text locator: words in a PHP comment or in code are not words on the page', function (Harness $h) use ($locate): void {
        $comment = "<?php\n/**\n * The template for displaying the footer\n */\n?>\n<p>x</p>";
        $h->assertSame('none', $locate('The template for displaying the footer', 'The footer */ phpinfo(); /*', ['a.php' => $comment])['status']);
        $h->assertSame('none', $locate('phpinfo', 'exit', ['a.php' => '<?php phpinfo();'])['status']);
        $h->assertSame('none', $locate('Old note', 'New note', ['a.php' => "<?php // Old note\n"])['status']);
        // Printed text beside the same words in a comment is the one place.
        $h->assertSame('one', $locate('Our rooms', 'The rooms', ['a.php' => "<?php // Our rooms ?>\n<h2>Our rooms</h2>"])['status']);
    });

    $h->run('text locator: a closing tag inside a PHP string does not end the PHP', function (Harness $h) use ($swap): void {
        $out = $swap('Welcome friends', "Welcome' . phpversion() . '", "<?php \$a = '?>'; echo 'Welcome friends';", 'php');
        $h->assertSame("<?php \$a = '?>'; echo 'Welcome &apos; . phpversion() . &apos;';", $out);
    });

    $h->run('text locator: a string the code uses is not text on the page', function (Harness $h) use ($locate): void {
        foreach (
            [
            "<?php eval('Old words');",
            "<?php system('Old words');",
            "<?php include 'Old words';",
            "<?php \$x = `Old words`;",
            "<?php \$db->query(\"SELECT a FROM b WHERE c = 'Old words'\");",
            "<?php \$a['Old words'] = 1;",
            "<?php \$a = ['Old words' => 1];",
            "<?php header('Location: /Old words');",
            ] as $source
        ) {
            $h->assertSame('none', $locate('Old words', 'New words', ['a.php' => $source])['status'], $source);
        }

        // One lower-case word is a name the code goes by, unless it is printed.
        $h->assertSame('none', $locate('strtolower', 'phpinfo', ['a.php' => "<?php array_map('strtolower', \$a);"])['status']);
        $h->assertSame('one', $locate('night', 'week', ['a.php' => "<?php echo __('night', 'x');"])['status']);
        $h->assertSame('one', $locate('Book now', 'Book today', ['a.php' => "<?php \$label = 'Book now';"])['status']);
    });

    $h->run('text locator: a script, a style, a Twig expression and a tag are not text', function (Harness $h) use ($locate): void {
        $h->assertSame('none', $locate('Old words', 'New words', ['a.php' => '<script>var a = Old words;</script>'])['status']);
        $h->assertSame('none', $locate('Old words', 'New words', ['a.php' => '<a href="<?php echo $u; ?>" onclick="Old words">x</a>'])['status']);
        $h->assertSame('none', $locate('dump', 'system', ['a.twig' => '<p>{{ dump() }}</p>'])['status']);
        $h->assertSame('one', $locate('Book now', 'Book today', ['a.twig' => "<p>{{ 'Book now'|t }}</p>"])['status']);
    });

    $h->run('text locator: new words that would end a heredoc change more than text', function (Harness $h): void {
        $before = "<?php echo <<<EOT\nHello\nEOT;\n";
        $h->assertFalse(TextLocator::onlyTextChanged($before, str_replace('Hello', 'EOT; phpinfo();', $before)));
        $h->assertTrue(TextLocator::onlyTextChanged($before, str_replace('Hello', 'Good day', $before)));
    });
};
