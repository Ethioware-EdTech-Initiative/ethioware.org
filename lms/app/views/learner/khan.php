<?php /** @var array $seat @var array $rows @var string $code @var ?string $importedAt @var string $faq */ ?>
<section>
  <h1>Khan Academy</h1>
  <p class="muted">Do the work in Khan Academy, signed in to the account that joined your class. Progress here updates when the team imports the class report<?= $importedAt ? ' (last update ' . e(Lms\Time::dateTime($importedAt)) . ')' : '' ?>.</p>
</section>
<section class="panel">
  <h2>Your class</h2>
  <?php if ($code !== ''): ?>
    <p>Class code <strong><?= e($code) ?></strong> · <a href="https://www.khanacademy.org/join/<?= e($code) ?>" rel="noopener" target="_blank">Join the class</a></p>
  <?php else: ?><p>Your class code will appear here once the team sets it up.</p><?php endif; ?>
  <p>Your name in Khan: <strong><?= e($seat['ka_display_name'] !== '' ? $seat['ka_display_name'] : 'not set') ?></strong> · <a href="/settings">change</a></p>
</section>
<?php if (!$rows): ?>
  <section class="panel"><p>No units are open yet.</p></section>
<?php else: ?>
  <section class="panel scroll">
    <table><thead><tr><th>Week</th><th>Unit</th><th>Progress</th></tr></thead><tbody>
    <?php foreach ($rows as $x): ?>
      <tr><td><a href="/week/<?= (int) $x['week_no'] ?>"><?= (int) $x['week_no'] ?></a></td>
        <td><a href="<?= e(ka_url($x['ka_path'])) ?>" rel="noopener" target="_blank"><?= e($x['title']) ?></a><?= $x['tier'] === 'stretch' ? ' <span class="pill soft">optional</span>' : '' ?></td>
        <td><?= $x['score_pct'] !== null ? round((float) $x['score_pct']) . '%' : ($x['status'] === 'completed' ? 'done' : '—') ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  </section>
<?php endif; ?>
<?= $faq ?>
