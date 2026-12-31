<?php

declare(strict_types=1);

use Webgentic\Local\Plan\PlanReply;
use Webgentic\Local\Tests\FeatureFixture;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

/** A plan's draft of each new kind of thing (short description, category, search description, picture description): publish and undo are the real ones. */
return static function (Harness $h): void {
    $h->run('a draft of a short description, a category, a search description and a picture description is published and undone', function (Harness $h): void {
        $f = FeatureFixture::make($h, ['site_url' => 'https://site.example', 'cms_shared_secret' => str_repeat('c', 64)]);
        $site = new ArrayObject(['product/1/content' => '', 'product/1/excerpt' => 'Short.', 'attachment/44/alt' => '',
            'product/1/category' => '15', 'product/1/search_description' => '']);
        $f['handler']->useContentTransport(static function (string $url, string $body) use ($site): array {
            $d = json_decode($body, true);
            $say = static fn (int $status, array $more = []): array => ['status' => $status, 'body' => (string) json_encode(['ok' => $status === 200] + $more)];
            $ref = (string) ($d['ref'] ?? '');

            if (!isset($site[$ref])) {
                return $say(404, ['error' => 'no such page content']);
            }

            if ($d['op'] === 'write') {
                if (hash('sha256', $site[$ref]) !== $d['expect']) {
                    return $say(409, ['error' => 'changed']);
                }

                $site[$ref] = $d['value'];

                return $say(200, ['sha' => hash('sha256', $d['value'])]);
            }

            [$type, $id] = explode('/', $ref);

            return $say(200, ['item' => ['ref' => $ref, 'type' => $type, 'id' => (int) $id, 'title' => "Thing $id", 'url' => "https://site.example/?p=$id", 'builder' => '', 'value' => $site[$ref]]]);
        });
        $chat = (int) $f['client']->call('conversation.create', $f['owner']['auth'] + ['title' => 'shop'])['id'];
        $plan = $f['call']('planKeep', [$chat, 'My shop', 'What is wrong?', PlanReply::parse("GROUP: A | a\nEACH: Write.\nITEMS: product/1/content")]);
        $item = static fn (string $ref, string $type, int $id, string $field): array => ['ref' => $ref, 'type' => $type, 'id' => $id, 'field' => $field,
            'title' => "Thing $id", 'url' => "https://site.example/?p=$id", 'builder' => '', 'value' => $site[$ref]];

        $f['call']('planDraft', [$plan['id'], ['name' => 'Words'], [
            101 => [$item('product/1/excerpt', 'product', 1, 'excerpt'), 'A brown belt.'],
            102 => [$item('attachment/44/alt', 'attachment', 44, 'alt'), 'A brown leather belt'],
            103 => [$item('product/1/category', 'product', 1, 'category'), '17'],
            104 => [$item('product/1/search_description', 'product', 1, 'search_description'), 'A belt that lasts.'],
        ]]);
        $change = (int) $f['app']->database()->selectOne('SELECT MAX(id) AS id FROM changes')['id'];
        $shown = $f['client']->call('change.show', $f['owner']['auth'] + ['change_id' => $change]);
        $h->assertContains('short description', (string) json_encode($shown, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $f['client']->call('change.approve', $f['owner']['auth'] + ['change_id' => $change, 'confirm_large' => true]);
        $h->assertSame(['A brown belt.', 'A brown leather belt', '17', 'A belt that lasts.'], [$site['product/1/excerpt'], $site['attachment/44/alt'], $site['product/1/category'], $site['product/1/search_description']]);
        $f['client']->call('change.revert', $f['owner']['auth'] + ['change_id' => $change]);
        $h->assertSame(['Short.', '', '15', ''], [$site['product/1/excerpt'], $site['attachment/44/alt'], $site['product/1/category'], $site['product/1/search_description']]);
    });
};
