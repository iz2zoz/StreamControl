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
    private void HandleOverrideCommand(ScheduleReply reply,bool clockOk)
    {
        if(reply.OverrideCommand is not {} cmd||!OverrideRules.Hex(cmd.Id)||_schedule.OverrideReceipt?.Id==cmd.Id)return;
        long now=UtcNow();
        var next=_schedule;string code;
        var ev=_schedule.Plan.FirstOrDefault(e=>e.Id==cmd.EventId&&e.Revision==cmd.Revision);
        if(!RemoteOverrideAllowed()||!clockOk)code="disabled";
        else if(cmd.ExpiresAt<=now||cmd.ExpiresAt>reply.ServerAt+60)code="expired";
        else if(!OverrideRules.Hex(cmd.Expected)||cmd.Expected!=_schedule.OverrideToken||ev is null)code="changed";
        else if(_obsBusy||_scheduleActionBusy)code="busy";
        else (next,code)=OverrideRules.Apply(_schedule,ev,cmd.Action,cmd.Minutes,now,clockOk);
        // Persist the command receipt and the override in the SAME SQLite commit.
        // Retrying delivery cannot reapply an accepted command.
        if(SaveSchedule(next with{OverrideReceipt=new(cmd.Id,code=="accepted"?"accepted":"rejected",code)})){
            ObsActionText.Text="Override web: "+CodeLabel(code);
            RefreshObs();RefreshScheduleUi();
        }
    }
    private void OverrideSelection_Changed(object sender,SelectionChangedEventArgs e)=>RefreshOverrideButtons();
    private void RefreshOverrideButtons()
    {
        if(OverrideExtendButton is null||OverrideMinutesBox is null||ScheduleEventList is null)return;
        var row=ScheduleEventList.SelectedItem as ScheduleRow;
        var ev=row is null?null:_schedule.Plan.FirstOrDefault(x=>x.Id==row.Id&&x.Revision==row.Revision);
        bool ready=!_closed&&!_obsBusy&&!_scheduleActionBusy&&!_scheduleFault&&_scheduleStore is not null&&_scheduleClockOk&&ev is not null;
        int.TryParse((OverrideMinutesBox.SelectedItem as ComboBoxItem)?.Tag?.ToString(),out int minutes);
        bool Permitted(string action,int duration=0)=>ready&&OverrideRules.Apply(_schedule,ev!,action,duration,UtcNow(),_scheduleClockOk).Code=="accepted";
        OverrideHoldButton.IsEnabled=Permitted("hold");
        OverrideStartButton.IsEnabled=Permitted("start_now");
        OverrideStopButton.IsEnabled=Permitted("stop_now");
        OverrideResumeButton.IsEnabled=Permitted("resume");
        OverrideExtendButton.IsEnabled=Permitted("extend",minutes);
    }
    private async void Override_Click(object sender,RoutedEventArgs e)
    {
        if(sender is not Button button||button.Tag is not string action||_scheduleStore is null||_scheduleFault||
           _obsBusy||_scheduleActionBusy||ScheduleEventList.SelectedItem is not ScheduleRow row)return;
        var ev=_schedule.Plan.FirstOrDefault(x=>x.Id==row.Id&&x.Revision==row.Revision);
        if(ev is null){MessageBox.Show(this,"Seleziona un evento pronto per l'esecuzione.");return;}
        int minutes=0;
        if(action=="extend"&&(!int.TryParse((OverrideMinutesBox.SelectedItem as ComboBoxItem)?.Tag?.ToString(),out minutes)))return;
        var token=_schedule.OverrideToken;
        var check=OverrideRules.Apply(_schedule,ev,action,minutes,UtcNow(),_scheduleClockOk);
        if(check.Code!="accepted"){MessageBox.Show(this,"Override non disponibile: "+CodeLabel(check.Code));return;}
        if(MessageBox.Show(this,button.Content+" — "+ev.Title+"?\nLa regia resta riservata a questo evento. Controlla eventuali sovrapposizioni e la chiave YouTube (anche su altre regie).",
            "Override palinsesto",MessageBoxButton.YesNo,MessageBoxImage.Warning)!=MessageBoxResult.Yes)return;
        if(_closed||_obsBusy||_scheduleActionBusy||token!=_schedule.OverrideToken||!_schedule.Plan.Any(x=>x.Id==ev.Id&&x.Revision==ev.Revision))return;
        var (next,code)=OverrideRules.Apply(_schedule,ev,action,minutes,UtcNow(),_scheduleClockOk);
        if(code!="accepted"){MessageBox.Show(this,"Override non disponibile: "+CodeLabel(code));return;}
        if(SaveSchedule(next)){RefreshScheduleUi();RefreshObs();await SyncScheduleAsync();}
    }
}
