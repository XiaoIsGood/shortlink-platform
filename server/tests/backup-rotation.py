"""真实 gzip 文件与轮换范围验证，不接触运行备份。"""
import gzip
import importlib.util
import tempfile
from pathlib import Path

source = Path(__file__).resolve().parents[1] / 'deploy/rotate-backups.py'
spec = importlib.util.spec_from_file_location('rotate_backups', source)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)

with tempfile.TemporaryDirectory() as temporary:
    root = Path(temporary)
    for number in range(1, 6):
        with gzip.open(root / ('daily-202611%02dT000000Z-100.sql.gz' % number), 'wb') as stream:
            stream.write(b'valid SQL backup\n')
    historical = root / '20261101T000000Z.sql.gz'
    checkpoint = root / 'checkpoint-20261101T000000Z-100.sql.gz'
    historical.write_bytes(b'historical restore point')
    checkpoint.write_bytes(b'manual restore point')
    assert module.rotate(root, 3) == 2
    assert len(list(root.glob('daily-*'))) == 3
    assert historical.exists() and checkpoint.exists()
    newest = root / 'daily-20261106T000000Z-100.sql.gz'
    newest.write_bytes(b'corrupt backup')
    try:
        module.rotate(root, 3)
    except (OSError, EOFError):
        pass
    else:
        raise AssertionError('腐坏新备份必须阻止轮换')
    assert len(list(root.glob('daily-*'))) == 4
print('日常备份轮换、历史保护和坏备份拒绝验证通过。')
