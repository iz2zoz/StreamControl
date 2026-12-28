using System.Diagnostics;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace StreamControl.Agent;
internal sealed record ObsSnapshot(
    [property:JsonPropertyName("state")] string State,
    [property:JsonPropertyName("recording")] bool Recording=false,
    [property:JsonPropertyName("safe_to_close")] bool SafeToClose=false,
    [property:JsonPropertyName("remote_enabled")] bool RemoteEnabled=false,
    [property:JsonIgnore] ObsDetails? Details=null);
internal sealed record ObsCommand(
    [property:JsonPropertyName("id")] string Id,
    [property:JsonPropertyName("action")] string Action,
    [property:JsonPropertyName("target")] string? Target=null,
    [property:JsonPropertyName("switch_context")] ObsSwitchContext? SwitchContext=null,
    [property:JsonPropertyName("switch_expires_at")] long SwitchExpiresAt=0,
    [property:JsonPropertyName("source_item")] ObsSceneItem? SourceItem=null,
    [property:JsonPropertyName("audio_command")] ObsAudioCommand? AudioCommand=null);
internal sealed record ObsCommandResult(
    [property:JsonPropertyName("id")] string Id,
    [property:JsonPropertyName("outcome")] string Outcome,
    [property:JsonPropertyName("result_code")] string Code);
