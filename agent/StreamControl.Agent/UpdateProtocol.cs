using System;
using System.IO;
using System.Linq;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;
using System.Text.RegularExpressions;

namespace StreamControl.Agent;
internal sealed record ReleaseEnvelope(
    [property:JsonPropertyName("payload")] string Payload,
    [property:JsonPropertyName("signature")] string Signature);
internal sealed record ReleaseManifest(
    [property:JsonPropertyName("schema")] int Schema,
    [property:JsonPropertyName("repository")] string Repository,
    [property:JsonPropertyName("version")] string Version,
    [property:JsonPropertyName("url")] string Url,
    [property:JsonPropertyName("sha256")] string Sha256,
    [property:JsonPropertyName("size")] long Size);
internal sealed record UpdatePreferences(string Mode="notify",string PublicKey="",int StartHour=2,int EndHour=4);
internal sealed record UpdateReceipt(
    [property:JsonPropertyName("id")] string Id,
    [property:JsonPropertyName("agent_id")] string AgentId,
    [property:JsonPropertyName("outcome")] string Outcome,
    [property:JsonPropertyName("code")] string Code);
internal sealed record UpdateJob(string Id,string AgentId,string CurrentVersion,ReleaseEnvelope Envelope,int ParentPid,long ParentStarted,long Deadline,string? InstallDirectory=null);
internal static class UpdateProtocol
{
    internal const string Repository="iz2zoz/StreamControl";
    internal const long MaxInstaller=300L*1024*1024;
    internal static readonly string DataRoot=Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),"StreamControl","updates");
    internal static bool Hex(string? value,int n)=>value is not null&&value.Length==n&&Regex.IsMatch(value,@"\A[0-9a-f]+\z");
    internal static bool ValidVersion(string? v)=>v is not null&&Regex.IsMatch(v,@"\A(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\z");
    internal static bool Newer(string version,string current)=>ValidVersion(version)&&ValidVersion(current)&&System.Version.Parse(version)>System.Version.Parse(current);
    internal static string AssetName(string v)=>"StreamControl-Agent-"+v+"-win-x64-setup.exe";
    internal static string AssetUrl(string v)=>"https://github.com/"+Repository+"/releases/download/v"+v+"/"+AssetName(v);
    internal static bool ModeValid(string? m)=>m is "off" or "notify" or "manual" or "auto";
    internal static RSA ReadKey(string pem)
    {
        if(pem.Length>2048||!pem.Trim().StartsWith("-----BEGIN PUBLIC KEY-----",StringComparison.Ordinal)||
           !pem.Trim().EndsWith("-----END PUBLIC KEY-----",StringComparison.Ordinal)||pem.Contains("PRIVATE KEY",StringComparison.Ordinal))throw new InvalidDataException("Chiave pubblica non valida.");
        var rsa=RSA.Create();
        try{rsa.ImportFromPem(pem);if(rsa.KeySize is <3072 or >4096)throw new InvalidDataException("RSA 3072/4096 richiesto.");return rsa;}
        catch{rsa.Dispose();throw;}
    }
    internal static string Fingerprint(string pem)
    {
        using var rsa=ReadKey(pem);return Convert.ToHexString(SHA256.HashData(rsa.ExportSubjectPublicKeyInfo())).ToLowerInvariant();
    }
    internal static ReleaseManifest Verify(ReleaseEnvelope envelope,string pem)
    {
        if(envelope.Payload is null||envelope.Signature is null||envelope.Payload.Length>8192||envelope.Signature.Length>1024)throw new InvalidDataException();
        byte[] raw=Convert.FromBase64String(envelope.Payload),signature=Convert.FromBase64String(envelope.Signature);
        using var rsa=ReadKey(pem);
        if(!rsa.VerifyData(raw,signature,HashAlgorithmName.SHA256,RSASignaturePadding.Pkcs1))throw new InvalidDataException("Firma release non valida.");
        var m=JsonSerializer.Deserialize<ReleaseManifest>(raw)??throw new InvalidDataException();
        if(m.Schema!=1||m.Repository!=Repository||!ValidVersion(m.Version)||m.Url!=AssetUrl(m.Version)||!Hex(m.Sha256,64)||m.Size<100000||m.Size>MaxInstaller)
            throw new InvalidDataException("Manifest release non valido.");
        return m;
    }
    internal static bool TrustedDownload(Uri uri)=>uri.Scheme=="https"&&uri.IsDefaultPort&&string.IsNullOrEmpty(uri.UserInfo)&&
        (uri.Host is "github.com" or "release-assets.githubusercontent.com" or "objects.githubusercontent.com" or "github-releases.githubusercontent.com");
    internal static bool InWindow(UpdatePreferences p,DateTime local)
    {
        if(p.StartHour is <0 or >23||p.EndHour is <0 or >23||p.StartHour==p.EndHour)return false;
        int now=local.Hour*60+local.Minute,start=p.StartHour*60,end=p.EndHour*60;
        int elapsed=(now-start+1440)%1440,duration=(end-start+1440)%1440;
        return elapsed<duration&&duration-elapsed>=15;
    }
    internal static UpdatePreferences LoadPreferences()
    {
        string path=Path.Combine(DataRoot,"preferences.json");
        if(!File.Exists(path))return new();
        var p=Read<UpdatePreferences>(path,8192);
        if(!ModeValid(p.Mode)||p.StartHour is <0 or >23||p.EndHour is <0 or >23||p.StartHour==p.EndHour||p.PublicKey is null)throw new InvalidDataException();
        if(p.PublicKey.Length>0)_=Fingerprint(p.PublicKey);
        return p;
    }
    internal static string JobFolder(string id)=>Hex(id,32)?Path.Combine(DataRoot,"job-"+id):throw new InvalidDataException();
    internal static T Read<T>(string file,int max) where T:class
    {
        if(new FileInfo(file).Length>max)throw new InvalidDataException();
        return JsonSerializer.Deserialize<T>(File.ReadAllText(file))??throw new InvalidDataException();
    }
    internal static void Save<T>(string file,T value)
    {
        Directory.CreateDirectory(Path.GetDirectoryName(file)!);
        string temporary=file+"."+Guid.NewGuid().ToString("N")+".tmp";
        try{File.WriteAllText(temporary,JsonSerializer.Serialize(value));File.Move(temporary,file,true);}
        finally{if(File.Exists(temporary))File.Delete(temporary);}
    }
    internal static string ReceiptPath=>Path.Combine(DataRoot,"receipt.json");
    internal static void VerifyFile(string path,ReleaseManifest m)
    {
        using var file=new FileStream(path,FileMode.Open,FileAccess.Read,FileShare.Read);
        if(file.Length!=m.Size||!string.Equals(Convert.ToHexString(SHA256.HashData(file)),m.Sha256,StringComparison.OrdinalIgnoreCase))throw new InvalidDataException("Hash pacchetto non valido.");
    }
}


