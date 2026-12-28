using System.Diagnostics;
using System.Net;
using System.Net.Http;
using System.Text.Json.Serialization;
using System.Windows;
using System.Windows.Threading;

namespace StreamControl.Agent;
internal sealed record UpdateReply(
    [property:JsonPropertyName("agent_id")] string AgentId,
    [property:JsonPropertyName("envelope")] ReleaseEnvelope? Envelope,
    [property:JsonPropertyName("job_id")] string? JobId,
    [property:JsonPropertyName("approved")] bool Approved,
    [property:JsonPropertyName("receipt_ack")] string? ReceiptAck,
    [property:JsonPropertyName("server_at")] long ServerAt);
public partial class MainWindow
{
    private readonly DispatcherTimer _updateTimer=new(){Interval=TimeSpan.FromSeconds(47)};
    private UpdatePreferences _updatePrefs=new();
    private bool _updateBusy;
    private static readonly string[] UpdateModes=["off","notify","manual","auto"];
    private void InitializeUpdates()
    {
        try{_updatePrefs=UpdateProtocol.LoadPreferences();}catch{_updatePrefs=new("off");UpdateStatusText.Text="Configurazione aggiornamenti non leggibile; disabilitata.";}
        UpdateModeBox.ItemsSource=new[]{"Disattivati","Solo notifica","Su comando amministratore","Automatici in manutenzione"};
        UpdateModeBox.SelectedIndex=Array.IndexOf(UpdateModes,_updatePrefs.Mode);
        UpdateKeyBox.Text=_updatePrefs.PublicKey;UpdateStartBox.Text=_updatePrefs.StartHour.ToString();UpdateEndBox.Text=_updatePrefs.EndHour.ToString();
        UpdateFingerprintText.Text=UpdateKeyStatus();
        ShowUpdateInstallation();
        _updateTimer.Tick+=async (_,_)=>await CheckUpdatesAsync();
        _updateTimer.Start();
    }
    private string UpdateKeyStatus()=>_updatePrefs.PublicKey.Length==0?"Nessuna chiave di firma configurata.": "SHA-256: "+UpdateProtocol.Fingerprint(_updatePrefs.PublicKey);
    private void ShowUpdateInstallation()
    {
        if(UpdateInstallation.TryResolve(Environment.ProcessPath,out var installation,out var diagnostic))
            UpdateInstallationText.Text="Installazione Inno Setup: "+installation!.DirectoryPath;
        else UpdateInstallationText.Text=diagnostic;
    }
    private void SaveUpdate_Click(object sender,RoutedEventArgs e)
    {
        if(_updateBusy||UpdateModeBox.SelectedIndex<0)return;
        try{
            if(!int.TryParse(UpdateStartBox.Text,out int start)||!int.TryParse(UpdateEndBox.Text,out int end)||start is <0 or >23||end is <0 or >23||start==end){UpdateStatusText.Text="Orari non validi: inserisci due ore distinte tra 0 e 23.";return;}
            var next=new UpdatePreferences(UpdateModes[UpdateModeBox.SelectedIndex],UpdateKeyBox.Text.Trim(),start,end);
            if(next.PublicKey.Length>0){
                try{_=UpdateProtocol.Fingerprint(next.PublicKey);}
                catch{UpdateStatusText.Text="Chiave RSA pubblica PEM non valida. Sono supportate chiavi 3072/4096 bit.";return;}
            }
            if(next.Mode is ("manual" or "auto")){
                if(next.PublicKey.Length==0){UpdateStatusText.Text="Configurare prima la chiave pubblica di firma.";return;}
                if(!UpdateInstallation.TryResolve(Environment.ProcessPath,out var installation,out var diagnostic,true)){
                    UpdateStatusText.Text=diagnostic;ShowUpdateInstallation();return;
                }
                UpdateInstallationText.Text="Installazione Inno Setup verificata: "+installation!.DirectoryPath;
            }
            if((next.PublicKey!=_updatePrefs.PublicKey||next.Mode!=_updatePrefs.Mode)&&next.Mode!="off"&&MessageBox.Show(this,
                "Fidarsi della chiave pubblica indicata e della modalità selezionata? Verifica l'impronta con la chiave di release ottenuta da una fonte fidata. Gli aggiornamenti installano codice con i permessi di questo utente.",
                "Aggiornamenti agent",MessageBoxButton.YesNo,MessageBoxImage.Warning)!=MessageBoxResult.Yes)return;
            UpdateProtocol.Save(Path.Combine(UpdateProtocol.DataRoot,"preferences.json"),next);_updatePrefs=next;
            UpdateFingerprintText.Text=UpdateKeyStatus();UpdateStatusText.Text="Impostazioni salvate.";
            _=CheckUpdatesAsync();
        }catch{UpdateStatusText.Text="Impossibile salvare le impostazioni aggiornamenti. Verifica i permessi della cartella dati.";}
    }
    private async void CheckUpdate_Click(object sender,RoutedEventArgs e)=>await CheckUpdatesAsync();
    private string UpdateReadiness()
    {
        if(_updatePrefs.Mode is not ("manual" or "auto"))return "policy";
        if(_updatePrefs.PublicKey.Length==0||!UpdateInstallation.TryResolve(Environment.ProcessPath,out _,out _))return "installation";
        if(_updatePrefs.Mode=="auto"&&!UpdateProtocol.InWindow(_updatePrefs,DateTime.Now))return "window";
        if(_closed||_blocked||_credentials is null||_failures>0||_busy||_obsBusy||_scheduleActionBusy||_scheduleSyncing||_obsResult is not null||_obsProbeTask is {IsCompleted:false})return "busy";
        var now=UtcNow();
        if(_scheduleFault||_scheduleRevoked||!_scheduleClockOk||_scheduleStore is null||!ScheduleRules.LeaseValid(_schedule,now)||now-_schedule.LastSync>65)return "schedule";
        if(_schedule.Override is not null||ScheduleReserved||_schedule.Plan.Concat(_schedule.Waiting).Any(e=>!e.Canceled&&e.PrepareAt<=now+1800&&e.CloseAt>=now-60))return "schedule";
        // Require a freshly observed, actually closed OBS, even in manual mode.
        if(_obsSnapshot.State!="closed"||_obsObserved==0||Stopwatch.GetElapsedTime(_obsObserved)>TimeSpan.FromSeconds(10))return "obs";
        return "ready";
    }
    private UpdateReceipt? LocalReceipt(Credentials c)
    {
        try{var r=UpdateProtocol.Read<UpdateReceipt>(UpdateProtocol.ReceiptPath,4096);return r.AgentId==c.AgentId&&UpdateProtocol.Hex(r.Id,32)?r:null;}catch{return null;}
    }
    private async Task CheckUpdatesAsync()
    {
        if(_closed||_blocked||_updateBusy||_credentials is null)return;
        _updateBusy=true;var credentials=_credentials;var prefs=_updatePrefs;
        string? folder=null,claimedId=null;bool launched=false,created=false,handedOff=false;
        try{
            string reason=UpdateReadiness();
            var receipt=LocalReceipt(credentials);
            var reply=await _api.UpdateAsync(credentials,prefs,reason,receipt,null,_stop.Token);
            if(_closed||!ReferenceEquals(credentials,_credentials)||!ReferenceEquals(prefs,_updatePrefs))return;
            if(receipt is not null&&reply.ReceiptAck==receipt.Id){try{File.Delete(UpdateProtocol.ReceiptPath);}catch{}}
            if(reply.Envelope is null){UpdateStatusText.Text="Nessuna release pubblicata nel catalogo centrale.";return;}
            if(prefs.PublicKey.Length==0){UpdateStatusText.Text="Release disponibile nel catalogo; configura la chiave pubblica per verificarla.";return;}
            var manifest=UpdateProtocol.Verify(reply.Envelope,prefs.PublicKey);
            if(!UpdateProtocol.Newer(manifest.Version,AgentApi.Version)){UpdateStatusText.Text="Versione corrente: "+AgentApi.Version+" · nessun aggiornamento.";return;}
            UpdateStatusText.Text="Release verificata "+manifest.Version+" · "+(reason switch {
                "policy"=>"solo consultazione / disattivati","installation"=>"installazione non compatibile",
                "window"=>"fuori finestra manutenzione","busy"=>"agent occupato","schedule"=>"palinsesto non sicuro",
                "obs"=>"OBS non chiuso o non verificato","ready"=>"in attesa di autorizzazione",_=>"non disponibile"});
            if(!UpdateProtocol.Hex(reply.JobId,32)||reason!="ready"||UpdateReadiness()!="ready")return;
            if(!UpdateInstallation.TryResolve(Environment.ProcessPath,out var installation,out var diagnostic,true)){
                UpdateStatusText.Text=diagnostic;return;
            }
            string id=reply.JobId!;folder=UpdateProtocol.JobFolder(id);
            if(Directory.Exists(folder)){UpdateStatusText.Text="Tentativo precedente presente; richiedi un nuovo comando.";return;}
            Directory.CreateDirectory(folder);created=true;
            UpdateStatusText.Text="Download release "+manifest.Version+"…";
            await DownloadInstallerAsync(manifest,Path.Combine(folder,"setup.exe"),_stop.Token);
            if(_closed||!ReferenceEquals(credentials,_credentials)||!ReferenceEquals(prefs,_updatePrefs)||UpdateReadiness()!="ready")return;
            // Last server authorization is short-lived, and the final check is local.
            var approval=await _api.UpdateAsync(credentials,prefs,"ready",null,id,_stop.Token);
            if(approval.Approved&&approval.JobId==id)claimedId=id;
            if(!approval.Approved||approval.JobId!=id||approval.Envelope!=reply.Envelope||Math.Abs(UtcNow()-approval.ServerAt)>5||
                _closed||!ReferenceEquals(credentials,_credentials)||!ReferenceEquals(prefs,_updatePrefs)||UpdateReadiness()!="ready")return;
            if(!UpdateInstallation.TryResolve(Environment.ProcessPath,out var confirmedInstall,out var installError,true)||
                !UpdateInstallation.Same(installation!.DirectoryPath,confirmedInstall!.DirectoryPath)){
                UpdateStatusText.Text=string.IsNullOrEmpty(installError)?"Directory d'installazione cambiata.":installError;return;
            }
            using var self=Process.GetCurrentProcess();
            var job=new UpdateJob(id,credentials.AgentId,AgentApi.Version,reply.Envelope,self.Id,self.StartTime.ToUniversalTime().Ticks,UtcNow()+120,confirmedInstall!.DirectoryPath);
            UpdateProtocol.Save(Path.Combine(folder,"job.json"),job);
            File.Copy(confirmedInstall!.HelperExe,Path.Combine(folder,"StreamControl.Updater.exe"));
            var psi=new ProcessStartInfo(Path.Combine(folder,"StreamControl.Updater.exe")){UseShellExecute=false,WorkingDirectory=folder};
            psi.ArgumentList.Add(id);
            using var helper=Process.Start(psi)??throw new InvalidOperationException();
            launched=true;
            var wait=Stopwatch.StartNew();
            while(!helper.HasExited&&!File.Exists(Path.Combine(folder,"ready"))&&wait.Elapsed<TimeSpan.FromSeconds(20))await Task.Delay(150,_stop.Token);
            if(helper.HasExited||!File.Exists(Path.Combine(folder,"ready"))||_closed||!ReferenceEquals(credentials,_credentials)||!ReferenceEquals(prefs,_updatePrefs)||UpdateReadiness()!="ready"){
                return;
            }
            // No await from here to Close(): WPF cannot interleave another timer/command.
            UpdateStatusText.Text="Installazione autorizzata; riavvio agent.";
            File.WriteAllText(Path.Combine(folder,"go"),"go");handedOff=true;
            _exitRequested=true;Close();
        }catch(Exception ex){
            if(!_closed)UpdateStatusText.Text=ex is ApiException?"Servizio aggiornamenti non disponibile.":"Aggiornamento non applicato: verifica rete, firma, spazio disco e installazione.";
        }finally{
            // A downloaded but unclaimed job may be retried after safety conditions change.
            if(claimedId is not null&&!handedOff){try{UpdateProtocol.Save(UpdateProtocol.ReceiptPath,new UpdateReceipt(claimedId,credentials.AgentId,"failed","unsafe"));}catch{}}
            if(created&&folder is not null&&!launched){try{Directory.Delete(folder,true);}catch{}}
            _updateBusy=false;
        }
    }
    private static async Task DownloadInstallerAsync(ReleaseManifest manifest,string file,CancellationToken ct)
    {
        using var limit=CancellationTokenSource.CreateLinkedTokenSource(ct);limit.CancelAfter(TimeSpan.FromMinutes(4));
        using var client=new HttpClient(new HttpClientHandler{AllowAutoRedirect=false,UseCookies=false});
        client.Timeout=Timeout.InfiniteTimeSpan;
        var uri=new Uri(manifest.Url);
        for(int i=0;i<5;i++){
            if(!UpdateProtocol.TrustedDownload(uri))throw new InvalidDataException();
            using var response=await client.GetAsync(uri,HttpCompletionOption.ResponseHeadersRead,limit.Token);
            if((int)response.StatusCode is >=300 and <400&&response.Headers.Location is {} next){uri=new Uri(uri,next);continue;}
            response.EnsureSuccessStatusCode();
            if(response.Content.Headers.ContentLength is long length&&length!=manifest.Size)throw new InvalidDataException();
            await using(var stream=await response.Content.ReadAsStreamAsync(limit.Token))
            await using(var destination=new FileStream(file,FileMode.CreateNew,FileAccess.Write,FileShare.None)){
                byte[] buffer=new byte[65536];long total=0;int n;
                while((n=await stream.ReadAsync(buffer,limit.Token))!=0){total+=n;if(total>manifest.Size)throw new InvalidDataException();await destination.WriteAsync(buffer.AsMemory(0,n),limit.Token);}
                if(total!=manifest.Size)throw new InvalidDataException();
            }
            await Task.Run(()=>UpdateProtocol.VerifyFile(file,manifest),limit.Token);return;
        }
        throw new InvalidDataException();
    }
}
