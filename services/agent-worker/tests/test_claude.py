import json
from pathlib import Path

import pytest

from worker import claude


def argv_value(argv, flag):
    return argv[argv.index(flag) + 1]


def recorded(make_cfg):
    return json.loads(make_cfg.record.read_text())


def test_general_passes_no_tools_and_an_empty_config_dir(make_cfg, mode):
    mode("ok")
    cfg = make_cfg("general")
    assert claude.run("general", False, "SYSTEM", "PROMPT", cfg) == "fake reply\n"

    seen = recorded(make_cfg)
    argv = seen["argv"]
    assert argv[:4] == ["-p", "--output-format", "json", "--model"]
    assert argv_value(argv, "--model") == "haiku"
    assert argv_value(argv, "--tools") == ""
    assert argv_value(argv, "--max-turns") == "1"
    assert argv_value(argv, "--setting-sources") == ""
    assert argv_value(argv, "--system-prompt") == "SYSTEM"
    assert "--no-session-persistence" in argv and "--strict-mcp-config" in argv
    assert "--permission-mode" not in argv and "--settings" not in argv
    assert seen["stdin"] == "PROMPT"
    assert seen["env"]["CLAUDE_CONFIG_DIR"] != seen["cwd"]
    assert not seen["env"]["CLAUDE_CONFIG_DIR"].startswith(str(cfg.home))  # fresh temp dir
    assert not Path(seen["env"]["CLAUDE_CONFIG_DIR"]).exists()  # removed after the run
    assert seen["env"]["CLAUDE_CODE_OAUTH_TOKEN"] == "oauth-token"
    assert seen["env"]["has_api_key"] is False
    assert not seen["cwd"].startswith(str(cfg.home))  # a throwaway directory


def test_claudette_without_memory_is_sterile(make_cfg, mode):
    mode("ok")
    cfg = make_cfg("claudette")
    claude.run("claudette", False, "S", "P", cfg)

    seen = recorded(make_cfg)
    assert argv_value(seen["argv"], "--model") == "opus"
    assert argv_value(seen["argv"], "--tools") == ""
    assert argv_value(seen["argv"], "--max-turns") == "1"
    assert not seen["env"]["CLAUDE_CONFIG_DIR"].startswith(str(cfg.home))
    assert seen["env"]["has_api_key"] is False


def test_claudette_with_memory_may_write_only_her_folder(make_cfg, mode):
    mode("ok")
    cfg = make_cfg("claudette")
    claude.run("claudette", True, "S", "P", cfg)

    seen = recorded(make_cfg)
    argv = seen["argv"]
    mem = str(cfg.home / "claude-home")
    assert argv[argv.index("--tools") + 1 : argv.index("--tools") + 6] == [
        "Read",
        "Glob",
        "Grep",
        "Write",
        "Edit",
    ]
    assert argv_value(argv, "--permission-mode") == "dontAsk"
    assert argv_value(argv, "--max-turns") == "8"
    assert argv_value(argv, "--model") == "opus"
    assert json.loads(argv_value(argv, "--settings")) == {
        "permissions": {
            "allow": [
                f"Read(/{mem}/CLAUDE.md)",
                f"Read(/{mem}/projects/*/memory/**)",
                f"Edit(/{mem}/projects/-claudette/memory/**)",
            ],
            "deny": ["Bash", "WebFetch", "WebSearch"],
        }
    }
    # Neither the config directory nor the working directory is the memory folder: files in
    # the working directory are readable without a rule, so only the allow rules open memory.
    assert not seen["env"]["CLAUDE_CONFIG_DIR"].startswith(mem)
    assert not seen["cwd"].startswith(mem)
    assert seen["cwd"] != seen["env"]["CLAUDE_CONFIG_DIR"]
    assert not Path(seen["cwd"]).exists()  # removed after the run
    assert seen["env"]["has_api_key"] is False


def test_general_never_gets_memory_even_if_allowed(make_cfg, mode):
    mode("ok")
    claude.run("general", True, "S", "P", make_cfg("general"))
    assert argv_value(recorded(make_cfg)["argv"], "--tools") == ""


def test_timeout_raises_timeout(make_cfg, mode, monkeypatch):
    mode("timeout")
    monkeypatch.setitem(claude.TIMEOUTS, "general", 1)
    with pytest.raises(claude.Timeout):
        claude.run("general", False, "S", "P", make_cfg("general"))


def test_usage_limit_raises_usage_limit(make_cfg, mode):
    mode("usage_limit")
    with pytest.raises(claude.UsageLimit):
        claude.run("general", False, "S", "P", make_cfg("general"))


def test_other_errors_are_generic(make_cfg, mode):
    mode("error")
    with pytest.raises(claude.ClaudeError):
        claude.run("general", False, "S", "P", make_cfg("general"))


def test_empty_result_fails_the_request(make_cfg, mode):
    mode("empty")
    with pytest.raises(claude.BadOutput):
        claude.run("general", False, "S", "P", make_cfg("general"))


def test_garbage_output_raises_bad_output(make_cfg, mode):
    mode("garbage")
    with pytest.raises(claude.BadOutput):
        claude.run("general", False, "S", "P", make_cfg("general"))


def test_missing_binary_is_a_generic_error(make_cfg):
    cfg = make_cfg("general")
    cfg = type(cfg)(**{**cfg.__dict__, "claude_bin": "/nonexistent/claude"})
    with pytest.raises(claude.ClaudeError):
        claude.run("general", False, "S", "P", cfg)


def test_child_env_is_an_allowlist_and_disables_auto_memory(make_cfg, mode, monkeypatch):
    mode("ok")
    monkeypatch.setenv("SECRET_X", "leak")
    monkeypatch.setenv("TZ", "Asia/Jerusalem")
    for profile, memory in (("general", False), ("claudette", True)):
        claude.run(profile, memory, "S", "P", make_cfg(profile))
        env = recorded(make_cfg)["env"]
        assert "SECRET_X" not in env["all_keys"]
        assert set(env["all_keys"]) <= {
            "PATH",
            "HOME",
            "LANG",
            "LC_ALL",
            "TZ",
            "TMPDIR",
            "CLAUDE_CODE_OAUTH_TOKEN",
            "CLAUDE_CONFIG_DIR",
            "CLAUDE_CODE_DISABLE_AUTO_MEMORY",
        }
        assert env["CLAUDE_CODE_DISABLE_AUTO_MEMORY"] == "1"
        assert env["TZ"] == "Asia/Jerusalem"
