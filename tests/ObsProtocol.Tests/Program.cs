using System.Net.WebSockets;
using System.Text.Json;
using Microsoft.AspNetCore.Hosting.Server;
using Microsoft.AspNetCore.Hosting.Server.Features;
using StreamControl.Agent;

const string Password="TestPassword!",Salt="salt-fixture",Challenge="challenge-fixture";
const string Expected="gWoY1kGXS6QQ25bxtMzyuwE5FDbQ4TE64pMQgz7bNNs=";
if(ObsProtocol.Authentication(Password,Salt,Challenge)!=Expected)throw new Exception("Authentication vector mismatch.");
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
    try{await client.RequestAsync("StartStream",cancel.Token);throw new Exception("Unexpected mismatched response accepted");}
    catch(InvalidDataException){}
    Console.WriteLine("PASS: OBS auth, WebSocket handshake, status, allowlist and response correlation");
}finally{await app.StopAsync(CancellationToken.None);await app.DisposeAsync();}
