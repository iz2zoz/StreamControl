using System.Text.Json;
using System.Text.Json.Serialization;

namespace StreamControl.Agent;
internal sealed record ObsMultiviewFrame(
    [property:JsonPropertyName("state")] string State,
    [property:JsonPropertyName("program_name")] string? ProgramName=null,
    [property:JsonPropertyName("program_jpeg")] string? ProgramJpeg=null,
    [property:JsonPropertyName("preview_state")] string PreviewState="unavailable",
    [property:JsonPropertyName("preview_name")] string? PreviewName=null,
    [property:JsonPropertyName("preview_jpeg")] string? PreviewJpeg=null,
    [property:JsonPropertyName("collection")] string? Collection=null);
internal sealed record MultiviewReply([property:JsonPropertyName("active")] bool Active);
internal static partial class ObsController
{
    internal static async Task<ObsMultiviewFrame> CaptureAsync(ObsSettings settings,CancellationToken ct)
    {
        if(!settings.IsConfigured||!settings.MultiviewEnabled)return new("unavailable");
        using var timeout=CancellationTokenSource.CreateLinkedTokenSource(ct);
        timeout.CancelAfter(TimeSpan.FromSeconds(3));
        var token=timeout.Token;
        try{
            using var process=Find(settings);
            if(process is null)return new("closed");
            using var ws=await ObsProtocol.ConnectAsync(settings.Port,settings.Password,token);
            var collection=ObsCatalog.ReadName(await ws.RequestAsync("GetSceneCollectionList",token),"currentSceneCollectionName");
            var program=ObsCatalog.ReadName(await ws.RequestAsync("GetCurrentProgramScene",token),"currentProgramSceneName");
            var pgm=await ScreenshotAsync(ws,program,token);
            string status=pgm is null?"unavailable":"ok", previewState="unavailable";
            string? preview=null,pvw=null;
            try{
                var studio=await ws.RequestAsync("GetStudioModeEnabled",token);
                if(!studio.GetProperty("studioModeEnabled").GetBoolean())previewState="off";
                else{
                    preview=ObsCatalog.ReadName(await ws.RequestAsync("GetCurrentPreviewScene",token),"currentPreviewSceneName");
                    pvw=await ScreenshotAsync(ws,preview,token);
                    if(pvw is not null)previewState="ok";
                }
            }catch{/* Program can still be displayed independently. */}
            if(process.HasExited)return new("closed");
            // Avoid attributing an older, identically named scene to a newly loaded collection.
            string? verifiedCollection=null;
            try{
                var after=ObsCatalog.ReadName(await ws.RequestAsync("GetSceneCollectionList",token),"currentSceneCollectionName");
                if(collection!=after)return new("unavailable");
                verifiedCollection=after;
            }catch{/* Still useful in the legacy multiview; live switcher requires the collection match. */}
            return new(status,program,pgm,previewState,preview,pvw,verifiedCollection);
        }catch{return new("unavailable");}
    }
    private static async Task<string?> ScreenshotAsync(ObsProtocol ws,string? name,CancellationToken ct)
    {
        if(name is null)return null;
        try{
            var data=await ws.RequestAsync("GetSourceScreenshot",ct,name);
            var url=data.GetProperty("imageData").GetString();
            if(url is null)return null;
            var prefix=url.StartsWith("data:image/jpeg;base64,",StringComparison.Ordinal)?"data:image/jpeg;base64,":
                url.StartsWith("data:image/jpg;base64,",StringComparison.Ordinal)?"data:image/jpg;base64,":null;
            if(prefix is null||url.Length-prefix.Length>81920)return null;
            var bytes=Convert.FromBase64String(url[prefix.Length..]);
            if(bytes.Length is <4 or >61440||bytes[0]!=255||bytes[1]!=216||bytes[^2]!=255||bytes[^1]!=217)return null;
            return Convert.ToBase64String(bytes);
        }catch{return null;}
    }
}
