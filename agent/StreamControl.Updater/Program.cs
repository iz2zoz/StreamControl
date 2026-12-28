using System.Diagnostics;
using System.Security.Principal;
using StreamControl.Agent;

// Separate, unelevated helper, copied outside the installation before running.
// It has no network interface and accepts no URL, command, or path from the server.
if(args.Length!=1||!UpdateProtocol.Hex(args[0],32))return 2;
string id=args[0],folder=UpdateProtocol.JobFolder(id),
    backup=Path.Combine(folder,"backup"),failed=Path.Combine(folder,"failed"),package=Path.Combine(folder,"setup.exe");
string sid=WindowsIdentity.GetCurrent().User?.Value??Environment.UserName;
using var guard=new Mutex(true,@"Local\StreamControl.Update."+sid,out bool owns);
if(!owns)return 3;
UpdateJob? job=null;UpdateInstallation? target=null;bool handoff=false,backed=false,installerStarted=false,installerRunning=false,restart=false;
string outcome="failed",code="helper";
try{
    if(!string.Equals(Environment.ProcessPath,Path.Combine(folder,"StreamControl.Updater.exe"),StringComparison.OrdinalIgnoreCase))return 4;
    job=UpdateProtocol.Read<UpdateJob>(Path.Combine(folder,"job.json"),20000);
    if(job.Id!=id||!UpdateProtocol.Hex(job.AgentId,32)||job.Deadline<DateTimeOffset.UtcNow.ToUnixTimeSeconds()||job.Deadline>DateTimeOffset.UtcNow.ToUnixTimeSeconds()+180)return 5;
    var prefs=UpdateProtocol.LoadPreferences();
    if(prefs.Mode is not ("manual" or "auto"))return 6;
    var manifest=UpdateProtocol.Verify(job.Envelope,prefs.PublicKey);
    if(!UpdateProtocol.Newer(manifest.Version,job.CurrentVersion))return 7;
    using var parent=Process.GetProcessById(job.ParentPid);
    if(parent.StartTime.ToUniversalTime().Ticks!=job.ParentStarted)return 8;
    if(!UpdateInstallation.TryResolve(parent.MainModule?.FileName,out target,out _,true)||!target!.MatchesJob(job))return 8;
    string install=target.DirectoryPath;
    UpdateProtocol.VerifyFile(package,manifest);
    File.WriteAllText(Path.Combine(folder,"ready"),"ready");
    var clock=Stopwatch.StartNew();
    while(!File.Exists(Path.Combine(folder,"go"))&&!parent.HasExited&&clock.Elapsed<TimeSpan.FromSeconds(30))Thread.Sleep(100);
    if(!File.Exists(Path.Combine(folder,"go")))return 9;
    handoff=true;
    if(!parent.WaitForExit(20000)){code="parent_busy";return 10;}
    restart=true;
    if(DateTimeOffset.UtcNow.ToUnixTimeSeconds()>job.Deadline||Running("obs64")||Running("StreamControl.Agent")){code="unsafe";return 11;}
    // A copy, not a destructive move: the installed binary remains present until Setup starts.
    if(Directory.Exists(backup)||Directory.Exists(failed)){code="backup";return 12;}
    if(!UpdateInstallation.TryResolve(target.AgentExe,out var confirmed,out _,true)||!confirmed!.MatchesJob(job)){
        code="unsafe";restart=false;return 12;
    }
    UpdateFileTree.Copy(install,backup);
    backed=true;
    // Nothing from the manifest is interpreted as a CLI argument.
    using var hold=new FileStream(package,FileMode.Open,FileAccess.Read,FileShare.Read);
    UpdateProtocol.VerifyFile(package,manifest);
    if(Running("obs64")||DateTimeOffset.UtcNow.ToUnixTimeSeconds()>job.Deadline){code="unsafe";return 13;}
    var psi=new ProcessStartInfo(package){UseShellExecute=false,WorkingDirectory=folder};
    foreach(string arg in new[]{"/SP-","/VERYSILENT","/SUPPRESSMSGBOXES","/NORESTART","/NOCLOSEAPPLICATIONS","/NORESTARTAPPLICATIONS","/DIR="+install})psi.ArgumentList.Add(arg);
    using var setup=Process.Start(psi)??throw new InvalidOperationException();
    installerStarted=true;installerRunning=true;
    if(!setup.WaitForExit(8*60*1000)){code="manual_recovery";restart=false;return 14;} // Never restore while Setup may still be writing.
    installerRunning=false;
    if(setup.ExitCode!=0){code="installer";throw new InvalidOperationException();}
    var probe=new ProcessStartInfo(target.AgentExe){UseShellExecute=false,WorkingDirectory=install};
    probe.ArgumentList.Add("--update-probe");probe.ArgumentList.Add(id);
    using var check=Process.Start(probe)??throw new InvalidOperationException();
    if(!check.WaitForExit(30000)){
        try{check.Kill();check.WaitForExit(5000);}catch{}
        if(!check.HasExited){code="manual_recovery";restart=false;return 15;}
        code="probe";throw new InvalidOperationException();
    }
    if(check.ExitCode!=0||!File.Exists(Path.Combine(folder,"probe.ok"))||File.ReadAllText(Path.Combine(folder,"probe.ok"))!=manifest.Version){code="probe";throw new InvalidOperationException();}
    outcome="success";code="verified";return 0;
}catch{
    if(handoff&&backed&&installerStarted&&!installerRunning&&restart&&target is not null){
        try{
            target.ValidateExistingDirectory();
            UpdateFileTree.Restore(target.DirectoryPath,backup,failed);
            outcome="rolled_back";if(code=="helper")code="rollback";
        }catch{code="manual_recovery";restart=false;}
    }
    return 1;
}finally{
    if(restart&&target is not null&&(!UpdateInstallation.TryResolve(target.AgentExe,out var verifiedTarget,out _)||!UpdateInstallation.Same(verifiedTarget!.DirectoryPath,target.DirectoryPath))){
        restart=false;outcome="failed";code="manual_recovery";
    }
    if(handoff&&job is not null){
        try{UpdateProtocol.Save(UpdateProtocol.ReceiptPath,new UpdateReceipt(id,job.AgentId,outcome,code));}catch{}
        if(outcome=="success"){
            try{
                File.Delete(package);
                File.WriteAllText(Path.Combine(folder,"completed.marker"),"ok");
                foreach(var old in Directory.EnumerateDirectories(UpdateProtocol.DataRoot,"job-*")){
                    var name=Path.GetFileName(old);
                    if(old!=folder&&UpdateProtocol.Hex(name[4..],32)&&File.Exists(Path.Combine(old,"completed.marker"))&&
                       (File.GetAttributes(old)&FileAttributes.ReparsePoint)==0)Directory.Delete(old,true);
                }
            }catch{}
        }
    }
    guard.ReleaseMutex();
    if(restart&&target is not null&&File.Exists(target.AgentExe)){
        try{Process.Start(new ProcessStartInfo(target.AgentExe,"--autostart"){UseShellExecute=false,WorkingDirectory=target.DirectoryPath});}catch{}
    }
}
static bool Running(string name)
{
    var all=Process.GetProcessesByName(name);
    try{return all.Length>0;}finally{foreach(var p in all)p.Dispose();}
}
