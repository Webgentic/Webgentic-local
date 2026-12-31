<?php

declare(strict_types=1);

use Webgentic\Local\Picture\Maker;
use Webgentic\Local\Tests\AttachFixture;
use Webgentic\Local\Tests\Harness;
use Webgentic\Local\Tests\ScreenClient;

require_once dirname(__DIR__) . '/AttachFixture.php';

/** Making an image from words: a stand-in answers in the shape of OpenAI and Google. */
return static function (Harness $h): void {
    $key = 'test-' . str_repeat('k', 30);
    // 8 by 6 points, one colour.
    $jpeg = (string) base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDABsSFBcUERsXFhceHBsgKEIrKCUlKFE6PTBCYFVlZF9VXVtqeJmBanGQc1tdhbWGkJ6jq62rZ4C8ybqmx5moq6T/2wBDARweHigjKE4rK06kbl1upKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKSkpKT/wAARCAAGAAgDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAT/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAwT/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCAA6d//9k=');

    /** An install, what the service was asked, and what it answers next. */
    $make = static function (Harness $h, string $service = 'openai', int $aDay = 50) use ($key, $jpeg): array {
        $f = AttachFixture::make($h);
        $box = new ArrayObject(['asked' => [], 'started' => [], 'status' => 200, 'bytes' => $jpeg, 'body' => null]);
        $handler = $f['app']->handler();
        $transport = static function (string $method, string $url, ?string $body, array $headers) use ($box): array {
            $box['asked'] = array_merge($box['asked'], [[$method, $url, json_decode((string) $body, true), $headers]]);
            $data = base64_encode($box['bytes']);
            $good = str_contains($url, 'openai') ? ['data' => [['b64_json' => $data]]]
                : ['candidates' => [['content' => ['parts' => [['text' => 'Here'], ['inlineData' => ['mimeType' => 'image/jpeg', 'data' => $data]]]]]]];

            return ['status' => $box['status'], 'body' => (string) json_encode($box['body'] ?? $good)];
        };
        $handler->useImageTransport($transport);
        $handler->useImprove(static function (array $argv) use ($box): bool {
            $box['started'] = array_merge($box['started'], [$argv]);

            return true;
        });
        $handler->connectImages($service, $key, '', $aDay);
        $box['asked'] = [];

        return ['client' => new ScreenClient($handler), 'box' => $box, 'handler' => $handler, 'transport' => $transport] + $f;
    };

    $h->run('nothing is offered or made until a key is connected on the server', function (Harness $h): void {
        $f = AttachFixture::make($h);
        $h->assertSame('', $f['client']->call('session.resolve', $f['ana']['auth'])['images']);
        $h->assertThrows(static fn () => $f['client']->call('image.make', $f['ana']['auth'] + ['words' => 'A boat', 'shape' => 'wide']), 'not connected');
    });

    $h->run('the key is checked before it is kept, is kept for the service alone, and no reply holds it', function (Harness $h) use ($make, $key): void {
        $f = $make($h);
        $file = $f['data'] . '/image-key';
        $h->assertTrue(is_file($file));

        if (DIRECTORY_SEPARATOR === '/') {
            $h->assertSame(0600, fileperms($file) & 0777);
        }

        $h->assertSame('OpenAI', $f['client']->call('session.resolve', $f['ben']['auth'])['images']);
        $h->assertNotContains($key, (string) json_encode([$f['client']->call('session.resolve', $f['ana']['auth']), $f['handler']->imageService()]));
        $f['box']['status'] = 401;
        $before = file_get_contents($file);
        $h->assertThrows(static fn () => $f['handler']->connectImages('openai', 'another-key', '', 50), 'does not know this key. Nothing was changed.');

        // A service that is down, or that has no such model, has not said yes to the key.
        foreach ([500 => 'could not check the key', 429 => 'could not check the key', 302 => 'could not check the key', 403 => 'could not check the key', 404 => 'has no model', 0 => 'did not answer'] as $status => $said) {
            $f['box']['status'] = $status;
            $h->assertThrows(static fn () => $f['handler']->connectImages('openai', 'another-key', '', 50), $said);
        }

        $h->assertSame($before, file_get_contents($file));
        $f['box']['status'] = 403;
        $f['box']['body'] = ['error' => ['message' => 'You have insufficient permissions for this operation. Missing scopes: api.model.read.']];
        $h->assertSame('gpt-image-2.6-flare', $f['handler']->connectImages('openai', 'a-key-for-images-only', '', 50)['model']);
        $h->assertThrows(static fn () => $f['handler']->connectImages('openai', $key, '../models', 50), 'not the name of a model');
        $h->assertTrue($f['handler']->disconnectImages());
        $h->assertFalse(is_file($file));
        $h->assertSame('', $f['client']->call('session.resolve', $f['ana']['auth'])['images']);
    });

    foreach (['openai' => 'https://api.openai.com/v1/images/generations', 'google' => 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3-pro-image:generateContent'] as $service => $address) {
        $h->run($service . ': only the words and the shape are sent, and the image comes back as an attached file', function (Harness $h) use ($make, $service, $address, $key, $jpeg): void {
            $f = $make($h, $service);
            $made = $f['client']->call('image.make', $f['ana']['auth'] + ['words' => "  A boat\n at sunrise ", 'shape' => 'tall']);
            $h->assertSame('making', $made['state']);
            $h->assertCount(0, $f['box']['asked'], 'The request does not wait for the service.');
            $h->assertSame(['image', '--worker', (string) $made['id']], [$f['box']['started'][0][2], ...array_slice($f['box']['started'][0], -2)]);

            $f['handler']->runImage($made['id']);
            $f['handler']->runImage($made['id']);
            $h->assertCount(1, $f['box']['asked'], 'Asked, and paid for, once.');
            [$method, $url, $body, $headers] = $f['box']['asked'][0];
            $h->assertSame(['POST', $address], [$method, $url]);
            $h->assertContains($key, implode("\n", $headers));
            $h->assertSame($service === 'openai'
                ? ['model' => 'gpt-image-2.6-flare', 'prompt' => 'A boat at sunrise', 'size' => '1024x1536', 'quality' => 'medium', 'output_format' => 'jpeg', 'n' => 1]
                : ['contents' => [['parts' => [['text' => 'A boat at sunrise']]]], 'generationConfig' => ['responseModalities' => ['IMAGE'], 'imageConfig' => ['aspectRatio' => '2:3', 'imageSize' => '1K']]], $body);

            $now = $f['client']->call('image.look', $f['ana']['auth'] + ['image_id' => $made['id']]);
            $h->assertSame(['ready', 'a-boat-at-sunrise.jpg', strlen($jpeg)], [$now['state'], $now['upload']['name'], $now['upload']['bytes']]);
            $h->assertSame('data:image/jpeg;base64,' . base64_encode($jpeg), $now['upload']['picture']);
            $h->assertThrows(static fn () => $f['client']->call('image.look', $f['ben']['auth'] + ['image_id' => $made['id']]), 'no such image');

            // It is an upload like any other: this person can take it away again.
            $h->assertTrue($f['client']->call('upload.discard', $f['ana']['auth'] + ['upload_id' => $now['upload']['id']])['discarded']);
            $h->assertSame('gone', $f['client']->call('image.look', $f['ana']['auth'] + ['image_id' => $made['id']])['state']);
        });
    }

    $h->run('a refusal is said in words, without the key, and what is not an image is not kept', function (Harness $h) use ($make, $key): void {
        $f = $make($h);
        $try = static function (int $status, ?array $body, ?string $bytes = null) use ($f): array {
            $f['box']['status'] = $status;
            $f['box']['body'] = $body;
            $f['box']['bytes'] = $bytes ?? 'x';
            $made = $f['client']->call('image.make', $f['ana']['auth'] + ['words' => 'A boat', 'shape' => 'wide']);
            $f['handler']->runImage($made['id']);

            return $f['client']->call('image.look', $f['ana']['auth'] + ['image_id' => $made['id']]);
        };
        $h->assertSame('OpenAI did not make it: Refused for ***.', $try(400, ['error' => ['message' => "Refused\nfor " . $key . '.']])['error']);
        $f['handler']->useImageTransport(static fn (): array => ['status' => 400, 'body' => str_replace('test-', '\u0074est-', (string) json_encode(['error' => ['message' => 'Refused for ' . $key]]))]);
        $h->assertNotContains($key, $try(400, null)['error'], 'The key spelt in another way of JSON is still the key.');
        $f['handler']->useImageTransport($f['transport']);
        $h->assertContains('no credit left', $try(429, [])['error']);
        $h->assertContains('did not answer in time', $try(0, [])['error']);
        $h->assertContains('wgl images:connect openai', $try(401, [])['error']);
        $h->assertContains('sent no picture', $try(200, ['data' => []])['error']);
        $page = $try(200, null, '<svg onload="alert(1)">');
        $h->assertSame(['failed', 'What came back is not an image, so it was not kept.', null], [$page['state'], $page['error'], $page['upload']]);
        $h->assertContains('not an image', $try(200, null, "\xFF\xD8\xFF\xE0" . str_repeat('picture ', 40))['error'], 'The first bytes of one are not enough.');
        $h->assertCount(0, glob($f['data'] . '/uploads/*/*') ?: []);
    });

    $h->run('words go only to the service the person was told of, and an image that comes too late leaves nothing behind', function (Harness $h) use ($make, $key, $jpeg): void {
        $f = $make($h);
        $made = $f['client']->call('image.make', $f['ana']['auth'] + ['words' => 'A boat', 'shape' => 'wide']);
        $f['handler']->connectImages('google', $key, '', 50);
        $f['box']['asked'] = [];
        $f['handler']->runImage($made['id']);
        $h->assertCount(0, $f['box']['asked']);
        $h->assertContains('another service now', $f['client']->call('image.look', $f['ana']['auth'] + ['image_id' => $made['id']])['error']);

        $late = $f['client']->call('image.make', $f['ana']['auth'] + ['words' => 'A boat', 'shape' => 'wide']);
        $f['handler']->useImageTransport(static function () use ($f, $late, $jpeg): array {
            $f['clock']->advance(241);
            $f['client']->call('image.look', $f['ana']['auth'] + ['image_id' => $late['id']]);

            return ['status' => 200, 'body' => (string) json_encode(['candidates' => [['content' => ['parts' => [['inlineData' => ['data' => base64_encode($jpeg)]]]]]]])];
        });
        $f['handler']->runImage($late['id']);
        $h->assertSame('failed', $f['client']->call('image.look', $f['ana']['auth'] + ['image_id' => $late['id']])['state']);
        $h->assertCount(0, glob($f['data'] . '/uploads/*/*') ?: []);
    });

    $h->run('one at a time for a person, a limit in a day for all, and one that died makes room', function (Harness $h) use ($make): void {
        $f = $make($h, 'openai', 3);
        $ask = static fn (string $who): array => $f['client']->call('image.make', $f[$who]['auth'] + ['words' => 'A boat', 'shape' => 'square']);
        $first = $ask('ana');
        $h->assertThrows(static fn () => $ask('ana'), 'being made for you already');
        $ask('ben');
        $f['clock']->advance(241);
        $h->assertSame('failed', $f['client']->call('image.look', $f['ana']['auth'] + ['image_id' => $first['id']])['state']);
        $f['handler']->runImage($first['id']);
        $h->assertCount(0, $f['box']['asked'], 'What was given up on is not asked for afterwards.');
        $ask('ana');
        $f['clock']->advance(241);
        $h->assertThrows(static fn () => $ask('ana'), 'limit of 3 images in 24 hours');
        $f['clock']->advance(86400);
        $f['ana']['auth'] = $f['app']->sessions()->create($f['ana']['id']);
        $f['ana']['auth'] = ['token' => $f['ana']['auth']['token'], 'csrf' => $f['ana']['auth']['csrf']];
        $h->assertSame('making', $f['client']->call('image.make', $f['ana']['auth'] + ['words' => 'A boat', 'shape' => 'square'])['state']);
    });

    $h->run('words and shape are checked, and the request needs a sign-in and its token', function (Harness $h) use ($make): void {
        $f = $make($h);
        $ana = $f['ana']['auth'];
        $h->assertThrows(static fn () => $f['client']->call('image.make', $ana + ['words' => " \n", 'shape' => 'wide']), 'Describe the image');
        $h->assertThrows(static fn () => $f['client']->call('image.make', $ana + ['words' => str_repeat('a', Maker::MAX_WORDS + 1), 'shape' => 'wide']), 'Describe the image');
        $h->assertThrows(static fn () => $f['client']->call('image.make', $ana + ['words' => 'A boat', 'shape' => '9999x9999']), 'wide, square or tall');
        $h->assertThrows(static fn () => $f['client']->call('image.make', ['token' => $ana['token'], 'csrf' => 'x', 'words' => 'A boat', 'shape' => 'wide']), 'refused');
        $h->assertCount(0, $f['box']['started']);
    });
};
