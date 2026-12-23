"""The worker's TOML configuration. Secrets stay in files the config points to."""

import tomllib
from dataclasses import dataclass
from pathlib import Path

PROFILES = ("general", "claudette")


@dataclass(frozen=True)
class Environment:
    name: str
    base_url: str
    token_file: Path


@dataclass(frozen=True)
class Config:
    profile: str
    environments: tuple[Environment, ...]
    claude_bin: str
    oauth_token_file: Path
    pause_file: Path
    home: Path


def read_secret(path: Path) -> str:
    """The content of a token file, without surrounding whitespace."""
    value = Path(path).read_text(encoding="utf-8").strip()
    if not value:
        raise ValueError(f"{path} is empty")
    return value


def _expand(command: str) -> str:
    """ "~/.local/bin/claude" works; a bare command name is left to PATH."""
    return str(Path(command).expanduser()) if command.startswith("~") else command


def load(path: str | Path) -> Config:
    with open(path, "rb") as handle:
        raw = tomllib.load(handle)

    profile = raw["profile"]
    if profile not in PROFILES:
        raise ValueError(f"profile must be one of {PROFILES}, not {profile!r}")

    environments = tuple(
        Environment(
            name=item["name"],
            base_url=item["base_url"].rstrip("/"),
            token_file=Path(item["token_file"]).expanduser(),
        )
        for item in raw.get("environments", [])
    )
    if not environments:
        raise ValueError("at least one [[environments]] entry is required")

    return Config(
        profile=profile,
        environments=environments,
        claude_bin=_expand(raw.get("claude_bin", "claude")),
        oauth_token_file=Path(raw["oauth_token_file"]).expanduser(),
        pause_file=Path(raw["pause_file"]).expanduser(),
        home=Path(raw["home"]).expanduser(),
    )
