using System.Diagnostics;
using System.Net.WebSockets;
using System.Text.Json;
using Microsoft.AspNetCore.Hosting.Server;
using Microsoft.AspNetCore.Hosting.Server.Features;
using StreamControl.Agent;

const string Password="TestPassword!",Salt="salt-fixture",Challenge="challenge-fixture";
const string Expected="gWoY1kGXS6QQ25bxtMzyuwE5FDbQ4TE64pMQgz7bNNs=";
if(ObsProtocol.Authentication(Password,Salt,Challenge)!=Expected)throw new Exception("Authentication vector mismatch.");
if(TelemetryMath.Kbps(1000,4_001_000,5)!=6400||TelemetryMath.Kbps(99,1,5)!=null||TelemetryMath.Kbps(1,2,30)!=null)
    throw new Exception("Rate/reset/age mismatch.");
long t=Stopwatch.GetTimestamp(), later=t+Stopwatch.Frequency*5;
var previous=new StreamCounter(1000,10000,4,t,10);
var nextCounter=new StreamCounter(4_001_000,15000,6,later,10);
var streamDelta=TelemetryMath.StreamDelta(previous,nextCounter);
if(streamDelta.Kbps!=6400||streamDelta.Skipped!=2||TelemetryMath.StreamDelta(previous,nextCounter with {DurationMs=500}).Kbps!=null
   ||TelemetryMath.StreamDelta(previous,nextCounter with {ProcessId=11}).Kbps!=null)throw new Exception("Stream delta mismatch.");
var nicA=new NicCounter("eth","Ethernet",1000,1000,t);
var nicB=new NicCounter("eth","Ethernet",4_001_000,1_001_000,later);
var network=NetworkTelemetry.AddRates(new ObsDetails(),nicA,nicB);
if(network.UpKbps!=6400||network.DownKbps!=1600||NetworkTelemetry.AddRates(new ObsDetails(),nicA,nicB with {Id="wifi"}).UpKbps!=null)
    throw new Exception("Network rate mismatch.");
using(var doc=JsonDocument.Parse(JsonSerializer.Serialize(new ObsDetails{StreamCounter=nextCounter})))
    if(doc.RootElement.TryGetProperty("StreamCounter",out _)||doc.RootElement.TryGetProperty("streamCounter",out _))throw new Exception("Raw counter serialized.");
if(ObsCatalog.ValidName("")||ObsCatalog.ValidName(new string('a',129))||!ObsCatalog.ValidName("Messa – HD"))throw new Exception("Catalog name validation.");
var cache=new ObsCatalogCache().Update(new ObsDetails{Profiles=["HD","UHD"],Collections=["Messa"]},DateTimeOffset.UtcNow);
var retained=cache.Update(new ObsDetails(),DateTimeOffset.UtcNow);
if(retained.Profiles?.Names.Length!=2||retained.Collections?.Names.Length!=1||
    retained.ForHeartbeat(new ObsDetails{Profiles=["HD"]}).Profiles is not null||
    retained.ForHeartbeat(null).Profiles is null)throw new Exception("Catalog cache lost or duplicated.");
using var sceneJson=JsonDocument.Parse("""{"currentProgramSceneName":"Camera","currentPreviewSceneName":"RVM","scenes":[{"sceneName":"Camera"},{"sceneName":"RVM"},{"sceneName":"Tappo"}]}""");
using var transitionJson=JsonDocument.Parse("""{"currentSceneTransitionName":"Fade","transitions":[{"transitionName":"Cut"},{"transitionName":"Fade"}]}""");
var sw=ObsSwitching.Parse("Messa",true,sceneJson.RootElement,transitionJson.RootElement,1)??throw new Exception("Switch catalog missing");
if(!ObsSwitching.Allowed(sw,"take","RVM",sw.Context)||!ObsSwitching.Allowed(sw,"set_preview","Tappo",sw.Context)||
   !ObsSwitching.Allowed(sw,"set_transition","Cut",sw.Context)||ObsSwitching.Allowed(sw,"set_program","RVM",sw.Context)||
   ObsSwitching.Allowed(sw,"take","Camera",sw.Context)||ObsSwitching.Allowed(sw,"take","RVM",sw.Context with {Preview="Tappo"})||
   ObsSwitching.Allowed(sw with {Stable=false},"take","RVM",sw.Context)||ObsSwitching.Allowed(sw,"set_preview","Missing",sw.Context))
    throw new Exception("Switch guard mismatch.");
