"""Verify package hashes and use the extracted CLI without Composer."""
import hashlib, json, os, subprocess, tempfile
from pathlib import Path
from zipfile import ZipFile
from package_candidate import build, FILES

with tempfile.TemporaryDirectory() as folder:
    root = Path(folder)
    a,b = root/"a.zip",root/"b.zip"
    digest=build(a)
    assert build(b)==digest and a.read_bytes()==b.read_bytes()
    clean=root/"clean"
    with ZipFile(a) as archive:
        assert archive.testzip() is None
        manifest=json.loads(archive.read("MANIFEST.json"))
        assert set(archive.namelist())==set(FILES)|{"MANIFEST.json"}
        assert set(manifest["sha256"])==set(FILES)
        for name,checksum in manifest["sha256"].items():
            assert hashlib.sha256(archive.read(name)).hexdigest()==checksum
        archive.extractall(clean)
    def cli(script,*args):
        return subprocess.check_output([os.environ.get("PHP","php"),script,*map(str,args)],cwd=clean,timeout=15)
    source=root/"catalog.json"
    backup=root/"backup.json"
    cli("main.php","adicionar",source,"test-1","Objeto ficticio","objetos","2026-12-24")
    before=source.read_bytes()
    cli("main.php","backup",source,backup)
    assert backup.read_bytes()==source.read_bytes()==before
    cli("main.php","devolver",source,"test-1","2026-12-24")
    assert json.loads(cli("main.php","pendentes",backup))[0]["id"]=="test-1"
    assert len(json.loads(cli("main.php","todos",source)))==1
    assert json.loads(cli("main.php","todos",source))[0]["status"]=="devolvido"
    assert backup.read_bytes()==before
    print(f"Candidato 2x: {a.stat().st_size} bytes SHA256 {digest}")
