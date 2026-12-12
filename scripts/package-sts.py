"""Build only the PHP runtime and separate installation resources."""
from pathlib import Path
from zipfile import ZipFile, ZIP_DEFLATED
import subprocess

root = Path(__file__).resolve().parents[1]
paths = subprocess.check_output(['git','ls-files'],cwd=root,text=True).splitlines()
with ZipFile(root/'sedco-sts-php.zip','w',ZIP_DEFLATED) as out:
    for name in paths:
        p = Path(name)
        if ((len(p.parts)==1 and p.suffix in {'.css','.js','.php'})
            or (p.parent==Path('includes') and p.suffix=='.php')
            or name in {'assets/sedco-logo.png','uploads/applications/.htaccess','uploads/profiles/.gitkeep'}):
            out.write(root/name,'public/'+name)
    for name in ['SQL.sql','MIGRATE_P0_WORKFLOW_V2.sql','MIGRATE_P0_WORKFLOW_V2_ROLLBACK.sql','INSTALL.md']:
        out.write(root/name,'setup/'+name)
with ZipFile(root/'sedco-sts-php.zip') as archive:
    assert archive.testzip() is None
    for name in ['index.php','includes/auth.php','uploads/applications/.htaccess','attachment.php','login.php']:
        assert 'public/'+name in archive.namelist()
    print(len(archive.namelist()), 'files packaged')
