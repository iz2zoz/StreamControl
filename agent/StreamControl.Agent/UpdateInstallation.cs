using System;
using System.IO;
using System.Linq;
using System.Collections.Generic;
using System.Text.RegularExpressions;
using Microsoft.Win32;

namespace StreamControl.Agent;

// Paths are resolved locally from the current user's Inno registration.
// Neither the release manifest nor the management server can choose an install directory.
internal sealed record SetupRegistration(string AppPath,string InstallLocation,string UninstallString);
internal sealed record UpdateInstallation(string DirectoryPath)
{
    internal const string AgentName="StreamControl.Agent.exe",HelperName="StreamControl.Updater.exe";
    internal const string UninstallKey=@"Software\Microsoft\Windows\CurrentVersion\Uninstall\{B1E4F048-D228-4355-B19C-728736367AC8}_is1";
    internal string AgentExe=>Path.Combine(DirectoryPath,AgentName);
    internal string HelperExe=>Path.Combine(DirectoryPath,HelperName);
    internal static string LegacyDirectory=>Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),"Programs","StreamControl Agent");
    internal static bool Same(string a,string b)=>string.Equals(Normalize(a),Normalize(b),StringComparison.OrdinalIgnoreCase);
    private static string Normalize(string p)
    {
        if(string.IsNullOrWhiteSpace(p)||!Regex.IsMatch(p,@"\A[A-Za-z]:[\\/]")||p.IndexOf(':',2)>=0||p.Contains('\0'))throw new InvalidDataException("Percorso non locale o non assoluto.");
        return Path.TrimEndingDirectorySeparator(Path.GetFullPath(p));
    }
    private static bool Within(string path,string directory)=>Same(path,directory)||path.StartsWith(Path.TrimEndingDirectorySeparator(directory)+Path.DirectorySeparatorChar,StringComparison.OrdinalIgnoreCase);
    private static void CheckDirectory(string directory)
    {
        var root=Path.GetPathRoot(directory)!;
        if(Same(directory,root)||new DriveInfo(root).DriveType!=DriveType.Fixed)throw new InvalidDataException("Serve una cartella dedicata su disco locale fisso.");
        // Refuse the application data tree, broad system/user directories, and all their ancestors.
        var data=Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),"StreamControl");
        if(Within(directory,data)||Within(data,directory))throw new InvalidDataException("La directory del programma non può coincidere con quella dei dati utente.");
        foreach(var special in new[]{Environment.SpecialFolder.UserProfile,Environment.SpecialFolder.LocalApplicationData,Environment.SpecialFolder.ApplicationData,
            Environment.SpecialFolder.DesktopDirectory,Environment.SpecialFolder.MyDocuments,Environment.SpecialFolder.ProgramFiles,Environment.SpecialFolder.ProgramFilesX86,Environment.SpecialFolder.CommonApplicationData})
        {
            var p=Environment.GetFolderPath(special);
            if(!string.IsNullOrWhiteSpace(p)&&Within(Normalize(p),directory))throw new InvalidDataException("Serve una cartella dedicata esclusivamente al programma.");
        }
        var windows=Environment.GetFolderPath(Environment.SpecialFolder.Windows);
        if(!string.IsNullOrWhiteSpace(windows)&&(Within(directory,Normalize(windows))||Within(Normalize(windows),directory)))throw new InvalidDataException("Directory di sistema non supportata.");
        for(DirectoryInfo? d=new(directory);d is not null;d=d.Parent)
            if(!d.Exists||(d.Attributes&FileAttributes.ReparsePoint)!=0)throw new InvalidDataException("Directory mancante o collegamento/junction non supportato.");
    }
    private static void RequireFile(string file,string message)
    {
        if(!File.Exists(file)||(File.GetAttributes(file)&FileAttributes.ReparsePoint)!=0)throw new InvalidDataException(message);
    }
    // Testable resolution of the actual process against a local registration.
    internal static UpdateInstallation ResolveRegistered(string? processPath,SetupRegistration registration,bool checkWrite=false)
    {
        if(string.IsNullOrWhiteSpace(processPath))throw new InvalidDataException("Percorso dell'agent non rilevabile.");
        var exe=Normalize(processPath);
        var directory=Path.GetDirectoryName(exe)??throw new InvalidDataException("Percorso agent non valido.");
        var registered=Normalize(registration.AppPath);
        if(!Same(registered,registration.InstallLocation)||!Same(directory,registered)||!Same(exe,Path.Combine(directory,AgentName)))
            throw new InvalidDataException("L'agent in esecuzione non coincide con la directory registrata dall'installer Inno Setup.");
        CheckDirectory(directory);
        var result=new UpdateInstallation(directory);
        RequireFile(result.AgentExe,"Eseguibile agent mancante o non valido.");
        RequireFile(result.HelperExe,"StreamControl.Updater.exe mancante: reinstalla il pacchetto completo.");
        // Inno registers the uninstall executable, normally quoted. Never execute it.
        string uninstaller=registration.UninstallString.Trim();
        if(uninstaller.StartsWith('"'))
        {
            int end=uninstaller.IndexOf('"',1);
            if(end<0)throw new InvalidDataException("Registrazione disinstallatore non valida.");
            uninstaller=uninstaller[1..end];
        }
        uninstaller=Normalize(uninstaller);
        if(!Same(Path.GetDirectoryName(uninstaller)??"",directory)||!Regex.IsMatch(Path.GetFileName(uninstaller),@"\Aunins[0-9]{3}\.exe\z",RegexOptions.IgnoreCase))
            throw new InvalidDataException("Registrazione disinstallatore non coerente.");
        RequireFile(uninstaller,"Disinstallatore Inno Setup non trovato.");
        RequireFile(Path.ChangeExtension(uninstaller,".dat"),"Registro di installazione Inno Setup non trovato.");
        if(checkWrite)
        {
            // A real write test, not a check of the read-only attribute.
            var test=Path.Combine(directory,".streamcontrol-write-"+Guid.NewGuid().ToString("N"));
            try{using var f=new FileStream(test,FileMode.CreateNew,FileAccess.Write,FileShare.None,4096,FileOptions.DeleteOnClose);f.WriteByte(0);f.Flush();}
            catch(Exception e)when(e is IOException or UnauthorizedAccessException){throw new InvalidDataException("La directory d'installazione non è scrivibile dall'utente corrente.",e);}
        }
        return result;
    }
    internal static UpdateInstallation Resolve(string? processPath,bool checkWrite=false)
    {
        if(!OperatingSystem.IsWindows())throw new InvalidDataException("Aggiornamento disponibile solo su Windows.");
        UpdateInstallation? install=null;
        foreach(var view in new[]{RegistryView.Registry64,RegistryView.Registry32})
        {
            using var hive=RegistryKey.OpenBaseKey(RegistryHive.CurrentUser,view);
            using var key=hive.OpenSubKey(UninstallKey,false);
            if(key is null)continue;
            string Read(string name)=>key.GetValue(name,null,RegistryValueOptions.DoNotExpandEnvironmentNames) as string??"";
            if(string.IsNullOrWhiteSpace(Read("Inno Setup: Setup Version")))throw new InvalidDataException("Registrazione Inno Setup incompleta.");
            var resolved=ResolveRegistered(processPath,new(Read("Inno Setup: App Path"),Read("InstallLocation"),Read("UninstallString")),checkWrite);
            if(install is not null&&!Same(install.DirectoryPath,resolved.DirectoryPath))throw new InvalidDataException("Registrazioni di installazione in conflitto.");
            install=resolved;
        }
        return install??throw new InvalidDataException("Installazione Inno Setup per l'utente corrente non trovata. La versione portabile non può aggiornarsi.");
    }
    internal static bool TryResolve(string? processPath,out UpdateInstallation? installation,out string diagnostic,bool checkWrite=false)
    {
        try{installation=Resolve(processPath,checkWrite);diagnostic="";return true;}
        catch(InvalidDataException e){installation=null;diagnostic=e.Message;return false;}
        catch{installation=null;diagnostic="Impossibile verificare il percorso o i permessi di installazione.";return false;}
    }
    internal void ValidateExistingDirectory()=>CheckDirectory(DirectoryPath);
    internal bool MatchesJob(UpdateJob job)=>Same(DirectoryPath,job.InstallDirectory??LegacyDirectory);
}

