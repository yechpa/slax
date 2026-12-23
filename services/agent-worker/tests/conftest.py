import json
import shutil
import stat
from pathlib import Path

import pytest

from worker.config import Config, Environment

FAKE_SOURCE = Path(__file__).parent / "fake_claude.py"


@pytest.fixture
def make_cfg(tmp_path, monkeypatch):
    fake = tmp_path / "bin" / "claude"
    fake.parent.mkdir()
    shutil.copy(FAKE_SOURCE, fake)
    fake.chmod(fake.stat().st_mode | stat.S_IXUSR)
    record = tmp_path / "record.json"
    settings = fake.with_name("fake.json")
    settings.write_text(json.dumps({"mode": "ok", "record": str(record)}))
    monkeypatch.setenv("ANTHROPIC_API_KEY", "must-not-reach-claude")
    token = tmp_path / "oauth"
    token.write_text("oauth-token\n")

    def make(profile="general", names=("dev",)):
        return Config(
            profile=profile,
            environments=tuple(Environment(n, f"https://{n}.example", tmp_path / n) for n in names),
            claude_bin=str(fake),
            oauth_token_file=token,
            pause_file=tmp_path / "pause",
            home=tmp_path / "home",
        )

    make.record = record
    make.settings = settings
    return make


@pytest.fixture
def mode(make_cfg):
    def set_mode(value):
        make_cfg.settings.write_text(json.dumps({"mode": value, "record": str(make_cfg.record)}))

    return set_mode
