"""Verify package hashes and use the extracted CLI without Composer."""
import hashlib, json, os, stat, subprocess, sys, tempfile
from pathlib import Path
from zipfile import ZipFile
from package_candidate import build, FILES
from unittest.mock import patch

with tempfile.TemporaryDirectory() as folder:
    root = Path(folder)
    a,b = root/"a.zip",root/"b.zip"
    previous_umask = os.umask(0o022) if os.name == "posix" else None
    try:
        digest=build(a)
        assert build(b)==digest and a.read_bytes()==b.read_bytes()
    finally:
        if previous_umask is not None:
            os.umask(previous_umask)
    if os.name == "posix":
        assert stat.S_IMODE(a.stat().st_mode)&0o077 == 0
        assert stat.S_IMODE(b.stat().st_mode)&0o077 == 0
        alias=root/"alias.zip"
        alias.symlink_to(a)
        try:
            build(alias)
        except FileExistsError:
            pass
        else:
            raise AssertionError("candidate overwrote a destination symlink")
        assert alias.is_symlink() and hashlib.sha256(a.read_bytes()).hexdigest()==digest
        # Test with a synthetic checkout and source: never read personal data.
        fake=root/"fake"
        fake.mkdir()
        original=root/"synthetic.txt"
        original.write_bytes(b"fictional data")
        linked=fake/"README.md"
        blocked=root/"blocked.zip"
        for create_link in (lambda: linked.symlink_to(original),
                            lambda: os.link(original, linked)):
            create_link()
            with patch("package_candidate.ROOT", fake), patch("package_candidate.FILES", ("README.md",)):
                try:
                    build(blocked)
                except ValueError:
                    pass
                else:
                    raise AssertionError("candidate accepted a linked source")
            assert not blocked.exists() and original.read_bytes()==b"fictional data"
            linked.unlink()
    try:
        build(a)
    except FileExistsError:
        pass
    else:
        raise AssertionError("candidate overwrote an existing output")
    assert hashlib.sha256(a.read_bytes()).hexdigest()==digest
    clean=root/"clean"
    with ZipFile(a) as archive:
        assert archive.testzip() is None
        manifest=json.loads(archive.read("MANIFEST.json"))
        assert set(archive.namelist())==set(FILES)|{"MANIFEST.json"}
        assert set(manifest["sha256"])==set(FILES)
        for name,checksum in manifest["sha256"].items():
            assert hashlib.sha256(archive.read(name)).hexdigest()==checksum
        archive.extractall(clean)
    rebuilt=root/"rebuilt.zip"
    subprocess.run([sys.executable,"scripts/package_candidate.py",str(rebuilt)],cwd=clean,check=True,timeout=15)
    assert rebuilt.read_bytes()==a.read_bytes()
    # Run every shipped CLI test without the original checkout or Composer.
    for test in sorted((clean/"tests").glob("*.php")):
        subprocess.run([os.environ.get("PHP","php"),str(test)],cwd=clean,check=True,timeout=45)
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
