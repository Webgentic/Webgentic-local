<?php

declare(strict_types=1);

use Webgentic\Local\Cli\Installer;
use Webgentic\Local\Cli\NginxSite;
use Webgentic\Local\Tests\Harness;

/** Finding a website in nginx's own configuration, and adding and taking out Webgentic's lines. */

return static function (Harness $h): void {
    $conf = <<<'N'
        # server { not this one }
        server {
            listen 80;
            listen [::]:80;
            server_name www.example.com example.com;
            return 301 https://$host$request_uri;
        }

        server {
            listen 443 ssl;
            listen [::]:443 ssl;
            http2 on;
            server_name www.example.com
                        example.com *.shop.example.com;
            root /home/site/public_html; # "the site" {
            add_header X-Test "a; b { c";
            location / {
                root /elsewhere;
                try_files $uri $uri/ /index.php?$args;
            }
            location ~ \.php$ { include snippets/fastcgi-php.conf; fastcgi_pass unix:/run/php/x.sock; }
        }
        server { listen 127.0.0.1:8080; root /one-line; }

        N;
    $dump = "nginx: the configuration file /etc/nginx/nginx.conf syntax is ok\n"
        . "# configuration file /etc/nginx/nginx.conf:\nevents { }\nhttp {\n    server {\n        listen 10.0.0.5:443 ssl;\n        server_name other.example.com;\n    }\n    include /etc/nginx/sites-enabled/*;\n}\n"
        . "# configuration file /etc/nginx/sites-enabled/site.conf:\n" . $conf;

    $h->run('every server block of every file, once for each port', function (Harness $h) use ($dump): void {
        $h->assertSame(
            [
                ['other.example.com', '10.0.0.5', 443, '/etc/nginx/nginx.conf', 3],
                ['www.example.com', '*', 80, '/etc/nginx/sites-enabled/site.conf', 2],
                ['www.example.com', '*', 443, '/etc/nginx/sites-enabled/site.conf', 9],
                ['_', '127.0.0.1', 8080, '/etc/nginx/sites-enabled/site.conf', 23],
            ],
            array_map(static fn (array $s): array => [$s['host'], $s['address'], $s['port'], $s['file'], $s['line']], NginxSite::fromDump($dump))
        );
    });

    $h->run('a mail or stream server is not a website, and changes nothing about one', function (Harness $h): void {
        $dump = "# configuration file /etc/nginx/nginx.conf:\nstream { server { listen 5432; server_name db; } }\nhttp { server { listen 443 ssl; server_name a.example.com; root /a; } }\nmail { server { listen 25; server_name m; } }\n";
        $h->assertSame([['a.example.com', 443]], array_map(static fn (array $v): array => [$v['host'], $v['port']], NginxSite::fromDump($dump)));
    });

    $h->run('the block, its names and its own root', function (Harness $h) use ($conf): void {
        $block = NginxSite::block($conf, 9);
        $h->assertSame(22, $block['end']);
        $h->assertSame('/home/site/public_html', NginxSite::documentRoot($block['text']));
        $h->assertSame(null, NginxSite::problem($block['text']));

        foreach (['www.example.com' => true, 'EXAMPLE.com' => true, 'a.shop.example.com' => true, 'shop.example.com' => false, 'ample.com' => false] as $name => $is) {
            $h->assertSame($is, NginxSite::answers('www.example.com', $block['text'], $name), $name);
        }

        $h->assertSame(null, NginxSite::block($conf, 23), 'A block on one line is left to a person.');
        $h->assertSame(null, NginxSite::block($conf, 10));
        $h->assertContains('root folder', (string) NginxSite::problem(NginxSite::block($conf, 2)['text']));
        $h->assertContains('already has a location', (string) NginxSite::problem("server {\n root /a;\n location ^~ /webgentic/ { }\n}"));
    });

    $h->run('the lines go in first, once, and come out byte for byte', function (Harness $h) use ($conf): void {
        $files = ['/etc/webgentic-local/generated/nginx-path.conf'];

        foreach ([$conf, str_replace("\n", "\r\n", $conf)] as $text) {
            $new = (string) NginxSite::with($text, 9, $files);
            $rows = array_map('trim', explode("\n", $new));
            $h->assertSame('server {', $rows[8]);
            $h->assertContains('BEGIN Webgentic Local', $rows[9]);
            $h->assertSame('include /etc/webgentic-local/generated/nginx-path.conf;', $rows[10]);
            $h->assertSame($text, NginxSite::without($new, $files));
            $h->assertContains('already has Webgentic lines', (string) NginxSite::problem(NginxSite::block($new, 9)['text']));
            $h->assertSame(null, NginxSite::without(str_replace('nginx-path.conf;', 'nginx-path.conf; allow all;', $new), $files), 'Changed by hand: a person looks.');
        }
    });

    $h->run('the include holds the deny rules first, and the interface in its own pool', function (Harness $h): void {
        $made = Installer::nginxPath(dirname(__DIR__, 2), '/webgentic', '/run/php/wgl-web.sock');
        $h->assertNotContains('{{', $made);
        $h->assertTrue(strpos($made, 'git|svn') !== false && strpos($made, 'git|svn') < strpos($made, 'location ^~ /webgentic/assets/'));
        $h->assertContains('fastcgi_pass unix:/run/php/wgl-web.sock;', $made);
        $h->assertSame(substr_count($made, '{'), substr_count($made, '}'));
        $refused = '';

        try {
            Installer::nginxPath(dirname(__DIR__, 2), '/a b;', '/x');
        } catch (InvalidArgumentException $e) {
            $refused = $e->getMessage();
        }

        $h->assertNotSame('', $refused);
    });
};
