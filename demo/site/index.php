<?php
$pageTitle = 'Harbour View Guest House, by the sea in Porthmellow';
$bodyClass = 'home';
require __DIR__ . '/includes/header.php';
?>
<main>
  <section class="hero">
    <div class="hero-inner">
      <h1>Harbour View Guest House</h1>
      <p class="hero-lead">Six rooms above the harbour in Porthmellow, a short walk from the beach. Breakfast made with local food, every morning.</p>
      <div class="hero-actions">
        <a class="btn btn-book" href="/book.php">Check availability</a>
        <a class="btn btn-quiet" href="/rooms.php">See the rooms</a>
      </div>
    </div>
  </section>

  <section class="features" aria-labelledby="why">
    <h2 id="why">Why guests come back</h2>
    <div class="feature-grid">
      <article class="feature">
        <h3>Sea views</h3>
        <p>Four of our six rooms look straight out over the harbour.</p>
      </article>
      <article class="feature">
        <h3>Cornish breakfast</h3>
        <p>Eggs from the farm up the hill and bread from the bakery on Fore Street.</p>
      </article>
      <article class="feature">
        <h3>Walks from the door</h3>
        <p>The coast path starts at the end of our street.</p>
      </article>
    </div>
  </section>

  <section class="rooms" aria-labelledby="rooms">
    <h2 id="rooms">Our rooms</h2>
    <div class="room-grid">
      <article class="room-card">
        <h3>Harbour Room</h3>
        <p>A double with a bay window over the boats.</p>
        <p class="price">From £95 a night</p>
      </article>
      <article class="room-card">
        <h3>Garden Room</h3>
        <p>A quiet twin at the back, with its own door to the garden.</p>
        <p class="price">From £85 a night</p>
      </article>
      <article class="room-card">
        <h3>The Loft</h3>
        <p>Our largest room, under the roof, with a sofa bed for a child.</p>
        <p class="price">From £120 a night</p>
      </article>
    </div>
  </section>

  <section class="reviews" aria-labelledby="reviews">
    <h2 id="reviews">What guests say</h2>
    <div class="review-grid">
      <blockquote class="review">
        <p>“The best breakfast we had all week, and the view from the Harbour Room is something else.”</p>
        <footer>Sarah, stayed in June</footer>
      </blockquote>
      <blockquote class="review">
        <p>“Spotless, friendly and five minutes from the beach. We have booked again for next year.”</p>
        <footer>Tom and Priya, stayed in August</footer>
      </blockquote>
    </div>
  </section>

  <section class="faq" aria-labelledby="faq">
    <h2 id="faq">Good to know</h2>
    <details>
      <summary>What time is check-in?</summary>
      <p>From 3pm. If you arrive earlier we are happy to keep your bags.</p>
    </details>
    <details>
      <summary>Do you take dogs?</summary>
      <p>Not at the moment, sorry.</p>
    </details>
    <details>
      <summary>Is breakfast included?</summary>
      <p>Yes, in every room, served from 8am to 9.30am.</p>
    </details>
  </section>

  <section class="find-us" aria-labelledby="find">
    <h2 id="find">Find us</h2>
    <p>12 Quay Street, Porthmellow, TR19 9ZZ</p>
    <p>Phone 01632 960 123</p>
    <p>Reception is open from 8am to 8pm.</p>
  </section>

  <section class="cta-band">
    <h2>Ready for some sea air?</h2>
    <p>Book direct with us for the best price.</p>
    <a class="btn btn-book" href="/book.php">Check availability</a>
  </section>
</main>
<?php require __DIR__ . '/includes/footer.php';
