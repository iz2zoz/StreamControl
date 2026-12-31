<?php
declare(strict_types=1);

// Navigation is a presentation layer. The destination pages still enforce their
// existing server-side authorization; no access rule is changed here.
function navGroups(string $role): array {
    $groups=[
        'programmazione'=>['label'=>'Programmazione','items'=>[
            ['id'=>'palinsesto','label'=>'Palinsesto','href'=>'palinsesto.php'],
            ['id'=>'youtube','label'=>'YouTube','href'=>'youtube.php'],
        ]],
        'live'=>['label'=>'Controllo live','items'=>[
            ['id'=>'multiview','label'=>'Multiview','href'=>'multiview.php'],
            ['id'=>'switcher','label'=>'Regia live','href'=>'switcher.php'],
        ]],
        'monitoraggio'=>['label'=>'Monitoraggio','items'=>[
            ['id'=>'alerts','label'=>'Allarmi','href'=>'alerts.php'],
            ['id'=>'reports','label'=>'Storico','href'=>'reports.php'],
        ]],
    ];
    if(in_array($role,['admin','operator'],true)){
        $groups['setup']=['label'=>'Setup','items'=>[
            ['id'=>'system_setup','label'=>'Setup sistema','href'=>'system_setup.php'],
        ]];
        if($role==='admin')array_push($groups['setup']['items'],
            ['id'=>'updates','label'=>'Aggiornamenti','href'=>'updates.php'],
            ['id'=>'backup','label'=>'Backup','href'=>'backup.php'],
            ['id'=>'audit','label'=>'Registro','href'=>'index.php?view=audit'],
            ['id'=>'users','label'=>'Utenti','href'=>'users.php']);
    }
    return $groups;
}

// Preserve the highlighted section even on secondary pages or filtered views.
function navPage(string $script,mixed $view=null): array {
    $file=basename($script);
    return match($file){
        'index.php',''=>[$view==='audit'?'audit':'regie','page'],
        'obs.php'=>['regie','location'],
        'override.php'=>['palinsesto','location'],
        'pairings.php','alerts_setup.php'=>['system_setup','location'],
        default=>[pathinfo($file,PATHINFO_FILENAME),'page'],
    };
}

// Keep the badge independent from the full alert scan. Never run migrations,
// trigger notifications or change settings from the common navigation.
function navAlertCount(): ?int {
    try {
        return (int)q('SELECT COUNT(*) FROM sc_alert_incidents i WHERE i.active_key IS NOT NULL AND NOT EXISTS(SELECT 1 FROM sc_alert_ack k WHERE k.incident_id=i.id)')->fetchColumn();
    }catch(Throwable $e){
        // A newly installed or not-yet-migrated alert schema is not an excuse
        // to disable navigation or pretend there are zero incidents.
        return null;
    }
}
function navBadge(?int $count): void {
    $description=$count===null?'Numero di allarmi non disponibile':$count.' allarmi attivi';
    $label=$count===null?'?':($count>99?'99+':(string)$count);
    ?>
    <span class="nav-alert-count<?= $count===null?' is-unavailable':'' ?>" data-alert-count title="<?= e($description) ?>"<?= $count===0?' hidden':'' ?>><span data-alert-number aria-hidden="true"><?= e($label) ?></span><span class="nav-sr-only" data-alert-description><?= e($description) ?></span></span>
    <?php
}
function navLink(array $item,array $current,string $class=''): void { ?>
    <a<?= $class!==''?' class="'.e($class).'"':'' ?> href="<?= e($item['href']) ?>"<?= $item['id']===$current[0]?' aria-current="'.e($current[1]).'"':'' ?>><?= e($item['label']) ?></a>
<?php }
function renderNavigation(array $user,array $current,?int $count): void {
    $groups=navGroups((string)($user['role']??''));
    ?>
    <button class="nav-mobile-toggle" type="button" aria-controls="primary-navigation" aria-expanded="false" aria-label="Apri menu" data-nav-toggle>
        <span class="nav-menu-icon" aria-hidden="true"><span></span><span></span><span></span></span>
        <?php navBadge($count); ?>
    </button>
    <nav id="primary-navigation" class="primary-nav" aria-label="Navigazione principale" data-primary-nav>
        <?php navLink(['id'=>'regie','label'=>'Regie','href'=>'index.php'],$current,'nav-top-link'); ?>
        <?php foreach($groups as $id=>$group): $active=in_array($current[0],array_column($group['items'],'id'),true); ?>
        <details class="nav-group<?= $active?' is-current':'' ?>" data-nav-group="<?= e($id) ?>">
            <summary><span><?= e($group['label']) ?><?= $active?'<span class="nav-sr-only"> (sezione corrente)</span>':'' ?></span><?php if($id==='monitoraggio')navBadge($count); ?></summary>
            <div class="nav-dropdown">
                <?php foreach($group['items'] as $item)navLink($item,$current); ?>
            </div>
        </details>
        <?php endforeach; ?>
    </nav>
    <details class="nav-group nav-account<?= $current[0]==='account'?' is-current':'' ?>" data-nav-group="account">
        <summary aria-label="Menu account" title="Menu account"><span class="nav-user-icon" aria-hidden="true"></span></summary>
        <div class="nav-dropdown">
            <?php navLink(['id'=>'account','label'=>'Il mio account','href'=>'account.php'],$current); ?>
            <form method="post" action="index.php" class="nav-logout"><?= csrfField() ?><input type="hidden" name="action" value="logout"><button type="submit">Esci</button></form>
        </div>
    </details>
<?php }
