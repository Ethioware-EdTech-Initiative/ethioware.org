<?php /** @var array $track @var array $weeks @var string $faq */ ?>
<section>
  <p class="muted"><a href="/">All courses</a></p>
  <h1><?= e($track['title']) ?></h1>
  <p class="lead"><?= e($track['focus']) ?></p>
  <?php if ($track['summary']): ?><p><?= e($track['summary']) ?></p><?php endif; ?>
</section>
<?php if ($weeks): ?>
<section>
  <h2>The eight weeks</h2>
  <p class="muted">Required work is marked <strong>core</strong>. <strong>Stretch</strong> items are optional and never affect your score.</p>
  <?php foreach ($weeks as $w): ?>
    <details class="weekbox"<?= $w['week_no'] === 1 ? ' open' : '' ?>>
      <summary><strong>Week <?= (int) $w['week_no'] ?></strong> · <?= e($w['theme']) ?>
        <?php if ((float) $w['core_hours'] > 0): ?><span class="pill"><?= e(rtrim(rtrim(number_format((float) $w['core_hours'], 1), '0'), '.')) ?> core hours</span><?php endif; ?>
      </summary>
      <?php if ($w['items']): ?>
        <ul class="items">
          <?php foreach ($w['items'] as $it): ?>
            <li><?= e($it['title']) ?><?= $it['subject'] ? ' <span class="muted">(' . e($it['subject']) . ')</span>' : '' ?>
              <span class="pill <?= $it['tier'] === 'stretch' ? 'soft' : '' ?>"><?= e($it['tier']) ?></span>
              <?php if (hours_label((int) $it['est_minutes']) !== ''): ?><span class="muted"> · <?= e(hours_label((int) $it['est_minutes'])) ?></span><?php endif; ?></li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="muted"><?= $w['is_catch_up'] ? 'Catch-up week: no new required work.' : 'Details are shared with enrolled learners.' ?></p>
      <?php endif; ?>
    </details>
  <?php endforeach; ?>
</section>
<?php else: ?>
  <p class="muted">The weekly plan will be available once it is approved.</p>
<?php endif; ?>
<?= $faq ?>