internal sealed record ObsOutcome(string Outcome,string Code);
internal static partial class ObsController
{
    internal static bool KnownAction(string? action)=>(action is "open" or "close" or "start_stream" or "stop_stream" or "start_record" or "stop_record" or "set_profile" or "set_collection")||ObsSwitching.IsAction(action);
    internal static bool OutputAction(string? action)=>action is "start_stream" or "stop_stream" or "start_record" or "stop_record";
    internal static bool RecordAction(string? action)=>action is "start_record" or "stop_record";
    // A single obs64.exe, same configured binary and Windows session. Ambiguous or
    // elevated processes are not managed. Never launch another instance blindly.
    private static Process? Find(ObsSettings s)
    {
        var all=Process.GetProcessesByName("obs64");
        Process? selected=null;
        try{
            if(all.Length==0)return null;
            if(all.Length!=1)throw new InvalidOperationException("Più istanze OBS.");
            using var self=Process.GetCurrentProcess();
            var p=all[0];
            if(p.SessionId!=self.SessionId||!string.Equals(Path.GetFullPath(p.MainModule?.FileName??""),Path.GetFullPath(s.Executable),StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException("OBS non corrispondente.");
            selected=p;return p;
        }finally{foreach(var p in all)if(!ReferenceEquals(p,selected))p.Dispose();}
    }
    private static async Task<ObsSnapshot> ReadAsync(ObsSettings s,ObsProtocol ws,CancellationToken ct,bool includeDetails=false,int processId=0)
    {
        var stream=await ws.RequestAsync("GetStreamStatus",ct);
        var record=await ws.RequestAsync("GetRecordStatus",ct);
        bool active=stream.GetProperty("outputActive").GetBoolean(),reconnecting=stream.GetProperty("outputReconnecting").GetBoolean();
        bool recording=record.GetProperty("outputActive").GetBoolean();
        bool safe=false;
        if(!active&&!reconnecting&&!recording){
            try{
                var outputs=await ws.RequestAsync("GetOutputList",ct);
                safe=outputs.GetProperty("outputs").EnumerateArray().All(output=>!output.GetProperty("outputActive").GetBoolean());
            }catch(ObsRequestException){/* Unknown output => no close. */}
        }
        var basic=new ObsSnapshot(reconnecting?"reconnecting":active?"streaming":"ready",recording,safe,s.RemoteEnabled);
        if(!includeDetails)return basic;
        // Optional data must not make a confirmed encoder state unknown.
        var details=new ObsDetails();
        if(active||reconnecting){
            long? duration=TelemetryMath.Count(stream,"outputDuration"),bytes=TelemetryMath.Count(stream,"outputBytes");
            var congestion=TelemetryMath.Number(stream,"outputCongestion",1);
            details=details with {
                StreamSeconds=duration/1000, CongestionPct=congestion is double c?Math.Round(c*100,1):null,
                StreamSkipped=TelemetryMath.Count(stream,"outputSkippedFrames"),StreamFrames=TelemetryMath.Count(stream,"outputTotalFrames"),
                StreamCounter=active&&!reconnecting&&duration is long dur&&bytes is long b?new(b,dur,TelemetryMath.Count(stream,"outputSkippedFrames"),Stopwatch.GetTimestamp(),processId):null
            };
        }
        try{
            var profile=await ws.RequestAsync("GetProfileList",ct);
            string? current=ObsCatalog.ReadName(profile,"currentProfileName");
            details=details with {Profile=current,Profiles=ObsCatalog.Names(profile,"profiles",current)};
        }catch(ObsRequestException){}
        catch{return basic with {Details=details};}
        try{
            var collection=await ws.RequestAsync("GetSceneCollectionList",ct);
            string? current=ObsCatalog.ReadName(collection,"currentSceneCollectionName");
            details=details with {Collection=current,Collections=ObsCatalog.Names(collection,"sceneCollections",current)};
        }catch(ObsRequestException){}
        catch{return basic with {Details=details};}
        if(s.RemoteSwitchEnabled){
            try{details=details with {Switcher=await ObsSwitching.ReadAsync(ws,ct,s.RemoteEnabled&&s.RemoteSourceEnabled)};}
            catch(ObsRequestException){}
            catch{return basic with {Details=details};}
        }
        try{
            var stats=await ws.RequestAsync("GetStats",ct);
            details=details with {
                CpuPct=TelemetryMath.Number(stats,"cpuUsage",100),MemoryMb=TelemetryMath.Number(stats,"memoryUsage",10_000_000),
                Fps=TelemetryMath.Number(stats,"activeFps",1000),RenderMs=TelemetryMath.Number(stats,"averageFrameRenderTime",100_000),
                RenderSkipped=TelemetryMath.Count(stats,"renderSkippedFrames"),EncodeSkipped=TelemetryMath.Count(stats,"outputSkippedFrames")
            };
        }catch{/* Stats optional. */}
        return basic with {Details=details};
    }
    internal static async Task<ObsSnapshot> ProbeAsync(ObsSettings settings,CancellationToken ct,bool includeDetails=false,bool includeAudio=false)
    {
        if(!settings.IsConfigured)return new("unconfigured");
        Process? process;
        try{process=Find(settings);}catch{return new("blocked",RemoteEnabled:settings.RemoteEnabled);}
        using(process){
            if(process is null)return new("closed",RemoteEnabled:settings.RemoteEnabled);
            using var timeout=CancellationTokenSource.CreateLinkedTokenSource(ct);timeout.CancelAfter(TimeSpan.FromSeconds(4));
            try{
                using var ws=await ObsProtocol.ConnectAsync(settings.Port,settings.Password,timeout.Token);
                var snapshot=await ReadAsync(settings,ws,timeout.Token,includeDetails,process.Id);
                if(includeAudio&&settings.RemoteEnabled&&settings.RemoteSwitchEnabled&&settings.RemoteAudioEnabled&&snapshot.Details is {Switcher:{Stable:true}} details){
                    // Separate, optional, bounded work: even a meter timeout preserves basic OBS status.
                    using var audioTimeout=CancellationTokenSource.CreateLinkedTokenSource(timeout.Token);
                    audioTimeout.CancelAfter(TimeSpan.FromMilliseconds(1800));
                    var audioCt=audioTimeout.Token;
                    try{
                        var audio=await ObsAudio.ReadAsync(ws,details.Switcher.Context.Collection,audioCt);
                        if(audio is not null){
                            try{
                                using var meter=await ObsProtocol.ConnectAsync(settings.Port,settings.Password,audioCt,true);
                                var peaks=await meter.SamplePeaksAsync(audioCt);
                                audio=audio.Select(x=>x with {PeakDb=peaks.TryGetValue(x.Name,out var peak)?Math.Round(peak,1):null}).ToArray();
                            }catch{/* Missing meters are not silence. */}
                            var collection=ObsCatalog.ReadName(await ws.RequestAsync("GetSceneCollectionList",audioCt),"currentSceneCollectionName");
                            if(collection==details.Switcher.Context.Collection)snapshot=snapshot with {Details=details with {Audio=audio}};
                        }
                    }catch{/* Mixer unavailable; preserve encoder telemetry. */}
                }
                if(process.HasExited)return new("closed",RemoteEnabled:settings.RemoteEnabled);
                return snapshot;
            }catch{return new("unreachable",RemoteEnabled:settings.RemoteEnabled);}
        }
    }
    internal static async Task<ObsOutcome> ExecuteAsync(ObsSettings s,string action,CancellationToken ct,string? target=null,ProcessStamp? expectedProcess=null,Func<bool>? allow=null)
    {
        if(!KnownAction(action)||ObsSwitching.IsAction(action)||!s.IsConfigured||(ObsCatalog.IsSelection(action)?!ObsCatalog.ValidName(target):target is not null))return new("rejected","not_allowed");
        if(allow is not null&&!allow())return new("rejected","not_allowed");
        bool submitted=false;
        using var timeout=CancellationTokenSource.CreateLinkedTokenSource(ct);timeout.CancelAfter(TimeSpan.FromSeconds(40));
        var token=timeout.Token;
        try{
            using var process=Find(s);
            if(expectedProcess is not null&&(process is null||!SameProcess(process,expectedProcess)))return new("rejected","changed");
            if(action=="open"){
                if(process is not null)return new("success","already");
                token.ThrowIfCancellationRequested();
                // No arguments from server, no elevation, correct OBS working directory.
                using var launched=Process.Start(new ProcessStartInfo(s.Executable){
                    WorkingDirectory=Path.GetDirectoryName(s.Executable)!,UseShellExecute=false
                });
                if(launched is null)return new("uncertain","error");
                submitted=true;
                return await VerifyAsync(s,action,token,target);
            }
            if(process is null)return action=="close"?new("success","already"):new("rejected","not_allowed");
            // Fresh safety check on local instance, independently of dashboard state.
            using var requestTimeout=CancellationTokenSource.CreateLinkedTokenSource(token);requestTimeout.CancelAfter(TimeSpan.FromSeconds(8));
            var requestToken=requestTimeout.Token;
            using(var ws=await ObsProtocol.ConnectAsync(s.Port,s.Password,requestToken)){
                var before=await ReadAsync(s,ws,requestToken);
                if(process.HasExited||(expectedProcess is not null&&!SameProcess(process,expectedProcess)))return new("rejected","changed");
                if(action=="close"){
                    if(before.State!="ready"||!before.SafeToClose||before.Recording)return new("rejected","not_allowed");
                    // Normal close only; no kill and no bypass of OBS output/dialog protection.
                    requestToken.ThrowIfCancellationRequested();
                    if(!process.CloseMainWindow())return new("rejected","not_allowed");
                    submitted=true;
                }else if(ObsCatalog.IsSelection(action)){
                    if(before.State!="ready"||!before.SafeToClose||before.Recording)return new("rejected","not_allowed");
                    bool profile=action=="set_profile";
                    var list=await ws.RequestAsync(profile?"GetProfileList":"GetSceneCollectionList",requestToken);
                    string? current=ObsCatalog.ReadName(list,profile?"currentProfileName":"currentSceneCollectionName");
                    var names=ObsCatalog.Names(list,profile?"profiles":"sceneCollections",current);
                    if(current==target)return new("success","already");
                    if(!names.Contains(target!,StringComparer.Ordinal))return new("rejected","changed");
                    // Revalidate outputs immediately before changing the profile/collection.
                    var final=await ReadAsync(s,ws,requestToken);
                    if(final.State!="ready"||!final.SafeToClose||final.Recording||process.HasExited)return new("rejected","not_allowed");
                    submitted=true;
                    await ws.RequestAsync(profile?"SetCurrentProfile":"SetCurrentSceneCollection",requestToken,target);
                }else if(RecordAction(action)){
                    if(before.State is not ("ready" or "streaming" or "reconnecting"))return new("rejected","not_allowed");
                    bool desired=action=="start_record";
                    if(before.Recording==desired)return new("success","already");
                    if(allow is not null&&!allow())return new("rejected","changed");
                    requestToken.ThrowIfCancellationRequested();
                    submitted=true;await ws.RequestAsync(desired?"StartRecord":"StopRecord",requestToken);
                }else if(action=="start_stream"){
                    if(before.State is "streaming" or "reconnecting")return new("success","already");
                    if(before.State!="ready")return new("rejected","not_allowed");
                    if(allow is not null&&!allow())return new("rejected","changed");
                    submitted=true;await ws.RequestAsync("StartStream",requestToken);
                }else{
                    if(before.State=="ready")return new("success","already");
                    if(before.State is not ("streaming" or "reconnecting"))return new("rejected","not_allowed");
                    if(allow is not null&&!allow())return new("rejected","changed");
                    submitted=true;await ws.RequestAsync("StopStream",requestToken);
                }
            }
            return await VerifyAsync(s,action,token,target);
        }catch(Exception) when(submitted&&ObsCatalog.IsSelection(action)&&!token.IsCancellationRequested){
            // OBS can close a WebSocket or suspend responses while changing a collection.
            // Reconnect only to verify; do NOT send the command again.
            try{return await VerifyAsync(s,action,token,target);}
            catch{return new("uncertain","timeout");}
        }catch(OperationCanceledException){return new(submitted?"uncertain":"rejected","timeout");}
        catch(ObsRequestException){return new(submitted?"uncertain":"rejected","error");}
        catch(Exception){return new(submitted?"uncertain":"rejected",submitted?"error":"connection");}
    }
    private static async Task<ObsOutcome> VerifyAsync(ObsSettings s,string action,CancellationToken ct,string? target)
    {
        // Check actual output/process status; acceptance of a request alone isn't success.
        while(!ct.IsCancellationRequested){
            await Task.Delay(TimeSpan.FromMilliseconds(850),ct);
            var after=await ProbeAsync(s,ct,ObsCatalog.IsSelection(action));
            bool reached=action switch{
                "open"=>after.State is "ready" or "streaming" or "reconnecting",
                "close"=>after.State=="closed",
                "start_stream"=>after.State=="streaming",
                "stop_stream"=>after.State=="ready"||after.State=="closed",
                "start_record"=>after.State is ("ready" or "streaming" or "reconnecting")&&after.Recording,
                "stop_record"=>after.State is ("ready" or "streaming" or "reconnecting")&&!after.Recording,
                "set_profile"=>after.State=="ready"&&after.Details?.Profile==target,
                "set_collection"=>after.State=="ready"&&after.Details?.Collection==target,
                _=>false
            };
            if(reached)return new("success","verified");
        }
        return new("uncertain","timeout");
    }
}
