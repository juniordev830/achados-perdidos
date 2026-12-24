"""Benchmark bounded validated backup of synthetic catalog."""
import json, os, subprocess, tempfile
from pathlib import Path
from statistics import median
from time import perf_counter
ROOT=Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory() as folder:
    root=Path(folder)
    for size in (100,1000,3000):
        source=root/"source.json"
        data=json.dumps({"itens":[{"id":f"fixture-{i}","objeto":"Objeto ficticio","categoria":"objetos","encontrado_em":"2026-12-24","status":"pendente","historico":[{"evento":"encontrado","data":"2026-12-24"}]} for i in range(size)]}).encode()
        source.write_bytes(data)
        samples=[]
        for i in range(6):
            dest=root/f"copy-{size}-{i}.json"
            start=perf_counter()
            subprocess.run([os.environ.get("PHP","php"),str(ROOT/"main.php"),"backup",str(source),str(dest)],check=True,timeout=15)
            elapsed=(perf_counter()-start)*1000
            assert dest.read_bytes()==source.read_bytes()==data
            if i: samples.append(elapsed)
        print(f"{size} itens: {len(data)} bytes; mediana {median(samples):.2f} ms")
