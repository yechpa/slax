import stat
from pathlib import Path

import pytest

from worker.config import Config, Environment

FAKE = Path(__file__).parent / "fake_claude.py"


@pytest.fixture
def make_cfg(tmp_path, monkeypatch):
    FAKE.chmod(FAKE.stat().st_mode | stat.S_IXUSR)
    record = tmp_path / "record.json"
    monkeypatch.setenv("FAKE_RECORD", str(record))
    monkeypatch.setenv("ANTHROPIC_API_KEY", "must-not-reach-claude")
    token = tmp_path / "oauth"
    token.write_text("oauth-token\n")

    def make(profile="general", names=("dev",)):
        return Config(
            profile=profile,
            environments=tuple(Environment(n, f"https://{n}.example", tmp_path / n) for n in names),
            claude_bin=str(FAKE),
            oauth_token_file=token,
            pause_file=tmp_path / "pause",
            home=tmp_path / "home",
        )

    make.record = record
    return make


@pytest.fixture
def mode(monkeypatch):
    return lambda value: monkeypatch.setenv("FAKE_MODE", value)
