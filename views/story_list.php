<?php
/* Histoires en cours du persona (src/stories.php) : volet Personnage, rechargé après chaque action. */
$storyToday = chat_now()->format('Y-m-d');
$stories = story_list((int) $persona['id']);
?>
<ul class="story-list" data-story-list>
    <?php foreach ($stories as $s): ?>
        <li class="story<?= (int) $s['closed'] === 1 ? ' is-closed' : '' ?>">
            <div class="story-head">
                <strong><?= e((string) $s['title']) ?></strong>
                <span class="story-steps"><?= e((int) $s['closed'] === 1 ? t('chat.story.ended')
                    : ((int) $s['steps'] === 0 ? t('chat.story.waiting')
                    : t('chat.story.step', ['n' => (int) $s['steps'], 'max' => STORY_MAX_STEPS]))) ?></span>
            </div>
            <?php if ((int) $s['closed'] === 1): ?>
                <p><?= e(trim((string) $s['ending']) !== '' ? (string) $s['ending'] : t('chat.story.stopped')) ?></p>
            <?php else: ?>
                <p><?= e(trim((string) $s['state']) !== '' ? (string) $s['state'] : t('chat.story.not_started')) ?></p>
                <?php if (trim((string) $s['next']) !== '' && (int) $s['steps'] === 0): ?>
                    <small class="life-next"><?= e(t('chat.story.start', ['what' => (string) $s['next']])) ?></small>
                <?php elseif (trim((string) $s['next']) !== ''): ?>
                    <small class="life-next"><?= e(t('chat.story.next', ['when' => story_due_label((string) $s['due_on'], $storyToday), 'what' => (string) $s['next']])) ?></small>
                <?php endif; ?>
            <?php endif; ?>
            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/story" class="story-actions" data-story-form>
                <input type="hidden" name="_token" value="<?= e($token) ?>">
                <input type="hidden" name="story_id" value="<?= (int) $s['id'] ?>">
                <?php if ((int) $s['closed'] === 0): ?>
                    <button class="btn btn-ghost btn-sm" type="submit" name="op" value="close"><?= e(t('chat.story.close')) ?></button>
                <?php endif; ?>
                <button class="btn btn-ghost btn-sm" type="submit" name="op" value="delete"><?= e(t('chat.story.delete')) ?></button>
            </form>
        </li>
    <?php endforeach; ?>
    <?php if (!$stories): ?>
        <li class="story-empty"><?= e(t('chat.story.empty')) ?></li>
    <?php endif; ?>
</ul>