// Only known status codes are rendered; no raw server response enters the report.
internal static class UpdateDiagnosticLabels
{
    internal static string? Server(string? code)=>code switch{
        null=>null,"ready"=>"Condizioni centrali soddisfatte.",
        "obs_missing"=>"Server: stato OBS non ricevuto.",
        "obs_open"=>"Server: OBS non risulta chiuso.",
        "obs_stale"=>"Server: stato OBS non recente.",
        "obs_pending"=>"Server: comando OBS in attesa.",
        "event_near"=>"Server: evento in corso o preparazione entro 30 minuti.",
        "override"=>"Server: override attivo.",
        "override_pending"=>"Server: comando override in attesa.",
        "schedule_missing"=>"Server: palinsesto non ancora sincronizzato.",
        "schedule_revision"=>"Server: revisione del palinsesto non confermata.",
        "schedule_stale"=>"Server: sincronizzazione del palinsesto non recente.",
        _=>"Verifica centrale non riconosciuta."
    };
    internal static string Mode(string? mode)=>mode switch{
        "off"=>"Disattivati","notify"=>"Solo notifica","manual"=>"Su comando amministratore","auto"=>"Automatici in manutenzione",_=>"Non riconosciuta"
    };
    internal static string Obs(string? state)=>state switch{
        "unconfigured"=>"Non configurato","closed"=>"Chiuso","ready"=>"Pronto","streaming"=>"In streaming","reconnecting"=>"Riconnessione",
        "unreachable"=>"Aperto / WebSocket non raggiungibile","blocked"=>"Controllo non disponibile","busy"=>"Operazione in corso",_=>"Non riconosciuto"
    };
}
