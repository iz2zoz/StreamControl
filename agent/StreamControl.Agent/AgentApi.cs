using System.IO;
using System.Net;
using System.Net.Http;
using System.Net.Http.Json;
using System.Text.Json.Serialization;
using System.Text.RegularExpressions;

namespace StreamControl.Agent;
internal sealed record Credentials(string Server, string AgentId, string Token, string Label);
internal sealed record PairResponse(
    [property: JsonPropertyName("agent_id")] string AgentId,
    [property: JsonPropertyName("token")] string Token,
    [property: JsonPropertyName("label")] string Label,
    [property: JsonPropertyName("heartbeat_seconds")] int Interval,
    [property: JsonPropertyName("server_utc")] DateTimeOffset ServerUtc);
internal sealed record HeartbeatResponse(
    [property: JsonPropertyName("agent_id")] string AgentId,
    [property: JsonPropertyName("label")] string Label,
    [property: JsonPropertyName("heartbeat_seconds")] int Interval,
    [property: JsonPropertyName("server_utc")] DateTimeOffset ServerUtc,
    [property: JsonPropertyName("obs_protocol")] int ObsProtocol = 0,
    [property: JsonPropertyName("obs_command")] ObsCommand? Command = null,
    [property: JsonPropertyName("obs_result_ack")] string? ResultAck = null,
    [property: JsonPropertyName("obs_details_version")] int DetailsVersion=0,
    [property: JsonPropertyName("multiview_active")] bool MultiviewActive=false,
    [property: JsonPropertyName("audio_active")] bool AudioActive=false);
internal sealed class ApiException(string message, HttpStatusCode status) : Exception(message)
{
    public HttpStatusCode Status { get; } = status;
}
internal sealed class AgentApi : IDisposable
{
    public const string Version = "0.12.3";
    private readonly HttpClient _client = new(new HttpClientHandler
    {
        AllowAutoRedirect = false,
        UseCookies = false
        // Validazione normale del certificato TLS di Windows; nessuna eccezione TLS.
    })
    { Timeout = TimeSpan.FromSeconds(15), MaxResponseContentBufferSize = 2 * 1024 * 1024 };

