Add-Type -AssemblyName System.Drawing
$b=New-Object System.Drawing.Bitmap 256,256
$g=[System.Drawing.Graphics]::FromImage($b)
$g.SmoothingMode='AntiAlias'
$g.Clear([System.Drawing.Color]::FromArgb(7,59,52))
$p=New-Object System.Drawing.Pen ([System.Drawing.Color]::FromArgb(221,190,126)),8
$g.DrawEllipse($p,16,16,224,224)
$f=New-Object System.Drawing.Font 'Georgia',130
$brush=New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(242,213,155))
$fmt=New-Object System.Drawing.StringFormat
$fmt.Alignment='Center';$fmt.LineAlignment='Center'
$g.DrawString([string][char]0x03A8,$f,$brush,[System.Drawing.RectangleF]::new(0,0,256,256),$fmt)
$m=New-Object System.IO.MemoryStream
$b.Save($m,[System.Drawing.Imaging.ImageFormat]::Png)
$bytes=$m.ToArray()
$w=New-Object System.IO.BinaryWriter ([System.IO.File]::Create("$PWD/app.ico"))
$w.Write([uint16]0);$w.Write([uint16]1);$w.Write([uint16]1)
$w.Write([byte]0);$w.Write([byte]0);$w.Write([byte]0);$w.Write([byte]0)
$w.Write([uint16]1);$w.Write([uint16]32);$w.Write([uint32]$bytes.Length);$w.Write([uint32]22);$w.Write($bytes);$w.Close()
$g.Dispose();$b.Dispose()
