using System.Security.Cryptography;
using System.Text;
using System.Text.Json;

namespace StreamControl.Agent;
internal sealed record ObsSettings(string Executable, int Port, string Password, bool RemoteEnabled, string NetworkId="", bool RemoteSelectionEnabled=false, bool MultiviewEnabled=false, bool RemoteSwitchEnabled=false, bool RemoteSourceEnabled=false, bool RemoteRecordEnabled=false, bool RemoteOverrideEnabled=false, bool RemoteAudioEnabled=false)
{
    internal static ObsSettings Default => new(
        Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles),"obs-studio","bin","64bit","obs64.exe"),4455,"",false);
    internal bool IsConfigured => Path.IsPathFullyQualified(Executable)
        && string.Equals(Path.GetFileName(Executable),"obs64.exe",StringComparison.OrdinalIgnoreCase)
        && File.Exists(Executable) && Port is >=1 and <=65535 && !string.IsNullOrEmpty(Password) && Password.Length<=512;
}
internal static class ObsSettingsStore
{
    private static readonly string Folder=Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),"StreamControl");
    private static readonly string FilePath=Path.Combine(Folder,"obs.dat");
    private static readonly byte[] Entropy=Encoding.UTF8.GetBytes("StreamControl.Agent.obs.v1");
    internal static ObsSettings Load()
    {
        if(!File.Exists(FilePath))return ObsSettings.Default;
        if(new FileInfo(FilePath).Length>32768)throw new InvalidDataException("Impostazioni OBS non valide.");
        var plain=ProtectedData.Unprotect(File.ReadAllBytes(FilePath),Entropy,DataProtectionScope.CurrentUser);
        try {
            var value=JsonSerializer.Deserialize<ObsSettings>(plain)??throw new InvalidDataException();
            if(value.Executable is null||value.Password is null||value.Port is <1 or >65535||value.Password.Length>512||(value.NetworkId?.Length??0)>256)throw new InvalidDataException();
            return value;
        } finally {CryptographicOperations.ZeroMemory(plain);}
    }
    internal static void Save(ObsSettings settings)
    {
        Directory.CreateDirectory(Folder);
        byte[] plain=JsonSerializer.SerializeToUtf8Bytes(settings);
        string temporary=FilePath+"."+Guid.NewGuid().ToString("N")+".tmp";
        try { File.WriteAllBytes(temporary,ProtectedData.Protect(plain,Entropy,DataProtectionScope.CurrentUser));File.Move(temporary,FilePath,true); }
        finally {CryptographicOperations.ZeroMemory(plain);if(File.Exists(temporary))File.Delete(temporary);}
    }
}
