#!/usr/bin/env python3
"""仅轮换本项目 daily- 前缀的日常备份，不删除历史／手动恢复点。"""
import argparse
import gzip
import re
from pathlib import Path


def rotate(directory, keep):
    if not 1 <= keep <= 3650:
        raise ValueError('保留份数需为1至3650。')
    directory = Path(directory)
    if directory.is_symlink() or not directory.is_dir():
        raise ValueError('备份目录不可用。')
    candidates = sorted(
        path for path in directory.iterdir()
        if re.fullmatch(r'daily-\d{8}T\d{6}Z-\d+\.sql\.gz', path.name)
        and path.is_file() and not path.is_symlink()
    )
    if len(candidates) <= keep:
        return 0
    # 新备份通过完整CRC验证后才允许移除更旧的日常副本。
    with gzip.open(candidates[-1], 'rb') as stream:
        while stream.read(1024 * 1024):
            pass
    removed = 0
    for path in candidates[:-keep]:
        if path.is_symlink() or path.parent.resolve() != directory.resolve():
            raise ValueError('备份路径发生变化。')
        path.unlink()
        removed += 1
    return removed


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--directory', required=True)
    parser.add_argument('--keep', type=int, default=30)
    args = parser.parse_args()
    print('日常备份轮换完成，移除过期副本：' + str(rotate(args.directory, args.keep)))
