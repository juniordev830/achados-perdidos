"""Create a reproducible, internal CLI source candidate."""
from pathlib import Path
from zipfile import ZipFile, ZipInfo
import hashlib, json, os, stat, sys

ROOT = Path(__file__).resolve().parents[1]
FILES = (
    "README.md", "ARQUITETURA.md", "docs/CANDIDATO.md",
    "docs/ENGENHARIA_REVERSA.md", "docs/PRIMEIRO_INCREMENTO.md",
    "docs/SPEC-LISTAS-DO-CATALOGO.md", "main.php", "operations.php",
    "reports.php", "src/CatalogReports.php", "src/Operations.php", "src/ReturnReceipt.php",
    "tests/BackupTest.php", "tests/ConcurrentWritesTest.php", "tests/OperationsCliTest.php",
    "tests/OperationsTest.php", "tests/ReportsTest.php", "tests/return_receipt_test.php",
    "scripts/benchmark.py", "scripts/package_candidate.py", "scripts/test_candidate.py",
)

def build(destination):
    # Keep the allowlist explicit and fail closed if CLI source or tests are omitted.
    expected = {path.relative_to(ROOT).as_posix()
                for directory, pattern in (("src", "*.php"), ("tests", "*.php"), ("scripts", "*.py"))
                for path in (ROOT / directory).glob(pattern)}
    if not expected.issubset(FILES):
        raise ValueError("candidate misses CLI source or regression files")
    entries = {}
    for name in FILES:
        source = ROOT / name
        if not source.is_file() or source.resolve() != source:
            raise ValueError("candidate requires regular files")
        flags = os.O_RDONLY | getattr(os, "O_BINARY", 0)
        flags |= getattr(os, "O_NOFOLLOW", 0) | getattr(os, "O_NONBLOCK", 0)
        with os.fdopen(os.open(source, flags), "rb") as opened:
            info = os.fstat(opened.fileno())
            if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
                raise ValueError("candidate requires regular files with one hard link")
            entries[name] = opened.read()
    entries["MANIFEST.json"] = (json.dumps({
        "version": "0.1.2", "status": "internal-cli-source-candidate",
        "sha256": {name: hashlib.sha256(data).hexdigest() for name, data in entries.items()}
    }, sort_keys=True, indent=2) + "\n").encode()
    flags = os.O_RDWR | os.O_CREAT | os.O_EXCL | getattr(os, "O_BINARY", 0)
    # The ZIP is private from creation and cannot replace an existing path.
    with os.fdopen(os.open(destination, flags, 0o600), "w+b") as target:
        with ZipFile(target, "w") as archive:
            for name, data in sorted(entries.items()):
                info = ZipInfo(name, (1980,1,1,0,0,0))
                info.create_system = 3
                info.external_attr = 0o100644 << 16
                archive.writestr(info, data)
        target.seek(0)
        return hashlib.sha256(target.read()).hexdigest()

if __name__ == "__main__":
    print(build(Path(sys.argv[1])))
