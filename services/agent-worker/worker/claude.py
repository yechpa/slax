"""Runs Claude Code (`claude -p`) on the owner's subscription for one request."""

import json
import os
import re
import signal
import subprocess
import tempfile
from pathlib import Path

from worker.config import Config, read_secret

MODELS = {"general": "haiku", "claudette": "opus"}
TIMEOUTS = {"general": 90, "claudette": 300}
MEMORY_PROJECT = "projects/-claudette/memory"
ENV_ALLOWLIST = ("PATH", "HOME", "LANG", "LC_ALL", "TZ", "TMPDIR")
USAGE_LIMIT = re.compile(r"usage limit|limit reached|rate limit", re.IGNORECASE)


class Timeout(Exception):
    pass


class UsageLimit(Exception):
    pass


class BadOutput(Exception):
    pass


class ClaudeError(Exception):
    """Claude Code failed for another reason."""


def memory_settings(mem: Path) -> dict:
    """The permissions of Claudette with memory: read all memory, write only her folder.

    Absolute paths take a `//` prefix in permission rules (a single `/` is relative to the
    working directory)."""
    root = f"/{mem}"
    return {
        "permissions": {
            # Read covers Glob and Grep; Edit covers Write.
            "allow": [
                f"Read({root}/CLAUDE.md)",
                f"Read({root}/projects/*/memory/**)",
                f"Edit({root}/{MEMORY_PROJECT}/**)",
            ],
            "deny": ["Bash", "WebFetch", "WebSearch"],
        }
    }


def run(profile: str, memory_allowed: bool, system: str, prompt: str, cfg: Config) -> str:
    """The reply text. Raises Timeout, UsageLimit, BadOutput or ClaudeError."""
    use_memory = profile == "claudette" and memory_allowed
    argv = [
        cfg.claude_bin,
        "-p",
        "--output-format",
        "json",
        "--model",
        MODELS[profile],
        "--no-session-persistence",
        "--strict-mcp-config",
        "--setting-sources",
        "",
        "--system-prompt",
        system,
    ]
    env = {k: os.environ[k] for k in ENV_ALLOWLIST if k in os.environ}
    env["CLAUDE_CODE_OAUTH_TOKEN"] = read_secret(cfg.oauth_token_file)
    env["CLAUDE_CODE_DISABLE_AUTO_MEMORY"] = "1"

    if use_memory:
        mem = cfg.home / "claude-home"
        (mem / MEMORY_PROJECT).mkdir(parents=True, exist_ok=True)
        argv += [
            "--tools",
            "Read",
            "Glob",
            "Grep",
            "Write",
            "Edit",
            "--permission-mode",
            "dontAsk",
            "--settings",
            json.dumps(memory_settings(mem)),
            "--max-turns",
            "8",
        ]
    else:
        argv += ["--tools", "", "--max-turns", "1"]
    # A fresh, empty config directory and working directory for every run. Never the memory
    # folder: Claude Code reads files under its working directory without a rule, which would
    # open everything synced there; memory is reached only through the allow rules above.
    with tempfile.TemporaryDirectory() as config, tempfile.TemporaryDirectory() as cwd:
        env["CLAUDE_CONFIG_DIR"] = config
        return _execute(argv, prompt, env, cwd, TIMEOUTS[profile])


def _execute(argv: list[str], prompt: str, env: dict, cwd: str, timeout: float) -> str:
    # The prompt goes through stdin: variadic flags such as --tools must not swallow it.
    try:
        process = subprocess.Popen(
            argv,
            stdin=subprocess.PIPE,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            env=env,
            cwd=cwd,
            text=True,
            start_new_session=True,
        )
    except OSError as error:
        raise ClaudeError(f"cannot start claude: {type(error).__name__}") from error
    try:
        stdout, stderr = process.communicate(prompt, timeout=timeout)
    except subprocess.TimeoutExpired as error:
        os.killpg(process.pid, signal.SIGKILL)
        process.communicate()
        raise Timeout from error
    return _parse(process.returncode, stdout, stderr)


def _parse(returncode: int, stdout: str, stderr: str) -> str:
    try:
        data = json.loads(stdout)
    except ValueError:
        data = None
    if not isinstance(data, dict):
        data = None

    result = data.get("result") if data else None
    text = result if isinstance(result, str) else ""

    if (data and data.get("is_error")) or returncode != 0:
        if USAGE_LIMIT.search(text) or USAGE_LIMIT.search(stderr):
            raise UsageLimit
        raise ClaudeError(f"claude failed (exit {returncode})")
    if data is None or not text.strip():
        raise BadOutput("no usable result")
    return text
