using System.IO;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;

namespace StreamControl.Agent;
internal static class CredentialStore
{
    private static readonly string Folder = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),"StreamControl");
    private static readonly string FilePath = Path.Combine(Folder,"agent.dat");
    private static readonly byte[] Entropy = Encoding.UTF8.GetBytes("StreamControl.Agent.credentials.v1");
    public static Credentials? Load()
    {
        if (!File.Exists(FilePath)) return null;
        var info = new FileInfo(FilePath);
        if (info.Length > 16384) throw new InvalidDataException("Archivio credenziali non valido.");
        var plain = ProtectedData.Unprotect(File.ReadAllBytes(FilePath),Entropy,DataProtectionScope.CurrentUser);
        try
        {
            var c = JsonSerializer.Deserialize<Credentials>(plain) ?? throw new InvalidDataException("Credenziale vuota.");
            if (!AgentApi.IsHex(c.AgentId,32) || !AgentApi.IsHex(c.Token,64) || string.IsNullOrWhiteSpace(c.Label))
                throw new InvalidDataException("Credenziale non valida.");
            return c with { Server = AgentApi.NormalizeServer(c.Server) };
        }
        finally { CryptographicOperations.ZeroMemory(plain); }
    }
    public static void Save(Credentials c)
    {
        Directory.CreateDirectory(Folder);
        byte[] plain = JsonSerializer.SerializeToUtf8Bytes(c);
        string temporary = FilePath + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            byte[] encrypted = ProtectedData.Protect(plain,Entropy,DataProtectionScope.CurrentUser);
            File.WriteAllBytes(temporary,encrypted);
            File.Move(temporary,FilePath,true);
        }
        finally
        {
            CryptographicOperations.ZeroMemory(plain);
            if (File.Exists(temporary)) File.Delete(temporary);
        }
    }
    public static void Delete() { if (File.Exists(FilePath)) File.Delete(FilePath); }
}
