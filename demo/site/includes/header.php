<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= htmlspecialchars($pageTitle ?? 'Harbour View Guest House') ?></title>
  <link rel="stylesheet" href="/style.css">
  <script src="{{base_url}}/assets/dock.js" data-base="{{base_url}}" data-show="always" defer></script>
</head>
<body class="<?= htmlspecialchars($bodyClass ?? 'page') ?>">
<header class="site-header">
  <a class="brand" href="/">Harbour View</a>
  <nav class="site-nav" aria-label="Main">
    <a href="/">Home</a>
    <a href="/rooms.php">Rooms</a>
    <a href="/contact.php">Contact</a>
    <a class="nav-book" href="/book.php">Book a room</a>
  </nav>
</header>
