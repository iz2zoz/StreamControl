using System.IO;
using System.ComponentModel;
using Forms = System.Windows.Forms;
using System.Net;
using System.Net.Http;
using System.Text.Json;
using System.Windows;
using System.Windows.Media;
using System.Windows.Threading;

namespace StreamControl.Agent;
public partial class MainWindow : Window
{
    private readonly AgentApi _api = new();
    private readonly CancellationTokenSource _stop = new();
    private readonly DispatcherTimer _timer = new() { Interval = TimeSpan.FromSeconds(30) };
    private Credentials? _credentials;
    private bool _busy, _closed, _blocked, _storeError;
    private int _failures;
    private DateTimeOffset? _lastCentralContactUtc;
    private Preferences _preferences = new();
    private readonly bool _autoStarted;
    private Forms.NotifyIcon? _tray;
    private Forms.ContextMenuStrip? _trayMenu;
    private System.Drawing.Icon? _trayIcon;
    private bool _exitRequested, _loaded;
    public MainWindow(bool autoStarted = false)
    {
        InitializeComponent();
        _autoStarted = autoStarted;
        _timer.Tick += async (_, _) => await HeartbeatAsync();
    }
    private async void Window_Loaded(object sender, RoutedEventArgs e)
    {
        if (_loaded) return;
        _loaded = true;
        HostText.Text = Environment.MachineName;
        LoadSettings();
        InitializeObs();
        CreateTray();
        try { _credentials = CredentialStore.Load(); }
        catch (Exception)
        {
            _storeError = true;
            SetStatus("Credenziale illeggibile","Scollegare in locale e generare un nuovo codice. Revocare la vecchia regia dalla dashboard.","#493C23");
        }
        InitializeScheduler();
        InitializeUpdates();
        if (_credentials is not null)
        {
            ServerBox.Text = _credentials.Server;
            LabelText.Text = "Regia: " + _credentials.Label;
            if (_autoStarted && _preferences.StartHidden && _tray is not null) HideToTray();
            await HeartbeatAsync();
        }
        RefreshControls();
    }
    private void Window_Closed(object? sender, EventArgs e)
    {
        _closed = true; _updateTimer.Stop(); _timer.Stop(); _obsTimer.Stop(); _multiviewTimer.Stop(); _scheduleTimer.Stop(); _scheduleSyncTimer.Stop(); _stop.Cancel(); _scheduleStore?.Dispose(); _api.Dispose();
        if (_tray is not null) { _tray.Visible = false; _tray.Dispose(); }
        _trayMenu?.Dispose(); _trayIcon?.Dispose();
    }
    private void SetStatus(string status, string detail, string color)
    {
        if (_closed) return;
        StatusText.Text = status; DetailText.Text = detail;
        if (_tray is not null) _tray.Text = "StreamControl Agent · " + status;
        StatusBadge.Background = (Brush)new BrushConverter().ConvertFromString(color)!;
    }
    private void RefreshControls()
    {
        if (_closed) return;
        bool paired = _credentials is not null;
        ServerBox.IsEnabled = PairBox.IsEnabled = PairButton.IsEnabled = !_busy && !paired && !_storeError;
        SyncButton.IsEnabled = !_busy && paired && !_blocked;
        ForgetButton.IsEnabled = !_busy && (paired || _storeError);
    }
    private string SafeError(Exception ex) => ex switch
    {
        ApiException a => a.Message,
        ArgumentException => "Indirizzo HTTPS o codice non valido.",
        OperationCanceledException => "Tempo di risposta superato.",
        HttpRequestException => "Impossibile raggiungere il server. Controllare rete, DNS e certificato TLS.",
        JsonException or InvalidDataException => "Risposta del server non valida.",
        _ => "Errore locale durante l'operazione. Controllare la configurazione."
    };
    private async void Pair_Click(object sender, RoutedEventArgs e)
    {
        if (_busy || _credentials is not null || _storeError) return;
        _busy = true; RefreshControls();
        string code = PairBox.Password.Trim(); PairBox.Clear();
        bool remotelyPaired = false;
        try
        {
            var server = AgentApi.NormalizeServer(ServerBox.Text);
            SetStatus("Associazione", "Validazione del codice in corso.", "#283849");
            var result = await _api.PairAsync(server,code,_stop.Token);
            remotelyPaired = true;
            var credentials = new Credentials(server,result.AgentId,result.Token,result.Label);
            CredentialStore.Save(credentials);
            _credentials = credentials; _blocked = false; _failures = 0; _obsResult=null; _detailsVersion=0; _audioWatchTick=0; OpenScheduleStore(); _=SyncScheduleAsync();
            ServerBox.Text = server; LabelText.Text = "Regia: " + result.Label;
            MarkOnline(result.ServerUtc,result.Interval);
            _timer.Stop();_timer.Interval=TimeSpan.FromSeconds(1);_timer.Start();
        }
        catch (Exception ex)
        {
            SetStatus("Non associato", remotelyPaired ?
                "La regia è stata creata sul server ma il salvataggio locale è fallito. Revocarla e generare un nuovo codice." : SafeError(ex),
                "#493C23");
        }
        finally { _busy = false; RefreshControls(); }
    }
    private async void Sync_Click(object sender, RoutedEventArgs e) => await HeartbeatAsync();
    private async Task HeartbeatAsync()
    {
        if (_busy || _closed || _blocked || _credentials is null) return;
        _timer.Stop(); _busy = true; RefreshControls();
        try
        {
            int previousDetailsVersion=_detailsVersion;
            var result = await _api.HeartbeatAsync(_credentials,ObsForHeartbeat(),_obsResult,DetailsForHeartbeat(),_catalog,_obsSettings.IsConfigured&&_obsSettings.MultiviewEnabled,_stop.Token);
            if (_closed) return;
            _failures = 0; LabelText.Text = "Regia: " + result.Label;
            _multiviewActive=result.MultiviewActive&&_obsSettings.MultiviewEnabled;
            await HandleObsResponseAsync(result);
            MarkOnline(result.ServerUtc,result.Interval);
            if(!_closed&&((_obsResult is not null&&result.ObsProtocol==1)||(_detailsVersion==1&&previousDetailsVersion!=1))){_timer.Stop();_timer.Interval=TimeSpan.FromSeconds(2);_timer.Start();}
        }
        catch (ApiException ex) when (ex.Status == HttpStatusCode.Unauthorized)
        {
            _blocked = true; _multiviewActive=false; RevokeSchedule();
            SetStatus("Revocato / non autorizzato","Scollegare in locale e chiedere un nuovo codice di associazione.","#402B35");
        }
        catch (ApiException ex) when (ex.Status == HttpStatusCode.RequestEntityTooLarge && _detailsVersion==1)
        {
            _detailsVersion=0; _multiviewActive=false;
            if(!_closed){_timer.Stop();_timer.Interval=TimeSpan.FromSeconds(5);_timer.Start();}
            SetStatus("Aggiornamento telemetria","Il server non accetta il formato dettagliato; verifica la versione webapp.","#493C23");
        }
        catch (Exception ex)
        {
            if (_closed) return;
            _multiviewActive=false;
            _failures = Math.Min(5,_failures+1);
            int seconds = Math.Min(300,30 * (1 << _failures));
            SetStatus("Connessione assente",SafeError(ex) + $" Nuovo tentativo tra {seconds} s.","#493C23");
            if (!_closed) { _timer.Interval = TimeSpan.FromSeconds(seconds); _timer.Start(); }
            IntervalText.Text = $"Intervallo di retry: {seconds} s";
        }
        finally { _busy = false; RefreshControls(); }
    }
    private void MarkOnline(DateTimeOffset utc,int interval)
    {
        if (_closed) return;
        int seconds = Math.Clamp(interval,3,300);
        _lastCentralContactUtc=DateTimeOffset.UtcNow;
        SyncedText.Text = "Ultimo heartbeat: " + DateTimeOffset.Now.ToString("dd/MM/yyyy HH:mm:ss");
        ServerTimeText.Text = "Ora server: " + utc.UtcDateTime.ToString("dd/MM/yyyy HH:mm:ss") + " UTC";
        IntervalText.Text = $"Intervallo: {seconds} s";
        SetStatus("Online","Server raggiungibile. Heartbeat ricevuto.","#183C37");
        _timer.Stop(); _timer.Interval = TimeSpan.FromSeconds(seconds); _timer.Start();
    }
    private void Forget_Click(object sender, RoutedEventArgs e)
    {
        if (_busy||_scheduleActionBusy) return;
        if(ScheduleReserved){MessageBox.Show(this,"Prima prendi il controllo manuale nella scheda Palinsesto.");return;}
        if (MessageBox.Show("Rimuovere le credenziali locali? Per invalidare anche la credenziale remota, revocare la postazione dalla dashboard.",
                "Scollega postazione",MessageBoxButton.YesNo,MessageBoxImage.Warning) != MessageBoxResult.Yes) return;
        try
        {
            CredentialStore.Delete(); _timer.Stop(); _credentials = null; OpenScheduleStore(); _multiviewActive=false; _obsResult=null; _detailsVersion=0; _audioWatchTick=0; _blocked = false; _storeError = false; _failures = 0;
            _lastCentralContactUtc=null;_lastUpdateContactUtc=null;_verifiedReleaseVersion=null;_lastServerUpdateReason=null;
            LabelText.Text = "Regia: —"; SyncedText.Text = "Ultimo heartbeat: —"; ServerTimeText.Text = "Ora server: —"; IntervalText.Text = "Intervallo: —";
            SetStatus("Non associato","Generare un nuovo codice dalla dashboard.","#283849");
        }
        catch (Exception) { SetStatus("Errore","Impossibile rimuovere le credenziali locali.","#402B35"); }
        RefreshControls();
    }
    private void LoadSettings()
    {
        try
        {
            _preferences = PreferencesStore.Load();
            AutoStartBox.IsChecked = PreferencesStore.StartupCommand() is not null;
            if (AutoStartBox.IsChecked == true && !PreferencesStore.StartupMatches())
                SettingsStatus.Text = "L'avvio automatico punta a un'altra posizione. Salva per aggiornarlo.";
        }
        catch (Exception)
        {
            SettingsStatus.Text = "Impostazioni non leggibili. Verifica e salva di nuovo.";
        }
        StartHiddenBox.IsChecked = _preferences.StartHidden;
        CloseToTrayBox.IsChecked = _preferences.CloseToTray;
    }
    private void SaveSettings_Click(object sender,RoutedEventArgs e)
    {
        var next = new Preferences(StartHiddenBox.IsChecked == true, CloseToTrayBox.IsChecked == true);
        try
        {
            PreferencesStore.Save(next);
            _preferences = next;
            PreferencesStore.SetStartup(AutoStartBox.IsChecked == true);
            SettingsStatus.Text = "Impostazioni salvate.";
        }
        catch (Exception)
        {
            SettingsStatus.Text = "Salvataggio non completo. Verifica il Registro e riprova.";
            try { AutoStartBox.IsChecked = PreferencesStore.StartupCommand() is not null; } catch { }
        }
    }
    private void CreateTray()
    {
        try
        {
            using var stream = Application.GetResourceStream(new Uri("Assets/StreamControl.ico",UriKind.Relative))?.Stream
                ?? throw new InvalidDataException("Icona mancante.");
            using var loaded = new System.Drawing.Icon(stream);
            _trayIcon = (System.Drawing.Icon)loaded.Clone();
            _trayMenu = new Forms.ContextMenuStrip();
            _trayMenu.Items.Add("Apri StreamControl",null,(_,_) => Dispatcher.Invoke(ShowFromTray));
            _trayMenu.Items.Add("Sincronizza ora",null,(_,_) => Dispatcher.BeginInvoke(new Action(async () => await HeartbeatAsync())));
            _trayMenu.Items.Add(new Forms.ToolStripSeparator());
            _trayMenu.Items.Add("Esci dall'agent",null,(_,_) => Dispatcher.Invoke(ExitAgent));
            _tray = new Forms.NotifyIcon { Icon = _trayIcon, Text = "StreamControl Agent", ContextMenuStrip = _trayMenu, Visible = true };
            _tray.DoubleClick += (_,_) => Dispatcher.Invoke(ShowFromTray);
        }
        catch (Exception)
        {
            _tray?.Dispose(); _tray = null;
            _trayMenu?.Dispose(); _trayMenu = null;
            _trayIcon?.Dispose(); _trayIcon = null;
            SettingsStatus.Text = "Area di notifica non disponibile; la finestra resterà accessibile.";
        }
    }
    internal void ShowFromTray()
    {
        if (_closed || _exitRequested) return;
        Show(); WindowState = WindowState.Normal; Activate();
    }
    private void HideToTray()
    {
        if (_tray is null) return;
        Hide();
        WindowState = WindowState.Normal;
    }
    private void Window_StateChanged(object? sender,EventArgs e)
    {
        if (_loaded && !_exitRequested && _preferences.CloseToTray && WindowState == WindowState.Minimized)
            HideToTray();
    }
    private void Window_Closing(object? sender,CancelEventArgs e)
    {
        if (!_exitRequested && _preferences.CloseToTray && _tray is not null)
        {
            e.Cancel = true;
            HideToTray();
        }
    }
    internal void AllowShutdown() => _exitRequested = true;
    private void ExitAgent()
    {
        if (_closed) return;
        ShowFromTray();
        if (MessageBox.Show(this,"Terminare StreamControl Agent? Gli heartbeat e lo scheduler si fermeranno. Eventuali azioni non verranno eseguite finché l’agent non sarà riavviato.",
            "StreamControl",MessageBoxButton.YesNo,MessageBoxImage.Question) != MessageBoxResult.Yes) return;
        _exitRequested = true; Close();
    }
    private void Exit_Click(object sender,RoutedEventArgs e) => ExitAgent();
}
