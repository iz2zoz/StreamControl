using System.Text.Json;
using System.Text.Json.Serialization;

namespace StreamControl.Agent;
internal sealed record CatalogEntry(
    [property:JsonPropertyName("names")] string[] Names,
    [property:JsonPropertyName("observed_utc")] DateTimeOffset ObservedUtc);
internal sealed record ObsCatalogCache(
    [property:JsonPropertyName("profiles")] CatalogEntry? Profiles=null,
    [property:JsonPropertyName("collections")] CatalogEntry? Collections=null)
{
    internal ObsCatalogCache Update(ObsDetails d,DateTimeOffset now)
        => new(d.Profiles.Length>0?new(d.Profiles,now):Profiles,
               d.Collections.Length>0?new(d.Collections,now):Collections);
    internal ObsCatalogCache ForHeartbeat(ObsDetails? live)
        => new((live?.Profiles.Length??0)>0?null:Profiles,(live?.Collections.Length??0)>0?null:Collections);
}
internal static class CatalogStore
{
    private static readonly string Folder=Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),"StreamControl");
    private static readonly string FilePath=Path.Combine(Folder,"obs-catalog.json");
    private static CatalogEntry? Valid(CatalogEntry? e) => e is not null && e.Names is {Length:>0 and <=ObsCatalog.Limit} names
        && names.All(ObsCatalog.ValidName)&&e.ObservedUtc> DateTimeOffset.UnixEpoch
        && e.ObservedUtc<=DateTimeOffset.UtcNow.AddMinutes(5)?e:null;
    internal static ObsCatalogCache Load()
    {
        if(!File.Exists(FilePath))return new();
        if(new FileInfo(FilePath).Length>65536)throw new InvalidDataException();
        var c=JsonSerializer.Deserialize<ObsCatalogCache>(File.ReadAllBytes(FilePath))??throw new InvalidDataException();
        return new(Valid(c.Profiles),Valid(c.Collections));
    }
    internal static void Save(ObsCatalogCache cache)
    {
        Directory.CreateDirectory(Folder);
        var tmp=FilePath+"."+Guid.NewGuid().ToString("N")+".tmp";
        try{File.WriteAllBytes(tmp,JsonSerializer.SerializeToUtf8Bytes(cache));File.Move(tmp,FilePath,true);}
        finally{if(File.Exists(tmp))File.Delete(tmp);}
    }
}
