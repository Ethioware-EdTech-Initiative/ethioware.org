<?php /** @var array $s */ ?>
<label>Title <input name="title" required maxlength="200" value="<?= e($s['title'] ?? '') ?>"></label>
<label>Expert's name <input name="expert_name" required maxlength="120" value="<?= e($s['expert_name'] ?? '') ?>"></label>
<label>Expert's role <input name="expert_role" maxlength="200" value="<?= e($s['expert_role'] ?? '') ?>"></label>
<label>YouTube link (unlisted video) <input name="youtube" value="<?= e($s['youtube_id'] ?? '') ?>"></label>
<label>Length in minutes <input class="num" type="number" min="0" max="600" name="duration_min" value="<?= (int) (($s['duration_sec'] ?? 0) / 60) ?>"></label>
<label>Approximate size at 360p (MB) <input class="num" type="number" min="0" max="5000" name="approx_mb" value="<?= (int) ($s['approx_mb_360p'] ?? 0) ?>"></label>
<label>Resources the expert recommends <textarea name="resources_md" rows="4" maxlength="5000"><?= e($s['resources_md'] ?? '') ?></textarea></label>
<label class="check"><input type="checkbox" name="is_employability" value="1"<?= !empty($s['is_employability']) ? ' checked' : '' ?>> Shared employability session (for every track)</label>
