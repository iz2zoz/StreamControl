using System.Threading;
using System.Security.Principal;
using System.Windows;

namespace StreamControl.Agent;

public partial class App : Application
{
    private Mutex? _mutex;
    private bool _owns;
    protected override void OnStartup(StartupEventArgs e)
    {
        string sid = WindowsIdentity.GetCurrent().User?.Value ?? Environment.UserName;
        _mutex = new Mutex(true, @"Local\StreamControl.Agent." + sid, out _owns);
        if (!_owns)
        {
            MessageBox.Show("StreamControl Agent è già aperto per questo utente.", "StreamControl",
                MessageBoxButton.OK, MessageBoxImage.Information);
            Shutdown();
            return;
        }
        base.OnStartup(e);
    }
    protected override void OnExit(ExitEventArgs e)
    {
        if (_owns) _mutex?.ReleaseMutex();
        _mutex?.Dispose();
        base.OnExit(e);
    }
}
