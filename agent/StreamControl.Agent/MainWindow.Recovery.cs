using System.Diagnostics;
using System.Net;
using System.Windows;

namespace StreamControl.Agent;
public partial class MainWindow
{
    // An explicit retry is a new revision of the same event, not an edit of
    // terminal phase receipts. No OBS calls are made until the revision and
    // its local authorization have been durably saved together.
    private async Task RecoverScheduleAsync(string id,int revision,OverrideRequest? command)
    {
        string code="not_allowed";
        var store=_scheduleStore;var credentials=_credentials;
        var ev=_schedule.Plan.FirstOrDefault(e=>e.Id==id&&e.Revision==revision);
        if(_closed||_blocked||_scheduleRevoked||_scheduleFault||store is null||credentials is null||ev is null||!_obsSettings.IsConfigured||
            _scheduleSyncing||_scheduleActionBusy||_obsBusy)return;
        var token=_schedule.OverrideToken;
        bool Current()=>!_closed&&!_blocked&&!_scheduleRevoked&&!_scheduleFault&&ReferenceEquals(store,_scheduleStore)&&ReferenceEquals(credentials,_credentials)&&
            _schedule.OverrideToken==token&&(command is null||RemoteOverrideAllowed()&&command.Expected==token&&UtcNow()<command.ExpiresAt);
        _scheduleActionBusy=true;_obsBusy=true;_scheduleSyncing=true;RefreshObs();RefreshScheduleUi();
        try{
            code=OverrideRules.RetryReason(_schedule,ev,UtcNow(),_scheduleClockOk);
            if(code!="accepted"||!Current()){if(code=="accepted")code="changed";return;}
            code="not_allowed";
            if(_obsProbeTask is {IsCompleted:false})await _obsProbeTask;
            if(!Current())return;
            var settings=_obsSettings;
            var snap=await ObsController.ProbeAsync(settings,_stop.Token);
            if(snap.State!="closed"&&!(snap.State=="ready"&&snap.SafeToClose&&!snap.Recording)){code="busy";return;}
            if(!Current()||!Equals(settings,_obsSettings)){code="changed";return;}
            var request=new ScheduleRetryRequest(command?.Id??Guid.NewGuid().ToString("N"),ev.Id,ev.Revision);
            var t0=Stopwatch.GetTimestamp();
            var reply=await _api.SyncScheduleAsync(credentials,_schedule,_stop.Token,RemoteOverrideAllowed(),request);
            if(!Current())return;
            long now=UtcNow();
            bool clockOk=Stopwatch.GetElapsedTime(t0).TotalSeconds<=5&&Math.Abs(now-reply.ServerAt)<=5;
            _scheduleClockOk=clockOk;
            _clockTick=Stopwatch.GetTimestamp();_clockWall=DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
            bool granted=clockOk&&Equals(settings,_obsSettings)&&reply.RetryGrant is {} g&&g.Id==request.Id&&g.EventId==id&&g.Revision==revision+1&&
                reply.Events?.Any(x=>x.Id==id&&x.Revision==g.Revision&&x.RetryOnly&&!x.Canceled)==true;
            // Do not accidentally disable AUTO when the old (failed) override
            // is intentionally superseded by this specific granted revision.
            var source=granted?OverrideRules.Change(_schedule,null):_schedule;
            var next=ScheduleRules.Merge(source,reply,now,clockOk);
            if(!granted){code=reply.RetryCode is null or "accepted"?"changed":reply.RetryCode;SaveSchedule(next);return;}
            var recovered=next.Plan.Single(x=>x.Id==id&&x.Revision==revision+1);
            next=OverrideRules.ActivateRetry(next,recovered,now);
            if(command is not null)next=next with{OverrideReceipt=new(command.Id,"accepted","accepted")};
            if(SaveSchedule(next)){code="accepted";_scheduleSyncMessage="Recupero autorizzato: nuovo tentativo, stesso evento.";}
        }catch(ApiException ex) when(ex.Status==HttpStatusCode.Unauthorized){
            code="disabled";if(ReferenceEquals(store,_scheduleStore))RevokeSchedule();
        }catch{code="changed";}
        finally{
            _scheduleActionBusy=false;_obsBusy=false;_scheduleSyncing=false;
            if(!_closed&&ReferenceEquals(store,_scheduleStore)){
                if(command is not null&&code!="accepted"&&!_scheduleRevoked&&_schedule.OverrideReceipt?.Id!=command.Id)
                    SaveSchedule(_schedule with{OverrideReceipt=new(command.Id,"rejected",code is "busy" or "disabled" or "expired" or "conflict" or "changed" or "not_owned"?code:"not_allowed")});
                ObsActionText.Text="Recupero: "+CodeLabel(code);
                _scheduleSyncMessage=code=="accepted"?"Recupero autorizzato: nuova preparazione e avvio.":"Recupero non eseguito: "+CodeLabel(code)+". Sincronizza e verifica OBS prima di riprovare.";
                RefreshObs();RefreshScheduleUi();
                if(command is null&&code!="accepted")MessageBox.Show(this,_scheduleSyncMessage,"Recupero evento",MessageBoxButton.OK,MessageBoxImage.Information);
                _=SyncScheduleAsync();
            }
        }
    }
}
