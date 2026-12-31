<?php

declare(strict_types=1);

use Webgentic\Local\Agent\Sandbox;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\SecretScanner;
use Webgentic\Local\Cli\Doctor;
use Webgentic\Local\Cms\PlainPhp;
use Webgentic\Local\Tests\Harness;

/**
 * A plain PHP site keeps its database password wherever it likes. A file that holds one is kept
 * from the AI, whatever it is called.
 */

return static function (Harness $h): void {
    $site = static function (Harness $h): string {
        $site = $h->tempDir('site');

        foreach (
            [
            'config.php' => "<?php\ndefine('DB_PASSWORD', 'Tr0ub4dor');\n",
            'includes/db.php' => "<?php\n\$dbpass = 'hunter22';\n",
            'includes/settings.inc' => "<?php\nreturn ['host' => 'localhost', 'password' => 's3cret!x'];\n",
            'lib/connect.php' => "<?php\n\$link = mysqli_connect('localhost', 'shop', 'pa55word', 'shop');\n",
            'lib/pdo.php' => "<?php\n\$pdo = new PDO('mysql:host=localhost', 'shop', 'pa55word');\n",
            'app.ini' => "[db]\nuser = shop\npassword = hunter22\n",
            'mail.php' => "<?php\n\$key = 'sk_live_" . str_repeat('a1', 12) . "';\n",
            'index.php' => "<?php\necho '<input type=\"password\" name=\"password\">';\n\$password = \$_POST['password'];\n",
            'lang/en.php' => "<?php\nreturn ['password' => 'Password', 'new_password' => 'Choose a new password', 'api_key' => ''];\n",
            'form.php' => "<?php\n\$rules = ['password' => 'required|min:8'];\n\$fields = ['password' => '#password'];\n",
            'map.php' => "<?php\n// mysql://user:password@host\n\$does = ['wp_set_password' => 'users', 'reset_password' => 'users'];\nconst AUTH_KEY = 'key';\n",
            'deep/more.php' => "<?php\n\$config['db']['password'] = 'x1y2z3';\n",
            'mailer.php' => "<?php\ndefine('SMTP_PASS', 'abc-123-def');\n",
            'vendor/x/config.php' => "<?php\ndefine('DB_PASSWORD', 'Tr0ub4dor');\n",
            ] as $path => $code
        ) {
            $h->writeFile($site . '/' . $path, $code);
        }

        return $site;
    };

    $h->run('the files that hold a password or a key are found, and no other', function (Harness $h) use ($site): void {
        $found = SecretScanner::credentialFiles($site($h));
        sort($found['files']);

        $h->assertSame(['app.ini', 'config.php', 'deep/more.php', 'includes/db.php', 'includes/settings.inc', 'lib/connect.php', 'lib/pdo.php', 'mail.php', 'mailer.php'], $found['files']);
        $h->assertFalse($found['complete'], 'vendor was not looked in');
    });

    $h->run('passwords written the less usual ways are found', function (Harness $h): void {
        $site = $h->tempDir('site');
        $holds = [
            'address.php' => "<?php\n\$u = 'redis://default:Tr0ub4dor@cache/0';\n",
            'second.php' => "<?php\n// mysql://user:password@host\n\$u = 'redis://default:Tr0ub4dor@cache/0';\n",
            'compact.json' => '{"db":{"password":"abc 1$(23"}}',
            'settings.xml' => '<?xml version="1.0"?><config><password>hunter22</password></config>',
            'guarded.ini' => ";<?php exit; ?>\npassword = hunter22\n",
            'guarded.php' => ";<?php die(); ?>\ndb_password = hunter22\n",
            'special.ini' => "password = \"Xy\$9%k*2\"\n",
            'plain.yml' => "password: Xy\$9(kq\n",
            'inline.yml' => "db: {user: shop, password: 'hunter22'}\n",
            'root.php' => "<?php\ndefine('MYSQL_ROOT_PASSWORD', 'abc-123');\n",
            'redis.php' => "<?php\n\$redisPassword = 'abc-123';\n",
            'env.php' => "<?php\n\$c = env('DB_PASSWORD', 'hunter22');\n",
            'ternary.php' => "<?php\n\$password = getenv('DB') ?: 'hunter22';\n",
            'coalesce.php' => "<?php\n\$password = \$_ENV['DB_PASSWORD'] ?? 'hunter22';\n",
            'old.php' => "<?php\nmysql_connect('localhost', 'shop', 'pa55word');\n",
            'real.php' => "<?php\nmysqli_real_connect(\$l, 'localhost', 'shop', 'pa55word');\n",
            'method.php' => "<?php\n\$db->real_connect('localhost', 'shop', 'pa55word');\n",
            'joined.php' => "<?php\n\$databasepassword = 'hunter22';\n",
            'mail2.php' => "<?php\n\$mailpassword = 'hunter22';\n",
            'current.php' => "<?php\n\$currentPassword = 'hunter22';\n",
            'words.php' => "<?php\n\$password = 'my_secret';\n",
            'dollar.php' => "<?php\n\$password = '\$uperSecret1';\n",
            'behind.php' => "<?php die(); ?>\npassword = hunter22\n",
            'choice.php' => "<?php\n\$db_pass = \$local ? 'devpass1' : 'Prod123x';\n",
            'named.php' => "<?php\nconnect(user: 'x', password: 'Prod123x');\n",
            'setter.php' => "<?php\n\$mail->setPassword('Real1Pass');\n",
            'compared.php' => "<?php\nif (\$_POST['password'] === 'Tr0ub4dor') { go(); }\n",
            'compared2.php' => "<?php\nif ('Tr0ub4dor' == \$_POST['password']) { go(); }\n",
            'dsn.php' => "<?php\nnew PDO('pgsql:host=h;user=u;password=s3cret');\n",
            'dsn2.php' => "<?php\nnew PDO(\"pgsql:host=db;user=\$u;password=hunter2\");\n",
            'dsn3.php' => "<?php\n\$c = 'Server=db;Database=update;User=shop;Password=secret-9fK2x';\n",
            'dsn5.php' => "<?php\n\$c = 'Server=db;User=shop;Password=R3al\$Key9;';\n",
            'dsn6.php' => "<?php\n\$c = 'Server=db;User=shop;Password=hunter%2x;';\n",
            'dsn7.php' => "<?php\n\$c = 'Server=db;Application Name=Sales and Stock;User=shop;Password=R3alKey9';\n",
            'dsn9.php' => "<?php\n\$c = 'Server=db;User=shop;Password=P@\$\$w0rd';\n",
            'dsn10.php' => "<?php\n\$c = 'Server=db;User=shop;Password=ADMIN\$2026;';\n",
            'dsn11.php' => "<?php\n\$c = 'Server=db;User=shop;Password=abcd(ef;';\n",
            'dsn12.php' => "<?php\n\$c = 'Server=db;Application Name=Select From List;User=shop;Password=abc123';\n",
            'dsn13.txt' => "user=shop and password=hunter2\n",
            'dsn8.php' => "<?php\n\$c = 'Server=db;User=shop;Password=set-9fK2x';\n",
            'dsn4.php' => ";<?php exit; ?>\nServer=db;User=shop;Password=hunter2\n",
            'web.config' => '<c><add name="a" connectionString="Server=db;User Id=u;Pwd=s3cret;"/></c>',
            'app.config' => '<c><add key="SmtpPassword" value="s3cret"/></c>',
            'env.xml' => '<c><connection password="hunter22"/></c>',
            'bracket.ini' => "password = {x9Kd3\n",
            'pg.php' => "<?php\npg_connect('host=localhost user=shop password=abc123');\n",
        ];
        $clean = [
            'placeholders.yml' => "password: \${DB_PASSWORD}\nsecret: '%env(APP_SECRET)%'\n",
            'labels.php' => "<?php\n\$t = ['confirm_password' => 'Confirm', 'set_password' => 'Setzen', 'option_smtp_password' => 'smtp_password'];\n",
            'rules.xml' => '<?xml version="1.0"?><form><password>required</password></form>',
            'query.php' => "<?php\n\$q = 'SELECT 1 FROM u WHERE username = :username AND password = :password';\nfunction f(\$host = null, \$user = null, \$password = null) {}\n\$host = DB_HOST; \$user = DB_USER; \$password = DB_PASS;\n// Server=db;User=shop;Password=*****;\n\$r = 'UPDATE u SET username = other, password = newvalue'; \$s = 'SELECT 1 FROM u WHERE user = me AND password = mine'; // user=x, password=getenv('P')\n// connect(user=None, password=None) or f(user = undefined, password = undefined)\n",
            'compares.php' => "<?php\nif (\$type === 'password' || \$field['password'] === 'required') { go(); }\n",
            'page.php' => "<?php a(); ?>\n<label for=\"password\">Password</label><input type=\"password\" name=\"password\" placeholder=\"Password: 8 letters\">\n",
            'fields.xml' => '<form><field name="password" type="password" label="Password" validate="required"/></form>',
            'empty.php' => "<?php\n\$password = \$_POST['password'] ?? '';\n",
            // A service handed over, a field's description, a note: structures, not values.
            'services.yml' => "services:\n  x:\n    arguments:\n      password: '@password_checker'\n",
            'block.json' => "{\n  \"password\": {\"type\":\"string\"},\n  \"secret\": [\"a\",\"b\"]\n}\n",
            'readme.txt' => "Password: (optional)\n",
            // As WordPress core writes them: words that stand for a password and are not one.
            'keys.php' => "<?php\n\$a = [PHP_URL_PASS => 'pass', 'password' => 'FTP_PASS', 'private_key' => 'FTP_PRIKEY'];\n",
            'masks.php' => "<?php\n\$b = ['password' => '[------]']; \$c = ['password' => 'N/A']; const KEY_API_KEY = 'apiKey';\n",
        ];

        foreach ($holds + $clean as $path => $code) {
            $h->writeFile($site . '/' . $path, $code);
        }

        $found = SecretScanner::credentialFiles($site);
        $expected = array_keys($holds);
        sort($expected);
        sort($found['files']);

        $h->assertSame($expected, $found['files']);
        $h->assertTrue($found['complete']);
    });

    $h->run('a password file is not written either, and Undo can still put it back', function (Harness $h) use ($site): void {
        $root = $site($h);
        $deny = DenyList::forInstall(new PlainPhp(), $root, [])->alsoUnread(['config.php']);

        $h->assertFalse($deny->mayWrite($root . '/config.php')->allowed);
        $h->assertTrue($deny->mayWrite($root . '/index.php')->allowed);
        $h->assertTrue($deny->forUndo()->mayWrite($root . '/config.php')->allowed);
        $h->assertFalse($deny->forUndo()->mayWrite($root . '/.env')->allowed);
    });

    $h->run('a file that changes is read again', function (Harness $h) use ($site): void {
        $root = $site($h);
        SecretScanner::credentialFiles($root);
        $h->writeFile($root . '/index.php', "<?php\n\$db_password = 'now-it-has-one';\n");
        clearstatcache();

        $h->assertTrue(in_array('index.php', SecretScanner::credentialFiles($root)['files'], true));
    });

    $h->run('a file rewritten in the same second, at the same size, is read again', function (Harness $h): void {
        $root = $h->tempDir('site');

        foreach (["<?php\n\$password = \$_POST['p'];\n" => 0, "<?php\n\$password = 'hunter-22-ab';\n" => 1] as $code => $holds) {
            $h->writeFile($root . '/a.php', str_pad($code, 40));
            $h->assertSame($holds, count(SecretScanner::credentialFiles($root)['files']));
        }
    });

    $h->run('the AI is refused them by the permission rules and by the guard', function (Harness $h) use ($site): void {
        $root = $site($h);
        $deny = DenyList::forInstall(new PlainPhp(), $root, []);
        $h->assertTrue($deny->mayRead($root . '/config.php')->allowed, 'the name alone says nothing');
        $h->assertFalse($deny->alsoUnread(['config.php'])->mayRead($root . '/config.php')->allowed);
        $h->assertFalse($deny->alsoUnread(['config.php'])->mayReadOverMcp($root . '/config.php')->allowed);
        $h->assertTrue($deny->alsoUnread(['config.php'])->mayRead($root . '/lang/en.php')->allowed);

        $sandbox = new Sandbox(Sandbox::PHASE_PLAN, $root, null, [], [$root], ['/config.php']);
        $settings = (string) json_encode($sandbox->settings('r.json'), JSON_UNESCAPED_SLASHES);
        $h->assertContains(ltrim(str_replace('\\', '/', $root), '/') . '/config.php)', $settings);
        $h->assertNotContains('**/config.php', $settings);

        $files = $sandbox->writeFiles($h->tempDir('turn') . '/t');
        $ask = static function (string $path) use ($files, $root): int {
            $call = json_encode(['tool_name' => 'Read', 'tool_input' => ['file_path' => $root . '/' . $path], 'cwd' => $root]);
            $run = proc_open([PHP_BINARY, Sandbox::guardPath(), '--rules', $files['rules']], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
            fwrite($pipes[0], $call . "\n");
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);

            return proc_close($run);
        };

        $h->assertSame(2, $ask('config.php'));
        $h->assertSame(0, $ask('lang/en.php'));
    });

    $h->run('the service keeps them from a turn and from an AI app, and wgl doctor names them', function (Harness $h): void {
        $made = $h->makeApp();
        $h->writeFile($made['site'] . '/config.php', "<?php\ndefine('DB_PASSWORD', 'Tr0ub4dor');\n");
        $handler = $made['app']->handler();
        $ask = static fn (string $method): mixed => (new ReflectionMethod($handler, $method))->invoke($handler);

        $h->assertTrue(in_array('/config.php', $ask('noRead'), true));
        $h->assertFalse($ask('denyList')->mayReadOverMcp($made['site'] . '/config.php')->allowed);

        $said = Doctor::checkCredentialFiles($made['site']);
        $h->assertContains('config.php', $said['detail']);
    });
};
