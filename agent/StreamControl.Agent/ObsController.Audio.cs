namespace StreamControl.Agent;
internal static partial class ObsController
{
    internal static async Task<ObsOutcome> ExecuteAudioAsync(ObsSettings settings,string action,string? target,ObsSwitchContext? expected,ObsAudioCommand? command,CancellationToken ct,Func<string?,bool> allow)
    {
        if(!settings.IsConfigured||!settings.RemoteEnabled||!settings.RemoteSwitchEnabled||!settings.RemoteAudioEnabled||
           expected is null||!ObsAudio.Valid(command,action,target)||!allow(null))return new("rejected","not_allowed");
        var input=command!;
        bool submitted=false;
        using var limit=CancellationTokenSource.CreateLinkedTokenSource(ct);
        limit.CancelAfter(TimeSpan.FromSeconds(8));
        var token=limit.Token;
        try{
            using var process=Find(settings);
            if(process is null)return new("rejected","changed");
            using var ws=await ObsProtocol.ConnectAsync(settings.Port,settings.Password,token);
            var before=await ReadAsync(settings,ws,token);
            if(before.State is not ("ready" or "streaming"))return new("rejected","not_allowed");
            var list=ObsAudio.Catalog(await ws.RequestAsync("GetInputList",token));
            if(list is null||!list.Contains((input.Name,input.Uuid)))return new("rejected","changed");
            var actual=await ObsAudio.ReadInputAsync(ws,input.Name,input.Uuid,token);
            var state=await ObsSwitching.ReadAsync(ws,token);
            if(actual is null||!ObsAudio.Matches(actual,input)||state is not {Stable:true}||state.Context!=expected||
               process.HasExited||!allow(before.State))return new("rejected","changed");
            token.ThrowIfCancellationRequested();
            submitted=true;
            if(action=="set_input_volume")
                await ws.RequestAsync("SetInputVolume",token,input.Name,inputUuid:input.Uuid,volumeDb:input.ValueDb);
            else await ws.RequestAsync("SetInputMute",token,input.Name,inputUuid:input.Uuid,muted:action=="mute_input");
            // Verify once, never replay. A simultaneous local operation may change the result.
            var result=await ObsAudio.ReadInputAsync(ws,input.Name,input.Uuid,token);
            var collection=ObsCatalog.ReadName(await ws.RequestAsync("GetSceneCollectionList",token),"currentSceneCollectionName");
            if(result is not null&&collection==expected.Collection&&ObsAudio.Reached(result,input,action)&&!process.HasExited)
                return new("success","verified");
            return new("uncertain","changed");
        }catch(OperationCanceledException){return new(submitted?"uncertain":"rejected","timeout");}
        catch(ObsRequestException){return new(submitted?"uncertain":"rejected","error");}
        catch{return new(submitted?"uncertain":"rejected",submitted?"error":"connection");}
    }
}
