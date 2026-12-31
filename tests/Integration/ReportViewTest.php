<?php

declare(strict_types=1);

use Webgentic\Local\Tests\Harness;

/**
 * The room a report beside the drawer takes on the website's page. A message one side sends and
 * the other does not know is dropped in silence, so both ends are named here.
 */

return static function (Harness $h): void {
    $read = static fn (string $name): string => (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/' . $name);

    $h->run('REPORT ROOM: EVERY MESSAGE ABOUT IT IS KNOWN ON BOTH SIDES', function (Harness $h) use ($read): void {
        $app = $read('app.js');
        $dock = $read('dock.js');
        $list = static function (string $name) use ($app): array {
            preg_match('/var ' . $name . ' = \[(.*?)\];/s', $app, $found);
            preg_match_all("/'([a-z-]+)'/", $found[1] ?? '', $types);

            return $types[1];
        };

        foreach (['report-wide', 'report-narrow'] as $type) {
            $h->assertTrue(in_array($type, $list('PAGE_SENDABLE'), true), $type . ' is let through by app.js.');
            $h->assertTrue(str_contains($dock, "case '" . $type . "':"), $type . ' is known to dock.js.');
        }

        $h->assertTrue(in_array('report-closed', $list('PAGE_LISTENABLE'), true), 'report-closed may be listened for.');
        $h->assertTrue(str_contains($dock, "send('report-closed'"), 'report-closed is sent by dock.js.');
    });
};
