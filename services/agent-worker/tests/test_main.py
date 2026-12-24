import logging

from worker import claude, main, pause, slax


class FakeClient:
    def __init__(self, requests=(), claim_error=None):
        self.requests = list(requests)
        self.claim_error = claim_error
        self.claims = 0
        self.replies = []
        self.fails = []

    def claim(self):
        self.claims += 1
        if self.claim_error:
            raise self.claim_error
        return self.requests.pop(0) if self.requests else None

    def reply(self, request_id, body):
        self.replies.append((request_id, body))

    def fail(self, request_id, code):
        self.fails.append((request_id, code))


def request(request_id=1):
    return {
        "id": request_id,
        "kind": "dm",
        "channel": {"id": 1, "name": "dm", "kind": "dm"},
        "requester": {"id": 2, "name": "Dana"},
        "memory_allowed": False,
        "context": [],
        "message": {"author": "Dana", "at": "10:00", "body": "SECRET BODY", "files": []},
    }


def test_success_replies_with_the_result(make_cfg, mode):
    mode("ok")
    client = FakeClient([request(5)])
    assert main.run_once(make_cfg(), {"dev": client}) is True
    assert client.replies == [(5, "fake reply")]
    assert client.fails == []


def test_long_result_is_cut_with_an_ellipsis():
    clipped = main.clip("x" * 5000)
    assert len(clipped) == 4000 and clipped.endswith("…")


def test_timeout_fails_with_timeout(make_cfg, mode, monkeypatch):
    mode("timeout")
    monkeypatch.setitem(claude.TIMEOUTS, "general", 1)
    client = FakeClient([request(5)])
    assert main.run_once(make_cfg(), {"dev": client}) is True
    assert client.fails == [(5, "timeout")]
    assert client.replies == []


def test_usage_limit_fails_and_pauses(make_cfg, mode):
    mode("usage_limit")
    cfg = make_cfg()
    client = FakeClient([request(5)])
    assert main.run_once(cfg, {"dev": client}) is True
    assert client.fails == [(5, "usage_limit")]
    assert pause.active(cfg.pause_file)


def test_empty_result_fails_the_request(make_cfg, mode):
    mode("empty")
    client = FakeClient([request(5)])
    main.run_once(make_cfg(), {"dev": client})
    assert client.fails == [(5, "bad_output")]
    assert client.replies == []


def test_other_claude_errors_fail_with_error(make_cfg, mode):
    mode("error")
    client = FakeClient([request(5)])
    main.run_once(make_cfg(), {"dev": client})
    assert client.fails == [(5, "error")]


def test_paused_worker_does_not_claim(make_cfg, mode):
    mode("ok")
    cfg = make_cfg()
    pause.start(cfg.pause_file, 15)
    client = FakeClient([request()])
    assert main.run_once(cfg, {"dev": client}) is False
    assert client.claims == 0


def test_204_moves_on_to_the_next_environment(make_cfg, mode):
    mode("ok")
    cfg = make_cfg(names=("dev", "prod"))
    dev, prod = FakeClient(), FakeClient([request(9)])
    assert main.run_once(cfg, {"dev": dev, "prod": prod}) is True
    assert dev.claims == 1 and prod.replies == [(9, "fake reply")]


def test_nothing_anywhere_is_idle(make_cfg):
    cfg = make_cfg(names=("dev", "prod"))
    assert main.run_once(cfg, {"dev": FakeClient(), "prod": FakeClient()}) is False


def test_gone_reply_is_dropped_without_failing(make_cfg, mode):
    mode("ok")

    class Gone(FakeClient):
        def reply(self, request_id, body):
            raise slax.Gone("HTTP 409")

    client = Gone([request(5)])
    assert main.run_once(make_cfg(), {"dev": client}) is True
    assert client.fails == []


def test_auth_error_backs_off_that_environment_only(make_cfg, mode):
    mode("ok")
    cfg = make_cfg(names=("dev", "prod"))
    bad = FakeClient(claim_error=slax.AuthError("HTTP 401"))
    good = FakeClient([request(3), request(4)])
    state, clock = main.State(), [100.0]
    clients = {"dev": bad, "prod": good}

    assert main.run_once(cfg, clients, state, now=lambda: clock[0]) is True
    assert main.run_once(cfg, clients, state, now=lambda: clock[0]) is True
    assert bad.claims == 1  # backed off for 60 s after the first refusal
    assert [r[0] for r in good.replies] == [3, 4]

    clock[0] += 61
    good.requests = []
    main.run_once(cfg, clients, state, now=lambda: clock[0])
    assert bad.claims == 2


