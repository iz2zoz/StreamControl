namespace StreamControl.Agent;
internal static partial class ObsController
{
    // Bounded, one-shot operation. No automatic replay, even after an ambiguous response.
    internal static async Task<ObsOutcome> ExecuteSwitchAsync(ObsSettings settings,string action,string? target,ObsSwitchContext? expected,
        CancellationToken ct,Func<string?,bool> allow,ObsSceneItem? item=null)
    {
        if(!settings.IsConfigured||!settings.RemoteEnabled||!settings.RemoteSwitchEnabled||!ObsSwitching.IsAction(action)||ObsAudio.IsAction(action)||
           !ObsCatalog.ValidName(target)||expected is null||!allow(null)||
           (ObsSwitching.IsSource(action)?(!settings.RemoteSourceEnabled||!ObsSwitching.SourceTargetValid(item)||item!.Name!=target):item is not null))return new("rejected","not_allowed");
        bool submitted=false;
        using var limit=CancellationTokenSource.CreateLinkedTokenSource(ct);
        limit.CancelAfter(TimeSpan.FromSeconds(10));
        var token=limit.Token;
        try{
            using var process=Find(settings);
            if(process is null)return new("rejected","changed");
            using var ws=await ObsProtocol.ConnectAsync(settings.Port,settings.Password,token);
            var before=await ReadAsync(settings,ws,token);
            if(before.State is not ("ready" or "streaming"))return new("rejected","not_allowed");
            var state=await ObsSwitching.ReadAsync(ws,token);
            if(ObsSwitching.IsSource(action)){
                if(state is null||state.Context!=expected||!state.Stable)return new("rejected","changed");
                var items=await ObsSwitching.ReadItemsAsync(ws,item!.Scene,token);
                // After reading items, verify the collection, scene and transition again.
                state=await ObsSwitching.ReadAsync(ws,token);
                if(state is null||!ObsSwitching.SourceAllowed(state with {Items=items},action,item,expected))
                    return new("rejected","changed");
            }else if(!ObsSwitching.Allowed(state,action,target,expected))return new("rejected","changed");
            if(process.HasExited||!allow(before.State))return new("rejected","changed");
            token.ThrowIfCancellationRequested();
            submitted=true;
            switch(action){
                case "set_preview":await ws.RequestAsync("SetCurrentPreviewScene",token,target);break;
                case "set_program":await ws.RequestAsync("SetCurrentProgramScene",token,target);break;
                case "set_transition":await ws.RequestAsync("SetCurrentSceneTransition",token,target);break;
                case "take":await ws.RequestAsync("TriggerStudioModeTransition",token);break;
                case "show_source" or "hide_source":
                    await ws.RequestAsync("SetSceneItemEnabled",token,item!.Scene,item.Id,action=="show_source");break;
                default:return new("rejected","not_allowed");
            }
            // Confirm the result, not merely OBS's response. Don't resend on a timeout.
            while(!token.IsCancellationRequested&&!process.HasExited){
                await Task.Delay(350,token);
                var after=await ObsSwitching.ReadAsync(ws,token);
                if(ObsSwitching.IsSource(action)){
                    if(after is null||after.Context!=expected)break;
                    var items=await ObsSwitching.ReadItemsAsync(ws,item!.Scene,token);
                    if(ObsSwitching.SourceReached(items,item,action=="show_source")){
                        var final=await ObsSwitching.ReadAsync(ws,token);
                        if(final is {Stable:true}&&final.Context==expected)return new("success","verified");
                        break;
                    }
                }else if(ObsSwitching.Reached(after,action,target!,expected))return new("success","verified");
                if(after is not null&&(after.Context.Collection!=expected.Collection||after.Context.Studio!=expected.Studio))break;
            }
            return new("uncertain","timeout");
        }catch(OperationCanceledException){return new(submitted?"uncertain":"rejected","timeout");}
        catch(ObsRequestException){return new(submitted?"uncertain":"rejected","error");}
        catch{return new(submitted?"uncertain":"rejected",submitted?"error":"connection");}
    }
}
