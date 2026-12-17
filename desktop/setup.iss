[Setup]
AppId=PsychologicalService
AppName=Психологическая служба
AppVersion=1.0.0
DefaultDirName={localappdata}\Programs\PsychologicalService
DefaultGroupName=Психологическая служба
PrivilegesRequired=lowest
OutputDir=installer
OutputBaseFilename=PsychologicalService-Setup
SetupIconFile=app.ico
Compression=lzma2
SolidCompression=yes
[Files]
Source: "publish\*"; DestDir: "{app}"; Flags: recursesubdirs ignoreversion
[Icons]
Name: "{group}\Психологическая служба"; Filename: "{app}\PsychologicalService.exe"
Name: "{autodesktop}\Психологическая служба"; Filename: "{app}\PsychologicalService.exe"
[Run]
Filename: "{app}\PsychologicalService.exe"; Description: "Запустить программу"; Flags: nowait postinstall skipifsilent
