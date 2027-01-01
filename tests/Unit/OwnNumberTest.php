<?php

declare(strict_types=1);

use Webgentic\Local\Plan\Unasked;
use Webgentic\Local\Tests\Harness;

/** A telephone number the site already shows is not a new number. Nothing else passes with it. */

return static function (Harness $h): void {
    $h->run('OWN NUMBER: A TEL LINK AND THE WORDS ROUND A NUMBER SAY THAT IT IS A TELEPHONE', function (Harness $h): void {
        $page = '<p>Ring us on 01632 960 482, or write.</p><p>Telephone: 01632-960111</p><a href="tel:+441632960222">01632 960222</a>';

        $h->assertSame(['441632960222', '01632960222', '01632960482', '01632960111'], Unasked::telephones($page));
        $h->assertSame(['01632960444'], Unasked::telephones('<p>Tel. 01632 960444</p>'));
        $h->assertSame(['01632960333'], Unasked::telephones('', ['tel:01632%20960333', 'https://site.example/12345678/', 'mailto:a@b.example']));
    });

    $h->run('OWN NUMBER: NOT FROM CODE, A COMMENT, A SCRIPT, AN ACCOUNT NUMBER, OR A NUMBER WITH NO SUCH WORD', function (Harness $h): void {
        foreach (
            [
            '<?php $phone = "Call 01632 960482"; ?><p>Hello</p>',
            "<?php\n// Call 01632 960482\n?><p>Hello</p>",
            '<!-- Call 01632 960482 --><p>Hello</p>',
            '<script>var a = "Call 01632 960482";</script>',
            '<p>Our account number is 12345678.</p>',
            '<p>Call us to pay. Account 12345678.</p>',
            '<p>Call with your order 12345678.</p>',
            '<p>Mobile friendly since sort code 123456.</p>',
            '<p>Telephone</p><p>12345678</p>',
            '<p>So-called lot 12345678.</p>',
            ] as $page
        ) {
            $h->assertSame([], Unasked::telephones($page), $page);
        }
    });

    $h->run('OWN NUMBER: IT MAY BE WRITTEN IN A PLAN; A LONGER, SHORTER OR OTHER NUMBER MAY NOT', function (Harness $h): void {
        $own = ['01632960482'];
        $old = '<p>We mow lawns.</p>';

        $h->assertSame(null, Unasked::problem('content', $old, '<p>We mow lawns. Ring 01632 960 482.</p>', [], null, $own));
        $h->assertSame(null, Unasked::fileProblem('index.php', $old, '<p>We mow lawns. Ring 01632-960482.</p>', [], null, [], $own));

        foreach (['01632 960483', '901632 960482', '01632 9604821', '632 960482'] as $other) {
            $h->assertContains('new long number', (string) Unasked::problem('content', $old, "<p>Ring $other.</p>", [], null, $own), $other);
        }

        $h->assertContains('new long number', (string) Unasked::problem('content', $old, '<p>Ring 01632 960482 or pay 12345678.</p>', [], null, $own));
    });

    $h->run('OWN NUMBER: A BOOKING OR COMPANY NUMBER AFTER A WORD FOR TELEPHONING IS NOT A TELEPHONE NUMBER', function (Harness $h): void {
        foreach (
            [
            '<p>Call us with booking ID 12345678.</p>',
            '<p>Call quoting 123456.</p>',
            '<p>Mobile payments to 12345678</p>',
            '<p>Call us, Company No 12345678</p>',
            '<p>Give us a ring with A/C 12345678</p>',
            '<p>Call about your account on 12345678</p>',
            '<p>Mobile homes from £120000</p>',
            ] as $page
        ) {
            $h->assertSame([], Unasked::telephones($page), $page);
        }
    });

    $h->run('OWN NUMBER: NEVER GLUED TO OTHER DIGITS AND NEVER CUT SHORT', function (Harness $h): void {
        $h->assertSame(['441632960222'], Unasked::telephones('<a href="tel:+441632960222;ext=123">Open 9 to 5, ext 12</a>'));
        $h->assertSame(['01632960222'], Unasked::telephones('', ['tel:01632960222,,4']));
        $h->assertSame(['01632960222'], Unasked::telephones('<a href="tel:01632960222">Call 24/7: 01632 960222</a>'));
        $h->assertSame([], Unasked::telephones('<p>Phone 01632 960.482</p><p>Tel: (016329) 60482</p><p>Call 016329/60482</p>'));
    });

    $h->run('OWN NUMBER: THE EVERYDAY WAYS OF SAYING IT STILL COUNT', function (Harness $h): void {
        foreach (['Call Sam on', 'Ring our yard on', 'Call or text', 'Call us free on', 'Telephone number:', 'Tel No.', 'Phone/fax:', 'Call us today on'] as $words) {
            $h->assertSame(['01632960482'], Unasked::telephones("<p>$words 01632 960482.</p>"), $words);
        }
    });
};
