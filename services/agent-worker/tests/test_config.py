from pathlib import Path

from worker import config


def test_paths_and_claude_bin_expand_the_home_directory(tmp_path, monkeypatch):
    monkeypatch.setenv("HOME", str(tmp_path))
    path = tmp_path / "worker.toml"
    path.write_text(
        'profile = "general"\n'
        'claude_bin = "~/.local/bin/claude"\n'
        'oauth_token_file = "~/oauth"\n'
        'pause_file = "~/pause"\n'
        'home = "~/home"\n'
        '[[environments]]\nname = "dev"\nbase_url = "https://x.example/"\ntoken_file = "~/tok"\n'
    )
    cfg = config.load(path)
    assert cfg.claude_bin == str(tmp_path / ".local/bin/claude")
    assert cfg.oauth_token_file == tmp_path / "oauth"
    assert cfg.pause_file == tmp_path / "pause"
    assert cfg.home == tmp_path / "home"
    assert cfg.environments[0].token_file == tmp_path / "tok"


def test_a_bare_claude_command_stays_as_is(tmp_path):
    path = tmp_path / "worker.toml"
    path.write_text(
        'profile = "general"\noauth_token_file = "/o"\npause_file = "/p"\nhome = "/h"\n'
        '[[environments]]\nname = "dev"\nbase_url = "https://x.example"\ntoken_file = "/t"\n'
    )
    assert config.load(path).claude_bin == "claude"
