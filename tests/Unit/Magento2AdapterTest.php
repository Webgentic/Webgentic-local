<?php

declare(strict_types=1);

use Webgentic\Local\Cms\Magento2;
use Webgentic\Local\Tests\Harness;

/**
 * The Magento adapter's write allow-list. Magento's own modules are never offered as content,
 * including in a store installed from Magento's source repository, where they sit in
 * app/code/Magento beside the store's own modules.
 */

return static function (Harness $h): void {
    $store = static function (Harness $h, bool $sourceCheckout): string {
        $root = $h->tempDir('magento');
        $h->writeFile($root . '/bin/magento', "<?php\n");
        $h->writeFile($root . '/pub/index.php', "<?php\n");
        $h->writeFile($root . '/app/code/Acme/Widget/registration.php', "<?php\n");

        if ($sourceCheckout) {
            $h->writeFile($root . '/app/code/Magento/Catalog/registration.php', "<?php\n");
        }

        return $root;
    };

    $h->run('a composer install offers app/code as a whole', function (Harness $h) use ($store): void {
        $root = $store($h, false);
        $adapter = new Magento2();

        $h->assertSame($root, $adapter->appRoot($root . '/pub'));
        $h->assertTrue(in_array('app/code', $adapter->contentPaths(), true));
    });

    $h->run('a source checkout never offers Magento\'s own modules', function (Harness $h) use ($store): void {
        $root = $store($h, true);
        $adapter = new Magento2();
        $adapter->appRoot($root . '/pub');
        $paths = $adapter->contentPaths();

        $h->assertFalse(in_array('app/code', $paths, true), 'app/code as a whole would include app/code/Magento.');
        $h->assertFalse(in_array('app/code/Magento', $paths, true));
        $h->assertTrue(in_array('app/code/Acme', $paths, true), 'The store\'s own vendor folder stays writable.');
        $h->assertTrue(in_array('app/design', $paths, true));
    });
};
