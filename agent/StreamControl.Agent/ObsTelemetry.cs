using System.Diagnostics;
using System.Net;
using System.Net.NetworkInformation;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;

namespace StreamControl.Agent;

// Names are literal OBS catalog entries, never executable arguments or settings.
internal static class ObsCatalog
{
    internal const int Limit=32;
    internal static bool ValidName(string? name)=>!string.IsNullOrWhiteSpace(name)
        && Encoding.UTF8.GetByteCount(name)<=128 && !name.Any(char.IsControl);
    internal static bool IsSelection(string? action)=>action is "set_profile" or "set_collection";
    internal static string? ReadName(JsonElement value,string key)
        => value.ValueKind==JsonValueKind.Object&&value.TryGetProperty(key,out var v)&&v.ValueKind==JsonValueKind.String&&ValidName(v.GetString())?v.GetString():null;
    internal static string[] Names(JsonElement value,string key,string? current)
    {
        if(value.ValueKind!=JsonValueKind.Object||!value.TryGetProperty(key,out var arr)||arr.ValueKind!=JsonValueKind.Array)return [];
        var names=new List<string>();
        // Include current name first only when it is actually returned by OBS.
        var valid=arr.EnumerateArray().Where(v=>v.ValueKind==JsonValueKind.String).Select(v=>v.GetString())
            .Where(ValidName).Select(v=>v!).Distinct(StringComparer.Ordinal).ToArray();
        if(current is not null&&valid.Contains(current,StringComparer.Ordinal))names.Add(current);
        names.AddRange(valid.Where(n=>n!=current).Take(Limit-names.Count));
        return names.ToArray();
    }
}
internal sealed record ObsDetails
{
    [JsonPropertyName("output_control")] public bool? OutputControl {get;init;}
    [JsonPropertyName("record_enabled")] public bool RecordEnabled {get;init;}
    [JsonPropertyName("audio_enabled")] public bool AudioEnabled {get;init;}
    [JsonPropertyName("audio")] public ObsAudioInput[]? Audio {get;init;}
    [JsonPropertyName("source_enabled")] public bool SourceEnabled {get;init;}
    [JsonPropertyName("switch_enabled")] public bool SwitchEnabled {get;init;}
    [JsonPropertyName("switcher")] public ObsSwitchState? Switcher {get;init;}
    [JsonPropertyName("selection_enabled")] public bool SelectionEnabled {get;init;}
    [JsonPropertyName("profile")] public string? Profile {get;init;}
    [JsonPropertyName("profiles")] public string[] Profiles {get;init;}=[];
    [JsonPropertyName("collection")] public string? Collection {get;init;}
    [JsonPropertyName("collections")] public string[] Collections {get;init;}=[];
    [JsonPropertyName("stream_kbps")] public double? StreamKbps {get;init;}
    [JsonPropertyName("stream_seconds")] public long? StreamSeconds {get;init;}
    [JsonPropertyName("congestion_pct")] public double? CongestionPct {get;init;}
    [JsonPropertyName("stream_skipped")] public long? StreamSkipped {get;init;}
    [JsonPropertyName("stream_frames")] public long? StreamFrames {get;init;}
    [JsonPropertyName("stream_skipped_delta")] public long? StreamSkippedDelta {get;init;}
    [JsonPropertyName("cpu_pct")] public double? CpuPct {get;init;}
    [JsonPropertyName("memory_mb")] public double? MemoryMb {get;init;}
    [JsonPropertyName("fps")] public double? Fps {get;init;}
    [JsonPropertyName("render_ms")] public double? RenderMs {get;init;}
    [JsonPropertyName("render_skipped")] public long? RenderSkipped {get;init;}
    [JsonPropertyName("encode_skipped")] public long? EncodeSkipped {get;init;}
    [JsonPropertyName("nic")] public string? Nic {get;init;}
    [JsonPropertyName("up_kbps")] public double? UpKbps {get;init;}
    [JsonPropertyName("down_kbps")] public double? DownKbps {get;init;}
    // Only deltas are uploaded; local counters/timestamps are excluded.
    [JsonIgnore] public StreamCounter? StreamCounter {get;init;}
}
internal sealed record StreamCounter(long Bytes,long DurationMs,long? Skipped,long Tick,int ProcessId);
internal sealed record NicCounter(string Id,string Name,long Sent,long Received,long Tick);
internal sealed record NetworkOption(string Id,string Label)
{
    public override string ToString()=>Label;
}
internal static class TelemetryMath
{
    internal static double? Kbps(long before,long after,double seconds)
    {
        if(before<0||after<before||!double.IsFinite(seconds)||seconds<0.5||seconds>25)return null;
        double rate=(after-before)*8d/(1000*seconds);
        return double.IsFinite(rate)&&rate<=100_000_000?Math.Round(rate,1):null;
    }
    internal static (double? Kbps,long? Skipped) StreamDelta(StreamCounter? before,StreamCounter? after)
    {
        if(before is null||after is null||before.ProcessId!=after.ProcessId||after.DurationMs<before.DurationMs)return (null,null);
        double seconds=Stopwatch.GetElapsedTime(before.Tick,after.Tick).TotalSeconds;
        // A restart/reset or very delayed sample must not generate a bandwidth spike.
        if(!double.IsFinite(seconds)||seconds<0.5||seconds>25||Math.Abs((after.DurationMs-before.DurationMs)-seconds*1000)>2500)return (null,null);
        var rate=Kbps(before.Bytes,after.Bytes,seconds);
        long? skipped=rate is not null&&before.Skipped is long a&&after.Skipped is long b&&b>=a?b-a:null;
        return(rate,skipped);
    }
    internal static double? Number(JsonElement v,string name,double max)
        => v.ValueKind==JsonValueKind.Object&&v.TryGetProperty(name,out var x)&&x.ValueKind==JsonValueKind.Number&&x.TryGetDouble(out double n)&&double.IsFinite(n)&&n>=0&&n<=max?Math.Round(n,2):null;
    internal static long? Count(JsonElement v,string name)
        => v.ValueKind==JsonValueKind.Object&&v.TryGetProperty(name,out var x)&&x.ValueKind==JsonValueKind.Number&&x.TryGetInt64(out long n)&&n>=0&&n<=9_000_000_000_000_000L?n:null;
}
internal static class NetworkTelemetry
{
    private static NetworkInterface[] Adapters()=>NetworkInterface.GetAllNetworkInterfaces()
        .Where(x=>x.NetworkInterfaceType!=NetworkInterfaceType.Loopback&&!x.IsReceiveOnly).ToArray();
    internal static NetworkOption[] Options(string? saved)
    {
        var list=new List<NetworkOption>{new("","Automatica (unica scheda attiva con gateway)")};
        try{
            list.AddRange(Adapters().Select(x=>new NetworkOption(x.Id,x.Name+" · "+x.OperationalStatus)).OrderBy(x=>x.Label));
        }catch{/* No access to adapters; preserve stored choice. */}
        if(!string.IsNullOrEmpty(saved)&&!list.Any(x=>x.Id==saved))list.Add(new(saved,"Scheda configurata non disponibile"));
        return list.ToArray();
    }
    private static bool HasGateway(NetworkInterface adapter)
    {
        try{return adapter.GetIPProperties().GatewayAddresses.Any(g=>!g.Address.Equals(IPAddress.Any)&&!g.Address.Equals(IPAddress.IPv6Any));}
        catch{return false;}
    }
    internal static NicCounter? Sample(string? configured)
    {
        try{
            var active=Adapters().Where(x=>x.OperationalStatus==OperationalStatus.Up).ToArray();
            NetworkInterface? nic;
            if(!string.IsNullOrEmpty(configured))nic=active.FirstOrDefault(x=>x.Id==configured);
            else{
                var candidates=active.Where(HasGateway).ToArray();
                nic=candidates.Length==1?candidates[0]:null;
            }
            if(nic is null)return null;
            var stat=nic.GetIPStatistics();
            if(stat.BytesSent<0||stat.BytesReceived<0)return null;
            string label=ObsCatalog.ValidName(nic.Name)?nic.Name:"Scheda di rete selezionata";
            return new(nic.Id,label,stat.BytesSent,stat.BytesReceived,Stopwatch.GetTimestamp());
        }catch{return null;}
    }
    internal static ObsDetails AddRates(ObsDetails details,NicCounter? before,NicCounter? after)
    {
        if(after is null)return details with {Nic=null,UpKbps=null,DownKbps=null};
        if(before is null||before.Id!=after.Id)return details with {Nic=after.Name,UpKbps=null,DownKbps=null};
        double seconds=Stopwatch.GetElapsedTime(before.Tick,after.Tick).TotalSeconds;
        return details with {Nic=after.Name,UpKbps=TelemetryMath.Kbps(before.Sent,after.Sent,seconds),DownKbps=TelemetryMath.Kbps(before.Received,after.Received,seconds)};
    }
}
