<?php /** @var array $rows */ ?>
<h1>Help centre entries</h1>
<p><a class="btn small" href="/lead/faq/new">New entry</a></p>
<section class="panel scroll">
  <table><thead><tr><th>Question</th><th>Section</th><th>Shown on</th><th>Helped / not</th></tr></thead><tbody>
  <?php foreach ($rows as $f): ?>
    <tr><td><a href="/lead/faq/<?= e($f['slug']) ?>"><?= e($f['question']) ?></a><?= (int) $f['is_published'] ? '' : ' <span class="pill soft">hidden</span>' ?></td>
      <td><?= e($f['bucket']) ?></td><td class="muted"><?= e(str_replace(',', ', ', $f['placements'])) ?></td><td><?= (int) $f['yes'] ?> / <?= (int) $f['no'] ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
</section>
