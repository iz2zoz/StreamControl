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