    public static string NormalizeServer(string? value)
    {
        if (!Uri.TryCreate(value?.Trim(), UriKind.Absolute, out var uri)
            || uri.Scheme != Uri.UriSchemeHttps || string.IsNullOrEmpty(uri.Host)
            || !string.IsNullOrEmpty(uri.UserInfo) || !string.IsNullOrEmpty(uri.Query) || !string.IsNullOrEmpty(uri.Fragment))
            throw new ArgumentException("Indicare l'indirizzo HTTPS della cartella pubblica, senza parametri.");
        return uri.AbsoluteUri.TrimEnd('/');
    }
    public static bool IsHex(string? value, int length) =>
        value is not null && value.Length == length && Regex.IsMatch(value, @"\A[0-9a-f]+\z", RegexOptions.CultureInvariant);
    private static Uri Endpoint(string server, string action) => new(NormalizeServer(server) + "/api.php?action=" + action);
    public async Task<PairResponse> PairAsync(string server, string code, CancellationToken ct)
    {
        if (!IsHex(code, 64)) throw new ArgumentException("Il codice deve avere 64 caratteri esadecimali.");
        using var request = new HttpRequestMessage(HttpMethod.Post, Endpoint(server,"pair"))
        {
            Content = JsonContent.Create(new { pairing_code = code, hostname = Environment.MachineName, agent_version = Version })
        };
        var result = await SendAsync<PairResponse>(request, ct);
        if (!IsHex(result.AgentId,32) || !IsHex(result.Token,64) || string.IsNullOrWhiteSpace(result.Label))
            throw new InvalidDataException("Risposta di associazione non valida.");
        return result;
    }
    public async Task<HeartbeatResponse> HeartbeatAsync(Credentials credentials, ObsSnapshot obs, ObsCommandResult? obsResult, ObsDetails? details, ObsCatalogCache catalog, bool multiviewEnabled, CancellationToken ct)
    {
        using var request = new HttpRequestMessage(HttpMethod.Post,Endpoint(credentials.Server,"heartbeat"))
        {
            Content = JsonContent.Create(new { agent_id = credentials.AgentId, hostname = Environment.MachineName, agent_version = Version, obs, obs_result = obsResult, obs_details=details, obs_catalog=catalog.ForHeartbeat(details), multiview_enabled=multiviewEnabled })
        };
        request.Headers.Add("X-StreamControl-Token", credentials.Token);
        var result = await SendAsync<HeartbeatResponse>(request,ct);
        if (result.AgentId != credentials.AgentId || string.IsNullOrWhiteSpace(result.Label))
            throw new InvalidDataException("Risposta heartbeat non valida.");
        return result;
    }
    public async Task<MultiviewReply> MultiviewAsync(Credentials credentials,ObsMultiviewFrame frame,CancellationToken ct)
    {
        using var request=new HttpRequestMessage(HttpMethod.Post,Endpoint(credentials.Server,"multiview")){
            Content=JsonContent.Create(new {agent_id=credentials.AgentId,frame})
        };
        request.Headers.Add("X-StreamControl-Token",credentials.Token);
        return await SendAsync<MultiviewReply>(request,ct);
    }
    public async Task<ScheduleReply> SyncScheduleAsync(Credentials credentials,ScheduleState state,CancellationToken ct,bool remoteOverride=false,ScheduleRetryRequest? retry=null)
    {
        var results=state.Journal.Where(r=>!r.Sent&&r.Outcome!="running").OrderByDescending(r=>retry!=null&&r.EventId==retry.EventId).Take(96).Select(r=>new {
            event_id=r.EventId,revision=r.Revision,phase=r.Phase,outcome=r.Outcome,code=r.Code,at=r.At
        }).ToArray();
        using var request=new HttpRequestMessage(HttpMethod.Post,new Uri(NormalizeServer(credentials.Server)+"/schedule_api.php")){
            Content=JsonContent.Create(new {agent_id=credentials.AgentId,revision=state.Revision,day=state.Day,enabled=state.Enabled,results,retry_protocol=1,retry,override_status=new {token=state.OverrideToken,remote=remoteOverride,current=state.Override,receipt=state.OverrideReceipt}})
        };
        request.Headers.Add("X-StreamControl-Token",credentials.Token);
        var reply=await SendAsync<ScheduleReply>(request,ct);
        if(reply.AgentId!=credentials.AgentId)throw new InvalidDataException("Palinsesto di un'altra regia.");
        return reply;
    }
    public async Task<UpdateReply> UpdateAsync(Credentials credentials,UpdatePreferences settings,string reason,UpdateReceipt? receipt,string? claim,CancellationToken ct)
    {
        using var request=new HttpRequestMessage(HttpMethod.Post,new Uri(NormalizeServer(credentials.Server)+"/update_api.php")){
            Content=JsonContent.Create(new {agent_id=credentials.AgentId,version=Version,mode=settings.Mode,
                fingerprint=settings.PublicKey.Length==0?null:UpdateProtocol.Fingerprint(settings.PublicKey),ready=reason=="ready",reason,receipt,claim})};
        request.Headers.Add("X-StreamControl-Token",credentials.Token);
        var reply=await SendAsync<UpdateReply>(request,ct);
        if(reply.AgentId!=credentials.AgentId)throw new InvalidDataException();
        return reply;
    }
    private async Task<T> SendAsync<T>(HttpRequestMessage request, CancellationToken ct) where T: class
    {
        using var response = await _client.SendAsync(request, ct);
        if (!response.IsSuccessStatusCode)
        {
            var message = response.StatusCode switch
            {
                HttpStatusCode.Unauthorized => "Codice non valido, scaduto o credenziale revocata.",
                HttpStatusCode.TooManyRequests => "Troppi tentativi. Attendere prima di riprovare.",
                HttpStatusCode.NotFound => "Endpoint non trovato. Controllare l'indirizzo del server.",
                HttpStatusCode.Forbidden => "Server non accessibile: verificare HTTPS e configurazione.",
                _ => $"Risposta HTTP {(int)response.StatusCode}. Controllare il server."
            };
            throw new ApiException(message,response.StatusCode);
        }
        return await response.Content.ReadFromJsonAsync<T>(cancellationToken: ct) ?? throw new InvalidDataException("Risposta vuota.");
    }
    public void Dispose() => _client.Dispose();
}
