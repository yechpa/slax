"""The usage-limit pause: a file holding the epoch second it ends, shared by both workers."""

import os
import time
from pathlib import Path


def active(path: Path, now: float | None = None) -> bool:
    try:
        until = float(Path(path).read_text(encoding="utf-8").strip())
    except (OSError, ValueError):
        return False
    return (time.time() if now is None else now) < until


def start(path: Path, minutes: float = 15, now: float | None = None) -> None:
    path = Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    until = (time.time() if now is None else now) + minutes * 60
    temporary = path.with_name(path.name + ".tmp")
    temporary.write_text(str(until), encoding="utf-8")
    os.replace(temporary, path)
