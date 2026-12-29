using System.Diagnostics;
using System.Runtime.InteropServices;
using System.Text;
using System.Windows;
using System.Windows.Controls;

namespace StreamControl.Agent;
public partial class MainWindow
{
    private void AgentTabs_SelectionChanged(object sender,SelectionChangedEventArgs e)
    {
        if(_loaded&&!_closed&&ReferenceEquals(e.Source,AgentTabs)&&ReferenceEquals(AgentTabs.SelectedItem,DiagnosticsTab))
            RefreshDiagnosticReport();
    }
    private void RefreshDiagnostics_Click(object sender,RoutedEventArgs e)=>RefreshDiagnosticReport();
    private void CopyDiagnostics_Click(object sender,RoutedEventArgs e)
    {
        RefreshDiagnosticReport();
        try{Clipboard.SetText(DiagnosticReportBox.Text);DiagnosticStatusText.Text="Rapporto copiato negli appunti.";}
        catch{DiagnosticStatusText.Text="Appunti non disponibili. Seleziona il testo e copialo manualmente.";}
    }
    private void RefreshDiagnosticReport()
    {
        if(!_loaded||_closed)return;
        // Only fixed labels, numeric values and local booleans. Do not copy
        // text boxes, exception messages, raw OBS/server replies, names, credentials or paths.
        string YesNo(bool value)=>value?"Sì":"No";
        string At(DateTimeOffset? value)=>value is null?"Mai":value.Value.ToLocalTime().ToString("dd/MM/yyyy HH:mm:ss zzz");
        string Epoch(long value)=>value>0&&value<=253402300799?At(DateTimeOffset.FromUnixTimeSeconds(value)):"Non disponibile";
        try{
            var b=new StringBuilder();
            void Line(string label,string value)=>b.Append(label).Append(": ").AppendLine(value);
            Line("StreamControl Agent",AgentApi.Version+" Alpha");
            Line("Rapporto",At(DateTimeOffset.Now));
            Line("Windows",Environment.OSVersion.Version.ToString()+" · "+RuntimeInformation.OSArchitecture);
            Line("Architettura agent",RuntimeInformation.ProcessArchitecture.ToString());
            b.AppendLine().AppendLine("CONNESSIONE");
            Line("Associazione",_storeError?"Credenziale illeggibile":_blocked?"Non autorizzata":_credentials is null?"Assente":"Presente");
            Line("Ultimo contatto centrale",At(_lastCentralContactUtc));
            Line("Errori consecutivi",_failures.ToString());
            b.AppendLine().AppendLine("OBS");
            Line("Configurazione valida",YesNo(_obsSettings.IsConfigured));
            Line("Stato osservato",UpdateDiagnosticLabels.Obs(_obsSnapshot.State));
            Line("Età osservazione",_obsObserved==0?"Non disponibile":Math.Max(0,(long)Stopwatch.GetElapsedTime(_obsObserved).TotalSeconds)+" s");
            Line("Registrazione rilevata",YesNo(_obsSnapshot.Recording));
            Line("Controllo remoto consentito",YesNo(_obsSettings.RemoteEnabled));
            b.AppendLine().AppendLine("PALINSESTO");
            Line("Cache SQLite",_scheduleFault?"Errore":_scheduleStore is null?"Non disponibile":"Disponibile");
            Line("Automazione abilitata",YesNo(_schedule.Enabled));
            Line("Orologio allineato",YesNo(_scheduleClockOk));
            Line("Revisione",_schedule.Revision.ToString());
            Line("Ultima sincronizzazione",Epoch(_schedule.LastSync));
            Line("Validità offline",Epoch(_schedule.LeaseUntil));
            Line("Eventi in cache",_schedule.Plan.Length.ToString());
            Line("Eventi in attesa",_schedule.Waiting.Length.ToString());
            Line("Override attivo",YesNo(_schedule.Override is not null));
            Line("Regia riservata",YesNo(ScheduleReserved));
            b.AppendLine().AppendLine("AGGIORNAMENTI");
            Line("Modalità",UpdateDiagnosticLabels.Mode(_updatePrefs.Mode));
            Line("Chiave pubblica configurata",YesNo(_updatePrefs.PublicKey.Length>0));
            Line("Installazione Inno verificata",YesNo(UpdateInstallation.TryResolve(Environment.ProcessPath,out _,out _)));
            Line("Finestra locale",$"{_updatePrefs.StartHour:00}:00–{_updatePrefs.EndHour:00}:00");
            Line("Ultimo contatto aggiornamenti",At(_lastUpdateContactUtc));
            Line("Ultima release verificata",_verifiedReleaseVersion is {} version&&UpdateProtocol.ValidVersion(version)?version:"Non disponibile");
            // UpdateGate is the exact read-only readiness gate; its detail strings are fixed locally.
            var gate=UpdateGate();
            Line("Condizioni locali",gate.Detail);
            Line("Ultima verifica centrale",_lastServerUpdateReason??"Non comunicata");
            DiagnosticReportBox.Text=b.ToString();DiagnosticStatusText.Text="Rapporto aggiornato.";
        }catch{
            DiagnosticReportBox.Text="Diagnostica locale non disponibile. Riprova.";
            DiagnosticStatusText.Text="Impossibile acquisire lo stato.";
        }
    }
}
