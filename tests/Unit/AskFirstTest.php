<?php

declare(strict_types=1);

use Webgentic\Local\Seo\AskFirst;
use Webgentic\Local\Tests\Harness;

/**
 * What no draft may do without the person's yes to exactly that (Seo\AskFirst). Asking too little
 * takes a page out of search. Asking too much teaches people to tick without reading, so every
 * case that must ask stands beside the everyday ones that must not.
 */

return static function (Harness $h): void {
    $file = static fn (string $path, ?string $before, ?string $after): array => ['path' => $path, 'before' => $before, 'after' => $after];
    $ask = static fn (array $files, array $content = [], bool $ai = true, array $site = []): array => AskFirst::of($files, $content, $ai, static fn (): array => $site);
    $kinds = static fn (array $rows): array => array_values(array_unique(array_map(static fn (array $row): string => substr($row['kind'], strlen(AskFirst::PREFIX)), $rows)));
    $one = static fn (string $path, ?string $before, ?string $after): array => $kinds($ask([$file($path, $before, $after)]));

    $h->run('ASK FIRST: robots.txt beyond a sitemap line is asked, and names the crawlers it is about', function (Harness $h) use ($one, $ask, $file): void {
        $txt = "User-agent: *\nDisallow: /cart/\n";
        $h->assertSame([], $one('robots.txt', $txt, $txt . "\nSitemap: https://acme.test/sitemap.xml\n"), 'A sitemap line is what the skill lets through.');
        $h->assertSame([], $one('robots.txt', $txt, "# Our crawlers\r\nUser-agent:*\r\nDisallow:   /cart/   # the basket\r\n"), 'The same rules, written another way.');
        $h->assertSame(['robots', 'training'], $one('robots.txt', $txt, "User-agent: *\nDisallow: /\n"));
        $h->assertSame(['robots', 'training'], $one('pub/robots.txt', $txt, $txt . "\nUser-agent: GPTBot\nDisallow: /\n"));
        $h->assertSame(['robots'], $one('robots.txt', $txt, $txt . "\nUser-agent: OAI-SearchBot\nDisallow: /\n"));
        $h->assertSame(['robots', 'training'], $one('robots.txt', $txt, null), 'Taken away whole.');
        $h->assertSame(['robots'], $one('robots.txt', null, "User-agent: OAI-SearchBot\nAllow: /\n"));
        $h->assertSame(['robots'], $one('robots.txt', null, ''), 'A file takes the place of the one a CMS makes, whatever it says.');
        $h->assertSame(['robots'], $one('robots.txt', null, "Sitemap: https://acme.test/s.xml\n"));
        $h->assertSame(['robots'], $one('robots.txt', '', null));
        $h->assertSame(['robots'], $one('robots.txt', $txt . "Sitemap: https://acme.test/a.xml\n", $txt . "Sitemap: https://acme.test/b.xml\n"), 'A sitemap that goes.');
        $h->assertSame(['robots', 'training'], $one('robots.txt', $txt, "\xFF\xFE" . mb_convert_encoding("User-agent: *\nDisallow: /\n", 'UTF-16LE', 'UTF-8')));

        foreach (['robots.txt.liquid', 'templates/robots.txt.twig', 'robots.php', 'app/robots.ts', 'app/robots.txt/route.ts'] as $made) {
            $h->assertSame(['robots', 'training'], $one($made, "a\n", "a\nUser-agent: GPTBot\nDisallow: /\n"), $made);
        }
        $said = $ask([$file('robots.txt', $txt, $txt . "\nUser-agent: GPTBot\nDisallow: /\n")]);
        $h->assertContains('Adds: User-agent: GPTBot', $said[0]['message']);
        $h->assertContains('For GPTBot.', $said[1]['message']);
        $h->assertSame(['path' => 'robots.txt', 'kind' => 'ask-robots', 'status' => 'caution', 'line' => null], array_diff_key($said[0], ['message' => 1]));
    });

    $h->run('ASK FIRST: who may list a page: in a tag, a header, a CMS hook, a setting and the lines a page begins with', function (Harness $h) use ($one): void {
        $page = "<html><head>\n<title>Hello</title>\n%s\n</head><body><p>Words</p></body></html>\n";

        foreach (['<meta name="robots" content="noindex">', "<meta content='noindex, nofollow' name='robots' />", "<META\n  NAME=robots\n  CONTENT=none>", '<meta name="googlebot" content="noindex">'] as $tag) {
            $h->assertSame(['noindex'], $one('page.php', sprintf($page, ''), sprintf($page, $tag)), $tag);
            $h->assertSame(['noindex'], $one('page.php', sprintf($page, $tag), sprintf($page, '')), 'Taking it out is asked too: it may be meant.');
        }

        foreach (
            [
            "header('X-Robots-Tag: noindex');", "add_filter('wp_robots', 'wp_robots_no_robots');", "update_option('blog_public', 0);",
            "add_filter('wp_robots', function (\$r) { \$r['index'] = false; return \$r; });", '$robots = $secret ? "noindex" : "index";',
            ] as $code
        ) {
            $h->assertSame(['noindex'], $one('functions.php', "<?php\n", "<?php\n" . $code . "\n"), $code);
        }

        $h->assertSame(['noindex'], $one('content/about.md', "title: About\n", "title: About\nrobots: noindex\n"));
        $h->assertSame(['noindex'], $one('config.yaml', "a: 1\n", "a: 1\nnoindex: true\n"));
    });

    $h->run('ASK FIRST: a line that stays while what decides it changes is asked', function (Harness $h) use ($one): void {
        $if = "<?php if (is_page('%s')): ?>\n  <meta name=\"robots\" content=\"noindex\">\n<?php endif; ?>\n<h1>Hi</h1>\n";
        $h->assertSame(['noindex'], $one('header.php', sprintf($if, 'thanks'), sprintf($if, 'prices')));
        $hook = "<?php\nadd_filter('wp_robots', 'mine');\n\n\nfunction mine(\$r)\n{\n    \$r['index'] = %s;\n    return \$r;\n}\n";
        $h->assertSame(['noindex'], $one('functions.php', sprintf($hook, 'true'), sprintf($hook, 'false')), 'The function a hook names.');
        $twig = "{%% if %s %%}\n<link rel=\"canonical\" href=\"{{ url }}\">\n{%% endif %%}\n";
        $h->assertSame(['canonical'], $one('base.html.twig', sprintf($twig, 'main'), sprintf($twig, 'other')));
    });

    $h->run('ASK FIRST: a line stands under the conditions that are open there, however far above, and under no other', function (Harness $h) use ($one): void {
        $tag = '<meta name="robots" content="noindex">';
        $h->assertSame(['noindex'], $one('a.php', "<?php if (\$a): ?>$tag<?php endif; ?>", "<?php if (\$b): ?>$tag<?php endif; ?>"), 'All in one line.');
        $far = "<?php if (is_page('%s')): ?>\n" . str_repeat("<link rel=\"preload\" href=\"/a.css\">\n", 40) . "$tag\n<?php endif; ?>\n";
        $h->assertSame(['noindex'], $one('a.php', sprintf($far, 'thanks'), sprintf($far, 'prices')), 'Forty lines above.');
        $else = "<?php if (is_page('%s')): ?>\n<p>Hi</p>\n<?php else: ?>\n$tag\n<?php endif; ?>\n";
        $h->assertSame(['noindex'], $one('a.php', sprintf($else, 'thanks'), sprintf($else, 'prices')), 'The other half of it.');
        $leave = "<?php\nfunction tag() {\n    if (!is_page('%s')) {\n        return;\n    }\n\n    echo '$tag';\n}\n";
        $h->assertSame(['noindex'], $one('a.php', sprintf($leave, 'thanks'), sprintf($leave, 'prices')), 'One that leaves before the line is reached.');
        $h->assertSame(['noindex'], $one('a.php', "<?php\necho \$x === 'thanks'\n    ? '$tag'\n    : '';", "<?php\necho \$x === 'prices'\n    ? '$tag'\n    : '';"), 'The rest of its own statement.');
        $name = "<?php \$private = is_page('%s'); ?>\n<h1>Hi</h1>\n<?php if (\$private): ?>$tag<?php endif; ?>\n";
        $h->assertSame(['noindex'], $one('a.php', sprintf($name, 'thanks'), sprintf($name, 'prices')), 'What the name in the condition is given.');
        $link = "<?php \$url = '%s'; ?>\n<link rel=\"canonical\" href=\"<?= \$url ?>\">\n";
        $h->assertSame(['canonical'], $one('a.php', sprintf($link, '/a'), sprintf($link, '/b')));
        $h->assertSame(['noindex'], $one('site.yaml', "pages:\n  thanks:\n    noindex: true\n", "pages:\n  prices:\n    noindex: true\n"), 'The page it is set for.');
        $h->assertSame(['noindex'], $one('a.html', "{{#if a}}$tag{{/if}}", "{{#if b}}$tag{{/if}}"));
        $h->assertSame(['noindex'], $one('a.blade.php', "@if(\$a)\n$tag\n@endif", "@if(\$a || \$b)\n$tag\n@endif"));

        $live = "<title><?php if (\$isHome): ?>Old<?php else: ?>Page<?php endif; ?></title>\n<?php foreach (\$menu as \$one) { echo \$one; } ?>\n<link rel=\"canonical\" href=\"/a\">\n$tag\n";
        $h->assertSame([], $one('a.php', $live, str_replace(['$isHome', 'Old', '$menu'], ['$isFront', 'New', '$links'], $live)), 'Conditions that are over.');
        $h->assertSame([], $one('a.php', $live, "<?php if (\$user): ?><p>Hello</p><?php endif; ?>\n" . $live), 'One more of them above it.');
        $page = "<?php\n\$page = ['title' => '%s', 'description' => '%s', 'canonical' => '/boilers/', 'robots' => 'index'];\n";
        $h->assertSame([], $one('a.php', sprintf($page, 'Boilers', 'Old.'), sprintf($page, 'Boilers in Leeds', 'New.')), 'The rest of the list it is in.');
        $html = "<?php\n\$html = '<title>%s</title>';\n\$html .= '<link rel=\"canonical\" href=\"/a\">';\necho \$html;\n";
        $h->assertSame([], $one('a.php', sprintf($html, 'Old'), sprintf($html, 'New')));
        $noted = "<?php\n/** %s */\nfunction tag() {\n    // %s\n    echo '$tag';\n}\n";
        $h->assertSame([], $one('a.php', sprintf($noted, 'Old.', 'Old.'), sprintf($noted, 'New, with <link> in it.', 'New.')), 'A remark above it.');
        $class = "<?php\nclass My_Canonical {\n    function a() { return 1; }\n    function b() { return '%s'; }\n}\n";
        $h->assertSame([], $one('a.php', sprintf($class, 'Old'), sprintf($class, 'New')), 'What is in a class of that name.');
        $h->assertSame([], $one('config.json', "{\n  \"title\": \"A\",\n  \"canonical\": \"/a\"\n}\n", "{\n  \"title\": \"B\",\n  \"canonical\": \"/a\"\n}\n"));
    });

    $h->run('ASK FIRST: an article about these is an article', function (Harness $h) use ($one): void {
        $says = '<p>A canonical link, a noindex and hreflang: what they do. In robots.txt you say canonical: yes.</p>';
        $h->assertSame([], $one('blog/seo.html', '<h1>SEO</h1>', '<h1>SEO</h1>' . $says));
        $h->assertSame([], $one('blog/seo.md', "---\ntitle: SEO\n---\nHi\n", "---\ntitle: SEO\n---\nThe canonical link, and noindex: what they do.\n"));
        $h->assertSame([], $one('a.php', "<?php\nfoo();\n", "<?php\n// The canonical link and noindex are set by the theme.\nfoo();\n"), 'A remark in code.');
        $h->assertSame([], $one('a.html', '<p>A</p>', '<p>A</p><!-- <meta name="robots" content="noindex"> -->'));
        $h->assertSame(['redirect'], $one('a.php', '<p>A</p>', "<p>A</p><!-- <?php header('Location: /x'); ?> -->"), 'PHP runs in a remark of the page.');
        $h->assertSame(['noindex'], $one('blog/seo.md', "---\ntitle: SEO\n---\nHi\n", "---\ntitle: SEO\nnoindex: true\n---\nHi\n"));
    });

    $h->run('ASK FIRST: only what a form or a button does is no redirect', function (Harness $h) use ($one): void {
        $php = static fn (string $code): array => $one('page.php', "<p>A</p>\n", "<?php\n" . $code . "\n?>\n<p>A</p>\n");

        foreach (
            [
            "if (\$_SERVER['REQUEST_METHOD'] === 'GET') { header('Location: /x'); }",
            "if (isset(\$_POST['a'])) { save(); }\nheader('Location: /new', true, 301);",
            "if (isset(\$_POST['a'])) { save(); } else { wp_redirect('/new'); }",
            "if (!isset(\$_POST['a'])) { header('Location: /x'); }",
            "if (empty(\$_POST)) { header('Location: /x'); }",
            "if (isset(\$_POST['a']) || \$b) { header('Location: /x'); }",
            "if (!(isset(\$_POST['a']))) { header('Location: /x'); }",
            "wp_redirect('https://other.example/?nonce=1');",
            "if (wp_verify_nonce(\$_GET['n'], 'a')) { wp_redirect('/x'); }",
            "if (\$_SERVER['REQUEST_METHOD'] !== 'POST') { show(); }\nheader('Location: /x');",
            "if (is_page('old')) { wp_redirect('/new', 301); }",
            ] as $code
        ) {
            $h->assertSame(['redirect'], $php($code), $code);
        }

        foreach (
            [
            "if (\$_SERVER['REQUEST_METHOD'] === 'POST' && send(\$_POST)) {\n    if (\$ok) {\n        header('Location: /thanks');\n    }\n}",
            "if ('POST' === \$_SERVER['REQUEST_METHOD']) header('Location: /thanks');",
            "if (\$_SERVER['REQUEST_METHOD'] !== 'POST') { return; }\nsend();\nheader('Location: /thanks');",
            "if (!empty(\$_POST['email'])):\n wp_safe_redirect('/thanks');\nendif;",
            "if (\$a) { show(); } elseif (isset(\$_POST['a'])) { header('Location: /thanks'); }",
            "if (\$request->isMethod('post')) { return redirect('/thanks'); }",
            ] as $code
        ) {
            $h->assertSame([], $php($code), $code);
        }

        $h->assertSame(['redirect'], $one('a.html', '<body>', '<body onload="window.location=\'/x\'">'));
        $h->assertSame(['redirect'], $one('a.html', '<p>A</p>', '<p>A</p><script>window.location = "/x";</script>'));
        $h->assertSame(['redirect'], $one('a.html', '<p>A</p>', "<p>A</p><script>if (innerWidth < 600) { location = '/m/'; }</script>"));
        $h->assertSame([], $one('a.html', '<p>A</p>', "<p>A</p><script>b.addEventListener('click', () => { location.href = '/x'; });</script>"));
        $h->assertSame([], $one('App.jsx', '<p>A</p>', "<p>A</p>;\nconst B = () => <button onClick={() => { window.location.href = '/x' }}>Go</button>"));
    });

    $h->run('ASK FIRST: the ways a server, a host and a framework send an address elsewhere', function (Harness $h) use ($one, $ask, $file): void {
        foreach (
            [
            "header('Refresh: 0; url=/x');", "header(sprintf('Location: %s', \$to));", "return \$response->withHeader('Location', '/x');",
            "\$response->headers->set('Location', '/x');", "\$this->_redirect('/x');",
            ] as $code
        ) {
            $h->assertSame(['redirect'], $one('a.php', "<?php\n", "<?php\n" . $code . "\n"), $code);
        }

        $h->assertSame(['redirect'], $one('nginx.conf', "server {\n}\n", "server {\n  location /old { return 301 /new; }\n}\n"));
        $h->assertSame(['redirect'], $one('nginx.conf', "server {\n}\n", "server {\n  rewrite ^/old$ /new permanent;\n}\n"));
        $toml = "[build]\npublish = \"dist\"\n\n[[redirects]]\nfrom = \"/a\"\nto = \"%s\"\n";
        $h->assertSame(['redirect'], $one('netlify.toml', sprintf($toml, '/b'), sprintf($toml, '/c')));
        $h->assertSame([], $one('netlify.toml', sprintf($toml, '/b'), str_replace('dist', 'build', sprintf($toml, '/b'))));
        $h->assertSame(['noindex'], $one('netlify.toml', '', "[[headers]]\nfor = \"/*\"\n[headers.values]\nX-Robots-Tag = \"noindex\"\n"));
        $json = '{"cleanUrls": %s, "github": {"silent": %s}, "redirects": [{"source": "/a", "destination": "%s"}]}';
        $h->assertSame(['redirect'], $one('vercel.json', sprintf($json, 'true', 'true', '/b'), sprintf($json, 'true', 'true', '/c')));
        $h->assertSame(['redirect'], $one('vercel.json', sprintf($json, 'true', 'true', '/b'), sprintf($json, 'false', 'true', '/b')));
        $h->assertSame([], $one('vercel.json', sprintf($json, 'true', 'true', '/b'), sprintf($json, 'true', 'false', '/b')));
        $h->assertSame(['noindex'], $one('vercel.json', '{}', '{"headers": [{"source": "/(.*)", "headers": [{"key": "X-Robots-Tag", "value": "noindex"}]}]}'));
        $next = "module.exports = {\n  async redirects() {\n    return [\n      { source: '/a', destination: '%s', permanent: true },\n    ]\n  },\n}\n";
        $h->assertSame(['redirect'], $one('next.config.js', sprintf($next, '/b'), sprintf($next, '/c')));
        $long = "module.exports = { async redirects() { return [\n" . str_repeat("{ source: '/a', destination: '/b' },\n", 900) . "%s\n] } }\n";
        $h->assertSame(['redirect'], $one('next.config.js', sprintf($long, ''), sprintf($long, "{ source: '/z', destination: '/y' },")), 'At the end of a long list.');
    });

    $h->run('ASK FIRST: a file of rules is asked by what each rule is about, and by their order', function (Harness $h) use ($one, $ask, $file): void {
        $live = "RewriteEngine On\nRewriteCond %{HTTP_HOST} ^a\nRewriteRule ^x$ /y [R=301,L]\nRewriteRule ^(.*)$ /z [L]\n";
        $h->assertSame(['noindex'], $one('.htaccess', $live, $live . "Header set X-Robots-Tag \"noindex\"\n"), 'A yes to a redirect is none to this.');
        $h->assertSame(['canonical'], $one('.htaccess', $live, $live . "Header add Link '</a>; rel=\"canonical\"'\n"));
        $h->assertSame([], $one('.htaccess', $live, $live . "Header set Cache-Control \"max-age=600\"\n<IfModule mod_expires.c>\nExpiresActive On\n</IfModule>\n"));
        $said = $ask([$file('.htaccess', $live, "RewriteEngine On\nRewriteRule ^x$ /y [R=301,L]\nRewriteCond %{HTTP_HOST} ^a\nRewriteRule ^(.*)$ /z [L]\n")]);
        $h->assertSame('ask-redirect', $said[0]['kind']);
        $h->assertContains('Puts its lines in another order.', $said[0]['message']);
        $h->assertSame(['redirect'], $one('_redirects', "/a /b\n/* /c\n", "/* /c\n/a /b\n"));
        $h->assertSame(['redirect'], $one('.htaccess', "Redirect /a /b#c\n", "Redirect /a /b#d\n"), 'Only a line that begins with # is a remark.');
        $where = "<FilesMatch \"%s\">\nHeader set X-Robots-Tag noindex\n</FilesMatch>\n";
        $h->assertSame(['noindex'], $one('.htaccess', sprintf($where, 'pdf'), sprintf($where, 'html')));
        $mark = "SetEnvIf Host \"%s\" OFF\nHeader set X-Robots-Tag noindex env=OFF\n";
        $h->assertSame(['noindex'], $one('.htaccess', sprintf($mark, 'staging'), sprintf($mark, '.')));
        $heads = "/%s\n  X-Robots-Tag: noindex\n  Cache-Control: %s\n";
        $h->assertSame(['noindex'], $one('_headers', sprintf($heads, 'thanks', 'a'), sprintf($heads, '*', 'a')));
        $h->assertSame([], $one('_headers', sprintf($heads, 'thanks', 'a'), sprintf($heads, 'thanks', 'b')));
        $iis = '<configuration><system.webServer><rewrite><rules><rule name="a"><match url="^a$" /><action type="Redirect" url="%s" /></rule></rules></rewrite><staticContent><clientCache cacheControlMaxAge="%s" /></staticContent></system.webServer></configuration>';
        $h->assertSame(['redirect'], $one('web.config', sprintf($iis, '/b', '1'), sprintf($iis, '/c', '1')));
        $h->assertSame([], $one('web.config', sprintf($iis, '/b', '1'), sprintf($iis, '/b', '2')));
        $h->assertSame(['noindex'], $one('web.config', '<configuration></configuration>', '<configuration><add name="X-Robots-Tag" value="noindex" /></configuration>'));
        $h->assertSame(['redirect'], $one('.htaccess', $live, null), 'Taken away whole.');
        $h->assertSame(['noindex'], $one('redirect.php', "<?php\n", "<?php\necho '<meta name=\"robots\" content=\"noindex\">';\n"), 'The name of a file is not all it does.');
        $h->assertSame(['noindex', 'redirect'], $one('redirects.php', "<?php\n", "<?php\necho '<meta name=\"robots\" content=\"noindex\">';\n"));
        $h->assertSame(['redirect'], $one('redirects.php', "<?php return ['/a' => '/b'];\n", "<?php return ['/a' => '/c'];\n"));
    });

    $h->run('ASK FIRST: canonical addresses, language versions and redirects', function (Harness $h) use ($one): void {
        $tag = '<link rel="canonical" href="<?= $%s ?>">' . "\n";
        $h->assertSame(['canonical'], $one('header.php', sprintf($tag, 'url'), sprintf($tag, 'home')), 'What code puts in the tag.');
        $h->assertSame(['canonical'], $one('header.php', "<title>A</title>\n", "<title>A</title>\n" . sprintf($tag, 'url')));
        $h->assertSame(['canonical'], $one('header.php', "<link\n  rel=\"canonical\"\n  href=\"/a\">\n", "<link\n  rel=\"canonical\"\n  href=\"/b\">\n"));
        $h->assertSame(['canonical'], $one('functions.php', "<?php\n", "<?php\nremove_action('wp_head', 'rel_canonical');\n"));
        $h->assertSame(['language'], $one('header.php', '', '<link rel="alternate" hreflang="fr" href="/fr/">'));

        foreach (
            [
            "wp_redirect(home_url('/new/'), 301);", 'header("Location: /new/", true, 301);', "return new RedirectResponse('/new/');", "return redirect('/new');",
            "Route::redirect('/old', '/new');", 'echo \'<meta http-equiv="refresh" content="0;url=/new/">\';', "echo '<script>window.location = \"/new/\";</script>';",
            ] as $code
        ) {
            $h->assertTrue(in_array('redirect', $one('functions.php', "<?php\n", "<?php\n" . $code . "\n"), true), $code);
        }

        $h->assertSame(['redirect'], $one('_redirects', "/a /b\n", "/a /b\n/old /new 301\n"));
        $h->assertSame(['redirect'], $one('.htaccess', "RewriteEngine On\n", "RewriteEngine On\nRedirect 301 /old /new\n"));
        $h->assertSame([], $one('.htaccess', "RewriteEngine On\n", "# Ours\nRewriteEngine On\n"));
    });

    $h->run('ASK FIRST: an address that changes or goes, and not one that is new', function (Harness $h) use ($one, $ask, $kinds): void {
        $h->assertSame(['address'], $one('about.php', "<h1>About</h1>\n", null));
        $h->assertSame(['address'], $one('routes/web.php', "<?php\nRoute::get('/about', [A::class, 'b']);\n", "<?php\nRoute::get('/about-us', [A::class, 'b']);\n"));
        $h->assertSame([], $one('routes/web.php', "<?php\nRoute::get('/about', [A::class, 'b']);\n", "<?php\nRoute::get('/about', [A::class, 'c']);\nRoute::get('/team', [A::class, 'd']);\n"));
        $h->assertSame(['address'], $one('src/C.php', "<?php\n#[Route('/shop', name: 'shop')]\n", "<?php\n#[Route('/store', name: 'shop')]\n"));
        $h->assertSame(['address'], $one('pages/about.htm', "url = \"/about\"\n==\n<h1>Hi</h1>", "url = \"/us\"\n==\n<h1>Hi</h1>"));
        $h->assertSame(['address'], $one('functions.php', "<?php\nregister_post_type('job', ['rewrite' => ['slug' => 'jobs']]);\n", "<?php\nregister_post_type('job', ['rewrite' => ['slug' => 'careers']]);\n"));
        $h->assertSame(['address'], $one('src/pages/about.vue', '<p>A</p>', null));
        $h->assertSame(['address'], $one('pages/about.js', 'export default 1', null));
        $h->assertSame([], $one('js/slider.js', 'x()', null));
        $h->assertSame([], $one('templates/index.html', '<!-- wp:pattern {"slug":"ollie/grid"} /-->', '<!-- wp:template-part {"slug":"header"} /--><!-- wp:pattern {"slug":"ollie/list"} /-->'), 'A part of a block theme is no address.');
        $h->assertSame(['address'], $one('blog/a.md', "---\nslug: a\n---\nHi\n", "---\nslug: b\n---\nHi\n"));
        $h->assertSame([], $one('page.html', "<script>\nvar a = {\nurl: '/api/a'\n};\n</script>", "<script>\nvar a = {\nurl: '/api/b'\n};\n</script>"), 'What a script asks for is no address of a page.');
        $h->assertSame([], $one('new.php', null, "<h1>New</h1>\n"));
        $h->assertSame([], $one('css/old.css', 'a{}', null), 'A style is no page.');
        $row = static fn (string $field, string $a, string $b): array => ['path' => 'wordpress:page/3/' . $field, 'page' => 'the page "Prices"', 'field' => $field, 'before' => $a, 'after' => $b];
        $h->assertSame(['address'], $kinds($ask([], [$row('status', 'publish', 'draft')])));
        $h->assertSame([], $kinds($ask([], [$row('status', 'draft', 'publish')])));
        $h->assertSame(['address'], $kinds($ask([], [$row('slug', 'a', 'b')])), 'A field nobody told it about.');
    });

    $h->run('ASK FIRST: an everyday draft asks nothing', function (Harness $h) use ($one): void {
        $head = "<html>\n<head>\n<title>%s</title>\n<meta name=\"description\" content=\"%s\">\n<link rel=\"canonical\" href=\"<?= \$url ?>\">\n<meta name=\"robots\" content=\"index, follow\">\n</head>\n<body>\n%s\n</body>\n</html>\n";
        $live = sprintf($head, 'Boilers for Leeds', 'Old words.', '<h1>Boilers</h1>');
        $h->assertSame([], $one('header.php', $live, sprintf($head, 'Boiler repair for all of Leeds', 'New words, if you like.', "<h1>Boilers</h1>\n<p>In this case: call us.</p>")), 'A title and words beside those tags.');
        $h->assertSame([], $one('header.php', $live, str_replace("\n<link", "\n\n    <link", $live)), 'Another layout.');
        $h->assertSame([], $one('contact.php', "<h1>Contact</h1>\n", "<?php\nif (\$_SERVER['REQUEST_METHOD'] === 'POST') {\n    send();\n    header('Location: /thanks');\n    exit;\n}\n?>\n<h1>Contact</h1>\n"), 'Where a form goes after its button.');
        $h->assertSame([], $one('page.php', "<p>A</p>\n", "<p>A</p>\n<button onclick=\"window.location.href='/book'\">Book</button>\n"), 'A button that leads somewhere.');
        $h->assertSame([], $one('page.php', "<?php \$location = 'Leeds'; ?>\n", "<?php \$location = 'York'; ?>\n"));
        $h->assertSame([], $one('js/app.js', "fetch({ url: '/api/a' });\n", "fetch({ url: '/api/b' });\n"));
        $h->assertSame([], $one('style.css', 'a { color: red }', 'a { color: blue } /* canonical noindex */'));
        $h->assertSame([], $one('lib.min.js', 'x', 'y'));
        $h->assertSame([], $one('page.php', "<h1>Robots we build</h1>\n", "<h1>The robots we build</h1>\n<p>Our robots index parts.</p>\n"));
    });

    $h->run('ASK FIRST: a footer is not counted as a page', function (Harness $h) use ($ask, $file): void {
        $files = array_map(static fn (int $i): array => $file('p' . $i . '.php', '<h1>Old</h1>', '<h1>New ' . $i . '</h1>'), range(1, 6));
        $files[] = $file('includes/footer.php', '<p>Ring 1</p>', '<p>Ring 2</p>');
        $said = $ask($files)[0]['message'];
        $h->assertContains('New words in 7 files, parts that pages share among them', $said);
        $h->assertNotContains('on 7 pages', $said);
    });

    $h->run('ASK FIRST: new words on more than five pages at once, when the AI wrote them', function (Harness $h) use ($ask, $kinds, $file): void {
        $files = array_map(static fn (int $i): array => $file('p' . $i . '.php', '<h1>Old</h1>', '<h1>New ' . $i . '</h1>'), range(1, 5));
        $h->assertSame([], $kinds($ask($files)));
        $row = ['path' => 'wordpress:page/3/title', 'page' => 'Prices', 'field' => 'title', 'before' => 'a', 'after' => 'b'];
        $second = ['path' => 'wordpress:page/3/content', 'field' => 'content'] + $row;
        $said = $ask($files, [$row, $second]);
        $h->assertSame(['many'], $kinds($said));
        $h->assertContains('New words on 6 pages', $said[0]['message'], 'Two pieces of one page are one page.');
        $h->assertSame('', $said[0]['path']);
        $h->assertSame([], $kinds($ask($files, [$row], false)), 'The person named the words and the pages themselves.');
        $classes = array_map(static fn (int $i): array => $file('p' . $i . '.php', '<h1 class="a">Old</h1>', '<h1 class="b">Old</h1>'), range(1, 9));
        $h->assertSame([], $kinds($ask($classes)), 'How they look is not what they say.');
        $six = static fn (string $path, string $a, string $b): array => $kinds($ask(array_map(static fn (int $i): array => $file(sprintf($path, $i), $a, $b), range(1, 6))));
        $h->assertSame(['many'], $six('p%d.html', '<meta name="description" content="Old">', '<meta name="description" content="New">'), 'What a search engine lists of them.');
        $h->assertSame(['many'], $six('p%d.html', '<img src="a.png" alt="Old">', '<img src="a.png" alt="New">'));
        $h->assertSame(['many'], $six('p%d.php', "<?php echo 'We mend boilers.'; ?>", "<?php echo 'We mend all boilers.'; ?>"));
        $h->assertSame(['many'], $six('pages/P%d.jsx', 'const P = () => <h1>Old words</h1>', 'const P = () => <h1>New words</h1>'));
        $h->assertSame([], $six('p%d.html', '<p>A</p><script>a()</script><style>b{}</style>', '<p>A</p><script>c()</script><style>d{}</style>'));
        $h->assertSame([], $six('p%d.php', "<?php foo('btn btn-big'); ?>", "<?php foo('btn btn-small'); ?>"));
        $rows = static fn (string $a, string $b): array => array_map(static fn (int $i): array => ['path' => 'wordpress:page/' . $i . '/content', 'page' => 'P' . $i, 'field' => 'content', 'before' => $a, 'after' => $b], range(1, 6));
        $h->assertSame([], $kinds($ask([], $rows('<p class="a">Hi</p>', '<p class="b">Hi</p>'))));
        $h->assertSame(['many'], $kinds($ask([], $rows('<p>Hi</p>', '<p>Hello</p>'))));
    });

    $h->run('ASK FIRST: a fact in structured data that nothing on the site says', function (Harness $h) use ($ask, $kinds, $file): void {
        $data = static fn (string $more): string => '<h1>Acme</h1><p>Call 0113 496 0000. From £49.</p><script type="application/ld+json">{"@type":"Plumber","name":"Acme"' . $more . '}</script>';
        $try = static fn (string $more, array $site = [], bool $ai = true): array => $ask([$file('index.php', $data(''), $data($more))], [], $ai, $site);
        $h->assertSame([], $kinds($try(',"telephone":"+44 113 496 0000","priceRange":"£49","price":"49.00"')), 'All on the page, in the way a page writes it.');
        $said = $try(',"aggregateRating":{"ratingValue":"4.9","reviewCount":212}');
        $h->assertSame(['facts'], $kinds($said));
        $h->assertContains('ratingValue "4.9", reviewCount "212"', $said[0]['message']);
        $h->assertSame([], $kinds($try(',"postalCode":"LS1 4AP"', ['x', '<footer>LS1 4AP</footer>'])), 'Another file of the site says it.');
        $h->assertSame(['facts'], $kinds($try(',"postalCode":"LS1 4AP"', ['LS1 4A'])));
        $h->assertSame(['facts'], $kinds($try(',"ratingValue":"4.9"', ['version 14.9', '4.95', '4.9.1'])), 'Part of another number is not it.');
        $h->assertSame([], $kinds($try(',"ratingValue":"4.9"', [], false)));
        $h->assertSame([], $kinds($ask([$file('a.php', '<?php', "<?php \$d = ['telephone' => \"{\$phone}\", 'price' => \$price];")])), 'What code fills in is not made up.');
        $h->assertSame(['facts'], $kinds($ask([$file('a.php', '<?php', "<?php \$d = ['telephone' => '0113 496 9999'];")])));

        // The draft is no source for what the draft says.
        $page = '<h1>Acme</h1>%s<script type="application/ld+json">{"@type":"Plumber"%s}</script>';
        $h->assertSame(['facts'], $kinds($ask([$file('index.php', sprintf($page, '', ''), sprintf($page, '<p>Rated 4.9 out of 5. Call 0113 496 1111.</p>', ',"ratingValue":"4.9","telephone":"0113 496 1111"'))])));
        $h->assertSame([], $kinds($ask([$file('index.php', sprintf($page, '', ''), sprintf($page, '', ',"ratingValue":4.9'))], [], true, ['Please add our rating, 4.9 out of 5.'])), 'The person said it.');
    });

    $h->run('ASK FIRST: a number is on the site only where it is said to be that', function (Harness $h) use ($ask, $kinds, $file): void {
        $knows = static fn (string $data, string $site): array => $kinds($ask([$file('a.html', '<p>A</p>', '<p>A</p><script type="application/ld+json">{' . $data . '}</script>')], [], true, [$site]));

        foreach (
            [
            ['"ratingValue":"5"', '<h5 class="col-5">5 services</h5><img width="5">'], ['"reviewCount":12', '<div class="col-12">12 years, 12 vans</div>'], ['"price":"49"', 'In 49 towns'],
            ['"price":"$99"', '<p>A</p>'], ['"priceRange":"$10-$50"', '<p>A</p>'], ['"foundingDate":"1987"', 'Room 1987'], ['"reviewBody":"' . str_repeat('Very good work. ', 30) . '"', '<p>A</p>'],
            ['"openingHours":["Mo-Fr 09:00-17:00"]', '<p>A</p>'], ['"telephone":["0113 496 0001","0113 496 0002"]', 'Call 0113 496 0001'], ['"email":"hi@acme.test"', '<p>A</p>'],
            ['"ratingValue":"5"', '<span class="rating" itemprop="ratingCount">5</span>'], ['"reviewCount":5', '<span class="reviews" itemprop="ratingValue">5</span>'],
            ] as [$data, $site]
        ) {
            $h->assertSame(['facts'], $knows($data, $site), $data);
        }

        foreach (
            [
            ['"ratingValue":"5"', '<b>5</b> out of 5'], ['"ratingValue":4.9', "\$d = ['rating' => 4.9];"], ['"ratingValue":4.9', 'Rated 4.9 on the web'], ['"reviewCount":212', '212 happy customer reviews'],
            ['"reviewCount":1212', 'From 1,212 reviews'], ['"price":"1299.00"', '<span>&pound;1,299</span>'], ['"price":49', '"price": "49.00"'], ['"foundingDate":"1987-01-01"', 'Family run since 1987.'],
            ['"numberOfEmployees":14', 'A team of 14'], ['"openingHours":["Mo-Fr 09:00-17:00"]', '<meta itemprop="openingHours" content="Mo-Fr 09:00-17:00">'], ['"legalName":"Acme &amp; Sons"', 'Acme &amp; Sons'],
            ['"ratingValue":"5"', '<span itemprop="ratingValue" class="big">5</span>'], ['"ratingValue":"5"', '<b class="rating">5</b>'],
            ] as [$data, $site]
        ) {
            $h->assertSame([], $knows($data, $site), $data . ' by ' . $site);
        }

        $h->assertSame(['facts'], $kinds($ask([$file('a.html', '<p>A</p>', '<p itemscope><span itemprop="ratingValue">4.9</span></p>')])));
        $h->assertSame(['facts'], $kinds($ask([$file('src/App.vue', '<p>A</p>', "<script>const d = { '@type': 'Plumber', telephone: '0113 496 9999' }</script>")])));
        $h->assertSame([], $kinds($ask([$file('form.php', '<?php', "<?php \$labels = ['email' => 'Your email address', 'telephone' => 'Phone number', 'price' => 'Price', 'opens' => 'Opens at'];")])), 'What a form calls its fields.');
        $many = implode(',', array_map(static fn (int $i): string => '"price":"' . $i . '.37"', range(1, 90)));
        $h->assertSame(['facts'], $knows($many, 'nothing'), 'More than are looked for.');
    });

    $h->run('ASK FIRST: a draft that still asks for a fact is not finished', function (Harness $h) use ($file): void {
        $left = static fn (?string $a, ?string $b): array => array_column(AskFirst::unfinished([$file('page.php', $a, $b)]), 'message');
        $h->assertContains('"TO CONFIRM: the opening hours"', $left('<p>Hi</p>', '<p>Open TO CONFIRM: the opening hours</p>')[0]);
        $h->assertCount(1, $left(null, "<p>[TO CONFIRM the price]</p>\n<!-- TO CONFIRM: the town -->"));
        $h->assertSame([], $left('<p>TO CONFIRM: a</p>', '<p>TO CONFIRM: a</p><p>New</p>'), 'It was there before: this draft did not put it there.');
        $h->assertCount(1, $left('<p>TO CONFIRM: a</p>', '<p>TO CONFIRM: a</p><p>TO CONFIRM: b</p>'));
        $h->assertSame([], $left('', '<button>CLICK TO CONFIRM</button> We write to confirm: yes'));
        $h->assertSame('failed', AskFirst::unfinished([$file('page.php', '', 'TO CONFIRM: x')])[0]['status']);
        $h->assertCount(1, $left("\xff", "\xff TO CONFIRM: x"));
        $h->assertCount(1, $left('<p>TO CONFIRM: a</p>', '<p>TO CONFIRM: a</p><p>TO CONFIRM: a</p>'), 'One more of the same is new.');
    });

    $h->run('ASK FIRST: a yes counts for what it names and for nothing else', function (Harness $h) use ($ask, $file): void {
        $rows = $ask([$file('robots.txt', '', "User-agent: OAI-SearchBot\nDisallow: /\n"), $file('about.php', '<h1>A</h1>', null)]);
        $h->assertCount(2, AskFirst::open($rows, []));
        $h->assertContains('robots.txt', AskFirst::open($rows, ['ask-address'])[0]);
        $h->assertCount(1, AskFirst::open($rows, ['ask-address', 'ask-noindex']));
        $h->assertSame([], AskFirst::open($rows, ['ask-address', 'ask-robots']));
        $h->assertSame([], AskFirst::open([AskFirst::row('', 'size', 'caution', 'x')], []));
    });

    $h->run('ASK FIRST: a file made to be slow is read in one pass, or asked about', function (Harness $h) use ($one): void {
        foreach (['<meta ', 'canonical ', '<link rel=canonical ', 'noindex;', "if (\n", 'wp_redirect(', '{', "add_filter('wp_robots', 'a');", '"slug":"', '<?', '{{', '"price":"', "<?php if (\$a) return;", '}', "'\\'", '<script>', '"price":[', 'alt="', '<p itemprop="price"'] as $piece) {
            $big = str_repeat($piece, intdiv(1_000_000, strlen($piece)));
            $best = INF;

            for ($try = 0; $try < 3 && $best > 2.5; $try++) {
                $from = microtime(true);
                $one('page.php', $big, $big . '<meta name=robots content=noindex>');
                $best = min($best, microtime(true) - $from);
            }

            $h->assertTrue($best < 5, $piece . ' took ' . round($best, 1) . ' s');
        }

        foreach (['.htaccess' => "Redirect /%d /x\n", 'web.config' => '<a "%d">', 'a.md' => "\n", 'robots.txt' => "Disallow: /%d\n", 'netlify.toml' => "[a%d]\n"] as $path => $line) {
            $big = implode('', array_map(static fn (int $i): string => sprintf($line, $i), range(1, 60_000)));
            $from = microtime(true);
            $one($path, $big, strrev($big) . "\nslug: a\n");
            $h->assertTrue(microtime(true) - $from < 5, $path . ' took ' . round(microtime(true) - $from, 1) . ' s');
        }
    });
};
