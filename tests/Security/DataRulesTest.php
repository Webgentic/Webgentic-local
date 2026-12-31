<?php

declare(strict_types=1);

use Webgentic\Local\Change\DataRules;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\Differ;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Change\SyntaxCheck;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Tests\Harness;

/**
 * Code a change adds that writes a shop's records when it runs: what stops Publish, what is a
 * caution, and the everyday code that only reads and must pass.
 */

return static function (Harness $h): void {
    /** What a new PHP file is told: the status of each row, and its words. */
    $rows = static function (Harness $h, string $code, ?string $before = null, string $path = 'mu.php'): array {
        $site = $h->tempDir('site');
        $stageDir = $h->tempDir('stage');

        if ($before !== null) {
            $h->writeFile($site . '/' . $path, "<?php\n" . $before);
        }

        $h->writeFile($stageDir . '/' . $path, "<?php\n" . $code);
        $stage = new Stage($stageDir, $site, DenyList::forInstall(new PlainPhp(), $site, []));

        return DataRules::check($stage, (new Differ())->compare($stage));
    };
    $statuses = static fn (array $found): array => array_values(array_unique(array_column($found, 'status')));

    $stopped = [
        'SQL on the users table with the prefix property' => '$wpdb->query("UPDATE {$wpdb->prefix}users SET user_pass = \'x\' WHERE ID = 1");',
        'SQL on the users table by property' => '$wpdb->query("DELETE FROM $wpdb->users WHERE ID = " . (int) $id);',
        'SQL with the prefix joined on' => '$wpdb->query(\'UPDATE \' . $wpdb->prefix . \'wc_orders SET status = "wc-completed"\');',
        'SQL with another prefix, by PDO' => '$pdo->exec("INSERT INTO shop7_sales_order (state) VALUES (\'complete\')");',
        'SQL built with sprintf' => '$wpdb->query(sprintf(\'UPDATE %s SET meta_value = 1\', $wpdb->usermeta));',
        'the $wpdb helper on a table kept in a variable' => '$table = $wpdb->prefix . \'woocommerce_tax_rates\'; $wpdb->update($table, [\'tax_rate\' => 0], [\'tax_rate_id\' => 1]);',
        'the $wpdb helper on wp_options payment settings' => '$wpdb->update("wp_users", [\'user_email\' => $e], [\'ID\' => 1]);',
        'a new order' => '$order = wc_create_order(); $order->save();',
        'an order marked paid' => 'add_action(\'init\', function () { wc_get_order(12)->update_status(\'completed\'); });',
        'an order saved after it was read' => '$order = wc_get_order($id); $order->set_total(0); $order->save();',
        'a refund' => 'wc_create_refund([\'order_id\' => 12, \'amount\' => 5]);',
        'a new administrator role' => '$user = new WP_User(3); $user->set_role(\'administrator\');',
        'a user deleted by name of a callback' => 'array_map(\'wp_delete_user\', $ids);',
        'a customer changed' => '$customer = new WC_Customer(4); $customer->set_billing_email($to); $customer->save();',
        'payment settings' => 'update_option(\'woocommerce_bacs_settings\', [\'enabled\' => \'yes\']);',
        'a gateway option built from a name' => 'update_option("woocommerce_{$gateway}_settings", $settings);',
        'tax turned off' => 'update_option(\'woocommerce_calc_taxes\', \'no\');',
        'a delivery address on an order' => 'update_post_meta($id, \'_shipping_address_1\', \'1 Elsewhere\');',
        'a Magento payment setting' => '$this->configWriter->save(\'payment/checkmo/active\', 1);',
        'a Magento order saved by its repository' => '$order = $this->orderRepository->get($id); $order->setState(\'complete\'); $this->orderRepository->save($order);',
        'a Drupal user given a role' => '$account = \\Drupal\\user\\Entity\\User::load(5); $account->addRole(\'administrator\'); $account->save();',
        'a Drupal order table' => '\\Drupal::database()->update(\'commerce_order\')->fields([\'state\' => \'completed\'])->execute();',
        'an order kept as a post, by SQL' => '$wpdb->query("UPDATE {$wpdb->posts} SET post_status = \'wc-completed\' WHERE post_type = \'shop_order\'");',
        'an order kept as a post, by wp_update_post' => 'wp_update_post([\'ID\' => $id, \'post_status\' => \'wc-refunded\']);',
        'payment settings by the $wpdb helper on options' => '$wpdb->update($wpdb->options, [\'option_value\' => $v], [\'option_name\' => \'woocommerce_bacs_settings\']);',
        'an order or nothing' => '$o = wc_get_order($id) ?: null; $o->payment_complete();',
        'an order kept by ??=' => '$o = wc_get_order($id); $o ??= null; $o->payment_complete();',
        'a table kept by ??=' => '$table = "wp_users"; $table ??= "wp_log"; $wpdb->update($table, ["a" => 1], ["b" => 2]);',
        'a callback kept by ??=' => '$f = "wp_delete_user"; $f ??= "intval"; $f($id);',
        'a callback chosen while it runs' => 'array_map($remove ? \'wp_delete_user\' : \'intval\', $ids);',
        'a callback put in its own variable' => '$f = "wp_delete_user"; $f = $f($id);',
        'an order put in its own variable' => '$x = wc_get_order(1); $x = $x->update_status("completed") ? "ok" : "no";',
        'an order or null, by its type' => 'function f(WC_Order|null $o) { $o->update_status("completed"); }',
        'an order by reference, by its type' => 'function f(WC_Order &$o) { $o->update_status("completed"); }',
        'the users table through call_user_func' => 'call_user_func([$wpdb, "delete"], "wp_users", ["ID" => 1]);',
        'the users table through call_user_func_array' => 'call_user_func_array([$wpdb, "query"], ["UPDATE wp_users SET user_login = 1"]);',
        'who may register, through call_user_func' => 'call_user_func("update_option", "default_role", "administrator");',
        'a runner run by a runner' => 'call_user_func("call_user_func", "wp_delete_user", $id);',
        'a class named in a list' => 'call_user_func([WP_User::class, "add_role"], "administrator");',
        'tax through a prefix in a variable' => '$wpdb->update($prefix . "options", ["option_value" => "no"], ["option_name" => "woocommerce_calc_taxes"]);',
        'an order after a computed variable name' => 'function f() { $o = wc_get_order(1); ${"x"} = 2; $o->update_status("completed"); }',
        'a gateway turned on by its own method' => '$gateway->update_option(\'enabled\', \'yes\');',
        'a Drupal role added to a loaded user' => 'user_load(1)->addRole(\'administrator\');',
        'a role set on a user made in brackets' => '(new WP_User(3))->set_role(\'administrator\');',
        'an order made in brackets' => '(new WC_Order(12))->update_status(\'completed\');',
        'an order taken from a list' => '$orders[0]->update_status(\'completed\');',
        'a method written in braces' => '$order = wc_get_order(1); $order->{\'update_status\'}(\'completed\');',
        'a nullsafe call' => '$order = wc_get_order(1); $order?->update_status(\'completed\');',
        'a callback inside another call' => '$n = count(array_map(\'wp_delete_user\', $ids));',
        'a callback after a condition' => 'if (is_array($ids)) array_map(\'wp_delete_user\', $ids);',
        'a function called by its written name' => '(\'wp_delete_user\')($id);',
        'a function called by a kept name' => '$f = \'wc_create_refund\'; $f($args);',
        'a method handed over with its object' => 'call_user_func([$order, \'update_status\'], \'completed\');',
        'a quoted database and table' => '$wpdb->query("UPDATE `shop`.`wp_users` SET user_email = \'x\'");',
        'what follows a binary string' => '$a = b"x$y"; wp_delete_user(1);',
        'an order after another function\'s product' => 'function a() { $order = wc_get_product(1); } function b($order) { $order->update_status(\'completed\'); }',
        'an order handed to a catalogue repository' => '$order = wc_get_order($id); $this->catalogRepository->delete($order);',
        'tax by the $wpdb helper on options' => '$wpdb->update($wpdb->options, [\'option_value\' => \'no\'], [\'option_name\' => \'woocommerce_calc_taxes\']);',
        'tax by SQL on options' => '$wpdb->query("UPDATE {$wpdb->options} SET option_value = \'no\' WHERE option_name = \'woocommerce_calc_taxes\'");',
        'an order post type in capitals' => '$wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_type = \'SHOP_ORDER\'");',
        'roles by an option name with the prefix in it' => '$wpdb->update($wpdb->options, [\'option_value\' => $v], [\'option_name\' => "{$wpdb->prefix}user_roles"]);',
        'a callback given by its argument name' => 'array_map(callback: \'wp_delete_user\', array: $ids);',
        'an order handed to a catalogue resource' => '$order = wc_get_order($id); $this->catalogResource->save($order);',
        'a database named with a hyphen' => '$wpdb->query("UPDATE `my-shop`.`wp_users` SET user_email = \'x\'");',
        'orders passed through a list function' => 'foreach (array_filter(wc_get_orders()) as $one) { $one->update_status(\'completed\'); }',
        'the first of a list of orders' => '$one = reset($orders); $one->update_status(\'completed\');',
        'an order passed through a filter' => '$o = apply_filters(\'my_order\', wc_get_order($id)); $o->payment_complete();',
        'an order assigned inside a condition' => 'if ($o = wc_get_order($id)) { $o->update_status(\'completed\'); }',
        'an order from either side of a choice' => '$o = $id ? wc_get_order($id) : null; $o->update_status(\'completed\');',
        'a new administrator inside a hook' => 'add_action(\'init\', function () { wp_insert_user($data); });',
    ];

    foreach ($stopped as $name => $code) {
        $h->run('stops Publish: ' . $name, function (Harness $h) use ($rows, $statuses, $code): void {
            $found = $rows($h, $code);

            $h->assertTrue(in_array(SyntaxCheck::FAILED, $statuses($found), true), json_encode($found));
            $h->assertContains('never', implode(' ', array_column($found, 'message')));
        });
    }

    $cautioned = [
        'a price' => ['$product = wc_get_product(7); $product->set_regular_price(\'1\'); $product->save();', 'prices'],
        'a price field' => ['update_post_meta($id, \'_price\', \'1\');', 'prices'],
        'stock' => ['wc_update_product_stock($id, 0);', 'stock'],
        'a coupon' => ['$coupon = new WC_Coupon(); $coupon->set_amount(100); $coupon->save();', 'coupons'],
        'a setting' => ['update_option(\'blogname\', \'New\');', 'settings'],
        'an ordinary field' => ['update_post_meta($post->ID, \'subtitle\', \'Hello\');', 'database'],
        'another table' => ['$wpdb->query("DELETE FROM {$wpdb->prefix}bookings WHERE id = 3");', 'database'],
        'a function chosen while it runs, beside orders' => ['$order = wc_get_order($id); call_user_func($work, $order);', 'cannot tell'],
        'eval beside customer data' => ['eval($customer_code);', 'cannot tell'],
        'a Magento price table' => ['$connection->update(\'catalog_product_entity_decimal\', [\'value\' => 1]);', 'prices'],
        'a Magento sales rule' => ['$connection->insert($this->resource->getTableName(\'salesrule\'), $row);', 'coupons'],
        'catalogue price rules by SQL' => ['$wpdb->query("DELETE FROM catalogrule WHERE rule_id = 1");', 'coupons'],
        'a method chosen in braces, beside orders' => ['$order = wc_get_order($id); $order->{$method}();', 'cannot tell'],
        'a string too long to read, beside the database' => ['$s = "' . str_repeat('a', 500) . '";' . str_repeat(' $s = $s . $s;', 40) . ' $wpdb->query($s);', 'cannot tell'],
    ];

    foreach ($cautioned as $name => [$code, $word]) {
        $h->run('cautions, and does not stop: ' . $name, function (Harness $h) use ($rows, $statuses, $code, $word): void {
            $found = $rows($h, $code);

            $h->assertSame([SyntaxCheck::CAUTION], $statuses($found), json_encode($found));
            $h->assertContains($word, implode(' ', array_column($found, 'message')));
        });
    }

    $h->run('the price caution says what Undo does not put back', function (Harness $h) use ($rows): void {
        $h->assertSame(
            'This code changes prices by itself when it runs. Undo removes the code but does not put the old prices back.',
            $rows($h, 'update_post_meta($id, \'_sale_price\', \'1\');')[0]['message'] ?? ''
        );
    });

    $harmless = [
        'a price shown in a template' => '$product = wc_get_product(get_the_ID()); echo \'<p class="price">\' . wp_kses_post($product->get_price_html()) . \'</p>\';',
        'a query that only reads' => '$rows = $wpdb->get_results($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE user_registered > %s", $since)); $n = $wpdb->get_var("SELECT COUNT(*) FROM wp_wc_orders");',
        'the add to cart button\'s words' => 'add_filter(\'woocommerce_product_single_add_to_cart_text\', function () { return __(\'Add to basket\', \'shop\'); });',
        'an order read and printed' => '$order = wc_get_order($order_id); foreach ($order->get_items() as $item) { echo esc_html($item->get_name()); } echo esc_html($order->get_billing_first_name()), $order->get_formatted_order_total();',
        'names in comments and ordinary words' => "// wc_create_order(); UPDATE wp_users SET a = 1\n/* wp_delete_user(1) */\necho 'Update your order details', 'Delete from basket', 'Call wc_create_order to add one', __('Insert into your account');",
        'the signed-in user\'s name and saved settings read' => '$user = wp_get_current_user(); echo esc_html($user->display_name); $on = get_option(\'woocommerce_calc_taxes\'); $meta = get_user_meta($user->ID, \'nickname\', true);',
        'a function kept in a variable, beside a price' => '$show = static fn ($product) => $product->get_price_html(); echo $show(wc_get_product(1));',
        'a cache and a file of our own cleared' => '$this->cache->delete($customerId); $wp_filesystem->delete($user_file); $customerSession->save();',
        'a Magento order collection sorted' => '$orders = $this->orderCollectionFactory->create(); $orders->setOrder(\'created_at\', \'DESC\')->setPageSize(5); $sortOrder->setDirection(\'ASC\');',
        'hooks that share a function\'s name' => 'add_action(\'add_user_to_blog\', \'my_logger\'); add_action(\'register_new_user\', \'my_cb\'); add_filter(\'update_user_meta\', \'my_filter\', 10, 5); do_action(\'wp_delete_user\', $id); if (x()) add_action(\'delete_user_meta\', [$this, \'note\']);',
        'a plugin\'s own save and delete put on hooks' => 'add_action(\'save_post\', [$this, \'save\']); add_action(\'wp_ajax_x\', array(__CLASS__, \'delete\')); add_filter(\'y\', \'Shop_Box::save\');',
        'a list that names a user, saved somewhere of its own' => '$args = array($user->ID => \'x\'); $this->thing->save_settings($args); $args->delete();',
        'arrays and conditions around reads' => '$o = wc_get_order($id); $all = array_map(\'intval\', [$o->get_id()]); if (!empty($o->get_items())) { echo count($all); }',
    ];

    foreach ($harmless as $name => $code) {
        $h->run('passes: ' . $name, function (Harness $h) use ($rows, $code): void {
            $h->assertSame([], $rows($h, $code));
        });
    }

    $h->run('code that was there before stops nothing, and what is added to it does', function (Harness $h) use ($rows, $statuses): void {
        $old = "function pay(\$id) { \$order = wc_get_order(\$id); \$order->update_status('completed'); }\n";

        $h->assertSame([], $rows($h, $old . "echo 'Thank you';\n", $old));
        $h->assertSame([], $rows($h, "if (true) {\n    " . $old . "}\n", $old));
        $h->assertSame([SyntaxCheck::FAILED], $statuses($rows($h, $old . $old, $old)));
        $h->assertSame([SyntaxCheck::FAILED], $statuses($rows($h, str_replace('completed', 'refunded', $old), $old)));
    });

    $h->run('thousands of long texts do not run the reader out of memory', function (Harness $h) use ($rows): void {
        $code = '$s = "' . str_repeat('a', 60000) . '";';

        for ($i = 0; $i < 3000; $i++) {
            $code .= " \$v{$i} = \$s . 'x';";
        }

        $h->assertSame([], $rows($h, $code));
    });

    $h->run('calls nested thousands deep are read without running out of memory', function (Harness $h) use ($rows, $statuses): void {
        $code = str_repeat('a(', 20000) . 'wp_delete_user(1)' . str_repeat(')', 20000) . ';';

        $h->assertSame([SyntaxCheck::FAILED], $statuses($rows($h, $code)));
    });

    $h->run('a maker given an order is not an order', function (Harness $h) use ($rows, $statuses): void {
        $found = $rows($h, '$order = wc_get_order($id); $pdf = generate_pdf($order); $pdf->save($path);');

        $h->assertNotContains(SyntaxCheck::FAILED, implode(' ', $statuses($found)));
    });

    $h->run('only PHP is read, under any name PHP runs', function (Harness $h) use ($rows): void {
        $h->assertSame([], $rows($h, 'wp_delete_user(1);', null, 'notes.txt'));
        $h->assertTrue($rows($h, 'user_delete(5);', null, 'custom.module') !== []);
    });
};
