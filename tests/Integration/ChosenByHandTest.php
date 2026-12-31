<?php

declare(strict_types=1);

/*
 * A draft that holds a product's category or picture chosen by hand is never given to the AI, as
 * a plan or as a working copy.
 */

use Webgentic\Local\Tests\FeatureFixture as F;
use Webgentic\Local\Tests\Harness;

require_once dirname(__DIR__) . '/FeatureFixture.php';

return static function (Harness $h): void {
    $h->run('SHOP DRAFT: the AI cannot name a category or a picture in a plan, nor go on from a draft that holds one', function (Harness $h): void {
        $f = F::make($h);
        $handler = $f['handler'];
        $plan = new ReflectionMethod($handler, 'planPages');
        $guard = new ReflectionMethod($handler, 'refuseChosenByHand');

        foreach (['category' => 'A category', 'picture' => 'picture'] as $field => $said) {
            $ref = 'wordpress:product/58/' . $field;
            $h->assertSame([[$ref], [], []], $plan->invoke($handler, [$ref], true), 'Not page content the AI is given.');
            $id = F::waiting($f, $f['owner'], [F::CSS => "h1 { color: red; }\n"]);
            $h->assertSame('', F::refusalOf(static fn () => $guard->invoke($handler, $id)), 'An ordinary draft goes on.');
            $f['db']->execute(
                'INSERT INTO change_content (change_id, cms, ref, path, label, before_value, after_value, before_sha, after_sha) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, 'wordpress', 'product/58/' . $field, 'wordpress:product/58/' . $field, 'A product', '15', '17', hash('sha256', '15'), hash('sha256', '17')]
            );
            $h->assertContains($said, F::refusalOf(static fn () => $guard->invoke($handler, $id)));
        }
    });
};
