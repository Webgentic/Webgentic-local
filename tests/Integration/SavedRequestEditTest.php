<?php

declare(strict_types=1);

use Webgentic\Local\Bridge\DirectClient;
use Webgentic\Local\Bridge\Handler;
use Webgentic\Local\Storage\Migrations;
use Webgentic\Local\Tests\Harness;

/**
 * A saved request's words can be changed in place, by the person who saved it only; the route
 * needs the session's CSRF token; the drawer offers the new keys and the words-only review
 * without writing markup.
 */

return static function (Harness $h): void {
    $setUp = static function (Harness $h): array {
        $made = $h->makeApp([], 'plainphp');
        /** @var \Webgentic\Local\App $app */
        $app = $made['app'];
        Migrations::run($app->database());

        $client = new DirectClient($app->handler());
        $owner = $app->users()->createLocal('owner@example.test', 'a long enough password 12', 'Olive Owner', true);
        $other = $app->users()->createLocal('other@example.test', 'a long enough password 12', 'Otto Other', false);
        $session = $app->sessions()->create($owner);
        $otherSession = $app->sessions()->create($other);
        $auth = ['token' => $session['token'], 'csrf' => $session['csrf']];
        $otherAuth = ['token' => $otherSession['token'], 'csrf' => $otherSession['csrf']];

        return compact('app', 'client', 'auth', 'otherAuth');
    };

    $h->run('A SAVED REQUEST TAKES NEW WORDS IN ITS PLACE, AND ITS TITLE FOLLOWS THEM', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $s['client']->call('saved.save', $s['auth'] + ['body' => 'Make the footer text smaller.']);
        $list = $s['client']->call('saved.save', $s['auth'] + ['body' => 'Add our phone number to the header.']);
        $h->assertSame(2, count($list['saved']));
        $footer = array_values(array_filter($list['saved'], static fn (array $row): bool => str_starts_with($row['body'], 'Make the footer')))[0];

        $next = $s['client']->call('saved.update', $s['auth'] + ['saved_id' => $footer['id'], 'body' => "Make the footer text a little bigger.\u{202E}"]);
        $h->assertSame(2, count($next['saved']), 'Still two: edited in place, not added.');
        $edited = array_values(array_filter($next['saved'], static fn (array $row): bool => $row['id'] === $footer['id']))[0];
        $h->assertSame('Make the footer text a little bigger.', $edited['body'], 'New words, control characters removed.');
        $h->assertSame('Make the footer text a little bigger', $edited['title'], 'The title follows the words.');
    });

    $h->run('ONLY THE PERSON WHO SAVED IT CAN CHANGE IT; EMPTY, TOO LONG AND DUPLICATE WORDS ARE REFUSED', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $s['client']->call('saved.save', $s['auth'] + ['body' => 'First request']);
        $list = $s['client']->call('saved.save', $s['auth'] + ['body' => 'Second request']);
        $ids = array_column($list['saved'], 'id', 'body');

        $h->assertThrows(static fn () => $s['client']->call('saved.update', $s['otherAuth'] + ['saved_id' => $ids['First request'], 'body' => 'Taken over']), 'not there any more');
        $h->assertSame('First request', $s['client']->call('saved.list', $s['auth'])['saved'][0]['body'], 'Another person changed nothing.');
        $h->assertThrows(static fn () => $s['client']->call('saved.update', $s['auth'] + ['saved_id' => $ids['First request'], 'body' => '   ']), 'Type the request');
        $h->assertThrows(static fn () => $s['client']->call('saved.update', $s['auth'] + ['saved_id' => $ids['First request'], 'body' => str_repeat('a', Handler::SAVED_BODY_MAX + 1)]), 'too long');
        $h->assertThrows(static fn () => $s['client']->call('saved.update', $s['auth'] + ['saved_id' => $ids['First request'], 'body' => 'Second request']), 'already saved');
        $h->assertThrows(static fn () => $s['client']->call('saved.update', $s['auth'] + ['saved_id' => 999, 'body' => 'Nowhere']), 'not there any more');

        // The same words as itself are not a duplicate.
        $same = $s['client']->call('saved.update', $s['auth'] + ['saved_id' => $ids['First request'], 'body' => 'First request']);
        $h->assertSame(2, count($same['saved']));
    });

    $h->run('SAVED.UPDATE NEEDS A SESSION AND ITS CSRF TOKEN, AND HAS ITS OWN ROUTE', function (Harness $h) use ($setUp): void {
        $s = $setUp($h);
        $list = $s['client']->call('saved.save', $s['auth'] + ['body' => 'Keep me']);
        $id = (int) $list['saved'][0]['id'];

        $h->assertThrows(static fn () => $s['client']->call('saved.update', ['token' => 'nope', 'csrf' => 'x', 'saved_id' => $id, 'body' => 'x']), 'session');
        $h->assertThrows(static fn () => $s['client']->call('saved.update', ['token' => $s['auth']['token'], 'csrf' => 'x', 'saved_id' => $id, 'body' => 'x']), 'refused');
        $h->assertSame('Keep me', $s['client']->call('saved.list', $s['auth'])['saved'][0]['body']);

        $router = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/Router.php');
        $h->assertContains("self::route('POST', '/api/saved/{id}', 'updateSaved', self::AUTH_REQUIRED, true)", $router);
    });

    $h->run('THE DRAWER OFFERS THE NEW KEYS AND READS WORDS WITHOUT WRITING MARKUP', function (Harness $h): void {
        $root = dirname(__DIR__, 2);
        $js = (string) file_get_contents($root . '/public/assets/app.js');
        $view = (string) file_get_contents($root . '/src/Http/View.php');

        foreach (['<kbd>W</kbd>', '<kbd>J</kbd> <kbd>K</kbd>', '<kbd>]</kbd> <kbd>[</kbd>', 'In a review'] as $words) {
            $h->assertContains($words, $view, 'The shortcuts list names ' . $words);
        }

        // The words a visitor reads are found with string work and shown as text nodes.
        $start = strpos($js, 'function visibleWords(');
        $h->assertTrue($start !== false, 'visibleWords exists');
        $body = substr($js, (int) $start, 2500);
        $h->assertFalse(str_contains($body, 'innerHTML') || str_contains($body, 'DOMParser'), 'No markup parsing of a file\'s lines.');
        $h->assertContains("createTextNode(seen)", $js, 'The words go in as a text node.');
    });
};
