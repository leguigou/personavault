<?php
/** @var array $conv @var array $persona @var array $messages @var array $convs @var array $models @var bool $chatReady @var string $chatModel */
$hue   = hue_for((string) $persona['name']);
$token = csrf_token();
$model = (string) ($conv['model'] !== '' ? $conv['model'] : $chatModel);
$fmt   = fn (float $n): string => fmt_number($n);
$openingPending = !$messages && $conv['opening_questions'] === '';
$questions = chat_opening_questions($conv, $messages, $totalMsgs);
// « . "\n" » après un texte en fin de ligne : garde le saut de ligne qu’avalerait la balise PHP fermante.
?>
<div class="chat-shell">
    <aside class="chat-side">
        <div class="chat-side-head">
            <span><?= e(t($contactView ? 'settings.look.chat_contacts' : 'nav.chats')) ?></span>
            <a class="mini" href="/chat"><?= e(t('chat.side.all')) ?></a>
        </div>
        <?php
        $sideRows = $contactView ? array_column($sideContacts, 'latest') : $convs;
        foreach ($sideRows as $c):
            $sideContact = $sideContacts[(int) $c['persona_id']] ?? null;
            $active = $contactView ? (int) $c['persona_id'] === (int) $conv['persona_id'] : (int) $c['id'] === (int) $conv['id'];
            $unread = $sideContact['unread'] ?? ((int) $c['unread'] === 1);
        ?>
            <a class="chat-side-row <?= $active ? 'is-on' : '' ?>" href="/chat/<?= (int) $c['id'] ?>">
                <span class="chat-side-mono">
                    <?php if ($contactView && $c['persona_avatar']): ?>
                        <img src="<?= e(media_url((string) $c['persona_avatar'])) ?>" alt="">
                    <?php else: ?>
                        <?= e(initials((string) $c['persona_name'])) ?>
                    <?php endif; ?>
                </span>
                <span class="chat-side-name">
                    <?php if ($unread): ?><span class="unread-dot" aria-label="<?= e(t('chat.unread')) ?>"></span><?php endif; ?>
                    <?php if ($contactView): ?><strong><?= e((string) $c['persona_name']) ?></strong><?php endif; ?>
                    <span data-side-title="<?= (int) $c['id'] ?>"><?= e((string) $c['title']) ?></span>
                </span>
            </a>
        <?php endforeach; ?>
    </aside>

    <section class="chat-main" id="chat" data-chat data-chat-theme="<?= e(chat_theme_for($conv)) ?>" data-gm-visible="<?= (int) ($conv['gm_visible'] ?? 1) ?>"
             data-conversation-id="<?= (int) $conv['id'] ?>"
             data-memory-persona="<?= e(chat_first_name((string) $persona['name'])) ?>"
             <?php if ($targetMessage > 0): ?>data-target-message="<?= $targetMessage ?>"<?php endif; ?>
             data-send="/chat/<?= (int) $conv['id'] ?>/send"
             data-compress="/chat/<?= (int) $conv['id'] ?>/compress"
             data-remember="/chat/<?= (int) $conv['id'] ?>/remember"
             <?php $__facts = facts_settings(); ?>
             data-facts-timing="<?= e($__facts['frequency'] === 'off' ? 'off' : $__facts['timing']) ?>"
             data-facts-idle="<?= (int) $__facts['idle'] ?>"
             data-status="/chat/<?= (int) $conv['id'] ?>/status"
             data-relationship="/chat/<?= (int) $conv['id'] ?>/relationship"
             <?php if (relationship_memory_on($conv)): ?>data-relationship-window="<?= relationship_wait_ms((int) $persona['id']) ?>"<?php endif; ?>
             <?php if ($openingPending): ?>data-opening="/chat/<?= (int) $conv['id'] ?>/opening"<?php endif; ?>
             data-token="<?= e($token) ?>"
             data-reactions="<?= e(json_encode(chat_reaction_options(), JSON_UNESCAPED_UNICODE)) ?>"
             data-klipy-alt="<?= e(t('chat.klipy_alt')) ?>"
             data-klipy-key="<?= setting('klipy_api_key') !== '' ? '1' : '0' ?>"
             data-auto-title="<?= (int) ($conv['title_auto'] ?? 1) === 1 && chat_title_mode() !== 'off' ? 1 : 0 ?>"
             data-split="<?= (string) setting('chat_split_enabled', '1') === '1' ? '1' : '0' ?>"
             data-split-words="<?= (int) setting('chat_split_words', '50') ?>"
             data-split-position="<?= setting('chat_split_position', 'before') === 'after' ? 'after' : 'before' ?>"
             data-split-max="<?= (int) setting('chat_split_max_bubbles', '2') ?>"
             data-split-delay-min="<?= e((string) setting('chat_split_delay_min', '1')) ?>"
             data-split-delay-max="<?= e((string) setting('chat_split_delay_max', '2')) ?>"
             data-name="<?= e((string) $persona['name']) ?>"
             data-persona-id="<?= (int) $persona['id'] ?>"
             data-max-tokens="<?= (int) $conv['max_tokens'] ?>"
             data-max-tokens-next="<?= cut_suggested_tokens((int) $conv['max_tokens']) ?>"
             data-model="<?= e($model) ?>"
             style="--hue: <?= $hue ?>">

        <header class="chat-head">
            <a class="icon-btn" href="/chat" aria-label="<?= e(t('chat.head.back')) ?>">
                <svg viewBox="0 0 24 24" class="ico"><path d="M14 6l-6 6 6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </a>
            <a class="chat-id" href="/p/<?= e((string) $persona['slug']) ?>" title="<?= e(t('chat.head.open_persona')) ?>">
                <div class="chat-avatar">
                    <?php if ($persona['avatar']): ?>
                        <img src="<?= e(media_url((string) $persona['avatar'])) ?>" alt="">
                    <?php else: ?>
                        <div class="avatar-fallback"><span><?= e(initials((string) $persona['name'])) ?></span></div>
                    <?php endif; ?>
                </div>
                <div class="chat-id-text">
                    <strong><?= e((string) $persona['name']) ?>
                        <!-- humeur du persona dans cette conversation (palette des humeurs) -->
                        <span class="chat-mood" data-chat-mood hidden><span class="duo-dot" aria-hidden="true"></span><span data-chat-mood-text></span></span>
                    </strong>
                    <span class="chat-model">
                        <i class="model-dot" data-model-dot data-state="idle" title="<?= e(t('chat.head.model_state')) ?>"></i>
                        <span data-model-name><?= e($model !== '' ? $model : t('chat.head.model_default')) ?></span>
                        <!-- icône : modèle choisi pour cette conversation seulement (≠ celui du persona) -->
                        <span class="model-test" data-model-test role="img" aria-label="<?= e(t('chat.model.test_badge')) ?>" title="<?= e(t('chat.model.test_badge')) ?>" <?= trim((string) ($conv['model_override'] ?? '')) === '' ? 'hidden' : '' ?>>
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9.5 3.5h5M10.5 3.5v5.2L5.4 17.6A2 2 0 0 0 7.1 20.5h9.8a2 2 0 0 0 1.7-2.9l-5.1-8.9V3.5" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/><path d="M7.6 14.5h8.8" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/></svg>
                        </span>
                    </span>
                </div>
            </a>
            <button class="chat-memory-btn" type="button" data-open-settings="memory" aria-expanded="false" aria-controls="chat-settings">
                <span data-ctx-ring aria-hidden="true"><?= chat_ring($memory, 28) ?></span>
                <?= e(t('chat.memory.title')) ?>
            </button>
            <details class="chat-more" data-chat-more>
                <summary class="icon-btn" aria-label="<?= e(t('chat.find.menu')) ?>" title="<?= e(t('chat.find.menu')) ?>">
                    <svg viewBox="0 0 24 24" class="ico" aria-hidden="true"><circle cx="12" cy="5" r="1.9" fill="currentColor"/><circle cx="12" cy="12" r="1.9" fill="currentColor"/><circle cx="12" cy="19" r="1.9" fill="currentColor"/></svg>
                </summary>
                <div class="chat-more-panel">
                    <button type="button" class="chat-menu-action" data-find-open>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="m16 16 4 4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                        <?= e(t('chat.find.open')) ?>
                    </button>
                    <button type="button" class="chat-menu-action" data-open-settings="conversation" aria-expanded="false"
                            aria-controls="chat-settings" title="<?= e(t('chat.head.settings')) ?>" aria-label="<?= e(t('chat.head.settings')) ?>">
                        <svg viewBox="0 0 24 24" class="ico"><path d="M12 15.2a3.2 3.2 0 1 0 0-6.4 3.2 3.2 0 0 0 0 6.4Z" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M19.4 13.5a7.6 7.6 0 0 0 0-3l1.7-1.2-1.8-3.1-2 .8a7.6 7.6 0 0 0-2.6-1.5L14.4 3h-3.6l-.3 2.5a7.6 7.6 0 0 0-2.6 1.5l-2-.8L4 9.3l1.7 1.2a7.6 7.6 0 0 0 0 3L4 14.7l1.8 3.1 2-.8a7.6 7.6 0 0 0 2.6 1.5l.3 2.5h3.6l.3-2.5a7.6 7.6 0 0 0 2.6-1.5l2 .8 1.8-3.1-1.6-1.2Z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg>
                        <?= e(t('chat.head.settings')) ?>
                    </button>
                    <button type="button" class="chat-menu-action" data-open-godmode aria-haspopup="dialog"
                            data-godmode-label="<?= e(t('chat.godmode.prompt')) ?>"
                            data-godmode-submit="<?= e(t('chat.godmode.send')) ?>"
                            data-godmode-max="<?= CHAT_GODMODE_MAX ?>">
                        <svg viewBox="0 0 24 24" class="ico" aria-hidden="true"><path d="m13 2-9 12h7l-1 8 10-12h-7l1-8Z" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/></svg>
                        Godmode
                    </button>
                    <?php if (!(int) $persona['archived']): ?>
                        <form method="post" action="/chat/<?= (int) $conv['id'] ?>/new" data-new-chat
                              data-title="<?= e(t('chat.head.new')) ?>" data-help="<?= e(t('chat.new.help')) ?>"
                              data-fresh="<?= e(t('chat.new.fresh')) ?>" data-continue="<?= e(t('chat.new.continue')) ?>">
                            <input type="hidden" name="_token" value="<?= e($token) ?>">
                            <input type="hidden" name="mode" value="fresh">
                            <button type="submit" class="chat-menu-action" aria-haspopup="dialog" title="<?= e(t('chat.head.new')) ?>" aria-label="<?= e(t('chat.head.new')) ?>">
                                <svg viewBox="0 0 24 24" class="ico" aria-hidden="true"><path d="M12 5H6a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2v-6M16 5l3 3m-9 6 3.6-.8 6-6a2.1 2.1 0 0 0-3-3l-6 6L10 14Z" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                <?= e(t('chat.head.new')) ?>
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </details>
        </header>
        <div class="chat-context-notice" data-context-notice hidden>
            <span data-context-notice-text role="status"></span>
            <button class="mini-link" type="button" data-open-settings="conversation" data-sheet-pane="model"
                    aria-expanded="false" aria-controls="chat-settings"><?= e(t('chat.sheet.model')) ?></button>
        </div>

        <section class="chat-find" data-chat-find data-timezone="<?= e(chat_now()->getTimezone()->getName()) ?>" hidden
                 role="search" aria-label="<?= e(t('chat.find.open')) ?>">
            <header class="chat-find-head">
                <button type="button" class="icon-btn" data-find-close aria-label="<?= e(t('chat.find.close')) ?>">
                    <svg viewBox="0 0 24 24" class="ico" aria-hidden="true"><path d="M14 6l-6 6 6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
                <div class="chat-find-field">
                    <input type="text" inputmode="search" enterkeyhint="search" autocomplete="off" maxlength="160" data-find-input
                           aria-label="<?= e(t('chat.find.placeholder')) ?>" placeholder="<?= e(t('chat.find.placeholder')) ?>">
                    <button type="button" class="icon-btn" data-find-clear aria-label="<?= e(t('chat.find.clear')) ?>" hidden>
                        <svg viewBox="0 0 24 24" class="ico" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                    </button>
                </div>
            </header>
            <div class="chat-find-list" data-find-list>
                <p class="chat-find-message" data-find-message role="status"><?= e(t('chat.find.placeholder')) ?></p>
                <ul data-find-results></ul>
                <button type="button" class="btn btn-ghost btn-sm" data-find-more hidden><?= e(t('chat.find.more')) ?></button>
            </div>
            <div class="chat-find-reading" data-find-reading hidden>
                <div class="chat-scroll" data-find-thread></div>
                <div class="chat-find-steps">
                    <button type="button" class="icon-btn" data-find-step="1" aria-label="<?= e(t('chat.find.older')) ?>" title="<?= e(t('chat.find.older')) ?>">
                        <svg viewBox="0 0 24 24" class="ico" aria-hidden="true"><path d="m6 15 6-6 6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>
                    <button type="button" class="icon-btn" data-find-step="-1" aria-label="<?= e(t('chat.find.newer')) ?>" title="<?= e(t('chat.find.newer')) ?>">
                        <svg viewBox="0 0 24 24" class="ico" aria-hidden="true"><path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>
                </div>
            </div>
            <div class="chat-find-date" id="chat-find-date" data-find-date hidden>
                <label for="chat-find-day"><?= e(t('chat.find.date')) ?></label>
                <input id="chat-find-day" class="input" type="date" data-find-day>
                <button type="button" class="btn btn-ghost btn-sm" data-find-day-clear><?= e(t('chat.find.clear_date')) ?></button>
            </div>
            <footer class="chat-find-footer">
                <button type="button" class="icon-btn" data-find-date-toggle aria-expanded="false" aria-controls="chat-find-date"
                        aria-label="<?= e(t('chat.find.date')) ?>" title="<?= e(t('chat.find.date')) ?>">
                    <svg viewBox="0 0 24 24" class="ico" aria-hidden="true"><rect x="4" y="6" width="16" height="14" rx="2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M8 3v5m8-5v5M4 11h16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </button>
                <span data-find-count role="status"></span>
                <button type="button" class="chat-find-mode" data-find-mode hidden><?= e(t('js.chat.find.thread')) ?></button>
            </footer>
        </section>

        <div class="chat-scroll" data-scroll data-gallery data-gallery-name="<?= e(slugify((string) $persona['name'])) ?>-chat">
            <?php if ($sourceExcerpt !== false): ?>
                <details class="settings-card chat-source-excerpt" data-source-excerpt open>
                    <summary><?= e(t('relationship.source')) ?></summary>
                    <p><?= nl2br(e($sourceExcerpt)) ?></p>
                </details>
            <?php endif; ?>
            <?php if (!empty($olderLeft)): ?>
                <div class="chat-older">
                    <button type="button" class="btn btn-ghost btn-sm" data-load-older
                            data-before="<?= (int) $messages[0]['id'] ?>"
                            data-url="/chat/<?= (int) $conv['id'] ?>/messages">
                        <?= e(t('js.chat.load_older', (int) $olderLeft)) ?>
                    </button>
                </div>
            <?php endif; ?>

            <?php if (!$messages): ?>
                <?php
                $starters = array_map(static fn (string $starter): string => str_replace('{name}', (string) $persona['name'], $starter),
                    explode('|', t('chat.intro.starters')));
                $packs = array_chunk($starters, 3);
                $first = ((int) $conv['id'] - 1) % count($packs);
                $packs = array_merge(array_slice($packs, $first), array_slice($packs, 0, $first));
                ?>
                <div class="chat-intro">
                    <div class="chat-avatar chat-avatar-lg">
                        <?php if ($persona['avatar']): ?>
                            <img src="<?= e(media_url((string) $persona['avatar'])) ?>" alt="">
                        <?php else: ?>
                            <div class="avatar-fallback"><span><?= e(initials((string) $persona['name'])) ?></span></div>
                        <?php endif; ?>
                    </div>
                    <h2><?= e((string) $persona['name']) ?></h2>
                    <?php if ($persona['tagline']): ?><p><?= e((string) $persona['tagline']) ?></p><?php endif; ?>
                    <span class="hint" data-opening-status role="status"<?= $openingPending ? '' : ' hidden' ?>><?= e(t('chat.intro.preparing', ['name' => $persona['name']])) ?></span>
                    <span class="hint" data-opening-fallback<?= $openingPending ? ' hidden' : '' ?>><?= e(t('chat.intro.first_message')) ?></span>
                    <div class="chat-starters" id="chat-starters" role="group" aria-live="polite" aria-label="<?= e(t('chat.intro.starters_label')) ?>"
                         data-starter-packs="<?= e(json_encode($packs, JSON_UNESCAPED_UNICODE)) ?>"<?= $openingPending || $questions ? ' hidden' : '' ?>>
                        <?php foreach ($packs[0] as $starter): ?>
                            <button type="button" class="chip" data-starter><?= e($starter) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="chat-starters-more mini" data-starters-more aria-controls="chat-starters"<?= $openingPending || $questions ? ' hidden' : '' ?>><?= e(t('chat.intro.starters_more')) ?></button>
                </div>
            <?php endif; ?>

            <?php foreach ($messages as $m): ?>
                <?php $role = (string) $m['role']; ?>
                <?php if ($role === 'memory'): ?>
                    <?php $memoryBubble = chat_memory_bubble_fields((string) $m['content'], (string) $persona['name']); ?>
                    <div class="msg-memory" data-msg-id="<?= (int) $m['id'] ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5a4 4 0 0 0-4 4 3 3 0 0 0 0 6 3.5 3.5 0 0 0 4 4V5Zm0 0a4 4 0 0 1 4 4 3 3 0 0 1 0 6 3.5 3.5 0 0 1-4 4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg>
                        <span><?php if ($memoryBubble['display_label'] !== ''): ?><strong><?= e($memoryBubble['display_label']) ?></strong> · <?php endif; ?><?= e($memoryBubble['display_content']) ?></span>
                    </div>
                <?php elseif ($role === 'web'): ?>
                    <div class="msg-web" data-msg-id="<?= (int) $m['id'] ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M3 12h18M12 3c2.6 2.5 3.9 5.5 3.9 9s-1.3 6.5-3.9 9c-2.6-2.5-3.9-5.5-3.9-9S9.4 5.5 12 3Z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>
                        <span><?= e((string) $m['content']) ?></span>
                    </div>
                <?php elseif ($role === 'notice'): ?>
                    <div class="msg-notice" data-msg-id="<?= (int) $m['id'] ?>"><?= e((string) $m['content']) ?></div>
                <?php elseif ($role === 'gm'): ?>
                    <div class="msg-gm" data-msg-id="<?= (int) $m['id'] ?>"><strong><?= e(t('chat.gm.label')) ?></strong><span><?= e((string) $m['content']) ?></span></div>
                <?php else: ?>
                    <?php
                    $bubbles = chat_message_bubbles($m);
                    $bubbleReactions = chat_bubble_reactions($m, $bubbles);
                    $godmode = $role === 'user' && !empty($m['godmode']);
                    ?>
                    <div class="msg msg-<?= $role === 'user' ? 'user' : 'bot' ?><?= $godmode ? ' msg-godmode' : '' ?>" data-msg-id="<?= (int) $m['id'] ?>" data-version-id="<?= (int) $m['version_id'] ?>"<?php if ($m['reaction_reply']): ?> data-reaction-reply="1"<?php endif; ?> data-at="<?= e(gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $m['created_at'] . ' UTC'))) ?>"<?php if (($replyVersions['mid'] ?? 0) === (int) $m['id']): ?> data-ver="<?= (int) $replyVersions['index'] ?>" data-vers="<?= (int) $replyVersions['total'] ?>"<?php endif; ?>>
                        <?php if ($role !== 'user'): ?>
                            <span class="msg-avatar">
                                <?php if ($persona['avatar']): ?>
                                    <img src="<?= e(media_url((string) $persona['avatar'])) ?>" alt="">
                                <?php else: ?>
                                    <span class="avatar-fallback"><span><?= e(initials((string) $persona['name'])) ?></span></span>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                        <?php
                        $photoOnly = $m['image'] !== '' && $m['content'] === '';
                        $photo = $m['image'] === '' ? '' : '<img class="bubble-img" src="' . e(media_url($m['image'], true))
                            . '" alt="' . e(t('chat.msg.photo_sent')) . '" data-full="' . e(media_url($m['image'], false)) . '">';
                        if (!$photoOnly) echo $photo;
                        ?>
                        <div class="bubbles">
                            <?php if ($godmode): ?><span class="godmode-tag">Godmode</span><?php endif; ?>
                            <?php if ($quote = chat_reply_quote($m)): ?>
                                <?php $tag = $quote['id'] > 0 ? 'button' : 'div'; ?>
                                <<?= $tag ?> class="chat-quote"<?php if ($quote['id'] > 0): ?> type="button" data-quote-id="<?= $quote['id'] ?>" data-quote-bubble="<?= $quote['bubble'] ?>"<?php endif; ?>>
                                    <strong><?= e($persona['name']) ?></strong>
                                    <span><?= e(mb_substr($quote['text'], 0, 220)) ?></span>
                                </<?= $tag ?>>
                            <?php endif; ?>
                            <?php foreach ($bubbles as $index => $part): ?>
                                <?php if ($role === 'assistant' && $part === '') continue; ?>
                                <div class="msg-bubble" data-bubble-index="<?= $index ?>" data-reaction="<?= e($bubbleReactions[$index] ?? '') ?>">
                                    <?php if ($photoOnly) echo $photo; ?>
                                    <div class="bubble"<?= $photoOnly ? ' hidden' : '' ?>><?= $godmode ? e($part) : nl2br(e($part)) ?></div>
                                </div>
                            <?php endforeach; ?>
                            <?php if ($mediaUrl = klipy_media_url($m['klipy_url'])): ?>
                                <figure class="bubble chat-klipy">
                                    <?php if (str_ends_with(strtolower($mediaUrl), '.mp4')): ?>
                                        <video src="<?= e($mediaUrl) ?>" controls playsinline preload="none" aria-label="<?= e(t('chat.klipy_alt')) ?>"></video>
                                    <?php else: ?>
                                        <img src="<?= e($mediaUrl) ?>" alt="<?= e(t('chat.klipy_alt')) ?>" loading="lazy" referrerpolicy="no-referrer">
                                    <?php endif; ?>
                                    <figcaption>Powered by KLIPY</figcaption>
                                </figure>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($openingPending || $questions): ?>
                <div class="chat-starters chat-opening-questions" data-opening-questions role="group"
                     aria-label="<?= e(t('chat.intro.starters_label')) ?>"<?= $questions ? '' : ' hidden' ?>>
                    <?php foreach ($questions as $question): ?>
                        <?php if (is_string($question)): ?><button type="button" class="chip" data-starter><?= e($question) ?></button><?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="attach-preview" data-attach-preview hidden>
            <img alt="<?= e(t('chat.composer.attach_preview')) ?>">
            <button type="button" data-attach-remove aria-label="<?= e(t('chat.composer.attach_remove')) ?>">&times;</button>
        </div>

        <p class="chat-queue" data-chat-queue role="status" hidden></p>
        <div class="chat-quote-draft" data-quote-draft hidden>
            <button type="button" class="chat-quote" data-quote-preview>
                <strong><?= e(t('chat.composer.reply_to', ['name' => $persona['name']])) ?></strong>
                <span data-quote-text></span>
            </button>
            <button type="button" class="icon-btn" data-quote-remove aria-label="<?= e(t('chat.composer.reply_remove')) ?>" title="<?= e(t('chat.composer.reply_remove')) ?>">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            </button>
        </div>
        <form method="post" action="/chat/<?= (int) $conv['id'] ?>/fork" data-chat-fork hidden>
            <input type="hidden" name="_token" value="<?= e($token) ?>">
            <input type="hidden" name="mid" value="">
        </form>
        <form class="chat-composer" data-chat-form>
            <div class="chat-field">
                <!-- « + » : photo, appareil photo, GIF, sticker, consigne ponctuelle (Godmode) -->
                <button class="chat-plus" type="button" data-chat-plus aria-haspopup="dialog" aria-controls="chat-plus"
                        aria-label="<?= e(t('chat.plus.open')) ?>" title="<?= e(t('chat.plus.open')) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round"/></svg>
                </button>
                <button class="chat-attach" type="button" data-attach hidden aria-label="<?= e(t('chat.composer.attach')) ?>" title="<?= e(t('chat.composer.attach')) ?>">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8.6 12.4 15 6a3.4 3.4 0 1 1 4.8 4.8l-7.6 7.6a5.4 5.4 0 0 1-7.6-7.6l7.2-7.2" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
                <input type="file" accept="image/*" hidden data-attach-input>
                <textarea class="chat-input" data-chat-input rows="1" placeholder="<?= e(t('chat.composer.placeholder')) ?>" aria-label="<?= e(t('chat.composer.label')) ?>"></textarea>
            </div>
            <button class="chat-send" type="submit" aria-label="<?= e(t('chat.composer.send')) ?>">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h13M12.5 6l6 6-6 6" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
            <button class="chat-send is-stop" type="button" data-chat-stop hidden
                    aria-label="<?= e(t('js.chat.stop_label')) ?>" title="<?= e(t('js.chat.stop')) ?>">
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="6.4" y="6.4" width="11.2" height="11.2" rx="2.6" fill="currentColor"/></svg>
            </button>
        </form>

        <!-- menu du « + » : les entrées sans objet (pas de modèle de vision, GIF désactivés) sont masquées par app.js -->
        <div class="modal action-sheet chat-plus-sheet" id="chat-plus" data-modal hidden>
            <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="chat-plus-title">
                <header class="modal-head">
                    <h2 id="chat-plus-title"><?= e(t('chat.plus.title')) ?></h2>
                    <button type="button" class="icon-btn btn-close" data-close-modal aria-label="<?= e(t('common.close')) ?>">&times;</button>
                </header>
                <div class="action-list">
                    <button type="button" class="action-row action-row-2" data-plus="photo">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="5" width="17" height="14" rx="3" fill="none" stroke="currentColor" stroke-width="1.7"/><circle cx="9" cy="10" r="1.8" fill="currentColor"/><path d="m4 17 5-4.5 3.5 3 3-2.5 4.5 4" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/></svg>
                        <span><strong><?= e(t('chat.plus.photo')) ?></strong><small><?= e(t('chat.plus.photo_hint')) ?></small></span>
                    </button>
                    <button type="button" class="action-row action-row-2" data-plus="camera">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8.5A2.5 2.5 0 0 1 6.5 6h1.8l1.4-2h4.6l1.4 2h1.8A2.5 2.5 0 0 1 20 8.5v8a2.5 2.5 0 0 1-2.5 2.5h-11A2.5 2.5 0 0 1 4 16.5v-8Z" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><circle cx="12" cy="12.5" r="3.4" fill="none" stroke="currentColor" stroke-width="1.7"/></svg>
                        <span><strong><?= e(t('chat.plus.camera')) ?></strong><small><?= e(t('chat.plus.photo_hint')) ?></small></span>
                    </button>
                    <button type="button" class="action-row action-row-2" data-plus="gif" data-plus-text="<?= e(t('chat.plus.gif_text')) ?>">
                        <span class="plus-badge" aria-hidden="true">GIF</span>
                        <span><strong><?= e(t('chat.plus.gif')) ?></strong><small><?= e(t('chat.plus.gif_hint')) ?></small></span>
                    </button>
                    <button type="button" class="action-row action-row-2" data-plus="sticker" data-plus-text="<?= e(t('chat.plus.sticker_text')) ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 5h14v8l-6 6H5V5Z" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M13 19v-4a2 2 0 0 1 2-2h4" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><circle cx="9.5" cy="10" r="1" fill="currentColor"/><circle cx="14.5" cy="10" r="1" fill="currentColor"/></svg>
                        <span><strong><?= e(t('chat.plus.sticker')) ?></strong><small><?= e(t('chat.plus.gif_hint')) ?></small></span>
                    </button>
                    <button type="button" class="action-row action-row-2" data-plus="godmode">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3.5l1.9 5.1 5.1 1.9-5.1 1.9L12 17.5l-1.9-5.1L5 10.5l5.1-1.9L12 3.5Z" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/></svg>
                        <span><strong><?= e(t('chat.plus.godmode')) ?></strong><small><?= e(t('chat.plus.godmode_hint')) ?></small></span>
                    </button>
                </div>
            </div>
        </div>

        <?php if (!$chatReady): ?>
            <!-- seulement pour prévenir : modèle, contexte et compressions sont dans l'anneau en haut -->
            <p class="chat-foot is-ko" data-chat-foot><?= e(t('chat.foot.no_model')) ?></p>
        <?php endif; ?>
    </section>
