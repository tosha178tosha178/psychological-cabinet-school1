using System.Windows;
using System.Windows.Controls;
using System.Windows.Media;
using System.Windows.Input;
using System.Windows.Shell;
using Microsoft.Web.WebView2.Wpf;
using Microsoft.Web.WebView2.Core;
using System.Diagnostics;
using System.IO;
using System.Runtime.InteropServices;
using System.Windows.Interop;
class Program {
 [STAThread] static void Main(){var app=new Application();app.Run(new MainWindow());}
}
class MainWindow:Window {
 readonly WebView2 web=new();
 readonly TextBlock status=new(){Text="Подключение…",Foreground=Brushes.LightGray,VerticalAlignment=VerticalAlignment.Center,Margin=new Thickness(12,0,12,0)};
 const string Home="https://psysbor1.ru/psyspace/present-one.html";
 static Brush B(string s)=>(Brush)new BrushConverter().ConvertFromString(s)!;
 public MainWindow(){
 Title="Психологическая служба";Width=1280;Height=850;MinWidth=720;MinHeight=480;WindowStartupLocation=WindowStartupLocation.CenterScreen;WindowStyle=WindowStyle.None;Background=B("#073B34");
 WindowChrome.SetWindowChrome(this,new WindowChrome{CaptionHeight=0,ResizeBorderThickness=new Thickness(6),GlassFrameThickness=new Thickness(0),CornerRadius=new CornerRadius(0)});
 SourceInitialized+=(_,_)=>((HwndSource)PresentationSource.FromVisual(this)!).AddHook(WindowMessage);
 var border=new Border{BorderBrush=B("#C6A66B"),BorderThickness=new Thickness(1),Background=B("#073B34")};Content=border;
 var root=new DockPanel();border.Child=root;
 var bar=new DockPanel{Height=48,Background=new LinearGradientBrush((Color)ColorConverter.ConvertFromString("#123F37"),(Color)ColorConverter.ConvertFromString("#052B29"),0)};
 DockPanel.SetDock(bar,Dock.Top);root.Children.Add(bar);
 var buttons=new StackPanel{Orientation=Orientation.Horizontal};DockPanel.SetDock(buttons,Dock.Right);bar.Children.Add(buttons);
 void Add(string label,string tip,Action action){var b=new Button{Content=label,ToolTip=tip,Width=46,Height=46,FontSize=17,Foreground=Brushes.White,Background=Brushes.Transparent,BorderThickness=new Thickness(0)};b.Click+=(_,_)=>action();buttons.Children.Add(b);}
 Add("↻","Обновить",()=>web.Reload());Add("−","Свернуть",()=>WindowState=WindowState.Minimized);Add("□","Развернуть / восстановить",Toggle);Add("×","Закрыть",Close);
 DockPanel.SetDock(status,Dock.Right);bar.Children.Add(status);
 var brand=new StackPanel{Orientation=Orientation.Horizontal,VerticalAlignment=VerticalAlignment.Center,Margin=new Thickness(15,0,0,0)};
 var logo=new Border{Width=34,Height=34,CornerRadius=new CornerRadius(9),BorderBrush=B("#E6C98C"),BorderThickness=new Thickness(1),Background=B("#15584A"),Child=new TextBlock{Text="Ψ",FontFamily=new FontFamily("Georgia"),FontSize=25,Foreground=B("#F2D59B"),HorizontalAlignment=HorizontalAlignment.Center,VerticalAlignment=VerticalAlignment.Center}};
 brand.Children.Add(logo);brand.Children.Add(new TextBlock{Text=Title,FontSize=17,FontWeight=FontWeights.SemiBold,Foreground=Brushes.White,VerticalAlignment=VerticalAlignment.Center,Margin=new Thickness(12,0,0,0)});bar.Children.Add(brand);
 brand.MouseLeftButtonDown+=(_,e)=>{if(e.ClickCount==2)Toggle();else if(WindowState==WindowState.Normal)DragMove();};
 root.Children.Add(web);Loaded+=async(_,_)=>{try{
 var folder=Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),"PsychologicalService","WebView");
 var env=await CoreWebView2Environment.CreateAsync(null,folder);await web.EnsureCoreWebView2Async(env);
 web.CoreWebView2.Settings.AreDevToolsEnabled=false;
 web.CoreWebView2.NavigationStarting+=(_,e)=>{if(!Trusted(e.Uri)){e.Cancel=true;External(e.Uri);}else status.Text="Загрузка…";};
 web.CoreWebView2.NavigationCompleted+=(_,e)=>status.Text=e.IsSuccess?"● Онлайн":"Нет соединения";
 web.CoreWebView2.NewWindowRequested+=(_,e)=>{e.Handled=true;if(Trusted(e.Uri))web.CoreWebView2.Navigate(e.Uri);else External(e.Uri);};
 web.CoreWebView2.Navigate(Home);
 }catch(Exception ex){status.Text="Ошибка запуска";MessageBox.Show("Не удалось запустить WebView2. Проверьте наличие Microsoft Edge WebView2 Runtime.\n"+ex.Message,Title);}};
 }
 [StructLayout(LayoutKind.Sequential)] struct POINT { public int X,Y; }
 [StructLayout(LayoutKind.Sequential)] struct RECT { public int Left,Top,Right,Bottom; }
 [StructLayout(LayoutKind.Sequential)] struct MINMAXINFO { public POINT Reserved,MaxSize,MaxPosition,MinTrackSize,MaxTrackSize; }
 [StructLayout(LayoutKind.Sequential)] struct MONITORINFO { public int Size; public RECT Monitor,Work; public int Flags; }
 [DllImport("user32.dll")] static extern IntPtr MonitorFromWindow(IntPtr hwnd,uint flags);
 [DllImport("user32.dll",CharSet=CharSet.Auto)] [return:MarshalAs(UnmanagedType.Bool)] static extern bool GetMonitorInfo(IntPtr monitor,ref MONITORINFO info);
 IntPtr WindowMessage(IntPtr hwnd,int msg,IntPtr wp,IntPtr lp,ref bool handled){
 if(msg==0x0024){
 var mi=new MONITORINFO{Size=Marshal.SizeOf<MONITORINFO>()};
 if(GetMonitorInfo(MonitorFromWindow(hwnd,2),ref mi)){
 var m=Marshal.PtrToStructure<MINMAXINFO>(lp);
 m.MaxPosition.X=mi.Work.Left-mi.Monitor.Left;
 m.MaxPosition.Y=mi.Work.Top-mi.Monitor.Top;
 m.MaxSize.X=mi.Work.Right-mi.Work.Left;
 m.MaxSize.Y=mi.Work.Bottom-mi.Work.Top;
 Marshal.StructureToPtr(m,lp,false);handled=true;
 }}
 return IntPtr.Zero;
 }
 static bool Trusted(string url)=>Uri.TryCreate(url,UriKind.Absolute,out var u)&&u.Scheme=="https"&&u.Host=="psysbor1.ru";
 static void External(string url){if(Uri.TryCreate(url,UriKind.Absolute,out var u)&&(u.Scheme=="https"||u.Scheme=="http"))try{Process.Start(new ProcessStartInfo(url){UseShellExecute=true});}catch{}}
 void Toggle()=>WindowState=WindowState==WindowState.Maximized?WindowState.Normal:WindowState.Maximized;
}