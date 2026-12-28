using System.Diagnostics;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Threading;

namespace StreamControl.Agent;
public partial class MainWindow
{
    private ObsSettings _obsSettings=ObsSettings.Default;
    private ObsSnapshot _obsSnapshot=new("unconfigured");
    private readonly DispatcherTimer _obsTimer=new(){Interval=TimeSpan.FromSeconds(5)};
    private Task? _obsProbeTask;
    private bool _obsBusy;
    private long _obsObserved;
    private ObsCommandResult? _obsResult;
    private int _detailsVersion;
    private ObsDetails _obsDetails=new();
    private ObsCatalogCache _catalog=new();
    private bool _catalogSaveFailed;
    private StreamCounter? _lastStreamCounter;
    private NicCounter? _lastNicCounter;
    private readonly HashSet<string> _seenObsCommands=new();
    private readonly Queue<string> _seenObsOrder=new();
    private void InitializeObs()
    {
        try{_obsSettings=ObsSettingsStore.Load();}
        catch{ObsSettingsText.Text="Configurazione OBS non leggibile. Salvala nuovamente.";}
        ObsPathBox.Text=_obsSettings.Executable;
        ObsPortBox.Text=_obsSettings.Port.ToString();
        ObsPasswordBox.Password=_obsSettings.Password;
        ObsRemoteBox.IsChecked=_obsSettings.RemoteEnabled;
        ObsSelectionRemoteBox.IsChecked=_obsSettings.RemoteSelectionEnabled;
        FillNetworkOptions(_obsSettings.NetworkId);
        MultiviewBox.IsChecked=_obsSettings.MultiviewEnabled;
        try{_catalog=CatalogStore.Load();}catch{_catalogSaveFailed=true;}
        InitializeMultiview();
        RefreshObs();
        ObsExpander.IsExpanded=true;
        if(!_obsSettings.IsConfigured)AgentTabs.SelectedIndex=1;
        _obsTimer.Tick+=(_,_)=>ScheduleObsProbe();
        _obsTimer.Start();ScheduleObsProbe();
    }
    private void ScheduleObsProbe()
    {
        if(_closed||_obsBusy||_obsProbeTask is {IsCompleted:false})return;
        _obsProbeTask=ObserveObsAsync();
    }
    private async Task ObserveObsAsync()
    {
        var settings=_obsSettings;
        var snapshot=await ObsController.ProbeAsync(settings,_stop.Token,true);
        if(_closed||!ReferenceEquals(settings,_obsSettings))return;
        var details=snapshot.Details??new ObsDetails();
        if(details.Profiles.Length>0||details.Collections.Length>0){
            _catalog=_catalog.Update(details,DateTimeOffset.UtcNow);
            try{CatalogStore.Save(_catalog);_catalogSaveFailed=false;}catch{_catalogSaveFailed=true;}
        }
        var delta=TelemetryMath.StreamDelta(_lastStreamCounter,details.StreamCounter);
        _lastStreamCounter=details.StreamCounter;
        var nic=NetworkTelemetry.Sample(settings.NetworkId);
        _obsDetails=NetworkTelemetry.AddRates(details with {StreamKbps=delta.Kbps,StreamSkippedDelta=delta.Skipped},_lastNicCounter,nic);
        _lastNicCounter=nic;
        _obsSnapshot=snapshot;_obsObserved=Stopwatch.GetTimestamp();RefreshObs();
    }
    private ObsSnapshot ObsForHeartbeat()
    {
        if(_obsBusy)return new("busy",RemoteEnabled:_obsSettings.IsConfigured&&_obsSettings.RemoteEnabled);
        if(_obsObserved==0||Stopwatch.GetElapsedTime(_obsObserved)>TimeSpan.FromSeconds(15))
            return new("blocked",RemoteEnabled:_obsSettings.IsConfigured&&_obsSettings.RemoteEnabled);
        return _obsSnapshot with {RemoteEnabled=_obsSettings.IsConfigured&&_obsSettings.RemoteEnabled};
    }
    private ObsDetails? DetailsForHeartbeat()
    {
        if(_detailsVersion!=1||_obsBusy||_obsObserved==0||Stopwatch.GetElapsedTime(_obsObserved)>TimeSpan.FromSeconds(15))return null;
        return _obsDetails with {SelectionEnabled=_obsSettings.IsConfigured&&_obsSettings.RemoteEnabled&&_obsSettings.RemoteSelectionEnabled};
    }
    private static string Measure(double? value,string unit)=>value is double n?$"{n:0.##} {unit}":"—";
    private static string Rate(double? rate)=>rate is double n?Measure(n/1000,"Mb/s"):"—";
    private static void Choices(ComboBox box,string[] values,string? current)
    {
        if(box.ItemsSource is string[] existing&&existing.SequenceEqual(values,StringComparer.Ordinal))return;
        var previous=box.SelectedItem as string;
        box.ItemsSource=values;
        box.SelectedItem=previous is not null&&values.Contains(previous,StringComparer.Ordinal)?previous:current;
        if(box.SelectedIndex<0&&values.Length>0)box.SelectedIndex=0;
    }
    private void FillNetworkOptions(string? preferred)
    {
        var options=NetworkTelemetry.Options(preferred);
        ObsNetworkBox.ItemsSource=options;ObsNetworkBox.SelectedItem=options.FirstOrDefault(x=>x.Id==preferred)??options[0];
    }
    private void RefreshNetwork_Click(object sender,RoutedEventArgs e)
        =>FillNetworkOptions((ObsNetworkBox.SelectedItem as NetworkOption)?.Id??_obsSettings.NetworkId);
    private void RefreshObs()
    {
        if(_closed)return;
        var s=_obsSnapshot;
        ObsStateText.Text=_obsBusy?"Operazione in corso":s.State switch{
            "unconfigured"=>"Non configurato","closed"=>"Chiuso","ready"=>"Pronto","streaming"=>"In streaming",
            "reconnecting"=>"Riconnessione","unreachable"=>"WebSocket non raggiungibile","blocked"=>"Controllo non disponibile",_=>"Stato sconosciuto"
        };
        string rec=s.State is "ready" or "streaming" or "reconnecting"?(s.Recording?"Registrazione attiva":"Registrazione non attiva"):"Registrazione non verificabile";
        ObsDetailText.Text=rec+" · Controllo remoto: "+(_obsSettings.IsConfigured&&_obsSettings.RemoteEnabled?"abilitato":"disabilitato")+
            (s.State=="ready"&&!s.SafeToClose?" · Chiusura bloccata (output o stato non verificato)":"")+
            (ScheduleReserved?" · Regia riservata al palinsesto; per comandi manuali usa la scheda Palinsesto.":"");
        bool manual=!_obsBusy&&!ScheduleReserved;
        ObsOpenButton.IsEnabled=manual&&s.State=="closed";
        ObsCloseButton.IsEnabled=manual&&s.State=="ready"&&s.SafeToClose;
        ObsStartButton.IsEnabled=manual&&s.State=="ready";
        ObsStopButton.IsEnabled=manual&&(s.State is "streaming" or "reconnecting");
        ObsSaveButton.IsEnabled=ObsBrowseButton.IsEnabled=manual;
        var d=_obsDetails;
        ObsCurrentText.Text="Profilo: "+(d.Profile??"—")+" · Raccolta: "+(d.Collection??"—");
        var profiles=d.Profiles.Length>0?d.Profiles:_catalog.Profiles?.Names??[];
        var collections=d.Collections.Length>0?d.Collections:_catalog.Collections?.Names??[];
        Choices(ObsProfileBox,profiles,d.Profile);Choices(ObsCollectionBox,collections,d.Collection);
        string Seen(CatalogEntry? entry)=>entry is null?"mai rilevato":entry.ObservedUtc.ToLocalTime().ToString("dd/MM HH:mm:ss");
        ObsCatalogText.Text=(d.Profiles.Length>0?"Profili: OBS":"Profili: cache "+Seen(_catalog.Profiles))+" · "+
            (d.Collections.Length>0?"Raccolte: OBS":"Raccolte: cache "+Seen(_catalog.Collections))+
            (_catalogSaveFailed?" · Cache su disco non disponibile.":"");
        bool canSelect=manual&&s.State=="ready"&&s.SafeToClose&&!s.Recording;
        ObsProfileBox.IsEnabled=profiles.Length>0;
        ObsCollectionBox.IsEnabled=collections.Length>0;
        ObsProfileApply.IsEnabled=canSelect&&d.Profiles.Length>0;
        ObsCollectionApply.IsEnabled=canSelect&&d.Collections.Length>0;
        ObsTelemetryText.Text="Streaming: "+Rate(d.StreamKbps)+" · Congestione: "+Measure(d.CongestionPct,"%")+
            " · FPS: "+Measure(d.Fps,"")+" · CPU: "+Measure(d.CpuPct,"%")+" · RAM OBS: "+Measure(d.MemoryMb,"MB")+
            "\nRete ("+(d.Nic??"scheda non individuata")+"): ↑ "+Rate(d.UpKbps)+" · ↓ "+Rate(d.DownKbps);
    }
    private void BrowseObs_Click(object sender,RoutedEventArgs e)
    {
        var dialog=new Microsoft.Win32.OpenFileDialog{Filter="OBS Studio (obs64.exe)|obs64.exe",CheckFileExists=true};
        if(dialog.ShowDialog(this)==true)ObsPathBox.Text=dialog.FileName;
    }
    private void SaveObs_Click(object sender,RoutedEventArgs e)
    {
        if(_obsBusy||ScheduleReserved)return;
        try{
            if(!int.TryParse(ObsPortBox.Text,out int port))throw new ArgumentException();
            var next=new ObsSettings(ObsPathBox.Text.Trim().Trim('"'),port,ObsPasswordBox.Password,ObsRemoteBox.IsChecked==true,(ObsNetworkBox.SelectedItem as NetworkOption)?.Id??"",ObsRemoteBox.IsChecked==true&&ObsSelectionRemoteBox.IsChecked==true,MultiviewBox.IsChecked==true);
            if(!next.IsConfigured){
                if(_obsSettings.RemoteEnabled&&ObsRemoteBox.IsChecked!=true){DisableRemoteObs();return;}
                ObsSettingsText.Text="Indica un obs64.exe esistente, una porta valida e la password WebSocket.";return;
            }
            if(next.RemoteEnabled&&!_obsSettings.RemoteEnabled&&MessageBox.Show(this,
                "Consentire agli amministratori e operatori della dashboard di aprire/chiudere OBS e avviare/terminare lo streaming su questo PC?",
                "Controllo remoto OBS",MessageBoxButton.YesNo,MessageBoxImage.Warning)!=MessageBoxResult.Yes){ObsRemoteBox.IsChecked=false;return;}
            if(next.RemoteSelectionEnabled&&!_obsSettings.RemoteSelectionEnabled&&MessageBox.Show(this,
                "Consentire anche il cambio remoto del profilo OBS e della raccolta scene? Il profilo può cambiare destinazione e parametri dello streaming.",
                "Cambio configurazione OBS",MessageBoxButton.YesNo,MessageBoxImage.Warning)!=MessageBoxResult.Yes){ObsSelectionRemoteBox.IsChecked=false;return;}
            if(next.MultiviewEnabled&&!_obsSettings.MultiviewEnabled&&MessageBox.Show(this,
                "Consentire agli utenti autenticati di vedere miniature Program e Preview di questa regia?",
                "Multiview",MessageBoxButton.YesNo,MessageBoxImage.Warning)!=MessageBoxResult.Yes){MultiviewBox.IsChecked=false;return;}
            if(!next.MultiviewEnabled)_multiviewActive=false;
            ObsSettingsStore.Save(next);_obsSettings=next;
            ObsSelectionRemoteBox.IsChecked=next.RemoteSelectionEnabled;
            _lastStreamCounter=null;_lastNicCounter=null;_obsDetails=new();
            _obsSnapshot=new("blocked",RemoteEnabled:next.RemoteEnabled);_obsObserved=0;
            ObsSettingsText.Text="Configurazione salvata. Verifica lo stato OBS.";RefreshObs();
            ScheduleObsProbe();
            if(!_busy&&!_blocked&&_credentials is not null){_timer.Stop();_timer.Interval=TimeSpan.FromSeconds(1);_timer.Start();}
        }catch{ObsSettingsText.Text="Configurazione non salvata. Controlla il percorso, la porta e i permessi.";}
    }
    private void DisableRemoteObs_Click(object sender,RoutedEventArgs e)
    {
        try{DisableRemoteObs();}catch{ObsSettingsText.Text="Impossibile salvare la disattivazione. Controlla i permessi.";}
    }
    private void DisableRemoteObs()
    {
        var next=_obsSettings with {RemoteEnabled=false,RemoteSelectionEnabled=false};
        // Disable in memory first, even if an on-disk write fails.
        _obsSettings=next;ObsRemoteBox.IsChecked=false;ObsSelectionRemoteBox.IsChecked=false;
        _obsSnapshot=_obsSnapshot with {RemoteEnabled=false};RefreshObs();
        ObsSettingsStore.Save(next);
        ObsSettingsText.Text="Controllo remoto disattivato. Un comando già in esecuzione non viene interrotto.";
        if(!_busy&&!_blocked&&_credentials is not null){_timer.Stop();_timer.Interval=TimeSpan.FromSeconds(1);_timer.Start();}
    }
    private async void ObsCommand_Click(object sender,RoutedEventArgs e)
    {
        if(_obsBusy||sender is not Button button||button.Tag is not string action||!ObsController.KnownAction(action))return;
        if(action!="open"&&MessageBox.Show(this,button.Content+" su questa postazione?","Conferma comando OBS",MessageBoxButton.YesNo,MessageBoxImage.Question)!=MessageBoxResult.Yes)return;
        await RunObsAsync(action,"Locale");
        if(!_closed&&!_busy&&!_blocked&&_credentials is not null){_timer.Stop();_timer.Interval=TimeSpan.FromSeconds(1);_timer.Start();}
    }
    private async void ObsSelection_Click(object sender,RoutedEventArgs e)
    {
        if(_obsBusy||sender is not Button button||button.Tag is not string action||!ObsCatalog.IsSelection(action))return;
        var selected=(action=="set_profile"?ObsProfileBox.SelectedItem:ObsCollectionBox.SelectedItem) as string;
        if(!ObsCatalog.ValidName(selected))return;
        if(MessageBox.Show(this,button.Content+": "+selected+"?","Conferma configurazione OBS",MessageBoxButton.YesNo,MessageBoxImage.Warning)!=MessageBoxResult.Yes)return;
        await RunObsAsync(action,"Locale",selected);
        if(!_closed&&!_busy&&!_blocked&&_credentials is not null){_timer.Stop();_timer.Interval=TimeSpan.FromSeconds(1);_timer.Start();}
    }
    private async Task<ObsOutcome> RunObsAsync(string action,string origin,string? target=null)
    {
        if(_obsBusy||_closed||ScheduleReserved)return new("rejected","not_allowed");
        _obsBusy=true;RefreshObs();ObsActionText.Text=origin+": comando in corso…";
        try{
            if(_obsProbeTask is {IsCompleted:false})await _obsProbeTask;
            if(_closed)return new("rejected","not_allowed");
            if(origin=="Dashboard"&&(!_obsSettings.RemoteEnabled||(ObsCatalog.IsSelection(action)&&!_obsSettings.RemoteSelectionEnabled)))return new("rejected","disabled");
            var outcome=await ObsController.ExecuteAsync(_obsSettings,action,_stop.Token,target);
            if(!_closed){
                ObsActionText.Text=origin+": "+(outcome.Outcome switch {
                    "success"=>"stato richiesto verificato.",
                    "uncertain"=>"esito non confermato. Verifica OBS, nessun reinvio.",
                    _=>"comando rifiutato. Verifica stato e configurazione."
                });
                await ObserveObsAsync();
            }
            return outcome;
        }catch{return new("uncertain","error");}
        finally{_obsBusy=false;RefreshObs();}
    }
    private async Task HandleObsResponseAsync(HeartbeatResponse reply)
    {
        _detailsVersion=reply.DetailsVersion;
        if(reply.ObsProtocol!=1){
            if(_obsSettings.RemoteEnabled&&!_closed)ObsSettingsText.Text="La webapp non supporta il protocollo OBS. Solo il controllo locale è disponibile.";
            return;
        }
        if(_obsResult is not null&&reply.ResultAck==_obsResult.Id)_obsResult=null;
        if(reply.Command is not { } command||!AgentApi.IsHex(command.Id,32)||_obsResult is not null)return;
        if(!_seenObsCommands.Add(command.Id))return;
        _seenObsOrder.Enqueue(command.Id);
        if(_seenObsOrder.Count>256)_seenObsCommands.Remove(_seenObsOrder.Dequeue());
        ObsOutcome result;
        if(!_obsSettings.RemoteEnabled||!_obsSettings.IsConfigured)result=new("rejected","disabled");
        else if(!ObsController.KnownAction(command.Action)||_obsBusy)result=new("rejected","not_allowed");
        else result=await RunObsAsync(command.Action,"Dashboard",command.Target);
        _obsResult=new(command.Id,result.Outcome,result.Code);
    }
}
