<?php

declare(strict_types=1);

use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * A WordPress site can keep its whole database in a file inside the site (the SQLite plugin's
 * folder, wp-content/database). That file holds customers and orders. It must never be in
 * Webgentic's record of the site, and a sale must not read as a file "changed outside".
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $made = $h->makeApp([], 'wordpress');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        $site = $made['site'];
        $h->writeFile($site . '/wp-content/themes/demo/style.css', "/*\nTheme Name: Demo\n*/\nh1 { color: navy; }\n");
        $h->writeFile($site . '/wp-content/database/.ht.sqlite', "SQLite format 3\nA customer, an order.\n");
        $h->writeFile($site . '/wp-content/database/.ht.abc123/.ht.sqlite', "SQLite format 3\nAnother customer.\n");
        $h->writeFile($site . '/wp-content/database/.ht.abc123/.ht.sqlite-wal', "not yet written\n");
        $h->writeFile($site . '/wp-content/database/.htaccess', "DENY FROM ALL\n");
        Migrations::run($app->database());

        return compact('app', 'site');
    };

    $h->run('WORDPRESS: A DATABASE KEPT IN A FILE (THE SQLITE PLUGIN\'S FOLDER) IS NOT IN THE RECORD OF THE SITE', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $h->assertTrue(in_array('wp-content/database', $s['app']->adapter()->ignorePaths(), true), 'The folder is on the list of what is never recorded.');

        // The widest record a site can have: every file that is not ignored.
        $s['app']->git()->initialise($s['app']->adapter()->ignorePaths(), 'Test', 'test@localhost');
        $recorded = str_replace("\0", "\n", $s['app']->git()->tryRun(['ls-files', '-z'])['stdout']);
        $h->assertContains('wp-content/themes/demo/style.css', $recorded, 'The theme is recorded.');
        $h->assertNotContains('database', $recorded, 'Nothing of the database folder is.');
        $h->assertNotContains('.sqlite', $recorded, 'No database file under any name.');

        // A sale is made: the file changes. That is not a file "changed outside Webgentic".
        $h->writeFile($s['site'] . '/wp-content/database/.ht.sqlite', "SQLite format 3\nA customer, an order, and one more.\n");
        $h->writeFile($s['site'] . '/wp-content/themes/demo/style.css', "h1 { color: teal; }\n");
        $dirty = (string) json_encode($s['app']->git()->dirtyPaths());
        $h->assertContains('style.css', $dirty, 'An edit of the theme is seen.');
        $h->assertNotContains('database', $dirty, 'A change of the database is not listed.');
    });

    $h->run('WORDPRESS: AN INSTALL THAT ALREADY RECORDED THE DATABASE CAN TAKE IT OUT, AND THE FILE IS LEFT ALONE', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        // As an older version made the record: the same list without the database folder.
        $old = array_values(array_filter($s['app']->adapter()->ignorePaths(), static fn (string $path): bool => $path !== 'wp-content/database'));
        $s['app']->git()->initialise($old, 'Test', 'test@localhost');
        $h->assertContains('wp-content/database/.ht.sqlite', str_replace("\0", "\n", $s['app']->git()->tryRun(['ls-files', '-z'])['stdout']), 'The older record took the database in.');

        // The shop has been selling since: the live database is not what was recorded.
        $live = "SQLite format 3\nA customer, an order, and two more since.\n";
        $h->writeFile($s['site'] . '/wp-content/database/.ht.sqlite', $live);
        $h->assertContains('database', (string) json_encode($s['app']->git()->dirtyPaths()), 'Before the fix is applied, a sale reads as a file changed outside.');

        // What `wgl repo:untrack` does: the new list is written, then what it names leaves the
        // record. Then the commit it tells the person to make.
        $s['app']->git()->writeIgnore($s['app']->adapter()->ignorePaths());
        $removed = $s['app']->git()->untrack($s['app']->adapter()->ignorePaths());
        $h->assertTrue($removed >= 1, 'The database folder leaves the record: ' . $removed);
        $h->assertNotContains('database', str_replace("\0", "\n", $s['app']->git()->tryRun(['ls-files', '-z'])['stdout']), 'Nothing of it is in the record any more.');
        $h->assertSame($live, (string) file_get_contents($s['site'] . '/wp-content/database/.ht.sqlite'), 'The live database is untouched, with the sales made since.');
        $h->assertTrue(is_file($s['site'] . '/wp-content/database/.ht.abc123/.ht.sqlite-wal'), 'So is the rest of its folder.');

        $s['app']->git()->commit('Untrack generated output', 'Test', 'test@localhost', []);
        $h->assertNotContains('database', (string) json_encode($s['app']->git()->dirtyPaths()), 'After the commit nothing of the database waits in the record.');
        $h->writeFile($s['site'] . '/wp-content/database/.ht.sqlite', $live . "And one more.\n");
        $h->assertNotContains('database', (string) json_encode($s['app']->git()->dirtyPaths()), 'And the next sale is not a file changed outside.');
        $h->assertSame($live . "And one more.\n", (string) file_get_contents($s['site'] . '/wp-content/database/.ht.sqlite'), 'The commit did not touch the file either.');
    });
};
