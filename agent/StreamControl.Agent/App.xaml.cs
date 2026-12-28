using System.Security.Principal;
using System.Windows;

namespace StreamControl.Agent;

public partial class App : Application
{
    private Mutex? _mutex;
    private EventWaitHandle? _showSignal;
    private RegisteredWaitHandle? _showWait;
    private bool _owns;
    protected override void OnStartup(StartupEventArgs e)
    {
        string sid = WindowsIdentity.GetCurrent().User?.Value ?? Environment.UserName;
        if(e.Args.Length==2&&e.Args[0]=="--update-probe"){
            int result=1;
            try{
                var id=e.Args[1];var folder=UpdateProtocol.JobFolder(id);
                var job=UpdateProtocol.Read<UpdateJob>(Path.Combine(folder,"job.json"),20000);
                var manifest=UpdateProtocol.Verify(job.Envelope,UpdateProtocol.LoadPreferences().PublicKey);
                if(job.Id!=id||manifest.Version!=AgentApi.Version||!UpdateInstallation.TryResolve(Environment.ProcessPath,out var installation,out _)||!installation!.MatchesJob(job)||typeof(App).Assembly.GetName().Version?.ToString(3)!=manifest.Version)throw new InvalidDataException();
                var credential=CredentialStore.Load()??throw new InvalidDataException();
                if(credential.AgentId!=job.AgentId)throw new InvalidDataException();
                _=PreferencesStore.Load();_=ObsSettingsStore.Load();
                using(var store=ScheduleStore.ForAgent(credential.Server,credential.AgentId))_=store.Load();
                // Construct WPF UI without loading the window or starting any timer.
                _=new MainWindow();
                File.WriteAllText(Path.Combine(folder,"probe.ok"),AgentApi.Version);result=0;
            }catch{}
            Shutdown(result);return;
        }
        if(Mutex.TryOpenExisting(@"Local\StreamControl.Update."+sid,out var updateMutex)){
            using(updateMutex){
                bool free=false;try{free=updateMutex.WaitOne(0);}catch(AbandonedMutexException){free=true;}
                if(!free){Shutdown();return;}updateMutex.ReleaseMutex();
            }
        }
        _showSignal = new EventWaitHandle(false,EventResetMode.AutoReset,@"Local\StreamControl.Agent.Show." + sid);
        _mutex = new Mutex(true, @"Local\StreamControl.Agent." + sid, out _owns);
        if (!_owns)
        {
            _showSignal.Set();
            Shutdown();
            return;
        }
        base.OnStartup(e);
        var window = new MainWindow(e.Args.Contains("--autostart",StringComparer.OrdinalIgnoreCase));
        MainWindow = window;
        SessionEnding += (_, _) => window.AllowShutdown();
        _showWait = ThreadPool.RegisterWaitForSingleObject(_showSignal, (_, _) =>
        {
            if (!Dispatcher.HasShutdownStarted) Dispatcher.BeginInvoke(new Action(window.ShowFromTray));
        }, null, Timeout.Infinite, false);
        window.Show();
    }
    protected override void OnExit(ExitEventArgs e)
    {
        _showWait?.Unregister(null);
        _showSignal?.Dispose();
        if (_owns) _mutex?.ReleaseMutex();
        _mutex?.Dispose();
        base.OnExit(e);
    }
}
