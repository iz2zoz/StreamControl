using System.Text.Json;
using System.Text.Json.Serialization;

namespace StreamControl.Agent;

// Live only: unlike profile/collection catalogs, scenes are never cached on disk.
internal sealed record ObsSwitchContext(
    [property:JsonPropertyName("collection")] string Collection,
    [property:JsonPropertyName("studio")] bool Studio,
    [property:JsonPropertyName("program")] string Program,
    [property:JsonPropertyName("preview")] string? Preview,
    [property:JsonPropertyName("transition")] string Transition);
internal sealed record ObsSceneItem(
    [property:JsonPropertyName("scene")] string Scene,
    [property:JsonPropertyName("id")] int Id,
    [property:JsonPropertyName("name")] string Name,
    [property:JsonPropertyName("enabled")] bool Enabled);
internal sealed record ObsSwitchState(
    [property:JsonPropertyName("context")] ObsSwitchContext Context,
    [property:JsonPropertyName("scenes")] string[] Scenes,
    [property:JsonPropertyName("transitions")] string[] Transitions,
    [property:JsonPropertyName("stable")] bool Stable,
    [property:JsonPropertyName("items")] ObsSceneItem[]? Items=null);
internal static class ObsSwitching
{
    internal static bool IsAction(string? action)=>action is "set_preview" or "set_program" or "take" or "set_transition" or "show_source" or "hide_source"||ObsAudio.IsAction(action);
    internal static bool IsSource(string? action)=>action is "show_source" or "hide_source";
    internal static bool SourceTargetValid(ObsSceneItem? item)=>item is not null&&item.Id>=0&&ObsCatalog.ValidName(item.Scene)&&ObsCatalog.ValidName(item.Name);
    private static string[] Names(JsonElement value,string array,string field,int limit,params string?[] preferred)
    {
        if(value.ValueKind!=JsonValueKind.Object||!value.TryGetProperty(array,out var items)||items.ValueKind!=JsonValueKind.Array)return [];
        // If a name is ambiguous (possible for transitions), don't offer it.
        var unique=items.EnumerateArray().Select(x=>ObsCatalog.ReadName(x,field)).Where(ObsCatalog.ValidName)
            .Select(x=>x!).GroupBy(x=>x,StringComparer.Ordinal).Where(g=>g.Count()==1).Select(g=>g.Key).ToArray();
        if(unique.Length<=limit)return unique;
        var first=preferred.Where(x=>x is not null&&unique.Contains(x,StringComparer.Ordinal)).Select(x=>x!).Distinct(StringComparer.Ordinal).ToArray();
        return first.Concat(unique.Where(x=>!first.Contains(x,StringComparer.Ordinal))).Take(limit).ToArray();
    }
    internal static ObsSwitchState? Parse(string? collection,bool studio,JsonElement scenes,JsonElement transitions,double? cursor)
    {
        var pgm=ObsCatalog.ReadName(scenes,"currentProgramSceneName");
        var pvw=studio?ObsCatalog.ReadName(scenes,"currentPreviewSceneName"):null;
        var transition=ObsCatalog.ReadName(transitions,"currentSceneTransitionName");
        if(!ObsCatalog.ValidName(collection)||pgm is null||(studio&&pvw is null)||transition is null||cursor is null)return null;
        var sceneNames=Names(scenes,"scenes","sceneName",64,pgm,pvw);
        var transitionNames=Names(transitions,"transitions","transitionName",32,transition);
        if(!sceneNames.Contains(pgm,StringComparer.Ordinal)||(studio&&!sceneNames.Contains(pvw!,StringComparer.Ordinal))||
           !transitionNames.Contains(transition,StringComparer.Ordinal))return null;
        return new(new(collection!,studio,pgm,pvw,transition),sceneNames,transitionNames,cursor.Value==1);
    }
    internal static async Task<ObsSwitchState?> ReadAsync(ObsProtocol ws,CancellationToken ct,bool includeItems=false)
    {
        var collection=ObsCatalog.ReadName(await ws.RequestAsync("GetSceneCollectionList",ct),"currentSceneCollectionName");
        var mode=await ws.RequestAsync("GetStudioModeEnabled",ct);
        bool studio=mode.GetProperty("studioModeEnabled").GetBoolean();
        var transitions=await ws.RequestAsync("GetSceneTransitionList",ct);
        var modeAfter=await ws.RequestAsync("GetStudioModeEnabled",ct);
        var collectionAfter=ObsCatalog.ReadName(await ws.RequestAsync("GetSceneCollectionList",ct),"currentSceneCollectionName");
        if(collection!=collectionAfter||modeAfter.GetProperty("studioModeEnabled").GetBoolean()!=studio)return null;
        var scenes=await ws.RequestAsync("GetSceneList",ct);
        var cursor=await ws.RequestAsync("GetCurrentSceneTransitionCursor",ct);
        // No rounded value: a transition almost finished is still in progress.
        double? pos=cursor.ValueKind==JsonValueKind.Object&&cursor.TryGetProperty("transitionCursor",out var c)&&c.ValueKind==JsonValueKind.Number&&c.TryGetDouble(out double n)&&double.IsFinite(n)&&n>=0&&n<=1?n:null;
        var result=Parse(collection,studio,scenes,transitions,pos);
        if(result is null||!includeItems||!result.Stable)return result;
        try{
            var items=new List<ObsSceneItem>();
            foreach(var scene in new[]{result.Context.Program,result.Context.Preview}.OfType<string>().Distinct(StringComparer.Ordinal)){
                var group=await ReadItemsAsync(ws,scene,ct);
                if(group is null)return result;
                items.AddRange(group);
            }
            // Bound additional telemetry even with names requiring extensive JSON escaping.
            if(JsonSerializer.SerializeToUtf8Bytes(items).Length>24000)return result;
            return result with {Items=items.ToArray()};
        }catch(ObsRequestException){return result;}
    }
    internal static ObsSceneItem[]? ParseItems(string scene,JsonElement value)
    {
        if(!ObsCatalog.ValidName(scene)||value.ValueKind!=JsonValueKind.Object||
            !value.TryGetProperty("sceneItems",out var array)||array.ValueKind!=JsonValueKind.Array||array.GetArrayLength()>64)return null;
        var result=new List<ObsSceneItem>();var ids=new HashSet<int>();
        foreach(var entry in array.EnumerateArray()){
            if(entry.ValueKind!=JsonValueKind.Object||!entry.TryGetProperty("sceneItemId",out var ident)||
                ident.ValueKind!=JsonValueKind.Number||!ident.TryGetInt32(out int id)||id<0||!ids.Add(id)||
                !entry.TryGetProperty("sceneItemEnabled",out var visible)||visible.ValueKind is not (JsonValueKind.True or JsonValueKind.False))return null;
            var name=ObsCatalog.ReadName(entry,"sourceName");if(name is null)return null;
            result.Add(new(scene,id,name,visible.GetBoolean()));
        }
        return result.ToArray();
    }
    internal static async Task<ObsSceneItem[]?> ReadItemsAsync(ObsProtocol ws,string scene,CancellationToken ct)
        =>ParseItems(scene,await ws.RequestAsync("GetSceneItemList",ct,scene));
    internal static bool SourceAllowed(ObsSwitchState? state,string action,ObsSceneItem? item,ObsSwitchContext? expected)
        =>state is not null&&state.Stable&&expected is not null&&state.Context==expected&&IsSource(action)&&
          SourceTargetValid(item)&&(item!.Scene==expected.Program||expected.Studio&&item.Scene==expected.Preview)&&
          item.Enabled!=(action=="show_source")&&state.Items?.Contains(item)==true;
    internal static bool SourceReached(ObsSceneItem[]? items,ObsSceneItem item,bool enabled)
        =>items?.Contains(item with {Enabled=enabled})==true;
    internal static bool Allowed(ObsSwitchState? state,string action,string? target,ObsSwitchContext? expected)
    {
        if(state is null||expected is null||state.Context!=expected||!state.Stable||!ObsCatalog.ValidName(target))return false;
        var c=state.Context;
        return action switch{
            "set_preview"=>c.Studio&&target!=c.Preview&&state.Scenes.Contains(target!,StringComparer.Ordinal),
            "set_program"=>!c.Studio&&target!=c.Program&&state.Scenes.Contains(target!,StringComparer.Ordinal),
            "take"=>c.Studio&&target==c.Preview&&target!=c.Program&&state.Scenes.Contains(target!,StringComparer.Ordinal),
            "set_transition"=>target!=c.Transition&&state.Transitions.Contains(target!,StringComparer.Ordinal),
            _=>false
        };
    }
    internal static bool Reached(ObsSwitchState? state,string action,string target,ObsSwitchContext expected)
    {
        if(state is null||!state.Stable||state.Context.Collection!=expected.Collection||state.Context.Studio!=expected.Studio)return false;
        var c=state.Context;
        return action switch{
            "set_preview"=>c.Preview==target&&c.Program==expected.Program&&c.Transition==expected.Transition,
            "set_program" or "take"=>c.Program==target&&c.Transition==expected.Transition,
            "set_transition"=>c.Transition==target&&c.Program==expected.Program&&c.Preview==expected.Preview,
            _=>false
        };
    }
}
