using System;
using System.IO;
using System.Linq;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;

namespace StreamControl.Agent;

// Portable settings only. No agent token, update trust key, task, SQLite cache,
// ownership stamp, startup command or remote-control consent can be imported.
internal sealed record AgentBackupData(int Schema,string ObsPath,int ObsPort,string ObsPassword,bool StartHidden,bool CloseToTray);
internal static class AgentConfigBackup
{
    private static readonly byte[] Magic=Encoding.ASCII.GetBytes("SCAG1\n");
    private const int Iterations=600_000;
    private const int HeaderSize=34;
    private const int Overhead=50;
    internal const int MaxFileBytes=65536;
    internal static bool ValidPassphrase(string? pass)=>pass is not null&&Encoding.UTF8.GetByteCount(pass) is >=16 and <=256&&!pass.Contains('\0');
    internal static bool Valid(AgentBackupData? data)=>data is not null&&data.Schema==1
        &&data.ObsPath is {Length:>0 and <=1024}&&!data.ObsPath.Any(char.IsControl)
        &&data.ObsPort is >=1 and <=65535&&data.ObsPassword is {Length:<=512}&&!data.ObsPassword.Contains('\0');
    private static byte[] Key(string pass,byte[] salt)
    {
        if(!ValidPassphrase(pass))throw new InvalidDataException("Passphrase non valida.");
        var bytes=Encoding.UTF8.GetBytes(pass);
        try{return Rfc2898DeriveBytes.Pbkdf2(bytes,salt,Iterations,HashAlgorithmName.SHA256,32);}
        finally{CryptographicOperations.ZeroMemory(bytes);}
    }
    internal static byte[] Encrypt(AgentBackupData data,string pass)
    {
        if(!Valid(data))throw new InvalidDataException("Impostazioni non valide.");
        var salt=RandomNumberGenerator.GetBytes(16);var iv=RandomNumberGenerator.GetBytes(12);
        var plain=JsonSerializer.SerializeToUtf8Bytes(data);var key=Key(pass,salt);
        try{
            if(plain.Length>MaxFileBytes-Overhead)throw new InvalidDataException();
            var output=new byte[Overhead+plain.Length];
            Magic.CopyTo(output,0);salt.CopyTo(output,6);iv.CopyTo(output,22);
            using var aes=new AesGcm(key,16);
            aes.Encrypt(iv,plain,output.AsSpan(Overhead),output.AsSpan(HeaderSize,16),output.AsSpan(0,HeaderSize));
            return output;
        }finally{CryptographicOperations.ZeroMemory(plain);CryptographicOperations.ZeroMemory(key);}
    }
    internal static AgentBackupData Decrypt(byte[] blob,string pass)
    {
        if(blob.Length<=Overhead||blob.Length>MaxFileBytes||!blob.AsSpan(0,6).SequenceEqual(Magic))throw new InvalidDataException("Formato backup non valido.");
        var key=Key(pass,blob.AsSpan(6,16).ToArray());var plain=new byte[blob.Length-Overhead];
        try{
            using var aes=new AesGcm(key,16);
            aes.Decrypt(blob.AsSpan(22,12),blob.AsSpan(Overhead),blob.AsSpan(HeaderSize,16),plain,blob.AsSpan(0,HeaderSize));
            var data=JsonSerializer.Deserialize<AgentBackupData>(plain,new JsonSerializerOptions{UnmappedMemberHandling=System.Text.Json.Serialization.JsonUnmappedMemberHandling.Disallow});
            if(!Valid(data))throw new InvalidDataException("Contenuto backup non valido.");
            return data!;
        }finally{CryptographicOperations.ZeroMemory(plain);CryptographicOperations.ZeroMemory(key);}
    }
    internal static void SaveFile(string path,byte[] encrypted)
    {
        string temporary=path+"."+Guid.NewGuid().ToString("N")+".tmp";
        try{File.WriteAllBytes(temporary,encrypted);File.Move(temporary,path,true);}
        finally{if(File.Exists(temporary))File.Delete(temporary);}
    }
    internal static byte[] ReadFile(string path)
    {
        using var stream=new FileStream(path,FileMode.Open,FileAccess.Read,FileShare.Read);
        if(stream.Length<=Overhead||stream.Length>MaxFileBytes)throw new InvalidDataException();
        var data=new byte[(int)stream.Length];stream.ReadExactly(data);return data;
    }
}
