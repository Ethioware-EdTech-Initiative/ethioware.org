<?php /** @var array $e */ ?>
<label>Question <input name="question" required maxlength="255" value="<?= e($e['question'] ?? '') ?>"></label>
<label>Section <select name="bucket"><?php foreach (['deadlines', 'khan_academy', 'assessment', 'capstone_graduation', 'access', 'learning'] as $b): ?><option value="<?= $b ?>"<?= ($e['bucket'] ?? '') === $b ? ' selected' : '' ?>><?= e(str_replace('_', ' ', $b)) ?></option><?php endforeach; ?></select></label>
<label>Answer <textarea name="answer_md" rows="8" maxlength="5000" required><?= e($e['answer_md'] ?? '') ?></textarea></label>
<label>Also show on these screens (slot names, comma separated) <input name="placements" value="<?= e($e['placements'] ?? '') ?>"></label>
<label class="check"><input type="checkbox" name="is_published" value="1"<?= !isset($e['is_published']) || (int) $e['is_published'] ? ' checked' : '' ?>> Published</label>
