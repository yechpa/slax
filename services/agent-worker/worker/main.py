"""The worker: claims Slax requests, runs Claude Code, posts the reply."""

import argparse
import logging
import time
from dataclasses import dataclass, field

from worker import claude, pause, prompt, slax
from worker.config import Config, load, read_secret

IDLE_SECONDS = 2.5
PAUSE_MINUTES = 15
AUTH_BACKOFF = 60
RATE_BACKOFF = 30
NETWORK_BACKOFF = 10
MAX_BODY = 4000  # Message::MAX_BODY in the backend

log = logging.getLogger("agent-worker")


@dataclass
class State:
    """What survives between two run_once calls: per-environment back-off and rotation."""

    backoff_until: dict[str, float] = field(default_factory=dict)
    next_index: int = 0


def clip(text: str) -> str:
    text = text.strip()
    return text if len(text) <= MAX_BODY else text[: MAX_BODY - 1] + "…"


def run_once(
    cfg: Config, clients: dict[str, slax.Client], state: State | None = None, now=time.monotonic
) -> bool:
    """Claim and answer one request from the first environment that has one."""
    state = state or State()
    if pause.active(cfg.pause_file):
        return False

    names = [env.name for env in cfg.environments]
    start = state.next_index % len(names)
    state.next_index = start + 1
    for name in names[start:] + names[:start]:
        if state.backoff_until.get(name, 0) > now():
            continue
        try:
            request = clients[name].claim()
            if request is None:
                continue
            _handle(cfg, clients[name], name, request)
            return True
        except slax.AuthError:
            log.error("env=%s token refused (wrong token or agent banned); backing off 60 s", name)
            state.backoff_until[name] = now() + AUTH_BACKOFF
        except slax.RateLimited:
            log.warning("env=%s rate limited; backing off 30 s", name)
            state.backoff_until[name] = now() + RATE_BACKOFF
        except slax.NetworkError as error:
            log.warning("env=%s network trouble (%s); backing off 10 s", name, error)
            state.backoff_until[name] = now() + NETWORK_BACKOFF
        except Exception as error:  # one environment's trouble must not stop the other
            log.error("env=%s unexpected %s; backing off 10 s", name, type(error).__name__)
            state.backoff_until[name] = now() + NETWORK_BACKOFF
    return False


def _handle(cfg: Config, client: slax.Client, env: str, request: dict) -> None:
    request_id = request["id"]
    log.info("env=%s request=%s claimed kind=%s", env, request_id, request.get("kind"))

    failure = None
    text = ""
    try:
        system, user = prompt.build(request, cfg.profile, str(cfg.home / "claude-home"))
        text = clip(claude.run(cfg.profile, bool(request.get("memory_allowed")), system, user, cfg))
    except claude.Timeout:
        failure = "timeout"
    except claude.UsageLimit:
        failure = "usage_limit"
        pause.start(cfg.pause_file, PAUSE_MINUTES)
    except claude.BadOutput:
        failure = "bad_output"
    except Exception as error:  # a failed request must never kill the worker
        log.error("env=%s request=%s unexpected %s", env, request_id, type(error).__name__)
        failure = "error"

    try:
        if failure:
            client.fail(request_id, failure)
            log.info("env=%s request=%s failed code=%s", env, request_id, failure)
        else:
            client.reply(request_id, text)
            log.info("env=%s request=%s replied", env, request_id)
    except slax.Gone:
        log.warning("env=%s request=%s no longer ours; dropped", env, request_id)


def loop(cfg: Config, clients: dict[str, slax.Client], sleep=time.sleep) -> None:
    state = State()
    while True:
        try:
            handled = run_once(cfg, clients, state)
        except Exception as error:  # keep the worker alive whatever happens
            log.error("unexpected %s", type(error).__name__)
            handled = False
        if not handled:
            sleep(IDLE_SECONDS)


def main(argv: list[str] | None = None) -> None:
    parser = argparse.ArgumentParser(prog="worker.main")
    parser.add_argument("--config", required=True)
    args = parser.parse_args(argv)

    logging.basicConfig(level=logging.INFO, format="%(levelname)s %(name)s %(message)s")
    cfg = load(args.config)
    clients = {
        env.name: slax.Client(env.base_url, read_secret(env.token_file)) for env in cfg.environments
    }
    log.info("profile=%s environments=%s", cfg.profile, ",".join(clients))
    loop(cfg, clients)


if __name__ == "__main__":
    main()
