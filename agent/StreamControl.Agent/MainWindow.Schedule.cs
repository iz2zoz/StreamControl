using System.Diagnostics;
using System.Net;
using System.Windows;
using System.Windows.Threading;

namespace StreamControl.Agent;
public partial class MainWindow
{
    private readonly DispatcherTimer _scheduleTimer=new(){Interval=TimeSpan.FromSeconds(1)};
    private readonly DispatcherTimer _scheduleSyncTimer=new(){Interval=TimeSpan.FromSeconds(30)};
    private ScheduleStore? _scheduleStore;
    private ScheduleState _schedule=new();
    private bool _scheduleSyncing,_scheduleActionBusy,_scheduleFault,_scheduleClockOk=true,_scheduleRevoked;
    private long _clockTick;
    private long _clockWall;
    private string _scheduleSyncMessage="In attesa di sincronizzazione.";
    private sealed record ScheduleRow(string Id,int Revision,string Summary);
    private static long UtcNow()=>DateTimeOffset.UtcNow.ToUnixTimeSeconds();
    private static string LocalAt(long epoch,string format="dd/MM HH:mm:ss")
        =>DateTimeOffset.FromUnixTimeSeconds(epoch).ToLocalTime().ToString(format);
    private bool ScheduleReserved=>!_scheduleFault&&_schedule.Plan.Any(e=>_schedule.Reserved(e));
    private void InitializeScheduler()
    {
        ScheduleRangeBox.ItemsSource=new[]{"Oggi","7 giorni","30 giorni"};
        ScheduleRangeBox.SelectedIndex=1;
        _scheduleTimer.Tick+=async (_,_)=>await ScheduleTickAsync();
        _scheduleSyncTimer.Tick+=async (_,_)=>await SyncScheduleAsync();
        _scheduleTimer.Start();_scheduleSyncTimer.Start();
        OpenScheduleStore();
        _=SyncScheduleAsync();
    }
    private void OpenScheduleStore()
    {
        _scheduleStore?.Dispose();_scheduleStore=null;_schedule=new();
        _scheduleFault=false;_scheduleClockOk=true;_scheduleRevoked=false;
        _clockTick=Stopwatch.GetTimestamp();_clockWall=DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
        _scheduleSyncMessage="In attesa di sincronizzazione.";
        if(_credentials is not null){
            try{
                _scheduleStore=ScheduleStore.ForAgent(_credentials.Server,_credentials.AgentId);
                _schedule=_scheduleStore.Load().Recover(UtcNow());
                if(_schedule.LastSync>UtcNow()+5){_scheduleClockOk=false;_schedule=_schedule with{LeaseUntil=0};}
                _scheduleStore.Save(_schedule);
            }catch{_scheduleFault=true;_scheduleSyncMessage="Cache SQLite non utilizzabile. Automazione bloccata; verifica i dati locali.";}
        }
        RefreshScheduleUi();
    }
    private bool SaveSchedule(ScheduleState next)
    {
        if(_scheduleStore is null||_scheduleFault)return false;
        try{_scheduleStore.Save(next);_schedule=next;return true;}
        catch{
            _scheduleFault=true;
            _scheduleSyncMessage="Scrittura SQLite fallita. Automazione bloccata; verifica OBS manualmente.";
            RefreshScheduleUi();return false;
        }
    }
    private void RevokeSchedule()
    {
        _scheduleRevoked=true;
        if(_scheduleStore is not null&&!_scheduleFault)SaveSchedule(_schedule with{Enabled=false,LeaseUntil=0});
        _scheduleSyncMessage="Credenziale revocata. Nuove dirette disabilitate; verifica eventuale diretta già attiva.";
        RefreshScheduleUi();
    }
    private async Task SyncScheduleAsync()
    {
        if(_closed||_blocked||_scheduleRevoked||_scheduleFault||_scheduleSyncing||_credentials is null||_scheduleStore is null)return;
        var credentials=_credentials;
        var store=_scheduleStore;
        _scheduleSyncing=true;
        OverrideRequest? recovery=null;
        try{
            var t0=Stopwatch.GetTimestamp();
            var reply=await _api.SyncScheduleAsync(credentials,_schedule,_stop.Token,RemoteOverrideAllowed());
            if(_closed||!ReferenceEquals(store,_scheduleStore)||!ReferenceEquals(credentials,_credentials)||_scheduleRevoked)return;
            long now=UtcNow();
            var elapsed=Stopwatch.GetElapsedTime(t0).TotalSeconds;
            // Do not trust a stale/slow server timestamp for authorizing new starts.
            bool clockOk=elapsed<=5&&Math.Abs(now-reply.ServerAt)<=5;
            _scheduleClockOk=clockOk;
            _clockTick=Stopwatch.GetTimestamp();_clockWall=DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
            var next=ScheduleRules.Merge(_schedule,reply,now,clockOk);
            if(SaveSchedule(next)){
                recovery=HandleOverrideCommand(reply,clockOk);
                _scheduleSyncMessage=clockOk?"Palinsesto sincronizzato.":"Orologio non allineato al server. Verifica NTP.";
                var interval=TimeSpan.FromSeconds(reply.Events is not null||reply.OverrideCommand is not null?3:RemoteOverrideAllowed()?5:30);
                if(_scheduleSyncTimer.Interval!=interval){_scheduleSyncTimer.Stop();_scheduleSyncTimer.Interval=interval;_scheduleSyncTimer.Start();}
            }
        }catch(ApiException ex) when(ex.Status==HttpStatusCode.Unauthorized){
            if(ReferenceEquals(store,_scheduleStore)&&ReferenceEquals(credentials,_credentials))RevokeSchedule();
        }catch(ApiException ex) when(ex.Status==HttpStatusCode.NotFound){
            if(ReferenceEquals(store,_scheduleStore))_scheduleSyncMessage="Il server non supporta ancora lo scheduler.";
        }catch(Exception ex) when(ex is InvalidDataException or System.Text.Json.JsonException || (ex is ApiException a && (a.Status==HttpStatusCode.BadRequest||a.Status==HttpStatusCode.Conflict))){
            if(ReferenceEquals(store,_scheduleStore)){SaveSchedule(_schedule with{LeaseUntil=0});_scheduleSyncMessage="Palinsesto non valido o revisione arretrata. Nuovi avvii bloccati.";}
        }catch{
            if(ReferenceEquals(store,_scheduleStore))_scheduleSyncMessage="Server non raggiungibile. Si usa il palinsesto già ricevuto.";
        }finally{_scheduleSyncing=false;if(!_closed)RefreshScheduleUi();}
        if(recovery is not null)await RecoverScheduleAsync(recovery.EventId,recovery.Revision,recovery);
    }
    private void CheckScheduleClock()
    {
        long wall=DateTimeOffset.UtcNow.ToUnixTimeMilliseconds(),tick=Stopwatch.GetTimestamp();
        if(_clockTick!=0&&Math.Abs(wall-_clockWall-Stopwatch.GetElapsedTime(_clockTick,tick).TotalMilliseconds)>5000){
            _scheduleClockOk=false;SaveSchedule(_schedule with{LeaseUntil=0});
            _scheduleSyncMessage="Salto dell'orologio: automazione in pausa fino alla verifica con il server.";
            _=SyncScheduleAsync();
        }
        _clockTick=tick;_clockWall=wall;
    }
    private async Task ScheduleTickAsync()
    {
        if(_closed)return;
        CheckScheduleClock();
        RefreshScheduleUi();
        if(_scheduleStore is null||_scheduleFault||_scheduleActionBusy||_obsBusy)return;
        for(int i=0;i<8;i++){
            var decision=ScheduleRules.Next(_schedule,UtcNow(),_scheduleClockOk);
            if(decision is null)return;
            var e=decision.Event;var phase=decision.Phase;
            if(decision.SkipCode is string skip){
                var skipped=_schedule.Put(new(e.Id,e.Revision,phase,"skipped",skip,UtcNow()));
                if(!SaveSchedule(OverrideRules.Complete(skipped,e,phase,"skipped",skip)))return;
                continue;
            }
            // Fresh local authorization for new starts. Previously owned stops may
            // finish independently even when the new-start consent/lease expires.
            if((phase is "prepare" or "start")&&(_scheduleRevoked||_blocked||_credentials is null))return;
            _scheduleActionBusy=true;_obsBusy=true;
            RefreshObs();RefreshScheduleUi();
            try{
                if(_obsProbeTask is {IsCompleted:false})await _obsProbeTask;
                if(_closed)return;
                // Snapshot/consent may have changed while awaiting the probe.
                var fresh=ScheduleRules.Next(_schedule,UtcNow(),_scheduleClockOk);
                if(fresh is null||fresh.Event.Id!=e.Id||fresh.Event.Revision!=e.Revision||fresh.Phase!=phase||fresh.SkipCode is not null||fresh.OverrideTiming!=decision.OverrideTiming)continue;
                if((phase is "prepare" or "start")&&(_scheduleRevoked||_blocked||_credentials is null))continue;
                var overrideToken=_schedule.OverrideToken;
                if(!SaveSchedule(_schedule.Put(new(e.Id,e.Revision,phase,"running","verified",UtcNow()))))return;
                var prepared=_schedule.Result(e,"prepare")?.Proof;
                var started=_schedule.Result(e,"start")?.Proof;
                ObsActionText.Text="Palinsesto: "+e.Title+" · "+PhaseLabel(phase)+"…";
                var outcome=await ObsController.ScheduledAsync(_obsSettings,e,phase,prepared,started,_stop.Token,
                    ()=>!_closed&&!_scheduleRevoked&&!_blocked&&_scheduleClockOk&&!_scheduleFault&&_schedule.Enabled&&ScheduleRules.LeaseValid(_schedule,UtcNow()),
                    decision.OverrideTiming,()=>!_closed&&!_scheduleFault&&_scheduleClockOk&&_schedule.OverrideToken==overrideToken&&
                        _schedule.Override?.Matches(e)==true&&OverrideStillDue(e,phase));
                if(_closed)return;
                var completed=_schedule.Put(new(e.Id,e.Revision,phase,outcome.Outcome,outcome.Code,UtcNow(),outcome.Proof));
                if(SaveSchedule(OverrideRules.Complete(completed,e,phase,outcome.Outcome,outcome.Code)))
                    ObsActionText.Text="Palinsesto: "+e.Title+" · "+PhaseLabel(phase)+" — "+OutcomeLabel(outcome.Outcome);
                await ObserveObsAsync();
                _=SyncScheduleAsync();
            }catch{
                if(!_closed)SaveSchedule(OverrideRules.Complete(_schedule.Put(new(e.Id,e.Revision,phase,"uncertain","error",UtcNow())),e,phase,"uncertain","error"));
            }finally{_scheduleActionBusy=false;_obsBusy=false;if(!_closed){RefreshObs();RefreshScheduleUi();}}
            return;
        }
        RefreshScheduleUi();
    }
    private static string PhaseLabel(string phase)=>phase switch{"prepare"=>"Prepara OBS","start"=>"Start","stop"=>"Stop","close"=>"Chiusura",_=>phase};
    private static string OutcomeLabel(string? outcome)=>outcome switch{"ok"=>"OK","failed"=>"Fallito","skipped"=>"Saltato","uncertain"=>"Da verificare","running"=>"In corso",_=>"In attesa"};
    private static string CodeLabel(string code)=>code switch{
        "verified"=>"verificato","already"=>"già fermo/chiuso","not_allowed"=>"condizioni di sicurezza","connection"=>"connessione OBS",
        "timeout"=>"tempo scaduto","error"=>"errore locale","changed"=>"stato/configurazione cambiati","disabled"=>"nuovi avvii sospesi",
        "expired"=>"finestra scaduta","dependency"=>"fase precedente non riuscita","lease"=>"cache scaduta","manual"=>"controllo manuale",
        "canceled"=>"annullato","not_owned"=>"istanza/stream non riconosciuto","interrupted"=>"riavvio, esito incerto","keep_open"=>"lasciato aperto",
        "clock"=>"orologio non verificato","too_early"=>"sospensione disponibile nelle 2 ore prima della preparazione","conflict"=>"regia riservata","accepted"=>"richiesta acquisita","busy"=>"regia occupata",_=>code};
    private void RefreshScheduleUi()
    {
        if(_closed||ScheduleEventList is null)return;
        long now=UtcNow();
        bool available=_scheduleStore is not null&&!_scheduleFault;
        ScheduleModeText.Text=_scheduleFault?"ERRORE CACHE — automazione bloccata":!available?"Non associato":
            !_scheduleClockOk?"OROLOGIO — automazione sospesa":_scheduleRevoked?"REVOCATO — nuovi avvii sospesi":
            _schedule.Enabled?(ScheduleRules.LeaseValid(_schedule,now)?"AUTO — nuovi avvii abilitati":"AUTO — cache scaduta, nessun nuovo avvio"):"MANUALE / PAUSA — nuovi avvii sospesi";
        ScheduleModeText.Foreground=_schedule.Override is null
            ?(System.Windows.Media.Brush)FindResource("AccentBrush"):System.Windows.Media.Brushes.Orange;
        if(_schedule.Override is {} active){
            var ev=_schedule.Plan.FirstOrDefault(active.Matches);
            ScheduleModeText.Text+=" · OVERRIDE "+OverrideLabel(active.Mode)+" — "+(ev?.Title??active.EventId);
        }
        ScheduleSyncText.Text=_scheduleSyncMessage+(_schedule.LastSync>0?"\nUltimo sync: "+LocalAt(_schedule.LastSync)+
            " · Revisione "+_schedule.Revision+(_schedule.LeaseUntil>0?" · nuovi avvii fino al "+LocalAt(_schedule.LeaseUntil):""):"");
        ScheduleToggleButton.Content=_schedule.Enabled?"Sospendi nuovi avvii":"Abilita automazione";
        ScheduleToggleButton.IsEnabled=available&&!_scheduleRevoked&&!_scheduleActionBusy;
        ScheduleManualButton.IsEnabled=available&&!_scheduleActionBusy;
        ScheduleSyncButton.IsEnabled=available&&!_scheduleSyncing&&!_scheduleRevoked&&!_blocked;
        ScheduleSkipButton.IsEnabled=available&&!_scheduleActionBusy;
        var next=_schedule.Plan.Where(e=>!e.Canceled&&(!e.RetryOnly||_schedule.Override?.Matches(e)==true)).SelectMany(e=>ScheduleRules.Phases.Where(p=>_schedule.Result(e,p) is null).Select(p=>(Event:e,Phase:p,Due:OverrideRules.Due(_schedule,e,p)))).Where(v=>v.Due!=long.MaxValue).OrderBy(v=>v.Due).FirstOrDefault();
        ScheduleNextText.Text=next.Event is null?"Nessuna prossima operazione.":"Prossima: "+next.Event.Title+" · "+PhaseLabel(next.Phase)+" · "+LocalAt(next.Due)+
            (next.Due>now?" (tra "+TimeSpan.FromSeconds(next.Due-now).ToString(@"d\.hh\:mm\:ss")+")":" (scaduta/in corso)");
        var start=DateTimeOffset.Now.Date;
        int range=ScheduleRangeBox.SelectedIndex switch{0=>1,2=>30,_=>7};
        var from=new DateTimeOffset(start).ToUnixTimeSeconds();var to=new DateTimeOffset(start.AddDays(range)).ToUnixTimeSeconds();
        var rows=_schedule.Plan.Concat(_schedule.Waiting).Where(e=>(!e.Archived&&e.StartAt<to&&e.EndAt>=from)||_schedule.Reserved(e)).OrderBy(e=>e.StartAt).Select(e=>{
            bool pending=_schedule.Waiting.Any(x=>x.Id==e.Id);
            // One compact row per occurrence. Technical phases stay in the
            // scheduler journal and the next-operation indicator above.
            string status=e.RetryOnly&&_schedule.Override?.Matches(e)!=true?" · Recupero manuale":e.Consumed?" · GIÀ ESEGUITO / INTERVENUTO":e.Canceled?" · ANNULLATO":pending?" · YouTube in preparazione":"";
            if(_schedule.Override?.Matches(e)==true)status+=" · OVERRIDE "+OverrideLabel(_schedule.Override.Mode);
            if(!e.Canceled&&!pending&&ScheduleRules.Phases.Any(phase=>_schedule.Result(e,phase) is {Outcome:"failed" or "uncertain"}))
                status+=" · Da verificare";
            return new ScheduleRow(e.Id,e.Revision,LocalAt(e.StartAt,"dd/MM/yyyy HH:mm")+" – "+
                LocalAt(e.EndAt,DateTimeOffset.FromUnixTimeSeconds(e.StartAt).ToLocalTime().Date==DateTimeOffset.FromUnixTimeSeconds(e.EndAt).ToLocalTime().Date?"HH:mm":"dd/MM/yyyy HH:mm")+
                "  ·  "+e.Title+status);
        }).ToArray();
        if(ScheduleEventList.ItemsSource is not ScheduleRow[] previous||!previous.SequenceEqual(rows)){
            var selected=ScheduleEventList.SelectedItem as ScheduleRow;
            ScheduleEventList.ItemsSource=rows;
            if(selected is not null)ScheduleEventList.SelectedItem=rows.FirstOrDefault(r=>r.Id==selected.Id&&r.Revision==selected.Revision)??rows.FirstOrDefault(r=>r.Id==selected.Id);
        }
        RefreshOverrideButtons();
    }
    private async void ScheduleSync_Click(object sender,RoutedEventArgs e)=>await SyncScheduleAsync();
    private async void ScheduleToggle_Click(object sender,RoutedEventArgs e)
    {
        if(_scheduleActionBusy||_scheduleStore is null||_scheduleRevoked)return;
        bool enable=!_schedule.Enabled;
        if(enable&&MessageBox.Show(this,"Abilitare gli avvii automatici da questo palinsesto? Verifica prima i profili OBS e la destinazione di streaming. Gli eventi già sincronizzati possono partire anche offline.","Scheduler",MessageBoxButton.YesNo,MessageBoxImage.Warning)!=MessageBoxResult.Yes)return;
        if(SaveSchedule(_schedule with{Enabled=enable})){RefreshScheduleUi();await SyncScheduleAsync();}
    }
    private async void ScheduleManual_Click(object sender,RoutedEventArgs e)
    {
        if(_scheduleActionBusy||_scheduleStore is null)return;
        if(MessageBox.Show(this,"Passare al controllo manuale? Nessuno stream verrà interrotto. Si sospendono i nuovi avvii e si annullano le fasi residue degli eventi già riservati, incluso lo stop pianificato.","Controllo manuale",MessageBoxButton.YesNo,MessageBoxImage.Warning)!=MessageBoxResult.Yes)return;
        var state=_schedule with{Enabled=false};
        foreach(var ev in state.Plan.Where(e=>state.Reserved(e)||state.Result(e,"start") is {Outcome:"ok" or "uncertain"}&&state.Result(e,"close") is null).ToArray())
            foreach(var p in ScheduleRules.Phases)
                if(state.Result(ev,p) is null)state=state.Put(new(ev.Id,ev.Revision,p,"skipped","manual",UtcNow()));
        if(state.Override is not null)state=OverrideRules.Change(state,null);
        if(SaveSchedule(state)){RefreshObs();RefreshScheduleUi();await SyncScheduleAsync();}
    }
    private async void ScheduleSkip_Click(object sender,RoutedEventArgs e)
    {
        if(_scheduleActionBusy||_obsBusy||ScheduleEventList.SelectedItem is not ScheduleRow row)return;
        var ev=_schedule.Plan.Concat(_schedule.Waiting).FirstOrDefault(x=>x.Id==row.Id&&x.Revision==row.Revision);
        if(ev is null||_schedule.Result(ev,"start") is {Outcome:"ok" or "running" or "uncertain"}){
            MessageBox.Show(this,"Evento già avviato o incerto. Usa il passaggio a controllo manuale.");return;
        }
        if(MessageBox.Show(this,"Saltare questa occorrenza sulla macchina? L'annullamento è locale e verrà riportato negli esiti.","Palinsesto",MessageBoxButton.YesNo,MessageBoxImage.Question)!=MessageBoxResult.Yes)return;
        var state=_schedule;
        foreach(var p in ScheduleRules.Phases)if(state.Result(ev,p) is null)state=state.Put(new(ev.Id,ev.Revision,p,"skipped","manual",UtcNow()));
        if(state.Override?.Matches(ev)==true)state=OverrideRules.Change(state,null);
        if(SaveSchedule(state)){RefreshObs();RefreshScheduleUi();await SyncScheduleAsync();}
    }
}