using var itemsJson=JsonDocument.Parse("""{"sceneItems":[{"sceneItemId":7,"sourceName":"Logo","sceneItemEnabled":true},{"sceneItemId":8,"sourceName":"Logo","sceneItemEnabled":false}]}""");
var items=ObsSwitching.ParseItems("Camera",itemsJson.RootElement)??throw new Exception("Missing sources.");
var itemState=sw with {Items=items};
if(items.Length!=2||!ObsSwitching.SourceAllowed(itemState,"hide_source",items[0],sw.Context)||
    !ObsSwitching.SourceAllowed(itemState,"show_source",items[1],sw.Context)||
    ObsSwitching.SourceAllowed(itemState,"show_source",items[0],sw.Context)||
    ObsSwitching.SourceAllowed(itemState,"hide_source",items[0] with {Id=9},sw.Context)||
    ObsSwitching.SourceAllowed(itemState,"hide_source",items[0],sw.Context with {Program="RVM"})||
    !ObsSwitching.SourceReached(items,items[0],true)||ObsSwitching.SourceReached(items,items[0],false))
    throw new Exception("Source identity and desired-state guard mismatch.");
var off=ObsSwitching.Parse("Messa",false,sceneJson.RootElement,transitionJson.RootElement,1)!;
if(!ObsSwitching.Allowed(off,"set_program","RVM",off.Context)||ObsSwitching.Allowed(off,"take","RVM",off.Context))
    throw new Exception("Studio mode guard mismatch.");
var afterSwitch=sw with {Context=sw.Context with {Program="RVM",Preview="Camera"}};
if(!ObsSwitching.Reached(afterSwitch,"take","RVM",sw.Context)||ObsSwitching.Reached(afterSwitch with {Stable=false},"take","RVM",sw.Context)||
   ObsSwitching.Reached(sw,"take","RVM",sw.Context))throw new Exception("Verified Program guard mismatch.");
const string MicUuid="11111111-2222-3333-4444-555555555555";
var mic=new ObsAudioInput("Mic",MicUuid,-12.5,false);
var mute=new ObsAudioCommand("Mic",MicUuid,-12.5,false);
var gain=mute with {ValueDb=-6};
if(!ObsAudio.Valid(mute,"mute_input","Mic")||!ObsAudio.Valid(gain,"set_input_volume","Mic")||
   ObsAudio.Valid(mute,"unmute_input","Mic")||ObsAudio.Valid(gain with {ValueDb=27},"set_input_volume","Mic")||
   !ObsAudio.Matches(mic,mute)||ObsAudio.Matches(mic with {Uuid=null},mute)||ObsAudio.Matches(mic with {Db=-3},mute)||
   !ObsAudio.Reached(mic with {Muted=true},mute,"mute_input")||!ObsAudio.Reached(mic with {Db=-6},gain,"set_input_volume"))
    throw new Exception("Audio identity/desired-state guard mismatch.");
using var meters=JsonDocument.Parse("""{"op":5,"d":{"eventType":"InputVolumeMeters","eventData":{"inputs":[{"inputName":"Mic","inputLevelsMul":[[0.01,0.1,1],[0.2,0.5,1]]},{"inputName":"Silent","inputLevelsMul":[[0,0,0]]}]}}}""");
var peaks=new Dictionary<string,double>();
ObsAudio.AddPeaks(meters.RootElement,peaks);
if(Math.Abs(peaks["Mic"]+6.0206)>0.001||peaks["Silent"]!=-100||peaks.ContainsKey("Missing"))throw new Exception("Channel peak conversion mismatch.");
var builder=WebApplication.CreateBuilder(args);
builder.WebHost.UseUrls("http://127.0.0.1:0");
var app=builder.Build();
app.UseWebSockets();
using var cancel=new CancellationTokenSource(TimeSpan.FromSeconds(20));
static async Task Send(WebSocket ws,object value,CancellationToken ct)
    => await ws.SendAsync(new ArraySegment<byte>(JsonSerializer.SerializeToUtf8Bytes(value)),WebSocketMessageType.Text,true,ct);
