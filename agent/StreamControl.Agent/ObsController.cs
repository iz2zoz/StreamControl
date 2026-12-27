using System.Diagnostics;
using System.Text.Json.Serialization;

namespace StreamControl.Agent;
internal sealed record ObsSnapshot(
    [property:JsonPropertyName("state")] string State,
    [property:JsonPropertyName("recording")] bool Recording=false,
    [property:JsonPropertyName("safe_to_close")] bool SafeToClose=false,
    [property:JsonPropertyName("remote_enabled")] bool RemoteEnabled=false);
internal sealed record ObsCommand(
    [property:JsonPropertyName("id")] string Id,
    [property:JsonPropertyName("action")] string Action);
internal sealed record ObsCommandResult(
    [property:JsonPropertyName("id")] string Id,
    [property:JsonPropertyName("outcome")] string Outcome,
    [property:JsonPropertyName("result_code")] string Code);
internal sealed record ObsOutcome(string Outcome,string Code);
internal static class ObsController
{
    internal static bool KnownAction(string? action)=>action is "open" or "close" or "start_stream" or "stop_stream";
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
    private static async Task<ObsSnapshot> ReadAsync(ObsSettings s,ObsProtocol ws,CancellationToken ct)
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
        return new(reconnecting?"reconnecting":active?"streaming":"ready",recording,safe,s.RemoteEnabled);
    }
    internal static async Task<ObsSnapshot> ProbeAsync(ObsSettings settings,CancellationToken ct)
    {
        if(!settings.IsConfigured)return new("unconfigured");
        Process? process;
        try{process=Find(settings);}catch{return new("blocked",RemoteEnabled:settings.RemoteEnabled);}
        using(process){
            if(process is null)return new("closed",RemoteEnabled:settings.RemoteEnabled);
            using var timeout=CancellationTokenSource.CreateLinkedTokenSource(ct);timeout.CancelAfter(TimeSpan.FromSeconds(4));
            try{
                using var ws=await ObsProtocol.ConnectAsync(settings.Port,settings.Password,timeout.Token);
                var snapshot=await ReadAsync(settings,ws,timeout.Token);
                if(process.HasExited)return new("closed",RemoteEnabled:settings.RemoteEnabled);
                return snapshot;
            }catch{return new("unreachable",RemoteEnabled:settings.RemoteEnabled);}
        }
    }
    internal static async Task<ObsOutcome> ExecuteAsync(ObsSettings s,string action,CancellationToken ct)
    {
        if(!KnownAction(action)||!s.IsConfigured)return new("rejected","not_allowed");
        bool submitted=false;
        using var timeout=CancellationTokenSource.CreateLinkedTokenSource(ct);timeout.CancelAfter(TimeSpan.FromSeconds(40));
        var token=timeout.Token;
        try{
            using var process=Find(s);
            if(action=="open"){
                if(process is not null)return new("success","already");
                token.ThrowIfCancellationRequested();
                // No arguments from server, no elevation, correct OBS working directory.
                using var launched=Process.Start(new ProcessStartInfo(s.Executable){
                    WorkingDirectory=Path.GetDirectoryName(s.Executable)!,UseShellExecute=false
                });
                if(launched is null)return new("uncertain","error");
                submitted=true;
                return await VerifyAsync(s,action,token);
            }
            if(process is null)return action=="close"?new("success","already"):new("rejected","not_allowed");
            // Fresh safety check on local instance, independently of dashboard state.
            using var requestTimeout=CancellationTokenSource.CreateLinkedTokenSource(token);requestTimeout.CancelAfter(TimeSpan.FromSeconds(8));
            var requestToken=requestTimeout.Token;
            using(var ws=await ObsProtocol.ConnectAsync(s.Port,s.Password,requestToken)){
                var before=await ReadAsync(s,ws,requestToken);
                if(process.HasExited)return new("rejected","changed");
                if(action=="close"){
                    if(before.State!="ready"||!before.SafeToClose||before.Recording)return new("rejected","not_allowed");
                    // Normal close only; no kill and no bypass of OBS output/dialog protection.
                    requestToken.ThrowIfCancellationRequested();
                    if(!process.CloseMainWindow())return new("rejected","not_allowed");
                    submitted=true;
                }else if(action=="start_stream"){
                    if(before.State is "streaming" or "reconnecting")return new("success","already");
                    if(before.State!="ready")return new("rejected","not_allowed");
                    submitted=true;await ws.RequestAsync("StartStream",requestToken);
                }else{
                    if(before.State=="ready")return new("success","already");
                    if(before.State is not ("streaming" or "reconnecting"))return new("rejected","not_allowed");
                    submitted=true;await ws.RequestAsync("StopStream",requestToken);
                }
            }
            return await VerifyAsync(s,action,token);
        }catch(OperationCanceledException){return new(submitted?"uncertain":"rejected","timeout");}
        catch(ObsRequestException){return new(submitted?"uncertain":"rejected","error");}
        catch(Exception){return new(submitted?"uncertain":"rejected",submitted?"error":"connection");}
    }
    private static async Task<ObsOutcome> VerifyAsync(ObsSettings s,string action,CancellationToken ct)
    {
        // Check actual output/process status; acceptance of a request alone isn't success.
        while(!ct.IsCancellationRequested){
            await Task.Delay(TimeSpan.FromMilliseconds(850),ct);
            var after=await ProbeAsync(s,ct);
            bool reached=action switch{
                "open"=>after.State is "ready" or "streaming" or "reconnecting",
                "close"=>after.State=="closed",
                "start_stream"=>after.State=="streaming",
                "stop_stream"=>after.State=="ready"||after.State=="closed",
                _=>false
            };
            if(reached)return new("success","verified");
        }
        return new("uncertain","timeout");
    }
}
