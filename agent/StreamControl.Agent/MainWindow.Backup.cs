using System;
using System.Windows;
using Microsoft.Win32;

namespace StreamControl.Agent;
public partial class MainWindow
{
    private void ExportAgentBackup_Click(object sender,RoutedEventArgs e)
    {
        var pass=BackupPassBox.Password;var confirm=BackupConfirmBox.Password;
        BackupPassBox.Clear();BackupConfirmBox.Clear();
        if(!AgentConfigBackup.ValidPassphrase(pass)||pass!=confirm){BackupStatusText.Text="Inserisci e conferma una passphrase di almeno 16 byte.";return;}
        try{
            // Read only persisted settings, never the association store.
            var prefs=PreferencesStore.Load();var obs=ObsSettingsStore.Load();
            var data=new AgentBackupData(1,obs.Executable,obs.Port,obs.Password,prefs.StartHidden,prefs.CloseToTray);
            var dialog=new SaveFileDialog{Filter="Backup StreamControl Agent (*.scagent)|*.scagent",FileName="StreamControl-Agent-"+DateTime.Now.ToString("yyyyMMdd-HHmmss")+".scagent",DefaultExt=".scagent",AddExtension=true,OverwritePrompt=true};
            if(dialog.ShowDialog(this)!=true)return;
            AgentConfigBackup.SaveFile(dialog.FileName,AgentConfigBackup.Encrypt(data,pass));
            BackupStatusText.Text="Backup locale cifrato salvato. Conserva separatamente la passphrase.";
        }catch{BackupStatusText.Text="Backup non creato: verifica configurazione e permessi del file.";}
    }
    private bool AgentBackupDraftAllowed()=>!_closed&&_credentials is null&&!_storeError&&!_busy&&!_obsBusy&&!_scheduleActionBusy&&!_updateBusy;
    private void ImportAgentBackup_Click(object sender,RoutedEventArgs e)
    {
        var pass=BackupPassBox.Password;BackupPassBox.Clear();BackupConfirmBox.Clear();
        if(!AgentBackupDraftAllowed()){BackupStatusText.Text="Importa solo su un agent non associato e senza operazioni in corso.";return;}
        if(!AgentConfigBackup.ValidPassphrase(pass)){BackupStatusText.Text="Inserisci la passphrase del backup.";return;}
        try{
            var dialog=new OpenFileDialog{Filter="Backup StreamControl Agent (*.scagent)|*.scagent",Multiselect=false,CheckFileExists=true};
            if(dialog.ShowDialog(this)!=true)return;
            var data=AgentConfigBackup.Decrypt(AgentConfigBackup.ReadFile(dialog.FileName),pass);
            if(!AgentBackupDraftAllowed()){BackupStatusText.Text="Stato agent cambiato: importazione annullata.";return;}
            if(MessageBox.Show(this,"Caricare le impostazioni nei campi di Setup, senza salvarle? Verifica il percorso OBS, la porta e la password. Riabilita i consensi remoti solo volontariamente. Non vengono importate associazioni o chiavi di aggiornamento.",
                "Ripristino impostazioni",MessageBoxButton.YesNo,MessageBoxImage.Question)!=MessageBoxResult.Yes)return;
            if(!AgentBackupDraftAllowed())return;
            // Draft ONLY. No file write, startup registry change, execution or new consent.
            ObsPathBox.Text=data.ObsPath;ObsPortBox.Text=data.ObsPort.ToString();ObsPasswordBox.Password=data.ObsPassword;
            ObsRemoteBox.IsChecked=false;ObsSelectionRemoteBox.IsChecked=false;ObsSwitchRemoteBox.IsChecked=false;ObsSourceRemoteBox.IsChecked=false;
            ObsAudioRemoteBox.IsChecked=false;ObsRecordRemoteBox.IsChecked=false;ObsOverrideRemoteBox.IsChecked=false;MultiviewBox.IsChecked=false;
            StartHiddenBox.IsChecked=data.StartHidden;CloseToTrayBox.IsChecked=data.CloseToTray;
            BackupStatusText.Text="Bozza importata. Verifica e salva separatamente Impostazioni applicazione e Configurazione OBS. L'avvio automatico e la rete restano invariati.";
            ObsSettingsText.Text="Bozza da backup: controlla il percorso OBS e salva per applicare.";
            SettingsStatus.Text="Bozza da backup: salva dopo la verifica.";
            ObsExpander.IsExpanded=true;
        }catch{BackupStatusText.Text="Backup non leggibile: passphrase errata, file alterato o formato non valido. Nessuna impostazione salvata.";}
    }
}
