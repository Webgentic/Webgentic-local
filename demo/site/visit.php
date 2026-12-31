<?php
$pageTitle = 'Your visit to Harbour View';
$bodyClass = 'page visit-page';
$nearby = ['The beach, five minutes on foot', 'The bakery on Fore Street', 'The coast path'];
require __DIR__ . '/includes/header.php';
?>
<main>
  <section class="page-intro">
    <h1>Your visit</h1>
    <p class="welcome-line">Parking is free for guests.</p>
    <p class="keys">You will recieve your key at the front door.</p>
    <p class="bins">Put the the bins out on Friday.</p>
    <img class="big" src="/photo.jpg" alt="The harbour at dusk" width="300" height="200">
  </section>
  <section>
    <h2>Prices</h2>
    <table class="prices">
      <tr><th>Season</th><th>From</th></tr>
      <tr><td>Spring</td><td>£85</td></tr>
      <tr><td>Summer</td><td>£110</td></tr>
      <tr><td>Winter</td><td>£70</td></tr>
    </table>
    <h2>Before you come</h2>
    <ul class="tips">
      <li>Bring a coat.</li>
      <li>Tell us about dogs.</li>
      <li>Breakfast is at eight.</li>
    </ul>
    <h2>Nearby</h2>
    <ul class="loop-list">
<?php foreach ($nearby as $place): ?>
      <li><?= htmlspecialchars($place) ?></li>
<?php endforeach; ?>
    </ul>
  </section>
</main>
<?php require __DIR__ . '/includes/footer.php';
