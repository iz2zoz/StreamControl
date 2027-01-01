using System.Windows;
using System.Windows.Controls;

namespace StreamControl.Agent;
public partial class MainWindow
{
    private bool RemoteOverrideAllowed()=>!_closed&&!_blocked&&!_scheduleRevoked&&!_scheduleFault&&
        _obsSettings.IsConfigured&&_obsSettings.RemoteEnabled&&_obsSettings.RemoteOverrideEnabled;
    private static string OverrideLabel(string mode)=>mode switch{
        "hold"=>"AVVIO SOSPESO","start"=>"AVVIO MANUALE","rearm"=>"RIPRESA","extend"=>"PROLUNGAMENTO","stop"=>"STOP MANUALE","fault"=>"VERIFICA NECESSARIA",_=>mode};
    private bool OverrideStillDue(ScheduledEvent e,string phase)
    {
        if(_schedule.Override is not {} o||!o.Matches(e)||o.Mode is "hold" or "fault")return false;
        long now=UtcNow(),due=OverrideRules.Due(_schedule,e,phase);
        return now>=due&&now-due<=(phase is "prepare" or "start"?180:phase=="stop"?(o.Mode=="stop"?60:300):120)&&
            (phase is not ("prepare" or "start")||now<o.Until);
    }
    private OverrideRequest? HandleOverrideCommand(ScheduleReply reply,bool clockOk)
    {
        if(reply.OverrideCommand is not {} cmd||!OverrideRules.Hex(cmd.Id)||_schedule.OverrideReceipt?.Id==cmd.Id)return null;
        long now=UtcNow();
        var next=_schedule;string code;
        var ev=_schedule.Plan.FirstOrDefault(e=>e.Id==cmd.EventId&&e.Revision==cmd.Revision);
        if(!RemoteOverrideAllowed()||!clockOk)code="disabled";
        else if(cmd.ExpiresAt<=now||cmd.ExpiresAt>reply.ServerAt+60)code="expired";
        else if(!OverrideRules.Hex(cmd.Expected)||cmd.Expected!=_schedule.OverrideToken||ev is null)code="changed";
        else if(_obsBusy||_scheduleActionBusy)code="busy";
        else if(cmd.Action=="retry_now"&&cmd.Minutes==0){
            code=OverrideRules.RetryReason(_schedule,ev,now,clockOk);
            if(code=="accepted")return cmd;
        }else (next,code)=OverrideRules.Apply(_schedule,ev,cmd.Action,cmd.Minutes,now,clockOk);
        if(code=="lease")code="not_allowed";else if(code=="too_early")code="expired";
        // Persist the command receipt and the override in the SAME SQLite commit.
        // Retrying delivery cannot reapply an accepted command.
        if(SaveSchedule(next with{OverrideReceipt=new(cmd.Id,code=="accepted"?"accepted":"rejected",code)})){
            ObsActionText.Text="Override web: "+CodeLabel(code);
            RefreshObs();RefreshScheduleUi();
        }
        return null;
    }
    private void OverrideSelection_Changed(object sender,SelectionChangedEventArgs e)=>RefreshOverrideButtons();
    private void RefreshOverrideButtons()
    {
        if(OverrideExtendButton is null||OverrideMinutesBox is null||ScheduleEventList is null)return;
        var row=ScheduleEventList.SelectedItem as ScheduleRow;
        var ev=row is null?null:_schedule.Plan.FirstOrDefault(x=>x.Id==row.Id&&x.Revision==row.Revision);
        bool ready=!_closed&&!_obsBusy&&!_scheduleActionBusy&&!_scheduleFault&&!_scheduleRevoked&&!_blocked&&_scheduleStore is not null&&_scheduleClockOk&&ev is not null;
        string reason=row is null?"Seleziona un evento.":ev is null?"Evento non ancora eseguibile: verifica preparazione YouTube e sincronizzazione.":
            _scheduleFault?"Cache non valida.":_scheduleRevoked||_blocked?"Regia non autorizzata.":!_scheduleClockOk?"Orologio non allineato.":
            _obsBusy||_scheduleActionBusy?"Operazione OBS in corso.":!_obsSettings.IsConfigured?"Configura OBS in Setup.":"";
        ready=ready&&_obsSettings.IsConfigured;
        int.TryParse((OverrideMinutesBox.SelectedItem as ComboBoxItem)?.Tag?.ToString(),out int minutes);
        string Result(string action,int duration=0)=>ready?OverrideRules.Apply(_schedule,ev!,action,duration,UtcNow(),_scheduleClockOk).Code:"not_allowed";
        bool Permitted(string action,int duration=0)=>Result(action,duration)=="accepted";
        OverrideHoldButton.IsEnabled=Permitted("hold");
        OverrideStartButton.IsEnabled=Permitted("start_now");
        OverrideStopButton.IsEnabled=Permitted("stop_now");
        OverrideResumeButton.IsEnabled=Permitted("resume");
        OverrideExtendButton.IsEnabled=Permitted("extend",minutes);
        string retry=ready?OverrideRules.RetryReason(_schedule,ev!,UtcNow(),_scheduleClockOk):"not_allowed";
        OverrideRetryButton.IsEnabled=retry=="accepted"&&!_scheduleSyncing;
        if(OverrideStatusText is not null){
            if(reason.Length>0)OverrideStatusText.Text=reason;
            else if(retry=="accepted")OverrideStatusText.Text="Avvio precedente non riuscito. Dopo aver corretto OBS, usa Recupera e avvia. Il termine previsto non cambia.";
            else if(ev!.Canceled&&!ev.Consumed)OverrideStatusText.Text="Evento annullato.";
            else if(_schedule.Journal.Any(r=>r.EventId==ev.Id&&(r.Outcome is "failed" or "uncertain" or "skipped"))&&!OverrideStopButton.IsEnabled)
                OverrideStatusText.Text="Recupero: "+CodeLabel(retry)+". Disponibile con AUTO attivo, nella finestra prevista e senza uno start riuscito o incerto.";
            else if(_schedule.Result(ev,"close") is not null||_schedule.Result(ev,"stop") is not null||UtcNow()>=ev.StopAt&&_schedule.Override?.Matches(ev)!=true&&_schedule.Result(ev,"start") is null)
                OverrideStatusText.Text="Evento concluso o scaduto. Riprogrammalo dalla webapp.";
            else if(OverrideStartButton.IsEnabled&&UtcNow()<ev.PrepareAt-OverrideRules.EarlyWindow)
                OverrideStatusText.Text="Avvio anticipato disponibile: esecuzione ora per la durata encoder prevista. Non ripartirà alla vecchia data.";
            else if(!OverrideStartButton.IsEnabled&&!OverrideStopButton.IsEnabled&&!OverrideExtendButton.IsEnabled)
                OverrideStatusText.Text="Avvio: "+CodeLabel(Result("start_now"))+" · Stop: "+CodeLabel(Result("stop_now"))+".";
            else OverrideStatusText.Text="Azioni disponibili in base alla fase dell’evento.";
        }
    }
    private async void Override_Click(object sender,RoutedEventArgs e)
    {
        if(sender is not Button button||button.Tag is not string action||_scheduleStore is null||_scheduleFault||_scheduleRevoked||_blocked||!_obsSettings.IsConfigured||
           _obsBusy||_scheduleActionBusy||ScheduleEventList.SelectedItem is not ScheduleRow row)return;
        var ev=_schedule.Plan.FirstOrDefault(x=>x.Id==row.Id&&x.Revision==row.Revision);
        if(ev is null){MessageBox.Show(this,"Seleziona un evento pronto per l'esecuzione.");return;}
        if(action=="retry_now"){
            if(MessageBox.Show(this,"Ripetere la preparazione e avviare questa diretta? Verifica il profilo e la destinazione YouTube. Il termine previsto resta invariato; OBS deve essere chiuso o inattivo.","Recupero evento",MessageBoxButton.YesNo,MessageBoxImage.Warning)==MessageBoxResult.Yes)
                await RecoverScheduleAsync(ev.Id,ev.Revision,null);
            return;
        }
        int minutes=0;
        if(action=="extend"&&(!int.TryParse((OverrideMinutesBox.SelectedItem as ComboBoxItem)?.Tag?.ToString(),out minutes)))return;
        var token=_schedule.OverrideToken;
        var check=OverrideRules.Apply(_schedule,ev,action,minutes,UtcNow(),_scheduleClockOk);
        if(check.Code!="accepted"){MessageBox.Show(this,"Override non disponibile: "+CodeLabel(check.Code));return;}
        string timing=action=="start_now"&&UtcNow()<ev.PrepareAt-OverrideRules.EarlyWindow?
            "\nL’evento sarà eseguito ora per la durata encoder prevista, senza ripetersi alla data originale.":"";
        if(MessageBox.Show(this,button.Content+" — "+ev.Title+"?"+timing+"\nLa regia resta riservata a questo evento. Controlla eventuali sovrapposizioni e la chiave YouTube (anche su altre regie).",
            "Override palinsesto",MessageBoxButton.YesNo,MessageBoxImage.Warning)!=MessageBoxResult.Yes)return;
        if(_closed||_blocked||_scheduleRevoked||!_obsSettings.IsConfigured||_obsBusy||_scheduleActionBusy||token!=_schedule.OverrideToken||!_schedule.Plan.Any(x=>x.Id==ev.Id&&x.Revision==ev.Revision))return;
        var (next,code)=OverrideRules.Apply(_schedule,ev,action,minutes,UtcNow(),_scheduleClockOk);
        if(code!="accepted"){MessageBox.Show(this,"Override non disponibile: "+CodeLabel(code));return;}
        if(SaveSchedule(next)){RefreshScheduleUi();RefreshObs();await SyncScheduleAsync();}
    }
}
