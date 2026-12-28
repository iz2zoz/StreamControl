#ifndef PublishDir
  #define PublishDir "..\dist\agent"
#endif
[Setup]
AppId={{B1E4F048-D228-4355-B19C-728736367AC8}
AppName=StreamControl Agent
AppVersion=0.10.1
AppPublisher=IZ2ZOZ
DefaultDirName={localappdata}\Programs\StreamControl Agent
DefaultGroupName=StreamControl
PrivilegesRequired=lowest
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
OutputDir=..\dist\installer
OutputBaseFilename=StreamControl-Agent-0.10.1-win-x64-setup
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
SetupIconFile=..\agent\StreamControl.Agent\Assets\StreamControl.ico
UninstallDisplayIcon={app}\StreamControl.Agent.exe
[Languages]
Name: "italian"; MessagesFile: "compiler:Languages\Italian.isl"
Name: "english"; MessagesFile: "compiler:Default.isl"
[Tasks]
Name: "desktopicon"; Description: "Crea un collegamento sul desktop"; Flags: unchecked
[Files]
Source: "{#PublishDir}\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs
[Icons]
Name: "{group}\StreamControl Agent"; Filename: "{app}\StreamControl.Agent.exe"
Name: "{autodesktop}\StreamControl Agent"; Filename: "{app}\StreamControl.Agent.exe"; Tasks: desktopicon
[Run]
Filename: "{app}\StreamControl.Agent.exe"; Description: "Avvia StreamControl Agent"; Flags: nowait postinstall skipifsilent


[Code]
procedure CurUninstallStepChanged(CurUninstallStep: TUninstallStep);
var
  CurrentCommand, Expected: String;
begin
  if CurUninstallStep = usUninstall then
  begin
    Expected := '"' + ExpandConstant('{app}\StreamControl.Agent.exe') + '" --autostart';
    if RegQueryStringValue(HKCU, 'Software\Microsoft\Windows\CurrentVersion\Run', 'StreamControlAgent', CurrentCommand) then
      if Lowercase(CurrentCommand) = Lowercase(Expected) then
        RegDeleteValue(HKCU, 'Software\Microsoft\Windows\CurrentVersion\Run', 'StreamControlAgent');
  end;
end;
