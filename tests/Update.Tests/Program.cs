using System.Security.Cryptography;
using System.Text.Json;
using StreamControl.Agent;

using var rsa=RSA.Create(3072);
string pem=rsa.ExportSubjectPublicKeyInfoPem();
byte[] bytes=new byte[100000];RandomNumberGenerator.Fill(bytes);
var manifest=new ReleaseManifest(1,UpdateProtocol.Repository,"0.10.1",UpdateProtocol.AssetUrl("0.10.1"),Convert.ToHexString(SHA256.HashData(bytes)).ToLowerInvariant(),bytes.Length);
ReleaseEnvelope Sign(ReleaseManifest m){
    byte[] data=JsonSerializer.SerializeToUtf8Bytes(m);
    return new(Convert.ToBase64String(data),Convert.ToBase64String(rsa.SignData(data,HashAlgorithmName.SHA256,RSASignaturePadding.Pkcs1)));
}
void Require(bool ok,string name){if(!ok)throw new Exception(name);Console.WriteLine("PASS: "+name);}
void Reject(Action a,string name){try{a();}catch(InvalidDataException){Console.WriteLine("PASS: "+name);return;}throw new Exception(name);}
var envelope=Sign(manifest);
Require(UpdateProtocol.Verify(envelope,pem)==manifest,"valid signed manifest");
Reject(()=>UpdateProtocol.Verify(envelope with{Payload=Convert.ToBase64String(JsonSerializer.SerializeToUtf8Bytes(manifest with{Version="0.10.2"}))},pem),"tampered payload");
Reject(()=>UpdateProtocol.Verify(Sign(manifest with{Url="https://example.com/setup.exe"}),pem),"signed foreign URL");
Reject(()=>UpdateProtocol.Verify(Sign(manifest with{Repository="other/repo"}),pem),"signed foreign repository");
using var other=RSA.Create(3072);
Reject(()=>UpdateProtocol.Verify(envelope,other.ExportSubjectPublicKeyInfoPem()),"wrong public key");
Require(UpdateProtocol.Hex(UpdateProtocol.Fingerprint(pem),64),"fingerprint");
Require(UpdateProtocol.Newer("0.10.0","0.9.9")&&!UpdateProtocol.Newer("0.9.9","0.10.0")&&!UpdateProtocol.Newer("0.10.0","0.10.0"),"strict version increase");
Require(UpdateProtocol.TrustedDownload(new Uri("https://release-assets.githubusercontent.com/a"))&&!UpdateProtocol.TrustedDownload(new Uri("https://github.com.example.com/a"))&&!UpdateProtocol.TrustedDownload(new Uri("http://github.com/a")),"HTTPS allowlist");
var window=new UpdatePreferences("auto",pem,23,2);
Require(UpdateProtocol.InWindow(window,new DateTime(2026,1,1,0,30,0))&&!UpdateProtocol.InWindow(window,new DateTime(2026,1,1,1,50,0))&&!UpdateProtocol.InWindow(window,new DateTime(2026,1,1,12,30,0)),"maintenance window across midnight");
string temp=Path.GetTempFileName();
try{File.WriteAllBytes(temp,bytes);UpdateProtocol.VerifyFile(temp,manifest);bytes[0]^=1;File.WriteAllBytes(temp,bytes);Reject(()=>UpdateProtocol.VerifyFile(temp,manifest),"tampered installer");}
finally{File.Delete(temp);}

