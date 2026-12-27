using Microsoft.Win32;
using System.Text.Json;

namespace StreamControl.Agent;
internal sealed record Preferences(bool StartHidden = true, bool CloseToTray = false);
internal static class PreferencesStore
{
    private static readonly string Folder = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),"StreamControl");
    private static readonly string FilePath = Path.Combine(Folder,"preferences.json");
    private const string RunPath = @"Software\Microsoft\Windows\CurrentVersion\Run";
    private const string Entry = "StreamControlAgent";
    public static Preferences Load()
    {
        if (!File.Exists(FilePath)) return new();
        if (new FileInfo(FilePath).Length > 4096) throw new InvalidDataException("Impostazioni non valide.");
        return JsonSerializer.Deserialize<Preferences>(File.ReadAllText(FilePath)) ?? throw new InvalidDataException("Impostazioni non valide.");
    }
    public static void Save(Preferences settings)
    {
        Directory.CreateDirectory(Folder);
        string temporary = FilePath + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            File.WriteAllText(temporary,JsonSerializer.Serialize(settings));
            File.Move(temporary,FilePath,true);
        }
        finally { if (File.Exists(temporary)) File.Delete(temporary); }
    }
    public static string? StartupCommand()
    {
        using var key = Registry.CurrentUser.OpenSubKey(RunPath);
        return key?.GetValue(Entry) as string;
    }
    private static string ExpectedCommand()
    {
        var path = Environment.ProcessPath ?? throw new InvalidOperationException("Percorso agent non disponibile.");
        if (!string.Equals(Path.GetFileName(path),"StreamControl.Agent.exe",StringComparison.OrdinalIgnoreCase))
            throw new InvalidOperationException("Usare l'eseguibile StreamControl.Agent.exe per l'avvio automatico.");
        return $"\"{path}\" --autostart";
    }
    public static bool StartupMatches()
    {
        try { return string.Equals(StartupCommand(),ExpectedCommand(),StringComparison.OrdinalIgnoreCase); }
        catch (InvalidOperationException) { return false; }
    }
    public static void SetStartup(bool enabled)
    {
        using var key = Registry.CurrentUser.CreateSubKey(RunPath,true) ?? throw new InvalidOperationException("Registro non accessibile.");
        if (enabled) key.SetValue(Entry,ExpectedCommand(),RegistryValueKind.String);
        else key.DeleteValue(Entry,false);
    }
}