def test_rate_limit_and_network_backoff_durations(make_cfg):
    cfg = make_cfg()
    for error, seconds in ((slax.RateLimited("x"), 30), (slax.NetworkError("x"), 10)):
        state = main.State()
        main.run_once(cfg, {"dev": FakeClient(claim_error=error)}, state, now=lambda: 0.0)
        assert state.backoff_until["dev"] == seconds


def test_logs_never_contain_message_bodies(make_cfg, mode, caplog):
    mode("ok")
    caplog.set_level(logging.DEBUG)
    main.run_once(make_cfg(), {"dev": FakeClient([request(5)])})
    assert "SECRET BODY" not in caplog.text and "oauth-token" not in caplog.text


def test_a_404_on_claim_backs_off_that_environment_and_the_next_is_still_claimed(make_cfg, mode):
    mode("ok")
    cfg = make_cfg(names=("dev", "prod"))
    dev = FakeClient(claim_error=slax.Gone("HTTP 404"))
    prod = FakeClient([request(8)])
    state = main.State()
    assert main.run_once(cfg, {"dev": dev, "prod": prod}, state, now=lambda: 0.0) is True
    assert prod.replies == [(8, "fake reply")]
    assert state.backoff_until["dev"] == 10


def test_any_unexpected_error_backs_off_only_that_environment(make_cfg, mode):
    mode("ok")
    cfg = make_cfg(names=("dev", "prod"))
    dev = FakeClient(claim_error=KeyError("id"))
    prod = FakeClient([request(8)])
    state = main.State()
    assert main.run_once(cfg, {"dev": dev, "prod": prod}, state, now=lambda: 0.0) is True
    assert state.backoff_until["dev"] == 10


class StopLoop(Exception):
    pass


def test_loop_sleeps_2_5_seconds_when_every_environment_is_idle(make_cfg):
    sleeps = []

    def sleep(seconds):
        sleeps.append(seconds)
        if len(sleeps) == 2:
            raise StopLoop

    cfg = make_cfg(names=("dev", "prod"))
    try:
        main.loop(cfg, {"dev": FakeClient(), "prod": FakeClient()}, sleep=sleep)
    except StopLoop:
        pass
    assert sleeps == [2.5, 2.5]


class FlakyClient(FakeClient):
    """reply/fail raise the given error for the first N calls, then work."""

    def __init__(self, requests=(), reply_failures=0, fail_failures=0, error=None):
        super().__init__(requests)
        self.reply_failures, self.fail_failures = reply_failures, fail_failures
        self.error = error or slax.NetworkError("boom")
        self.reply_calls = 0
        self.fail_calls = 0

    def reply(self, request_id, body):
        self.reply_calls += 1
        if self.reply_calls <= self.reply_failures:
            raise self.error
        super().reply(request_id, body)

    def fail(self, request_id, code):
        self.fail_calls += 1
        if self.fail_calls <= self.fail_failures:
            raise self.error
        super().fail(request_id, code)


def test_reply_retried_after_network_errors_runs_claude_once(make_cfg, mode, monkeypatch):
    mode("ok")
    runs = []
    real_run = claude.run
    monkeypatch.setattr(claude, "run", lambda *args: runs.append(1) or real_run(*args))
    client = FlakyClient([request(5)], reply_failures=2)
    sleeps = []
    assert main.run_once(make_cfg(), {"dev": client}, sleep=sleeps.append) is True
    assert client.reply_calls == 3
    assert client.replies == [(5, "fake reply")]
    assert client.fails == []
    assert sleeps == [2, 5]
    assert len(runs) == 1


def test_rate_limited_reply_is_retried_too(make_cfg, mode):
    mode("ok")
    client = FlakyClient([request(5)], reply_failures=1, error=slax.RateLimited("429"))
    main.run_once(make_cfg(), {"dev": client}, sleep=lambda s: None)
    assert client.replies == [(5, "fake reply")]


def test_persistent_reply_failure_gives_up_after_4_attempts_then_fails_with_error(make_cfg, mode):
    mode("ok")
    client = FlakyClient([request(5)], reply_failures=99)
    sleeps = []
    assert main.run_once(make_cfg(), {"dev": client}, sleep=sleeps.append) is True
    assert client.reply_calls == 4
    assert sleeps == [2, 5, 15]
    assert client.fails == [(5, "error")]
    assert client.replies == []


def test_fail_is_retried_and_gives_up_quietly(make_cfg, mode, caplog):
    mode("empty")
    client = FlakyClient([request(5)], fail_failures=99)
    sleeps = []
    assert main.run_once(make_cfg(), {"dev": client}, sleep=sleeps.append) is True
    assert client.fail_calls == 4
    assert sleeps == [2, 5, 15]
    assert client.replies == []
    assert "SECRET BODY" not in caplog.text
