"""Publish only the two approved hair models and Anton's existing viewer."""
from pathlib import Path
from ftplib import FTP_TLS
import hashlib, ssl, os, urllib.request, time
root=Path('approved-hair')
paths=[
    (root/'anton-8k-hair-polished.glb','anton-8k-hair-polished.glb','anton-8k-hair-polished.glb?v=hair-20261224'),
    (root/'anton-hair-mobile.glb','anton-hair-mobile.glb','anton-hair-mobile.glb?v=hair-20261224'),
    (Path('psyspace/anton-smyslov-media/live-preview.js'),'anton-smyslov-media/live-preview.js','anton-smyslov-media/live-preview.js?v=anton-hair-20261224'),
    (Path('psyspace/anton-smyslov.html'),'anton-smyslov.html','anton-smyslov.html?check=hair-20261224'),
]
def digest(p):
    with p.open('rb') as f:return hashlib.file_digest(f,'sha256').hexdigest()
expected={target:digest(local) for local,target,uri in paths}
# Upload and verify all temporary files first; retain the old desktop and mobile GLB paths.
with FTP_TLS(context=ssl.create_default_context(), timeout=120) as ftp:
    ftp.connect(os.environ['REG_FTP_SERVER'].strip(),21)
    ftp.login(os.environ['REG_FTP_USERNAME'],os.environ['REG_FTP_PASSWORD'])
    ftp.prot_p()
    ftp.cwd('www/xn--b1addnjtebn.xn--p1ai/psyspace')
    for local,target,uri in paths:
        tmp=target+'.upload-hair-'+os.environ['GITHUB_RUN_ID']
        with local.open('rb') as f:ftp.storbinary('STOR '+tmp,f,blocksize=256*1024)
        h=hashlib.sha256()
        ftp.retrbinary('RETR '+tmp,h.update,blocksize=256*1024)
        assert h.hexdigest()==expected[target], 'FTPS transfer verification failed: '+target
        print('Staged and verified',target,expected[target],flush=True)
    for local,target,uri in paths:
        ftp.rename(target+'.upload-hair-'+os.environ['GITHUB_RUN_ID'],target)
        print('Published',target,flush=True)
for local,target,uri in paths:
    for attempt in range(3):
        try:
            url='https://psysbor1.ru/psyspace/'+uri
            req=urllib.request.Request(url,headers={'Cache-Control':'no-cache','Accept-Encoding':'identity','User-Agent':'PsySpace-Deployment-Check/1.0'})
            with urllib.request.urlopen(req,timeout=120) as r:
                assert r.status==200
                actual=hashlib.file_digest(r,'sha256').hexdigest()
            assert actual==expected[target], 'Public bytes differ: '+uri
            print('HTTPS verified',uri,actual,flush=True)
            break
        except Exception:
            if attempt==2:raise
            time.sleep(10)
