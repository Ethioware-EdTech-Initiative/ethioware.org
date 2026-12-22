<?php /** @var array $tracks */ ?>
<section class="hero">
  <h1>Pre-training for ambitious students</h1>
  <p class="lead">Eight weeks of guided study with Khan Academy, a live cohort and a Program Lead who knows your name. Finish, and you get a certificate anyone can verify online.</p>
  <p><a class="btn" href="/signin">Sign in to your cohort</a> <a class="btn ghost" href="/help">Read the questions people ask</a></p>
</section>
<section>
  <h2>Our courses</h2>
  <div class="cards">
    <?php foreach ($tracks as $t): ?>
      <a class="card" href="/courses/<?= e($t['slug']) ?>">
        <h3><?= e($t['title']) ?></h3>
        <p><?= e($t['focus']) ?></p>
        <span class="more">See the weekly plan</span>
      </a>
    <?php endforeach; ?>
    <?php if (!$tracks): ?><p class="muted">Courses will appear here once they are published.</p><?php endif; ?>
  </div>
</section>
