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
internal sealed record ObsSwitchState(
    [property:JsonPropertyName("context")] ObsSwitchContext Context,
    [property:JsonPropertyName("scenes")] string[] Scenes,
    [property:JsonPropertyName("transitions")] string[] Transitions,
    [property:JsonPropertyName("stable")] bool Stable);
internal static class ObsSwitching
{
    internal static bool IsAction(string? action)=>action is "set_preview" or "set_program" or "take" or "set_transition";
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
    internal static async Task<ObsSwitchState?> ReadAsync(ObsProtocol ws,CancellationToken ct)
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
        return Parse(collection,studio,scenes,transitions,pos);
    }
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