static async Task<JsonElement> Receive(WebSocket ws,CancellationToken ct)
{
    using var data=new MemoryStream();var chunk=new byte[4096];
    while(true){
        var r=await ws.ReceiveAsync(new ArraySegment<byte>(chunk),ct);
        if(r.MessageType!=WebSocketMessageType.Text)throw new Exception("Expected text");
        data.Write(chunk,0,r.Count);if(r.EndOfMessage)break;
    }
    using var doc=JsonDocument.Parse(data.ToArray());return doc.RootElement.Clone();
}
app.Run(async context=>{
    using var ws=await context.WebSockets.AcceptWebSocketAsync("obswebsocket.json");
    await Send(ws,new {op=0,d=new {rpcVersion=1,authentication=new {salt=Salt,challenge=Challenge}}},cancel.Token);
    var identify=await Receive(ws,cancel.Token);
    if(identify.GetProperty("op").GetInt32()!=1||identify.GetProperty("d").GetProperty("authentication").GetString()!=Expected)
        throw new Exception("Identify mismatch.");
    await Send(ws,new {op=2,d=new {negotiatedRpcVersion=1}},cancel.Token);
    var request=await Receive(ws,cancel.Token);
    var d=request.GetProperty("d");string? id=d.GetProperty("requestId").GetString();
    if(request.GetProperty("op").GetInt32()!=6||d.GetProperty("requestType").GetString()!="GetStreamStatus")
        throw new Exception("Request mismatch.");
    await Send(ws,new {op=7,d=new {requestType="GetStreamStatus",requestId=id,requestStatus=new {result=true,code=100},responseData=new {outputActive=false,outputReconnecting=false}}},cancel.Token);
    var catalog=await Receive(ws,cancel.Token);
    d=catalog.GetProperty("d");
    if(d.GetProperty("requestType").GetString()!="GetProfileList")throw new Exception("Expected profile list.");
    await Send(ws,new {op=7,d=new {requestType="GetProfileList",requestId=d.GetProperty("requestId").GetString(),requestStatus=new {result=true,code=100},
        responseData=new {currentProfileName="Messa – HD",profiles=new[]{"Messa – HD","Test"}}}},cancel.Token);
    foreach(var (type,key,target) in new[]{("SetCurrentProfile","profileName","Test"),("SetCurrentSceneCollection","sceneCollectionName","Regia 2")}){
        var change=await Receive(ws,cancel.Token);d=change.GetProperty("d");
        if(d.GetProperty("requestType").GetString()!=type||d.GetProperty("requestData").GetProperty(key).GetString()!=target)
            throw new Exception("Selection argument mismatch.");
        await Send(ws,new {op=7,d=new {requestType=type,requestId=d.GetProperty("requestId").GetString(),requestStatus=new {result=true,code=100}}},cancel.Token);
    }
    var screenshot=await Receive(ws,cancel.Token);d=screenshot.GetProperty("d");
    var shotArgs=d.GetProperty("requestData");
    if(d.GetProperty("requestType").GetString()!="GetSourceScreenshot"||shotArgs.GetProperty("sourceName").GetString()!="Program test"||
       shotArgs.GetProperty("imageFormat").GetString()!="jpg"||shotArgs.GetProperty("imageWidth").GetInt32()!=320||
       shotArgs.GetProperty("imageCompressionQuality").GetInt32()!=45)throw new Exception("Screenshot request mismatch.");
    await Send(ws,new {op=7,d=new {requestType="GetSourceScreenshot",requestId=d.GetProperty("requestId").GetString(),requestStatus=new {result=true,code=100},responseData=new {imageData="fixture"}}},cancel.Token);
    foreach(var type in new[]{"GetSceneCollectionList","GetStudioModeEnabled","GetSceneTransitionList","GetStudioModeEnabled","GetSceneCollectionList","GetSceneList","GetCurrentSceneTransitionCursor"}){
        var query=await Receive(ws,cancel.Token);d=query.GetProperty("d");
        if(d.GetProperty("requestType").GetString()!=type||d.TryGetProperty("requestData",out _))throw new Exception("Switch query mismatch: "+type);
        object response=type switch{
            "GetSceneCollectionList"=>new {currentSceneCollectionName="Messa",sceneCollections=new[]{"Messa"}},
            "GetStudioModeEnabled"=>new {studioModeEnabled=true},
            "GetSceneTransitionList"=>transitionJson.RootElement,
            "GetSceneList"=>sceneJson.RootElement,
            _=>new {transitionCursor=1.0}
        };
        await Send(ws,new {op=7,d=new {requestType=type,requestId=d.GetProperty("requestId").GetString(),requestStatus=new {result=true,code=100},responseData=response}},cancel.Token);
    }
    foreach(var (type,key,target) in new[]{("SetCurrentPreviewScene","sceneName","RVM"),("SetCurrentProgramScene","sceneName","Camera"),("SetCurrentSceneTransition","transitionName","Cut")}){
        d=(await Receive(ws,cancel.Token)).GetProperty("d");
        if(d.GetProperty("requestType").GetString()!=type||d.GetProperty("requestData").GetProperty(key).GetString()!=target)
            throw new Exception("Switch request arguments mismatch.");
        await Send(ws,new {op=7,d=new {requestType=type,requestId=d.GetProperty("requestId").GetString(),requestStatus=new {result=true,code=100}}},cancel.Token);
    }
    d=(await Receive(ws,cancel.Token)).GetProperty("d");
    if(d.GetProperty("requestType").GetString()!="TriggerStudioModeTransition"||d.TryGetProperty("requestData",out _))throw new Exception("TAKE request mismatch.");
    await Send(ws,new {op=7,d=new {requestType="TriggerStudioModeTransition",requestId=d.GetProperty("requestId").GetString(),requestStatus=new {result=true,code=100}}},cancel.Token);
    foreach(var type in new[]{"StartRecord","StopRecord"}){
        d=(await Receive(ws,cancel.Token)).GetProperty("d");
        if(d.GetProperty("requestType").GetString()!=type||d.TryGetProperty("requestData",out _))throw new Exception("Recording request mismatch.");
        await Send(ws,new {op=7,d=new {requestType=type,requestId=d.GetProperty("requestId").GetString(),requestStatus=new {result=true,code=100}}},cancel.Token);
    }
    d=(await Receive(ws,cancel.Token)).GetProperty("d");
    if(d.GetProperty("requestType").GetString()!="GetSceneItemList"||d.GetProperty("requestData").GetProperty("sceneName").GetString()!="Camera")
        throw new Exception("Scene item list request mismatch.");
    await Send(ws,new {op=7,d=new {requestType="GetSceneItemList",requestId=d.GetProperty("requestId").GetString(),requestStatus=new {result=true,code=100},responseData=itemsJson.RootElement}},cancel.Token);
    d=(await Receive(ws,cancel.Token)).GetProperty("d");
    var itemArgs=d.GetProperty("requestData");
    if(d.GetProperty("requestType").GetString()!="SetSceneItemEnabled"||itemArgs.GetProperty("sceneName").GetString()!="Camera"||
        itemArgs.GetProperty("sceneItemId").GetInt32()!=7||itemArgs.GetProperty("sceneItemEnabled").GetBoolean())
        throw new Exception("Explicit visibility RPC mismatch.");
    await Send(ws,new {op=7,d=new {requestType="SetSceneItemEnabled",requestId=d.GetProperty("requestId").GetString(),requestStatus=new {result=true,code=100}}},cancel.Token);
    foreach(var type in new[]{"GetInputVolume","GetInputMute","SetInputVolume","SetInputMute"}){
        d=(await Receive(ws,cancel.Token)).GetProperty("d");
        var audioArgs=d.GetProperty("requestData");
        if(d.GetProperty("requestType").GetString()!=type||audioArgs.GetProperty("inputUuid").GetString()!=MicUuid)
            throw new Exception("Audio identity RPC mismatch.");
        if(type=="SetInputVolume"&&audioArgs.GetProperty("inputVolumeDb").GetDouble()!=-6||
           type=="SetInputMute"&&!audioArgs.GetProperty("inputMuted").GetBoolean())throw new Exception("Audio absolute value mismatch.");
        object response=type switch {"GetInputVolume"=>new {inputVolumeDb=-12.5},"GetInputMute"=>new {inputMuted=false},_=>new {verified=true}};
        await Send(ws,new {op=7,d=new {requestType=type,requestId=d.GetProperty("requestId").GetString(),requestStatus=new {result=true,code=100},responseData=response}},cancel.Token);
    }
    var next=await Receive(ws,cancel.Token);
    await Send(ws,new {op=7,d=new {requestType="StartStream",requestId="wrong-id",requestStatus=new {result=true,code=100}}},cancel.Token);
});
await app.StartAsync(cancel.Token);
try{
    var addr=app.Services.GetRequiredService<IServer>().Features.Get<IServerAddressesFeature>()!.Addresses.Single();
    int port=new Uri(addr).Port;
    using var client=await ObsProtocol.ConnectAsync(port,Password,cancel.Token);
    var data=await client.RequestAsync("GetStreamStatus",cancel.Token);
    if(data.GetProperty("outputActive").GetBoolean())throw new Exception("Status mismatch");
    try{await client.RequestAsync("SetScene",cancel.Token);throw new Exception("Unexpected arbitrary request");}
    catch(ArgumentException){}
    var list=await client.RequestAsync("GetProfileList",cancel.Token);
    if(!ObsCatalog.Names(list,"profiles",ObsCatalog.ReadName(list,"currentProfileName")).SequenceEqual(new[]{"Messa – HD","Test"}))
        throw new Exception("Catalog mismatch.");
    try{await client.RequestAsync("SetCurrentProfile",cancel.Token);throw new Exception("Missing name accepted");}
    catch(ArgumentException){}
    await client.RequestAsync("SetCurrentProfile",cancel.Token,"Test");
    await client.RequestAsync("SetCurrentSceneCollection",cancel.Token,"Regia 2");
    var screenshot=await client.RequestAsync("GetSourceScreenshot",cancel.Token,"Program test");
    if(screenshot.GetProperty("imageData").GetString()!="fixture")throw new Exception("Screenshot response mismatch.");
    var stateRead=await ObsSwitching.ReadAsync(client,cancel.Token);
    if(stateRead is null||stateRead.Context!=sw.Context||!stateRead.Stable||!stateRead.Scenes.SequenceEqual(sw.Scenes))
        throw new Exception("Live switch-state RPC mismatch.");
    try{await client.RequestAsync("TriggerStudioModeTransition",cancel.Token,"RVM");throw new Exception("TAKE with arbitrary parameter accepted");}
    catch(ArgumentException){}
    try{await client.RequestAsync("SetCurrentPreviewScene",cancel.Token);throw new Exception("Missing scene accepted");}
    catch(ArgumentException){}
    await client.RequestAsync("SetCurrentPreviewScene",cancel.Token,"RVM");
    await client.RequestAsync("SetCurrentProgramScene",cancel.Token,"Camera");
    await client.RequestAsync("SetCurrentSceneTransition",cancel.Token,"Cut");
    await client.RequestAsync("TriggerStudioModeTransition",cancel.Token);
    try{await client.RequestAsync("SetSceneItemEnabled",cancel.Token,"Camera");throw new Exception("Missing source fields accepted");}
    catch(ArgumentException){}
    try{await client.RequestAsync("StartRecord",cancel.Token,"Camera");throw new Exception("Arbitrary record target accepted");}
    catch(ArgumentException){}
    await client.RequestAsync("StartRecord",cancel.Token);
    await client.RequestAsync("StopRecord",cancel.Token);
    var listed=await ObsSwitching.ReadItemsAsync(client,"Camera",cancel.Token);
    if(listed is null||!listed.SequenceEqual(items))throw new Exception("Scene items response mismatch.");
    await client.RequestAsync("SetSceneItemEnabled",cancel.Token,"Camera",7,false);
    var observedAudio=await ObsAudio.ReadInputAsync(client,"Mic",MicUuid,cancel.Token);
    if(observedAudio!=mic)throw new Exception("Audio state RPC mismatch.");
    try{await client.RequestAsync("SetInputVolume",cancel.Token,"Mic",volumeDb:double.NaN);throw new Exception("Invalid gain accepted");}
    catch(ArgumentException){}
    await client.RequestAsync("SetInputVolume",cancel.Token,"Mic",inputUuid:MicUuid,volumeDb:-6);
    await client.RequestAsync("SetInputMute",cancel.Token,"Mic",inputUuid:MicUuid,muted:true);
    try{await client.RequestAsync("StartStream",cancel.Token);throw new Exception("Unexpected mismatched response accepted");}
    catch(InvalidDataException){}
    Console.WriteLine("PASS: OBS auth, WebSocket handshake, status, catalog selection, allowlist, response correlation, telemetry deltas and guarded switch-state RPCs, recording, scene item visibility, audio fader/mute and peak conversion");
}finally{await app.StopAsync(CancellationToken.None);await app.DisposeAsync();}
