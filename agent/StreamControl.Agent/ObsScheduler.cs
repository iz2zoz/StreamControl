using System.Diagnostics;

namespace StreamControl.Agent;
internal sealed record ScheduledOutcome(string Outcome,string Code,ScheduleProof? Proof=null);
internal static partial class ObsController
{
    private static ProcessStamp Stamp(Process process)=>new(process.Id,process.StartTime.ToUniversalTime().Ticks);
    private static bool SameProcess(Process process,ProcessStamp stamp)=>!process.HasExited&&Stamp(process)==stamp;
    private static bool Idle(ObsSnapshot s)=>s.State=="ready"&&s.SafeToClose&&!s.Recording;
    private static async Task<bool> MatchesConfiguration(ObsProtocol ws,ScheduledEvent e,CancellationToken ct)
    {
        var p=await ws.RequestAsync("GetProfileList",ct);
        var c=await ws.RequestAsync("GetSceneCollectionList",ct);
        return ObsCatalog.ReadName(p,"currentProfileName")==e.Profile&&ObsCatalog.ReadName(c,"currentSceneCollectionName")==e.Collection;
    }
    private static ScheduledOutcome Translate(ObsOutcome outcome)=>new(outcome.Outcome=="uncertain"?"uncertain":"failed",outcome.Code);
    internal static async Task<ScheduledOutcome> ScheduledAsync(ObsSettings settings,ScheduledEvent ev,string phase,ScheduleProof? prepared,ScheduleProof? started,CancellationToken ct,Func<bool> allowNew,bool overrideTiming=false,Func<bool>? allowOverride=null)
    {
        if(!settings.IsConfigured||!ScheduleRules.Valid(ev))return new("failed","not_allowed");
        bool submitted=false;
        using var limit=CancellationTokenSource.CreateLinkedTokenSource(ct);
        long now=DateTimeOffset.UtcNow.ToUnixTimeSeconds();
        int seconds=phase=="prepare"?(overrideTiming?115:(int)Math.Clamp(ev.StreamAt-now-5,1,115)):phase=="start"?25:40;
        bool OverrideAllowed()=>!overrideTiming||allowOverride?.Invoke()==true;
        limit.CancelAfter(TimeSpan.FromSeconds(seconds));
        var token=limit.Token;
        try{
            if(phase=="prepare"){
                if(!allowNew()||!OverrideAllowed())return new("skipped","disabled");
                ProcessStamp stamp;bool opened=false;
                using(var existing=Find(settings)){
                    if(existing is null){
                        token.ThrowIfCancellationRequested();
                        if(!allowNew()||!OverrideAllowed())return new("skipped","disabled");
                        using var launched=Process.Start(new ProcessStartInfo(settings.Executable){
                            WorkingDirectory=Path.GetDirectoryName(settings.Executable)!,UseShellExecute=false
                        });
                        if(launched is null)return new("uncertain","error");
                        submitted=true;stamp=Stamp(launched);opened=true;
                    }else stamp=Stamp(existing);
                }
                // Wait for this exact instance, never an externally replaced process.
                if(opened){
                    while(!token.IsCancellationRequested){
                        var snap=await ProbeAsync(settings,token);
                        if(Idle(snap))break;
                        if(snap.State is "streaming" or "reconnecting" or "blocked")return new("failed","not_allowed");
                        await Task.Delay(750,token);
                    }
                }
                using(var check=Find(settings)){
                    if(check is null||!SameProcess(check,stamp))return new("failed","changed");
                }
                // SetCurrentProfile and SetCurrentSceneCollection each recheck idle outputs
                // and verify the actual selected value. A process stamp constrains the calls.
                if(!allowNew()||!OverrideAllowed())return new("skipped","disabled");
                var p=await ExecuteAsync(settings,"set_profile",token,ev.Profile,stamp);
                if(p.Outcome!="success")return Translate(p);
                if(!allowNew()||!OverrideAllowed())return new("skipped","disabled");
                var c=await ExecuteAsync(settings,"set_collection",token,ev.Collection,stamp);
                if(c.Outcome!="success")return Translate(c);
                using var process=Find(settings);
                if(process is null||!SameProcess(process,stamp))return new("failed","changed");
                using var ws=await ObsProtocol.ConnectAsync(settings.Port,settings.Password,token);
                if(!await MatchesConfiguration(ws,ev,token)||!Idle(await ReadAsync(settings,ws,token)))return new("failed","changed");
                return new("ok","verified",new(stamp,opened));
            }
            if(prepared is null)return new("skipped","dependency");
            using var current=Find(settings);
            if(current is null)return phase is "stop" or "close"?new("ok","already"):new("failed","changed");
            if(!SameProcess(current,prepared.Process))return new("skipped","not_owned");
            using(var ws=await ObsProtocol.ConnectAsync(settings.Port,settings.Password,token)){
                if(phase=="start"){
                    if(!await MatchesConfiguration(ws,ev,token)||!Idle(await ReadAsync(settings,ws,token))||!SameProcess(current,prepared.Process))
                        return new("failed","changed");
                    token.ThrowIfCancellationRequested();
                    if(!allowNew()||!OverrideAllowed())return new("skipped","disabled");
                    long issued=DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
                    if(!overrideTiming&&(issued/1000<ev.StreamAt||issued/1000>ev.StreamAt+60||issued/1000>=ev.StopAt))return new("skipped","expired");
                    submitted=true;
                    await ws.RequestAsync("StartStream",token);
                    while(!token.IsCancellationRequested){
                        var data=await ws.RequestAsync("GetStreamStatus",token);
                        if(data.GetProperty("outputActive").GetBoolean()&&!data.GetProperty("outputReconnecting").GetBoolean()){
                            var duration=TelemetryMath.Count(data,"outputDuration");
                            long measured=DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
                            if(duration is long d&&d>=0&&Math.Abs(measured-d-issued)<=5000&&SameProcess(current,prepared.Process))
                                return new("ok","verified",prepared with{StreamStartedMs=measured-d});
                            return new("uncertain","not_owned");
                        }
                        await Task.Delay(400,token);
                    }
                    return new("uncertain","timeout");
                }
                if(phase=="stop"){
                    if(started?.StreamStartedMs is not long origin||started.Process!=prepared.Process)return new("skipped","not_owned");
                    var data=await ws.RequestAsync("GetStreamStatus",token);
                    if(!data.GetProperty("outputActive").GetBoolean()&&!data.GetProperty("outputReconnecting").GetBoolean())return new("ok","already");
                    var duration=TelemetryMath.Count(data,"outputDuration");
                    long measured=DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
                    if(data.GetProperty("outputReconnecting").GetBoolean()||duration is not long d||Math.Abs(measured-d-origin)>5000||!SameProcess(current,prepared.Process))
                        return new("skipped","not_owned");
                    token.ThrowIfCancellationRequested();
                    if(!OverrideAllowed())return new("skipped","changed");
                    if(!overrideTiming&&(measured/1000<ev.StopAt||measured/1000>ev.StopAt+300))return new("skipped","expired");
                    submitted=true;await ws.RequestAsync("StopStream",token);
                }else if(phase=="close"){
                    if(!prepared.Opened||!ev.CloseObs)return new("skipped","keep_open");
                    if(!Idle(await ReadAsync(settings,ws,token))||!SameProcess(current,prepared.Process))return new("skipped","not_owned");
                    token.ThrowIfCancellationRequested();
                    long instant=DateTimeOffset.UtcNow.ToUnixTimeSeconds();
                    if(!OverrideAllowed())return new("skipped","changed");
                    if(!overrideTiming&&(instant<ev.CloseAt||instant>ev.CloseAt+120))return new("skipped","expired");
                    submitted=true;if(!current.CloseMainWindow())return new("failed","not_allowed");
                }else return new("failed","not_allowed");
            }
            var verified=await VerifyAsync(settings,phase=="stop"?"stop_stream":"close",token,null);
            return verified.Outcome=="success"?new("ok","verified"):Translate(verified);
        }catch(OperationCanceledException){return new(submitted?"uncertain":"failed","timeout");}
        catch{return new(submitted?"uncertain":"failed",submitted?"error":"connection");}
    }
}