// Filesystem and installer-registration checks. They use a disposable directory;
// the real registry is checked separately after installing the artifact in CI.
if(OperatingSystem.IsWindows()){
    string testRoot=Path.Combine(Path.GetTempPath(),"sc-update-tests-"+Guid.NewGuid().ToString("N"));
    var custom=Path.Combine(testRoot,"Custom Agent Folder");var backupDir=Path.Combine(testRoot,"backup");var failedDir=Path.Combine(testRoot,"failed");
    Directory.CreateDirectory(custom);
    try{
        string agent=Path.Combine(custom,UpdateInstallation.AgentName),updater=Path.Combine(custom,UpdateInstallation.HelperName),uninstaller=Path.Combine(custom,"unins000.exe");
        foreach(var file in new[]{agent,updater,uninstaller,Path.ChangeExtension(uninstaller,".dat")})File.WriteAllText(file,"fixture");
        var registration=new SetupRegistration(custom,custom+Path.DirectorySeparatorChar,"\""+uninstaller+"\"");
        var resolved=UpdateInstallation.ResolveRegistered(agent,registration,true);
        Require(UpdateInstallation.Same(resolved.DirectoryPath,custom),"custom install path and writable directory");
        Reject(()=>UpdateInstallation.ResolveRegistered(Path.Combine(testRoot,UpdateInstallation.AgentName),registration),"portable copy not registered at its running path");
        Reject(()=>UpdateInstallation.ResolveRegistered(agent,registration with{InstallLocation=testRoot}),"conflicting registry directories");
        Reject(()=>UpdateInstallation.ResolveRegistered(agent,registration with{UninstallString="http://example.com/unins000.exe"}),"foreign uninstall path");
        File.Delete(updater);
        Reject(()=>UpdateInstallation.ResolveRegistered(agent,registration),"missing updater");
        File.WriteAllText(updater,"fixture");
        var testJob=new UpdateJob(new string('a',32),new string('b',32),"0.10.1",envelope,1,1,1,custom);
        Require(resolved.MatchesJob(testJob)&&!resolved.MatchesJob(testJob with{InstallDirectory=testRoot}),"handoff bound to original installation");
        Require(!resolved.MatchesJob(testJob with{InstallDirectory=null}),"legacy job limited to standard directory");

        Directory.CreateDirectory(Path.Combine(custom,"runtime"));
        File.WriteAllText(Path.Combine(custom,"runtime","old.dll"),"original");
        File.WriteAllText(Path.Combine(custom,"user-note.txt"),"preserved");
        UpdateFileTree.Copy(custom,backupDir);
        File.WriteAllText(agent,"failed-version");
        File.Delete(Path.Combine(custom,"runtime","old.dll"));
        Directory.CreateDirectory(Path.Combine(custom,"new","nested"));
        File.WriteAllText(Path.Combine(custom,"new","nested","extra.dll"),"new");
        UpdateFileTree.Restore(custom,backupDir,failedDir);
        Require(File.ReadAllText(agent)=="fixture"&&File.ReadAllText(Path.Combine(custom,"runtime","old.dll"))=="original"&&
            File.ReadAllText(Path.Combine(custom,"user-note.txt"))=="preserved"&&!Directory.Exists(Path.Combine(custom,"new"))&&
            File.ReadAllText(Path.Combine(failedDir,UpdateInstallation.AgentName))=="failed-version","restore in place preserves original files and retains failed tree");
        Require(Directory.Exists(backupDir),"backup survives restoration");
    }finally{Directory.Delete(testRoot,true);}
    if(args.Length==2&&args[0]=="--installed-at"){
        var actual=UpdateInstallation.Resolve(Path.Combine(args[1],UpdateInstallation.AgentName),true);
        Require(UpdateInstallation.Same(actual.DirectoryPath,args[1]),"real Inno per-user registration in custom directory");
    }
}

Require(UpdateDiagnosticLabels.Server("schedule_revision")=="Server: revisione del palinsesto non confermata.","known central preflight message");
Require(UpdateDiagnosticLabels.Server("untrusted response with secret")=="Verifica centrale non riconosciuta.","unknown server string never echoed");
Require(UpdateDiagnosticLabels.Server(null) is null,"legacy server response supported");
Require(UpdateDiagnosticLabels.Obs("arbitrary text")=="Non riconosciuto","report does not echo foreign OBS state");