// Backup and recovery on different fixed volumes: do not rename the entire installation.
// Validate the whole tree before modifying it, keep a copy of the failed tree,
// and reconcile only paths relative to this registered installation.
internal static class UpdateFileTree
{
    private sealed record Tree(string[] Files,string[] Directories);
    private static void NoLink(string path)
    {
        if((File.GetAttributes(path)&FileAttributes.ReparsePoint)!=0)throw new IOException("Collegamento non supportato.");
    }
    private static Tree Inventory(string root)
    {
        var files=new List<string>();var dirs=new List<string>();
        void Visit(string directory)
        {
            NoLink(directory);
            foreach(var file in Directory.EnumerateFiles(directory)){NoLink(file);files.Add(Path.GetRelativePath(root,file));}
            foreach(var child in Directory.EnumerateDirectories(directory)){NoLink(child);dirs.Add(Path.GetRelativePath(root,child));Visit(child);}
        }
        Visit(root);return new(files.ToArray(),dirs.ToArray());
    }
    internal static void Copy(string source,string destination)
    {
        if(Directory.Exists(destination)||File.Exists(destination))throw new IOException("Cartella di backup già presente.");
        var tree=Inventory(source);
        Directory.CreateDirectory(destination);
        foreach(var relative in tree.Directories)Directory.CreateDirectory(Path.Combine(destination,relative));
        foreach(var relative in tree.Files)File.Copy(Path.Combine(source,relative),Path.Combine(destination,relative),false);
    }
    internal static void Restore(string install,string backup,string failed)
    {
        var original=Inventory(backup);
        if(Directory.Exists(install))
        {
            var current=Inventory(install);
            // Preserve all files (including any unrelated newly created ones) before removing anything.
            Copy(install,failed);
            var expectedFiles=new HashSet<string>(original.Files,StringComparer.OrdinalIgnoreCase);
            var expectedDirs=new HashSet<string>(original.Directories,StringComparer.OrdinalIgnoreCase);
            foreach(var relative in current.Files.Where(p=>!expectedFiles.Contains(p)))
                File.Delete(Path.Combine(install,relative));
            foreach(var relative in current.Directories.Where(p=>!expectedDirs.Contains(p)).Reverse())
                Directory.Delete(Path.Combine(install,relative),false);
        }
        else Directory.CreateDirectory(install);
        foreach(var relative in original.Directories)Directory.CreateDirectory(Path.Combine(install,relative));
        foreach(var relative in original.Files)
        {
            var target=Path.Combine(install,relative);
            var temporary=target+".sc-restore-"+Guid.NewGuid().ToString("N");
            try{File.Copy(Path.Combine(backup,relative),temporary,false);File.Move(temporary,target,true);}
            finally{if(File.Exists(temporary))File.Delete(temporary);}
        }
    }
}
