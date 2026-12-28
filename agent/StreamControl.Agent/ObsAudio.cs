using System.Text.Json;
using System.Text.Json.Serialization;

namespace StreamControl.Agent;

// Numeric telemetry only. No PCM, audio recordings or OBS input settings leave the PC.
internal sealed record ObsAudioInput(
    [property:JsonPropertyName("name")] string Name,
    [property:JsonPropertyName("uuid")] string? Uuid,
    [property:JsonPropertyName("db")] double Db,
    [property:JsonPropertyName("muted")] bool Muted,
    [property:JsonPropertyName("peak_db")] double? PeakDb=null);
internal sealed record ObsAudioCommand(
    [property:JsonPropertyName("name")] string Name,
    [property:JsonPropertyName("uuid")] string? Uuid,
    [property:JsonPropertyName("db")] double Db,
    [property:JsonPropertyName("muted")] bool Muted,
    [property:JsonPropertyName("value_db")] double? ValueDb=null);
internal static class ObsAudio
{
    internal static bool IsAction(string? action)=>action is "mute_input" or "unmute_input" or "set_input_volume";
    internal static bool ValidDb(double n)=>double.IsFinite(n)&&n>=-100&&n<=26;
    internal static bool ValidUuid(string? uuid)=>uuid is null||Guid.TryParseExact(uuid,"D",out _);
    internal static bool Valid(ObsAudioCommand? command,string action,string? target)
        =>command is not null&&ObsCatalog.ValidName(command.Name)&&command.Name==target&&ValidUuid(command.Uuid)&&ValidDb(command.Db)&&
           (action=="set_input_volume"?command.ValueDb is double db&&ValidDb(db)&&Math.Abs(db-command.Db)>=0.099:
            command.ValueDb is null&&(action=="mute_input"&&!command.Muted||action=="unmute_input"&&command.Muted));
    internal static bool Matches(ObsAudioInput input,ObsAudioCommand command)
        =>input.Name==command.Name&&input.Uuid==command.Uuid&&Math.Abs(input.Db-command.Db)<0.051&&input.Muted==command.Muted;
    internal static bool Reached(ObsAudioInput input,ObsAudioCommand command,string action)
        =>input.Name==command.Name&&input.Uuid==command.Uuid&&
           Math.Abs(input.Db-(command.ValueDb??command.Db))<0.11&&input.Muted==(action=="mute_input"||action=="set_input_volume"&&command.Muted);
    internal static (string Name,string? Uuid)[]? Catalog(JsonElement data)
    {
        if(data.ValueKind!=JsonValueKind.Object||!data.TryGetProperty("inputs",out var list)||list.ValueKind!=JsonValueKind.Array||list.GetArrayLength()>96)return null;
        var entries=new List<(string,string?)>();var names=new HashSet<string>(StringComparer.Ordinal);
        foreach(var item in list.EnumerateArray()){
            var name=ObsCatalog.ReadName(item,"inputName");
            if(name is null||!names.Add(name))return null;
            string? uuid=null;
            if(item.TryGetProperty("inputUuid",out var u)){
                if(u.ValueKind!=JsonValueKind.String||(uuid=u.GetString()) is null||!ValidUuid(uuid))return null;
            }
            entries.Add((name,uuid));
        }
        return entries.ToArray();
    }
    internal static async Task<ObsAudioInput?> ReadInputAsync(ObsProtocol ws,string name,string? uuid,CancellationToken ct)
    {
        try{
            var volume=await ws.RequestAsync("GetInputVolume",ct,name,inputUuid:uuid);
            var mute=await ws.RequestAsync("GetInputMute",ct,name,inputUuid:uuid);
            if(!volume.TryGetProperty("inputVolumeDb",out var d)||d.ValueKind!=JsonValueKind.Number||!d.TryGetDouble(out var db)||!double.IsFinite(db)||db>26.01||
               !mute.TryGetProperty("inputMuted",out var m)||m.ValueKind is not (JsonValueKind.True or JsonValueKind.False))return null;
            return new(name,uuid,Math.Round(Math.Clamp(db,-100,26),1),m.GetBoolean());
        }catch(ObsRequestException){return null;} // Non-audio inputs are not controllable.
    }
    internal static async Task<ObsAudioInput[]?> ReadAsync(ObsProtocol ws,string collection,CancellationToken ct)
    {
        var entries=Catalog(await ws.RequestAsync("GetInputList",ct));
        if(entries is null)return null;
        var inputs=new List<ObsAudioInput>();
        foreach(var (name,uuid) in entries){
            var input=await ReadInputAsync(ws,name,uuid,ct);
            if(input is not null)inputs.Add(input);
            if(inputs.Count>32)return null;
        }
        if(ObsCatalog.ReadName(await ws.RequestAsync("GetSceneCollectionList",ct),"currentSceneCollectionName")!=collection)return null;
        return inputs.ToArray();
    }
    internal static void AddPeaks(JsonElement message,Dictionary<string,double> peaks)
    {
        if(message.ValueKind!=JsonValueKind.Object||!message.TryGetProperty("op",out var op)||op.ValueKind!=JsonValueKind.Number||op.GetInt32()!=5||
           !message.TryGetProperty("d",out var d)||d.ValueKind!=JsonValueKind.Object||!d.TryGetProperty("eventType",out var type)||type.GetString()!="InputVolumeMeters"||
           !d.TryGetProperty("eventData",out var data)||data.ValueKind!=JsonValueKind.Object||!data.TryGetProperty("inputs",out var inputs)||inputs.ValueKind!=JsonValueKind.Array)return;
        foreach(var input in inputs.EnumerateArray()){
            var name=ObsCatalog.ReadName(input,"inputName");
            if(name is null||!input.TryGetProperty("inputLevelsMul",out var channels)||channels.ValueKind!=JsonValueKind.Array)continue;
            double? max=null;
            foreach(var channel in channels.EnumerateArray()){
                // OBS returns [magnitude, peak, input peak] for each channel.
                if(channel.ValueKind!=JsonValueKind.Array||channel.GetArrayLength()<2||channel[1].ValueKind!=JsonValueKind.Number||
                   !channel[1].TryGetDouble(out var mul)||!double.IsFinite(mul)||mul<0)continue;
                double db=mul==0?-100:Math.Clamp(20*Math.Log10(mul),-100,26);
                max=Math.Max(max??-100,db);
            }
            if(max is double value&&(peaks.ContainsKey(name)||peaks.Count<96))peaks[name]=Math.Max(peaks.GetValueOrDefault(name,-100),value);
        }
    }
}
