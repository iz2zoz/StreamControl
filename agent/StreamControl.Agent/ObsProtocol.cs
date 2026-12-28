using System.Net.WebSockets;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;

namespace StreamControl.Agent;
// obs-websocket 5.x JSON protocol; only localhost, authentication required.
internal sealed class ObsProtocol : IDisposable
{
    private readonly ClientWebSocket _socket=new();
    private const int MaxMessage=1024*1024;
    internal static string Authentication(string password,string salt,string challenge)
    {
        string secret=Convert.ToBase64String(SHA256.HashData(Encoding.UTF8.GetBytes(password+salt)));
        return Convert.ToBase64String(SHA256.HashData(Encoding.UTF8.GetBytes(secret+challenge)));
    }
    internal static async Task<ObsProtocol> ConnectAsync(int port,string password,CancellationToken ct,bool meters=false)
    {
        var client=new ObsProtocol();
        try {
            client._socket.Options.AddSubProtocol("obswebsocket.json");
            client._socket.Options.Proxy=new System.Net.WebProxy();
            await client._socket.ConnectAsync(new Uri($"ws://127.0.0.1:{port}"),ct);
            var hello=await client.ReceiveAsync(ct);
            if(hello.GetProperty("op").GetInt32()!=0)throw new InvalidDataException("Hello OBS non valido.");
            var d=hello.GetProperty("d");
            if(d.GetProperty("rpcVersion").GetInt32()<1||!d.TryGetProperty("authentication",out var auth))
                throw new InvalidDataException("WebSocket OBS deve richiedere autenticazione.");
            string salt=auth.GetProperty("salt").GetString()??throw new InvalidDataException();
            string challenge=auth.GetProperty("challenge").GetString()??throw new InvalidDataException();
            await client.SendAsync(new {op=1,d=new {rpcVersion=1,authentication=Authentication(password,salt,challenge),eventSubscriptions=meters?65536:0}},ct);
            var identified=await client.ReceiveAsync(ct);
            if(identified.GetProperty("op").GetInt32()!=2||identified.GetProperty("d").GetProperty("negotiatedRpcVersion").GetInt32()!=1)
                throw new InvalidDataException("Identificazione OBS non riuscita.");
            return client;
        } catch {client.Dispose();throw;}
    }
    private async Task SendAsync(object value,CancellationToken ct)
    {
        byte[] bytes=JsonSerializer.SerializeToUtf8Bytes(value);
        await _socket.SendAsync(new ArraySegment<byte>(bytes),WebSocketMessageType.Text,true,ct);
    }
    private async Task<JsonElement> ReceiveAsync(CancellationToken ct)
    {
        using var buffer=new MemoryStream();
        byte[] chunk=new byte[8192];
        while(true){
            var part=await _socket.ReceiveAsync(new ArraySegment<byte>(chunk),ct);
            if(part.MessageType!=WebSocketMessageType.Text||buffer.Length+part.Count>MaxMessage)
                throw new InvalidDataException("Messaggio OBS non valido.");
            buffer.Write(chunk,0,part.Count);
            if(part.EndOfMessage)break;
        }
        using var doc=JsonDocument.Parse(buffer.ToArray());return doc.RootElement.Clone();
    }
    internal async Task<JsonElement> RequestAsync(string type,CancellationToken ct,string? target=null,int? itemId=null,bool? itemEnabled=null,string? inputUuid=null,double? volumeDb=null,bool? muted=null)
    {
        // Only requests used by this agent; no arbitrary commands or request data.
        if(type is not ("GetInputList" or "GetInputVolume" or "GetInputMute" or "SetInputVolume" or "SetInputMute" or "GetStreamStatus" or "GetRecordStatus" or "GetOutputList" or "StartStream" or "StopStream" or "StartRecord" or "StopRecord" or "GetSceneItemList" or "SetSceneItemEnabled" or "GetStats" or "GetProfileList" or "GetSceneCollectionList" or "SetCurrentProfile" or "SetCurrentSceneCollection" or "GetCurrentProgramScene" or "GetStudioModeEnabled" or "GetCurrentPreviewScene" or "GetSourceScreenshot" or "GetSceneList" or "GetSceneTransitionList" or "GetCurrentSceneTransitionCursor" or "SetCurrentPreviewScene" or "SetCurrentProgramScene" or "SetCurrentSceneTransition" or "TriggerStudioModeTransition"))
            throw new ArgumentException("Richiesta OBS non consentita.");
        if(type!="SetSceneItemEnabled"&&(itemId is not null||itemEnabled is not null))
            throw new ArgumentException("Parametri sorgente non previsti.");
        bool audio=type is "GetInputVolume" or "GetInputMute" or "SetInputVolume" or "SetInputMute";
        if(!audio&&(inputUuid is not null||volumeDb is not null||muted is not null))throw new ArgumentException("Parametri audio non previsti.");
        string id=Guid.NewGuid().ToString("N");
        if(audio){
            if(!ObsCatalog.ValidName(target)||!ObsAudio.ValidUuid(inputUuid)||
               (type=="SetInputVolume"?volumeDb is null||!ObsAudio.ValidDb(volumeDb.Value):volumeDb is not null)||
               (type=="SetInputMute"?muted is null:muted is not null))throw new ArgumentException("Parametri audio non validi.");
            var requestData=new Dictionary<string,object>();
            if(inputUuid is not null)requestData["inputUuid"]=inputUuid;else requestData["inputName"]=target!;
            if(volumeDb is double db)requestData["inputVolumeDb"]=db;
            if(muted is bool m)requestData["inputMuted"]=m;
            await SendAsync(new {op=6,d=new {requestType=type,requestId=id,requestData}},ct);
        }else if(type is "SetCurrentProfile" or "SetCurrentSceneCollection" or "SetCurrentPreviewScene" or "SetCurrentProgramScene" or "SetCurrentSceneTransition"){
            if(!ObsCatalog.ValidName(target))throw new ArgumentException("Nome OBS non valido.");
            object requestData=type switch{
                "SetCurrentProfile"=>new {profileName=target},
                "SetCurrentSceneCollection"=>new {sceneCollectionName=target},
                "SetCurrentSceneTransition"=>new {transitionName=target},
                _=>new {sceneName=target}
            };
            await SendAsync(new {op=6,d=new {requestType=type,requestId=id,requestData}},ct);
        }else if(type=="GetSceneItemList"){
            if(!ObsCatalog.ValidName(target))throw new ArgumentException("Scena non valida.");
            await SendAsync(new {op=6,d=new {requestType=type,requestId=id,requestData=new {sceneName=target}}},ct);
        }else if(type=="SetSceneItemEnabled"){
            if(!ObsCatalog.ValidName(target)||itemId is null||itemId.Value<0||itemEnabled is null)
                throw new ArgumentException("Sorgente non valida.");
            await SendAsync(new {op=6,d=new {requestType=type,requestId=id,requestData=new {sceneName=target,sceneItemId=itemId.Value,sceneItemEnabled=itemEnabled.Value}}},ct);
        }else if(type=="GetSourceScreenshot"){
            if(!ObsCatalog.ValidName(target))throw new ArgumentException("Scena non valida.");
            await SendAsync(new {op=6,d=new {requestType=type,requestId=id,requestData=new {sourceName=target,imageFormat="jpg",imageWidth=320,imageCompressionQuality=45}}},ct);
        }else{
            if(target is not null)throw new ArgumentException("Parametro non previsto.");
            await SendAsync(new {op=6,d=new {requestType=type,requestId=id}},ct);
        }
        while(true){
            var response=await ReceiveAsync(ct);
            int op=response.GetProperty("op").GetInt32();
            if(op==5)continue;
            if(op!=7)throw new InvalidDataException("Risposta OBS non valida.");
            var d=response.GetProperty("d");
            if(d.GetProperty("requestId").GetString()!=id||d.GetProperty("requestType").GetString()!=type)
                throw new InvalidDataException("Risposta OBS non corrispondente.");
            if(!d.GetProperty("requestStatus").GetProperty("result").GetBoolean())
                throw new ObsRequestException();
            return d.TryGetProperty("responseData",out var data)?data:default;
        }
    }
    internal async Task<Dictionary<string,double>> SamplePeaksAsync(CancellationToken ct)
    {
        var peaks=new Dictionary<string,double>(StringComparer.Ordinal);
        using var sample=CancellationTokenSource.CreateLinkedTokenSource(ct);
        sample.CancelAfter(TimeSpan.FromMilliseconds(350));
        try{
            for(int i=0;i<12;i++)ObsAudio.AddPeaks(await ReceiveAsync(sample.Token),peaks);
        }catch(OperationCanceledException) when(!ct.IsCancellationRequested){}
        return peaks;
    }
    public void Dispose()=>_socket.Dispose();
}
internal sealed class ObsRequestException : Exception {}