</div>

<aside class="chat-sheet" id="chat-settings" role="region" aria-labelledby="chat-sheet-title" aria-hidden="true" inert>
    <!-- poignée : tirer vers le bas pour refermer (mobile) -->
    <div class="sheet-grab" data-sheet-grab aria-hidden="true"><span></span></div>
    <header class="sheet-head" data-sheet-drag>
        <div>
            <h2 id="chat-sheet-title" tabindex="-1"><?= e(t('chat.head.settings')) ?></h2>
            <p class="sheet-conversation-title"><?= e((string) $conv['title']) ?></p>
        </div>
        <button type="button" class="icon-btn btn-close" data-close-settings aria-label="<?= e(t('common.close')) ?>">&times;</button>
    </header>
    <nav class="sheet-tabs" data-sheet-tabs hidden aria-label="<?= e(t('chat.head.settings')) ?>">
        <?php foreach (['mood' => t('chat.sheet.mood'), 'character' => t('character.title'), 'options' => t('chat.sheet.options'), 'model' => t('chat.sheet.model')] as $pane => $label): ?>
            <button type="button" class="btn btn-ghost btn-sm" data-settings-pane="<?= e($pane) ?>"
                    aria-pressed="<?= $pane === 'mood' ? 'true' : 'false' ?>"><?= e($label) ?></button>
        <?php endforeach; ?>
    </nav>

    <div class="sheet-body">
        <?php
        $sceneOverride = chat_scene_override($conv['scene_day'] ?? 0, $conv['scene_time'] ?? '');
        $realNow = chat_now();
        $sceneNow = chat_scene_now($conv, $realNow);
        $sceneForced = $sceneNow !== $realNow;
        $sceneDays = [1 => t('persona.planning.day_1'), t('persona.planning.day_2'), t('persona.planning.day_3'),
            t('persona.planning.day_4'), t('persona.planning.day_5'), t('persona.planning.day_6'), t('persona.planning.day_7')];
        ?>
        <form method="post" action="/chat/<?= (int) $conv['id'] ?>/scene-time" class="sheet-card scene-time"
              data-sheet-group="conversation" data-conversation-pane="options" data-scene-time data-timezone="<?= e($realNow->getTimezone()->getName()) ?>"
              data-mode-current="<?= e(t('chat.scene.current')) ?>" data-mode-forced="<?= e(t('chat.scene.forced')) ?>"
              aria-labelledby="scene-title" aria-describedby="scene-help">
            <input type="hidden" name="_token" value="<?= e($token) ?>">
            <div class="mem-head">
                <h3 id="scene-title"><?= e(t('chat.scene.title')) ?></h3>
                <span class="scene-mode" data-scene-mode data-forced="<?= $sceneForced ? '1' : '0' ?>"><?= e(t($sceneForced ? 'chat.scene.forced' : 'chat.scene.current')) ?></span>
            </div>
            <p class="scene-moment" data-scene-moment><?= e($sceneDays[(int) $sceneNow->format('N')] . ' · ' . $sceneNow->format('H:i')) ?></p>
            <div class="scene-fields">
                <label class="field">
                    <span><?= e(t('chat.scene.day')) ?></span>
                    <select class="input" name="scene_day">
                        <option value="0"><?= e(t('chat.scene.current_day')) ?></option>
                        <?php foreach ($sceneDays as $day => $label): ?>
                            <option value="<?= $day ?>"<?= $sceneOverride['scene_day'] === $day ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field">
                    <span><?= e(t('chat.scene.time')) ?></span>
                    <input class="input" type="time" name="scene_time" value="<?= e($sceneOverride['scene_time']) ?>">
                </label>
            </div>
            <p class="hint" id="scene-help"><?= e(t('chat.scene.help')) ?></p>
            <div class="form-actions">
                <button class="btn btn-primary btn-sm" type="submit" name="op" value="save"><?= e(t('chat.scene.apply')) ?></button>
                <button class="btn btn-ghost btn-sm" type="submit" name="op" value="reset" formnovalidate><?= e(t('chat.scene.reset')) ?></button>
            </div>
        </form>

        <!-- humeur et ressentis du persona dans cette conversation (src/feelings.php) -->
        <?php $feelRomance = !feel_persona_minor($persona); ?>
        <section data-sheet-group="conversation" data-conversation-pane="mood" class="sheet-card feel-box" data-feel data-url="/chat/<?= (int) $conv['id'] ?>/feelings"
                 data-token="<?= e($token) ?>" data-gauge-colors="<?= e(json_encode(duo_gauge_colors())) ?>">
            <div class="mem-head"><h3><?= e(t('feel.title')) ?></h3></div>
            <div class="field">
                <span id="feel-mood-label"><?= e(t('duo.feelings.mood_of', ['name' => (string) $persona['name']])) ?></span>
                <!-- valeur réelle (lue par le script) ; on choisit dans le menu ci-dessous, aux couleurs du site -->
                <select data-feel-mood hidden disabled aria-hidden="true" tabindex="-1">
                    <?php foreach (duo_emotions() as $key => $emotion): ?>
                        <option value="<?= e($key) ?>" data-color="<?= e($emotion['color']) ?>"><?= e(duo_emotion_label($key)) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="mood-pick" data-mood-pick>
                    <button type="button" class="mood-pick-btn" data-mood-btn aria-haspopup="listbox" aria-expanded="false"
                            aria-labelledby="feel-mood-label" disabled>
                        <span class="mood-dot" data-mood-dot aria-hidden="true"></span>
                        <span class="mood-pick-label" data-mood-label></span>
                        <span class="mood-pick-val" data-mood-val></span>
                        <svg class="mood-pick-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>
                    <div class="mood-menu" role="listbox" aria-labelledby="feel-mood-label" data-mood-menu hidden>
                        <?php $__tone = null; foreach (duo_emotions() as $key => $emotion): ?>
                            <?php if ($__tone !== null && $__tone !== $emotion['tone']): ?><span class="mood-sep" aria-hidden="true"></span><?php endif; $__tone = $emotion['tone']; ?>
                            <button type="button" role="option" class="mood-opt" data-mood-opt="<?= e($key) ?>" style="--mood: <?= e($emotion['color']) ?>" aria-selected="false">
                                <span class="mood-dot" aria-hidden="true"></span>
                                <span class="mood-opt-label"><?= e(duo_emotion_label($key)) ?></span>
                                <svg class="mood-opt-check" viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php
            $feelGauges = ['intensity' => t('duo.gauge.intensity'), 'friendship' => t('duo.gauge.friendship'),
                'love' => t('duo.gauge.love'), 'anger' => t('duo.gauge.anger')];
            foreach ($feelGauges as $k => $label):
                $min = $k === 'friendship' || $k === 'love' ? -100 : 0;
                $off = $k === 'love' && !$feelRomance;
            ?>
                <?php if ($k === 'friendship'): ?>
                    <p class="duo-feel-title"><?= e(t('feel.towards_you', ['name' => (string) $persona['name']])) ?></p>
                <?php endif; ?>
                <div class="duo-gauge duo-gauge-<?= $k ?><?= $off ? ' is-off' : '' ?>" data-feel-gauge="<?= $k ?>">
                    <span class="duo-gauge-label"><?= e($label) ?></span>
                    <span class="duo-gauge-track">
                        <span class="duo-gauge-fill"></span>
                        <input class="duo-slider" type="range" min="<?= $min ?>" max="100" step="1" value="0" data-feel-slider="<?= $k ?>"
                               aria-label="<?= e($label) ?>" disabled>
                    </span>
                    <span class="duo-gauge-value">0</span>
                </div>
            <?php endforeach; ?>
            <p class="duo-feel-reason" data-feel-reason></p>
            <div class="feel-actions">
                <button type="button" class="btn btn-primary btn-sm" data-feel-confirm disabled><?= e(t('chat.sheet.save')) ?></button>
                <span class="hint" role="status" data-feel-draft hidden><?= e(t('feel.unsaved')) ?></span>
            </div>
            <p class="hint"><?= e($feelRomance ? t('feel.help') : t('feel.help_minor', ['age' => FEEL_MIN_AGE])) ?></p>
            <p class="hint"><?= e(t('feel.prompt_help')) ?></p>
        </section>

        <!-- mémoire -->
        <section data-sheet-group="memory" class="mem-box">
            <div class="mem-head">
                <h3 id="chat-summary-title"><?= e(t('chat.memory.summary_label')) ?></h3>
            </div>

            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/memory" class="mem-form">
                <input type="hidden" name="_token" value="<?= e($token) ?>">
                <textarea class="input" name="summary" rows="5" aria-labelledby="chat-summary-title"
                          placeholder="<?= e(t('chat.memory.summary_placeholder')) ?>"><?= e((string) $conv['summary']) ?></textarea>
                <div class="form-actions summary-actions">
                    <button class="btn btn-primary btn-sm" type="submit" name="op" value="save"><?= e(t('chat.sheet.save')) ?></button>
                    <button class="btn btn-ghost btn-sm" type="button" data-compress-now><?= e(t('chat.memory.compress')) ?></button>
                </div>
                <button class="summary-clear" type="submit" name="op" value="clear" formnovalidate
                        data-confirm="<?= e(t('chat.memory.clear_confirm')) ?>" data-confirm-danger
                        data-confirm-title="<?= e(t('chat.memory.clear')) ?>" data-confirm-ok="<?= e(t('chat.memory.clear')) ?>"><?= e(t('chat.memory.clear')) ?></button>
            </form>

        </section>

        <!-- souvenirs partagés avec toutes les conversations du persona -->
        <section data-sheet-group="memory" class="fact-box" data-fact-box
                 data-add="/chat/<?= (int) $conv['id'] ?>/fact-add"
                 data-del="/chat/<?= (int) $conv['id'] ?>/fact-delete"
                 data-facts-url="/chat/<?= (int) $conv['id'] ?>/facts-toggle"
                 data-token="<?= e($token) ?>">
            <div class="mem-head">
                <h3><?= e(t('chat.facts.title')) ?></h3>
                <a class="mini" href="/memories"><?= e(t('chat.facts.manage_all')) ?></a>
            </div>
            <p class="fact-hint"><?= e(t('chat.facts.hint', ['name' => (string) $persona['name']])) ?></p>

            <label class="check">
                <input type="checkbox" data-facts-toggle value="1" <?= (int) ($conv['facts_enabled'] ?? 1) === 1 ? 'checked' : '' ?>>
                <span><?= e(t('chat.facts.use')) ?></span>
            </label>

            <ul class="fact-list" data-fact-list>
                <?php foreach (($personaMemories ?? []) as $fm): ?>
                    <li data-fid="<?= (int) $fm['id'] ?>">
                        <span class="fact-txt"><?= $fm['subject'] === 'story' ? e(t('chat.facts.story') . ' · ') : '' ?><?= e($fm['display_content']) ?></span>
                        <button type="button" class="fact-del" data-fact-del="<?= (int) $fm['id'] ?>"
                                data-fact-global="<?= $fm['persona_id'] === null ? '1' : '0' ?>" aria-label="<?= e(t('chat.facts.delete')) ?>">&times;</button>
                    </li>
                <?php endforeach; ?>
                <?php if (empty($personaMemories)): ?>
                    <li class="fact-empty"><?= e(t('chat.facts.empty')) ?></li>
                <?php endif; ?>
            </ul>

            <form class="fact-add" data-fact-form>
                <input class="input" type="text" name="content" maxlength="200" placeholder="<?= e(t('chat.facts.add_placeholder')) ?>" aria-label="<?= e(t('chat.facts.add_label')) ?>">
                <button class="btn btn-ghost btn-sm" type="submit"><?= e(t('chat.facts.add')) ?></button>
            </form>

            <!-- nettoyage des souvenirs de l'histoire (src/memclean.php) -->
            <?php $mcReport = json_decode((string) setting('memclean_report_' . (int) $persona['id'], ''), true); ?>
            <div class="memclean-row" data-memclean data-url="/chat/<?= (int) $conv['id'] ?>/memclean">
                <small class="hint" data-memclean-report><?= is_array($mcReport)
                    ? e(t('chat.memclean.last', ['at' => chat_llm_date((string) $mcReport['at'] . ':00'),
                        'deleted' => (int) $mcReport['deleted'] + (int) $mcReport['expired'], 'merged' => (int) $mcReport['merged']]))
                    : e(t('chat.memclean.never')) ?></small>
                <button class="btn btn-ghost btn-sm" type="button" data-memclean-go><?= e(t('chat.memclean.go')) ?></button>
            </div>
        </section>

        <!-- recherche dans toutes les conversations du persona -->
        <section data-sheet-group="memory" class="recall-box" data-recall-box data-url="/chat/<?= (int) $conv['id'] ?>/search">
            <div class="mem-head">
                <h3><?= e(t('chat.recall.title')) ?></h3>
            </div>
            <p class="fact-hint"><?= e(t('chat.recall.hint', ['name' => (string) $persona['name']])) ?></p>

            <form class="fact-add" data-recall-form>
                <input class="input" type="search" name="q" placeholder="<?= e(t('chat.recall.placeholder')) ?>" aria-label="<?= e(t('chat.recall.label')) ?>">
                <button class="btn btn-ghost btn-sm" type="submit"><?= e(t('chat.recall.submit')) ?></button>
            </form>

            <ul class="fact-list recall-list" data-recall-list></ul>
        </section>

        <details data-sheet-group="memory" class="sheet-advanced sheet-context-details">
            <summary><?= e(t('chat.memory.context_details')) ?></summary>
            <div class="sheet-ctx">
                <span data-ctx-ring-big><?= chat_ring($memory, 52) ?></span>
                <div class="sheet-ctx-text">
                    <span><?= e(t('chat.sheet.ctx_tokens', ['used' => $fmt((float) $memory['context_tokens']), 'window' => $fmt((float) $memory['window'])])) ?></span>
                    <span data-threshold="<?= e($fmt((float) chat_memory_threshold())) ?>"><?= e(t('js.chat.ctx_auto_summary', ['n' => (int) $memory['compressions'], 'threshold' => $fmt((float) chat_memory_threshold())])) ?></span>
                </div>
            </div>
            <div class="mem-stats">
                <div><strong><?= (int) $memory['messages'] ?></strong><span><?= e(t('chat.memory.stat_messages')) ?></span></div>
                <div><strong><?= (int) $memory['unsummarized'] ?></strong><span><?= e(t('chat.memory.stat_unsummarized')) ?></span></div>
            </div>
        </details>

        <?php $lifeToday = life_enabled() ? life_day((int) $persona['id'], chat_now()->format('Y-m-d')) : []; ?>
        <?php if ($lifeToday): ?>
            <!-- sa journée (src/life.php) : ce qui lui arrive entre deux messages -->
            <section class="sheet-card sheet-settings-group life-day" data-sheet-group="conversation" data-conversation-pane="character">
                <div class="mem-head"><h3><?= e(t('chat.life.title', ['name' => $persona['name']])) ?></h3></div>
                <ul class="life-list">
                    <?php foreach ($lifeToday as $ev): ?>
                        <li>
                            <span class="life-at"><?= e(life_hour_label((string) $ev['at'])) ?></span>
                            <span><?= e((string) $ev['content']) ?><?php if (trim((string) $ev['next']) !== ''): ?>
                                <small class="life-next"><?= e(t('chat.life.next', ['what' => (string) $ev['next']])) ?></small><?php endif; ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <small class="hint"><?= e(t('chat.life.help')) ?></small>
            </section>
        <?php endif; ?>
        <?php if (life_enabled()): ?>
            <!-- ses histoires qui avancent sur plusieurs jours (src/stories.php) -->
            <section class="sheet-card sheet-settings-group story-card" data-sheet-group="conversation" data-conversation-pane="character" data-story-card>
                <div class="mem-head"><h3><?= e(t('chat.story.title', ['name' => $persona['name']])) ?></h3></div>
                <?php require __DIR__ . '/story_list.php'; ?>
                <details class="story-new">
                    <summary><?= e(t('chat.story.add')) ?></summary>
                    <form method="post" action="/chat/<?= (int) $conv['id'] ?>/story" class="sheet-directive" data-story-form>
                        <input type="hidden" name="_token" value="<?= e($token) ?>">
                        <input type="hidden" name="op" value="add">
                        <label class="field"><span><?= e(t('chat.story.add_title')) ?></span>
                            <input class="input" type="text" name="title" maxlength="80" required placeholder="<?= e(t('chat.story.add_title_placeholder')) ?>"></label>
                        <label class="field"><span><?= e(t('chat.story.add_idea')) ?></span>
                            <input class="input" type="text" name="idea" maxlength="200" placeholder="<?= e(t('chat.story.add_idea_placeholder')) ?>"></label>
                        <button class="btn btn-ghost" type="submit"><?= e(t('chat.story.add_submit')) ?></button>
                    </form>
                </details>
                <small class="hint"><?= e(t('chat.story.help', ['max' => STORY_MAX_STEPS])) ?></small>
            </section>
        <?php endif; ?>
        <section class="sheet-card sheet-settings-group" data-sheet-group="conversation" data-conversation-pane="character">
            <div class="mem-head"><h3><?= e(t('character.title')) ?></h3></div>
            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/character" class="sheet-directive" data-character-form>
                <input type="hidden" name="_token" value="<?= e($token) ?>">
                <?php
                if ($feelRomance):
                    $personaFidelity = (int) ($persona['fidelity'] ?? CHAT_FIDELITY_DEFAULT);
                    $fidelity = $conv['fidelity_override'] ?? null;
                ?>
                    <div class="field" data-level-control>
                        <label>
                            <?= e(t('character.fidelity')) ?> <output data-level-value><?= (int) ($fidelity ?? $personaFidelity) ?></output>/100
                            <input class="input" type="range" name="fidelity" min="0" max="100" value="<?= (int) ($fidelity ?? $personaFidelity) ?>"
                                   data-level-slider data-level-inherited="<?= $personaFidelity ?>">
                        </label>
                        <label class="check">
                            <input type="checkbox" name="inherit_fidelity" value="1" <?= $fidelity === null ? 'checked' : '' ?> data-level-default>
                            <span><?= e(t('character.fidelity_inherit', ['level' => $personaFidelity])) ?></span>
                        </label>
                        <small><?= e(t('character.fidelity_help')) ?></small>
                    </div>
                <?php endif; ?>
                <?php $obedience = (int) ($conv['coerced_obedience'] ?? 0); ?>
                <div class="field" data-level-control>
                    <label>
                        <?= e(t('character.obedience')) ?> <output data-level-value><?= $obedience ?></output>/100
                        <input class="input" type="range" name="coerced_obedience" min="0" max="100" value="<?= $obedience ?>" data-level-slider>
                    </label>
                    <small><?= e(t('character.obedience_help')) ?></small>
                </div>
                <?php $remorse = $conv['remorse_override'] ?? null; ?>
                <div class="field" data-level-control>
                    <label>
                        <?= e(t('character.remorse')) ?>
                        <span data-level-amount <?= $remorse === null ? 'hidden' : '' ?>><output data-level-value><?= (int) ($remorse ?? 50) ?></output>/100</span>
                        <input class="input" type="range" name="remorse" min="0" max="100" value="<?= (int) ($remorse ?? 50) ?>" data-level-slider>
                    </label>
                    <label class="check">
                        <input type="checkbox" name="automatic_remorse" value="1" <?= $remorse === null ? 'checked' : '' ?> data-level-default>
                        <span><?= e(t('character.remorse_auto')) ?></span>
                    </label>
                    <small><?= e(t('character.remorse_help')) ?></small>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary btn-sm" type="submit"><?= e(t('chat.sheet.save')) ?></button>
                </div>
            </form>
        </section>

        <!-- maître du jeu (src/gm.php) : relit le fil et guide le persona -->
        <section class="sheet-card sheet-settings-group" data-sheet-group="conversation" data-conversation-pane="options">
            <div class="mem-head"><h3><?= e(t('chat.gm.title')) ?></h3></div>
            <p class="hint"><?= e(t('chat.gm.help')) ?></p>
            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/gm" class="sheet-form" data-gm-form>
                <input type="hidden" name="_token" value="<?= e($token) ?>">
                <label class="check">
                    <input type="checkbox" name="gm_enabled" value="1" <?= (int) ($conv['gm_enabled'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <span><?= e(t('chat.gm.enable')) ?></span>
                </label>
                <label class="check">
                    <input type="checkbox" name="gm_visible" value="1" <?= (int) ($conv['gm_visible'] ?? 1) === 1 ? 'checked' : '' ?>>
                    <span><?= e(t('chat.gm.visible')) ?></span>
                </label>
                <label class="check">
                    <input type="checkbox" name="gm_trigger" value="1" <?= (int) ($conv['gm_trigger'] ?? 1) === 1 ? 'checked' : '' ?>>
                    <span><?= e(t('chat.gm.trigger')) ?></span>
                </label>
                <div class="form-actions" data-autosave-fallback>
                    <button class="btn btn-primary btn-sm" type="submit"><?= e(t('chat.sheet.save')) ?></button>
                </div>
            </form>
            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/gm-directive" class="sheet-directive" data-directive-form>
                <input type="hidden" name="_token" value="<?= e($token) ?>">
                <label class="field">
                    <span><?= e(t('chat.gm.directive')) ?></span>
                    <textarea class="input" name="gm_directive" rows="2" maxlength="1000" placeholder="<?= e(t('chat.gm.directive_placeholder')) ?>"><?= e((string) ($conv['gm_directive'] ?? '')) ?></textarea>
                </label>
                <div class="form-actions">
                    <button class="btn btn-ghost btn-sm" type="submit"><?= e(t('chat.directive.save')) ?></button>
                </div>
            </form>
        </section>

        <!-- thème d'affichage : fond, bulles et couleurs de cette discussion -->
        <section class="sheet-card sheet-settings-group" data-sheet-group="conversation" data-conversation-pane="options">
            <div class="mem-head"><h3><?= e(t('chat.theme.title')) ?></h3></div>
            <p class="hint"><?= e(t('chat.theme.help')) ?></p>
            <?php
            $__ownTheme = chat_theme_clean($conv['theme'] ?? '');
            $__globalTheme = chat_theme_clean(setting('ui_chat_theme', ''));
            $__themeLabels = chat_theme_labels();
            ?>
            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/theme" class="theme-picker" data-theme-form>
                <input type="hidden" name="_token" value="<?= e($token) ?>">
                <div class="theme-grid" role="radiogroup" aria-label="<?= e(t('chat.theme.title')) ?>">
                    <?php foreach (['' => $__globalTheme] + array_combine(CHAT_THEMES, CHAT_THEMES) as $__val => $__shown): ?>
                        <label class="theme-card">
                            <input type="radio" name="theme" value="<?= e((string) $__val) ?>" <?= $__ownTheme === (string) $__val ? 'checked' : '' ?>>
                            <span class="theme-mini" data-chat-theme="<?= e((string) $__shown) ?>" aria-hidden="true">
                                <i class="tm-in"></i><i class="tm-out"></i><i class="tm-in tm-short"></i>
                            </span>
                            <span class="theme-name"><?= e($__val === ''
                                ? t('chat.theme.default', ['name' => $__themeLabels[$__globalTheme]])
                                : $__themeLabels[$__val]) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <div class="form-actions" data-autosave-fallback>
                    <button class="btn btn-primary btn-sm" type="submit"><?= e(t('chat.sheet.save')) ?></button>
                </div>
            </form>
        </section>

        <section class="sheet-card sheet-settings-group" data-sheet-group="conversation" data-conversation-pane="options">
            <div class="mem-head"><h3><?= e(t('chat.sheet.behavior')) ?></h3></div>
            <p class="hint"><?= e(t('chat.sheet.autosave')) ?></p>
            <!-- options propres à cette conversation -->
            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/toggles" class="sheet-form">
                <input type="hidden" name="_token" value="<?= e($token) ?>">

                <label class="check">
                    <input type="checkbox" name="pinned" value="1" <?= (int) ($conv['pinned'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <span><?= e(t('chat.toggles.pinned')) ?></span>
                </label>

                <label class="check">
                    <input type="checkbox" name="memory_enabled" value="1" <?= (int) $conv['memory_enabled'] ? 'checked' : '' ?>>
                    <span><?= e(t('chat.toggles.memory')) ?></span>
                </label>

                <label class="check">
                    <input type="checkbox" name="auto_followup" value="1" <?= (int) ($conv['auto_followup'] ?? 1) === 1 ? 'checked' : '' ?>>
                    <span><?= e(t('chat.toggles.followup')) ?></span>
                </label>

                <input type="hidden" name="web_search_present" value="1">
                <label class="check">
                    <input type="checkbox" name="web_search" value="1" <?= (int) ($conv['web_search'] ?? 1) === 1 ? 'checked' : '' ?>>
                    <span><?= e(t('chat.toggles.web')) ?></span>
                </label>
                <?php if (!chat_web_any(chat_web_sources())): ?>
                    <p class="inline-warn" role="note">
                        <?= e(t('chat.toggles.web_global_off')) ?>
                        <a href="/settings#web"><?= e(t('chat.toggles.web_settings')) ?></a>
                    </p>
                <?php elseif ((int) ($persona['web_search'] ?? 1) !== 1): ?>
                    <p class="inline-warn" role="note"><?= e(t('chat.toggles.web_persona_off')) ?></p>
                <?php endif; ?>
                <?php
                // l'interrupteur ne sert à rien si les relances sont coupées partout,
                // ou si le planificateur (bin/followup.php) n'a jamais tourné
                $fuGlobalOff = setting('chat_followup_enabled', '1') !== '1';
                $fuNeverRan  = !$fuGlobalOff && setting('followup_last_run', '') === '';
                ?>
                <?php if ($fuGlobalOff): ?>
                    <p class="inline-warn" role="note">
                        <?= e(t('chat.toggles.followup_global_off')) ?>
                        <a href="/settings#followup"><?= e(t('chat.toggles.followup_enable')) ?></a>
                    </p>
                <?php elseif ($fuNeverRan): ?>
                    <p class="inline-warn" role="note">
                        <?= e(t('chat.toggles.followup_no_cron')) ?>
                        <a href="/settings#followup"><?= e(t('chat.toggles.followup_how')) ?></a>
                    </p>
                <?php else: ?>
                    <a class="mini-link" href="/settings#followup"><?= e(t('chat.toggles.followup_settings')) ?></a>
                <?php endif; ?>

                <div class="form-actions" data-autosave-fallback>
                    <button class="btn btn-primary btn-sm" type="submit"><?= e(t('chat.sheet.save')) ?></button>
                </div>
            </form>

            <!-- consigne propre à cette conversation (s'ajoute à celle du personnage) -->
            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/directive" class="sheet-directive" data-directive-form>
                <input type="hidden" name="_token" value="<?= e($token) ?>">
                <label class="field">
                    <span><?= e(t('chat.directive.label')) ?></span>
                    <textarea class="input" name="directive" rows="3" maxlength="2000" placeholder="<?= e(t('chat.directive.placeholder')) ?>"><?= e($convDirective ?? '') ?></textarea>
                    <small><?= e(t('chat.directive.help')) ?></small>
                </label>
                <div class="form-actions">
                    <button class="btn btn-ghost btn-sm" type="submit"><?= e(t('chat.directive.save')) ?></button>
                </div>
            </form>

            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/klipy" class="sheet-settings-form" data-klipy-settings>
                <input type="hidden" name="_token" value="<?= e($token) ?>">
                <?php
                $inheritsKlipy = (int) $conv['klipy_formats'] === -1;
                $klipyMask = (int) ($inheritsKlipy ? $persona['klipy_formats'] : $conv['klipy_formats']);
                ?>
                <strong><?= e(t('chat.klipy_formats')) ?></strong>
                <label class="check">
                    <input type="checkbox" name="inherit" value="1" <?= $inheritsKlipy ? 'checked' : '' ?>>
                    <span><?= e(t('chat.klipy_inherit')) ?></span>
                </label>
                <div class="klipy-options" role="group" aria-label="<?= e(t('chat.klipy_formats')) ?>">
                    <?php foreach (klipy_format_labels() as $format => $label): ?>
                        <label class="check">
                            <input type="checkbox" name="klipy_formats[]" value="<?= $format ?>" <?= ($klipyMask & KLIPY_FORMATS[$format]) ? 'checked' : '' ?>>
                            <span><?= e($label) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <div class="form-actions">
                    <button class="btn btn-ghost btn-sm" type="submit"><?= e(t('form.save')) ?></button>
                </div>
            </form>
        </section>

        <section class="sheet-card sheet-settings-group" data-sheet-group="conversation" data-conversation-pane="model">
            <div class="mem-head"><h3><?= e(t('chat.sheet.generation')) ?></h3></div>
            <div class="sheet-context-action" data-context-action hidden>
                <p class="hint" data-context-action-text role="status"></p>
                <button class="btn btn-ghost btn-sm" type="button" data-reload-context><?= e(t('chat.model.reload_context')) ?></button>
            </div>
            <!-- modèle de CETTE conversation (pour tester), sans toucher au persona -->
            <?php
            $overrideModel = trim((string) ($conv['model_override'] ?? ''));
            $personaModel  = (string) (($persona['model'] ?? '') !== '' ? $persona['model'] : $chatModel);
            $modelIds      = array_column($models ?? [], 'id');
            ?>
            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/model-override" class="conv-model" data-model-override>
                <input type="hidden" name="_token" value="<?= e($token) ?>">
                <label class="conv-model-label" for="conv-model"><?= e(t('chat.model.label')) ?></label>
                <div class="conv-model-row">
                    <select id="conv-model" name="model" class="input conv-model-select">
                        <option value=""><?= e(t('chat.model.persona_default', ['model' => $personaModel !== '' ? $personaModel : t('chat.persona.model_global')])) ?></option>
                        <?php foreach ($models ?? [] as $mo): ?>
                            <option value="<?= e((string) $mo['id']) ?>" <?= $overrideModel === (string) $mo['id'] ? 'selected' : '' ?>><?= e(($mo['fav'] ? '★ ' : '') . $mo['id']) ?></option>
                        <?php endforeach; ?>
                        <?php if ($overrideModel !== '' && !in_array($overrideModel, $modelIds, true)): ?>
                            <option value="<?= e($overrideModel) ?>" selected><?= e($overrideModel) ?></option>
                        <?php endif; ?>
                    </select>
                    <button type="button" class="btn btn-ghost btn-sm conv-model-reset" data-model-reset <?= $overrideModel === '' ? 'hidden' : '' ?>><?= e(t('chat.model.reset')) ?></button>
                </div>
                <p class="hint conv-model-legend" data-model-vision-hint hidden><?= e(t('chat.model.vision_legend')) ?></p>
                <p class="hint" data-model-hint><?= e($overrideModel !== '' ? t('chat.model.hint_on') : t('chat.model.hint_off')) ?></p>
                <noscript><button class="btn btn-ghost btn-sm" type="submit"><?= e(t('chat.sheet.save')) ?></button></noscript>
            </form>

            <section class="lms-status" data-lms-status data-state="loading">
                <span class="lms-dot"></span>
                <span class="lms-text"><?= e(t('chat.lms.checking')) ?></span>
                <button type="button" class="lms-refresh" data-lms-refresh aria-label="<?= e(t('chat.lms.refresh')) ?>">&#8635;</button>
            </section>

            <div><!-- chargement du modèle : bouton et progression (masquée par le JS) -->
            <div class="lms-actions">
                <button type="button" class="btn btn-ghost btn-sm" data-load-model>
                    <svg viewBox="0 0 24 24" class="ico"><path d="M12 4v10m0 0 4-4m-4 4-4-4M5 18h14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    <span data-load-label><?= e(t('js.lms.load_now')) ?></span>
                </button>
            </div>

            <div class="lms-progress" data-lms-progress hidden>
                <ol class="lms-steps" data-lms-steps>
                    <li data-step="server"><span class="n">1</span><span><?= e(t('chat.lms.step_server')) ?></span></li>
                    <li data-step="purge"><span class="n">2</span><span><?= e(t('chat.lms.step_purge')) ?></span></li>
                    <li data-step="request"><span class="n">3</span><span><?= e(t('chat.lms.step_request')) ?></span></li>
                    <li data-step="loading"><span class="n">4</span><span><?= e(t('chat.lms.step_loading')) ?></span></li>
                    <li data-step="ready"><span class="n">5</span><span><?= e(t('chat.lms.step_ready')) ?></span></li>
                </ol>
                <p class="lms-timer" data-lms-timer><?= e(t('chat.lms.timer_zero')) ?></p>
                <p class="hint lms-purged" data-lms-purged hidden></p>
            </div>
            <!-- échec du chargement : explication claire + message brut de LM Studio -->
            <div class="lms-error" data-lms-error role="alert" hidden>
                <p class="lms-error-hint" data-lms-error-hint></p>
                <details class="lms-error-more">
                    <summary><?= e(t('chat.lms.error_detail')) ?></summary>
                    <p data-lms-error-detail></p>
                </details>
                <button type="button" class="btn btn-ghost btn-sm" data-lms-error-reset hidden><?= e(t('chat.lms.error_reset')) ?></button>
            </div>
            </div>

            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/reasoning" class="sheet-settings-form">
                <input type="hidden" name="_token" value="<?= e($token) ?>">
                <label class="field">
                    <span><?= e(t('settings.chat.reasoning')) ?></span>
                    <select class="input" name="reasoning_effort">
                        <?php
                        $reasoningLabels = chat_reasoning_labels();
                        $inheritedEffort = chat_reasoning_effort($persona['reasoning_effort']) ?: setting('chat_reasoning_effort', 'none');
                        ?>
                        <option value=""><?= e(t('chat.reasoning_inherit')) ?></option>
                        <?php foreach ($reasoningLabels as $effort => $label): ?>
                            <option value="<?= $effort ?>" <?= $conv['reasoning_effort'] === $effort ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($conv['reasoning_effort'] === ''): ?>
                        <small><?= e(t('chat.reasoning_inherited_level', ['level' => $reasoningLabels[$inheritedEffort] ?? $reasoningLabels['none']])) ?></small>
                    <?php endif; ?>
                </label>
                <div class="form-actions">
                    <button class="btn btn-ghost btn-sm" type="submit"><?= e(t('form.save')) ?></button>
                </div>
            </form>

            <!-- réglages du personnage : communs à toutes ses conversations -->
            <section class="persona-summary">
                <div class="mem-head">
                    <h3><?= e(t('chat.persona.title')) ?></h3>
                    <a class="mini" href="/p/<?= e((string) $persona['slug']) ?>/edit#ia"><?= e(t('chat.persona.edit')) ?></a>
                </div>
                <p class="perso-line">
                    <b><?= e($model !== '' ? $model : t('chat.persona.model_global')) ?></b>
                    <span><?= e(t('chat.persona.temperature', ['value' => fmt_number((float) $conv['temperature'], 2, false)])) ?></span>
                    <span data-persona-max-tokens><?= e(t('chat.persona.max_tokens', ['count' => (int) $conv['max_tokens']])) ?></span>
                    <span><?= e(t('chat.persona.window', ['size' => fmt_number((int) $conv['context_window'])])) ?></span>
                </p>
                <?php $personaDirective = trim((string) ($persona['directive'] ?? '')); ?>
                <?php if ($personaDirective !== ''): ?>
                    <p class="hint perso-directive"><?= e(t('chat.persona.directive', ['text' => mb_substr($personaDirective, 0, 160)])) ?></p>
                <?php endif; ?>
            </section>
        </section>

        <section class="sheet-card sheet-settings-group" data-sheet-group="conversation" data-conversation-pane="options">
            <div class="mem-head"><h3><?= e(t('chat.sheet.manage')) ?></h3></div>
            <!-- exporter toute la conversation (texte, Markdown, page imprimable → PDF) -->
            <section class="recall-box export-box">
                <div class="mem-head">
                    <h3><?= e(t('export.sheet.title')) ?></h3>
                </div>
                <p class="fact-hint"><?= e(t('export.sheet.hint')) ?></p>
                <div class="form-actions">
                    <a class="btn btn-ghost btn-sm" href="/chat/<?= (int) $conv['id'] ?>/export.txt" download data-export="txt"><?= e(t('export.sheet.txt')) ?></a>
                    <a class="btn btn-ghost btn-sm" href="/chat/<?= (int) $conv['id'] ?>/export.md" download data-export="md"><?= e(t('export.sheet.md')) ?></a>
                    <a class="btn btn-ghost btn-sm" href="/chat/<?= (int) $conv['id'] ?>/print?auto=1" data-export="pdf"
                       title="<?= e(t('export.sheet.pdf_title')) ?>"><?= e(t('export.sheet.pdf')) ?></a>
                </div>
            </section>

            <!-- renommer / supprimer -->
            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/rename" class="rename-row">
                <input type="hidden" name="_token" value="<?= e($token) ?>">
                <input class="input" type="text" name="title" value="<?= e((string) $conv['title']) ?>" aria-label="<?= e(t('chat.rename.label')) ?>">
                <button class="btn btn-ghost btn-sm" type="submit"><?= e(t('chat.rename.submit')) ?></button>
            </form>

            <form method="post" action="/chat/<?= (int) $conv['id'] ?>/delete" data-confirm="<?= e(t('chat.delete.confirm')) ?>" class="chat-danger">
                <input type="hidden" name="_token" value="<?= e($token) ?>">
                <button class="btn btn-danger-ghost btn-block" type="submit">
                    <svg viewBox="0 0 24 24" class="ico"><path d="M6 7h12M9 7V5h6v2m-8 0 1 13h8l1-13" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/></svg>
                    <?= e(t('chat.delete.submit')) . "\n" ?>
                </button>
            </form>
        </section>
    </div>
</aside>

<div class="modal" id="fb-modal" hidden>
    <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="fb-title">
        <header class="modal-head">
            <h2 id="fb-title"><?= e(t('chat.fallback.title')) ?></h2>
            <button type="button" class="icon-btn btn-close" data-fb-wait aria-label="<?= e(t('common.close')) ?>">&times;</button>
        </header>
        <p class="fb-msg" data-fb-msg></p>
        <p class="fb-hint"><?= e(t('chat.fallback.hint')) ?></p>
        <div class="form-actions">
            <button type="button" class="btn btn-ghost" data-fb-wait><?= e(t('chat.fallback.wait')) ?></button>
            <button type="button" class="btn btn-primary" data-fb-use><?= e(t('chat.fallback.use')) ?></button>
        </div>
    </div>
</div>
