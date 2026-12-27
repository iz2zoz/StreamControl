using System.Windows.Threading;

namespace StreamControl.Agent;
public partial class MainWindow
{
    private readonly DispatcherTimer _multiviewTimer=new(){Interval=TimeSpan.FromSeconds(4)};
    private bool _multiviewActive,_multiviewBusy;
    private void InitializeMultiview()
    {
        _multiviewTimer.Tick+=async (_,_)=>await SendMultiviewAsync();
        _multiviewTimer.Start();
    }
    private async Task SendMultiviewAsync()
    {
        if(_closed||_blocked||!_multiviewActive||_multiviewBusy||_obsBusy||!_obsSettings.MultiviewEnabled||_credentials is null)return;
        var credentials=_credentials;var settings=_obsSettings;
        _multiviewBusy=true;
        try{
            var frame=await ObsController.CaptureAsync(settings,_stop.Token);
            if(_closed||_blocked||_obsBusy||!_multiviewActive||!ReferenceEquals(credentials,_credentials)||!ReferenceEquals(settings,_obsSettings))return;
            var reply=await _api.MultiviewAsync(credentials,frame,_stop.Token);
            if(ReferenceEquals(credentials,_credentials)&&!reply.Active)_multiviewActive=false;
        }catch{_multiviewActive=false;}
        finally{_multiviewBusy=false;}
    }
}
