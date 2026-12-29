using System.Security.Cryptography;
using System.Text;
using StreamControl.Agent;
static void Check(bool value,string label){if(!value)throw new Exception(label);Console.WriteLine("PASS: "+label);}
static void Reject(Action action,string label){try{action();}catch(Exception e)when(e is InvalidDataException or CryptographicException or System.Text.Json.JsonException){Console.WriteLine("PASS: "+label);return;}throw new Exception(label);}
var fixture=new AgentBackupData(1,@"C:\OBS\bin\64bit\obs64.exe",4455,"fixture-secret",true,false);
const string pass="test-fixture-passphrase";
var a=AgentConfigBackup.Encrypt(fixture,pass);
var b=AgentConfigBackup.Encrypt(fixture,pass);
Check(!a.SequenceEqual(b)&&AgentConfigBackup.Decrypt(a,pass)==fixture,"portable authenticated config round trip");
Check(!Encoding.UTF8.GetString(a).Contains(fixture.ObsPassword),"OBS password not present in plaintext");
Reject(()=>AgentConfigBackup.Decrypt(a,"different-fixture-passphrase"),"wrong password rejected");
var changed=(byte[])a.Clone();changed[^1]^=1;Reject(()=>AgentConfigBackup.Decrypt(changed,pass),"tampered ciphertext rejected");
changed=(byte[])a.Clone();changed[22]^=1;Reject(()=>AgentConfigBackup.Decrypt(changed,pass),"tampered header rejected");
Reject(()=>AgentConfigBackup.Decrypt(a[..40],pass),"truncated backup rejected");
Reject(()=>AgentConfigBackup.Encrypt(fixture with{ObsPort=0},pass),"invalid OBS port rejected");
Reject(()=>AgentConfigBackup.Encrypt(fixture,"short"),"minimum passphrase length");
var path=Path.Combine(Path.GetTempPath(),Guid.NewGuid()+".scagent");
try{AgentConfigBackup.SaveFile(path,a);Check(AgentConfigBackup.ReadFile(path).SequenceEqual(a),"encrypted file read/write");}
finally{File.Delete(path);}
