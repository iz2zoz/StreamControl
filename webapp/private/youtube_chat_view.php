<?php
declare(strict_types=1);
// View-only partial. Confirmation means the operator checked Studio; it does
// not claim to have read or changed the remote setting using Google APIs.
function ytChatPanel(array $j,array $user,string $return='youtube'): void {
    if(!empty($j['canceled'])||($j['status']??'')==='deleted')return;
    $choice=$j['chat_enabled']??null;$id=$j['event_id'];$video=$j['broadcast_id']??null;
    $knownVideo=ytId($video,64);
    $expected=$choice===null?'unset':(string)$choice;
    $warning=ytChatWarning($j);
    $confirmed=$choice!==null&&(int)$choice===0&&!empty($j['chat_confirmed_at']);
    ?>
    <div class="yt-chat-panel" id="chat-<?= e($id) ?>">
      <div class="section-head"><strong>Chat richiesta: <?= e(ytChatLabel($choice)) ?></strong>
      <?php if($warning): ?><span class="badge stale">Da disattivare in Studio</span>
      <?php elseif($confirmed): ?><span class="badge online">Confermata dall’operatore</span>
      <?php elseif($choice===null): ?><span class="badge offline">Preferenza non salvata</span><?php endif; ?></div>
      <?php if($warning): ?><p class="hint">La chat non può essere disattivata tramite API. <?= $knownVideo?'Apri la diretta in YouTube Studio, Modifica → Personalizzazione / Chat dal vivo, togli la spunta e salva.':'Dopo la creazione del link, disattiva la chat in YouTube Studio.' ?> Lo scheduler partirà comunque.</p>
      <?php elseif($confirmed): ?><p class="hint">Verifica manuale del <?= e(localDate($j['chat_confirmed_at'])) ?>; lo stato remoto non è monitorato automaticamente.</p>
      <?php elseif($choice!==null): ?><p class="hint">Verifica la chat in YouTube Studio se necessario: il modello non può modificarla automaticamente.</p>
      <?php else: ?><p class="hint">Evento creato prima di questa funzione. Puoi registrare la preferenza senza modificare il palinsesto.</p><?php endif; ?>
      <?php if($knownVideo&&canManageRegies($user)): ?><div class="schedule-actions yt-chat-actions">
      <a class="button secondary" href="https://studio.youtube.com/video/<?= e($video) ?>/livestreaming" target="_blank" rel="noopener noreferrer">Apri YouTube Studio</a>
      <?php if($warning||$confirmed): ?><form action="youtube_chat.php" method="post"><?= csrfField() ?>
        <input type="hidden" name="id" value="<?= e($id) ?>"><input type="hidden" name="video" value="<?= e($video) ?>"><input type="hidden" name="expected_chat" value="<?= e($expected) ?>"><input type="hidden" name="return" value="<?= e($return) ?>">
        <?php if($warning): ?><button name="action" value="confirm" class="secondary" data-confirm="Confermi di aver disattivato la chat e salvato su YouTube Studio?">Confermo chat disattivata</button>
        <?php else: ?><button name="action" value="clear" class="ghost">Riapri avviso</button><?php endif; ?>
      </form><?php endif; ?></div><?php endif; ?>
      <?php if(canManageRegies($user)): ?><details><summary>Modifica preferenza per questo evento</summary>
      <form class="schedule-actions yt-chat-actions" action="youtube_chat.php" method="post"><?= csrfField() ?>
      <input type="hidden" name="id" value="<?= e($id) ?>"><input type="hidden" name="expected_chat" value="<?= e($expected) ?>"><input type="hidden" name="return" value="<?= e($return) ?>">
      <label>Chat<select name="chat"><option value="0" <?= $choice===null||(int)$choice===0?'selected':'' ?>>No</option><option value="1" <?= $choice!==null&&(int)$choice===1?'selected':'' ?> <?= !empty($j['made_for_kids'])?'disabled':'' ?>>Sì</option></select></label>
      <button name="action" value="preference" class="secondary">Salva preferenza</button></form></details><?php endif; ?>
    </div>
    <?php
}
