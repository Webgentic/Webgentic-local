<?php

declare(strict_types=1);

use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Cms\WordPress;
use Webgentic\Local\Tests\Harness;

/**
 * Tests for the deny-list, which decides which paths the agent may read and write.
 *
 * Each case is something that must stay refused, or must stay allowed.
 */

return static function (Harness $h): void {
    $h->run('an allowed content path is writable', function (Harness $h): void {
        $site = $h->tempDir('site');
        @mkdir($site . '/wp-content/themes/active', 0700, true);

        $deny = DenyList::forInstall(new WordPress(), $site, []);

        $h->assertTrue(
            $deny->mayWrite($site . '/wp-content/themes/active/header.php')->allowed,
            'A theme file is the normal case.'
        );
    });

    $h->run('a path outside every content directory is refused', function (Harness $h): void {
        $site = $h->tempDir('site');
        @mkdir($site . '/wp-content/themes', 0700, true);
        @mkdir($site . '/wp-admin', 0700, true);

        $deny = DenyList::forInstall(new WordPress(), $site, []);
        $verdict = $deny->mayWrite($site . '/wp-admin/admin.php');

        $h->assertFalse($verdict->allowed, 'WordPress core is not in the allow-list.');
        $h->assertContains('outside every allowed content directory', $verdict->reason);
    });

    $h->run('a verdict always carries a reason naming the path', function (Harness $h): void {
        $site = $h->tempDir('site');
        $deny = DenyList::forInstall(new WordPress(), $site, []);
        $verdict = $deny->mayWrite($site . '/wp-admin/admin.php');

        // Without a reason the user sees only "something was blocked" and cannot tell why.
        $h->assertNotSame('', $verdict->reason);
        $h->assertContains('admin.php', $verdict->reason);
    });

    $h->run('dot-dot cannot climb out of the allow-list', function (Harness $h): void {
        $site = $h->tempDir('site');
        @mkdir($site . '/wp-content/themes', 0700, true);

        $deny = DenyList::forInstall(new WordPress(), $site, []);

        $h->assertFalse(
            $deny->mayWrite($site . '/wp-content/themes/../../wp-config.php')->allowed,
            'Normalisation must resolve .. before the compare.'
        );
    });

    $h->run('the install own tree is refused even inside an allowed root', function (Harness $h): void {
        $site = $h->tempDir('site');
        $data = $site . '/webgentic-local-data';
        @mkdir($data, 0700, true);

        // PlainPhp allows the whole application root, so only the blocked roots keep the
        // agent out of the install's own data.
        $deny = DenyList::forInstall(new PlainPhp(), $site, [$data]);

        $h->assertTrue($deny->mayWrite($site . '/index.php')->allowed);
        $h->assertFalse(
            $deny->mayWrite($data . '/webgentic.sqlite')->allowed,
            'The database must be unreachable even when the allow-list is the whole site.'
        );
    });

    $h->run('git and credential dotfiles are refused at any depth', function (Harness $h): void {
        $site = $h->tempDir('site');
        $deny = DenyList::forInstall(new PlainPhp(), $site, []);

        foreach (
            [
                '/.git/config',
                '/deep/nested/.git/HEAD',
                '/.ssh/id_rsa',
                '/.env',
                '/sub/.aws/credentials',
                '/.my.cnf',
                '/.claude/.credentials.json',
            ] as $relative
        ) {
            $h->assertFalse(
                $deny->mayWrite($site . $relative)->allowed,
                $relative . ' must be refused.'
            );
        }
    });

    $h->run('reading proc is refused', function (Harness $h): void {
        $site = $h->tempDir('site');
        $deny = DenyList::forInstall(new PlainPhp(), $site, []);

        // /proc/<pid>/environ holds a process's environment, which can include the Claude
        // token. The separate Unix users are the main protection. This second layer also
        // covers /proc/self/environ, which a user split cannot.
        $h->assertFalse($deny->mayRead('/proc/self/environ')->allowed);
        $h->assertFalse($deny->mayRead('/proc/1234/environ')->allowed);
    });

    $h->run('credential file patterns are refused for reading and writing', function (Harness $h): void {
        $site = $h->tempDir('site');
        $deny = DenyList::forInstall(new PlainPhp(), $site, []);

        foreach (
            [
                '/.env', '/.env.production', '/certs/site.pem', '/certs/site.key', '/a/b.p12',
                '/a/b.pfx', '/id_rsa', '/id_rsa.pub', '/id_ed25519', '/id_ecdsa', '/auth.json',
                '/.htpasswd', '/.netrc', '/.git-credentials', '/.npmrc', '/.my.cnf', '/.pgpass',
                '/wp-config.php', '/app/etc/env.php', '/sites/default/settings.php',
                '/sites/default/settings.local.php', '/configuration.php',
                '/webgentic-local-data/webgentic.sqlite', '/WP-CONFIG.PHP',
            ] as $relative
        ) {
            $h->assertFalse($deny->mayRead($site . $relative)->allowed, 'read ' . $relative);
            $h->assertFalse($deny->mayWrite($site . $relative)->allowed, 'write ' . $relative);
        }
    });

    $h->run('server configuration is readable but never writable', function (Harness $h): void {
        $site = $h->tempDir('site');
        $deny = DenyList::forInstall(new PlainPhp(), $site, []);

        foreach (['/.htaccess', '/sub/.user.ini', '/php.ini', '/web.config'] as $relative) {
            $h->assertTrue($deny->mayRead($site . $relative)->allowed, 'read ' . $relative);
            $h->assertFalse($deny->mayWrite($site . $relative)->allowed, 'write ' . $relative);
        }
    });

    $h->run('ordinary files that merely resemble a pattern are allowed', function (Harness $h): void {
        $site = $h->tempDir('site');
        $deny = DenyList::forInstall(new PlainPhp(), $site, []);

        foreach (['/environment.php', '/env.php', '/keys.php', '/monkey.php', '/sites/settings.php', '/app/env.php'] as $relative) {
            $h->assertTrue($deny->mayWrite($site . $relative)->allowed, $relative);
        }
    });

    $h->run('a parent folder name cannot refuse the whole site', function (Harness $h): void {
        $parent = $h->tempDir('webgentic-local-staging');
        @mkdir($parent . '/site', 0700, true);
        $deny = DenyList::forInstall(new PlainPhp(), $parent . '/site', []);

        $h->assertTrue($deny->mayWrite($parent . '/site/index.php')->allowed);
    });

    $h->run('the patterns are published for the sandbox, grouped by what they block', function (Harness $h): void {
        $patterns = DenyList::patterns();

        $h->assertTrue(in_array('.env.*', $patterns['no_read'], true));
        $h->assertTrue(in_array('wp-config.php', $patterns['no_read'], true));
        $h->assertTrue(in_array('.htaccess', $patterns['no_write'], true));
        $h->assertFalse(in_array('.htaccess', $patterns['no_read'], true), '.htaccess stays readable.');
        $h->assertFalse(method_exists(DenyList::class, 'mayRun'), 'The command API is gone: the agent has no shell.');
    });
    $h->run('normalise folds separators and strips dot segments', function (Harness $h): void {
        $h->assertSame(
            DenyList::normalise('/a/b/c'),
            DenyList::normalise('/a/./b/../b/c/'),
            'Both spellings must reduce to the same string.'
        );

        // Paths are compared as strings, so separators must be normalised in one place. If a
        // forward-slash path were compared with backslashed roots, every new file would be
        // refused on Windows.
        $h->assertSame(
            DenyList::normalise('C:/site/wp-content'),
            DenyList::normalise('C:\\site\\wp-content'),
            'Separators must not change the answer.'
        );
    });

    $h->run('a protected-table name is still in the list', function (Harness $h): void {
        // The agent has no SQL tool; DataRules reads this list for SQL in the code a change adds. This
        // test makes removing an entry a deliberate change.
        $listed = [
            'wp_users', 'wp_usermeta', 'wp_wc_orders', 'wp_wc_order_stats',
            'wp_woocommerce_order_items', 'wp_woocommerce_order_itemmeta',
            'wp_wc_customer_lookup', 'wp_wc_order_product_lookup', 'wp_wc_tax_rate_classes',
            'wp_woocommerce_tax_rates', 'wp_woocommerce_shipping_zone_methods',
            'wp_wc_orders_meta', 'wp_wc_order_addresses', 'wp_wc_order_operational_data',
            'wp_woocommerce_payment_tokens', 'wp_woocommerce_payment_tokenmeta',
            'wp_woocommerce_tax_rate_locations', 'wp_woocommerce_shipping_zones',
            'wp_woocommerce_shipping_zone_locations', 'sales_order', 'sales_order_item',
            'sales_order_payment', 'sales_order_grid', 'sales_invoice', 'sales_creditmemo',
            'quote', 'quote_item', 'quote_payment', 'customer_entity', 'customer_address_entity',
            'customer_grid_flat', 'tax_calculation', 'tax_calculation_rate',
            'tax_calculation_rule', 'tax_class', 'salesrule', 'catalogrule',
            'catalog_product_entity_decimal', 'core_config_data', 'admin_user', 'admin_passwords',
            'oauth_token', 'sales_order_address', 'sales_payment_transaction', 'quote_address',
            'authorization_role', 'authorization_rule', 'users_field_data', 'users_data',
            'user__roles', 'commerce_order', 'commerce_order_item', 'commerce_payment',
            'commerce_payment_method',
        ];

        foreach ($listed as $table) {
            $h->assertTrue(
                in_array($table, DenyList::PROTECTED_TABLES, true),
                $table . ' must stay in PROTECTED_TABLES.'
            );
        }
    });
};
