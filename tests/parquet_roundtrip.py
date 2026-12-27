"""Run with Python, PyArrow and PHP CLI (pdo_sqlite + plugin dependencies)."""
from decimal import Decimal
from pathlib import Path
import subprocess
import tempfile

import pyarrow.parquet as pq


with tempfile.TemporaryDirectory() as tmp:
    script = Path(__file__).with_name("parquet.php")
    result = subprocess.run(
        ["php", "-d", f"sys_temp_dir={tmp}", "-d", "display_errors=stderr", str(script)],
        capture_output=True, text=True,
    )
    if result.returncode or result.stderr:
        raise RuntimeError(result.stderr or result.stdout)
    folder = Path(result.stdout.strip())
    assert list(Path(tmp).iterdir()) == [folder], "Leaked temporary files"
    sample = pq.read_table(folder / "sample.parquet").to_pylist()
    assert sample[0] == {
        "id": "18446744073709551615", "flag": 2,
        "amount": "0.1234567890123456789", "price": Decimal("-12345.67"),
        "payload": b"\x00\xffA", "bits": "101", "raw": b"\x00\xff", "enabled": True,
    }
    assert all(value is None for value in sample[1].values())
    assert sample[2]["payload"] == sample[2]["raw"] == b""
    assert sample[2]["flag"] == -1 and sample[2]["enabled"] is False
    for name, column in [("empty", "flag"), ("query", "test_column")]:
        empty = pq.read_table(folder / f"{name}.parquet")
        assert empty.num_rows == 0 and empty.column_names == [column]
    many = pq.read_table(folder / "many.parquet")
    assert many.column("flag").to_pylist() == list(range(1, 10002))
    print("Parquet round-trip, empty schemas, ZIP and failure cases passed.")
