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
