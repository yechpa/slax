import io
import urllib.error

import pytest

from worker import slax


def client_answering(monkeypatch, status, body=b""):
    class Response(io.BytesIO):
        def __init__(self):
            super().__init__(body)
            self.status = status

        def __enter__(self):
            return self

        def __exit__(self, *args):
            return False

    def urlopen(request, timeout):
        if status >= 400:
            raise urllib.error.HTTPError(request.full_url, status, "x", {}, None)
        return Response()

    monkeypatch.setattr(slax.urllib.request, "urlopen", urlopen)
    return slax.Client("https://x.example", "t")


@pytest.mark.parametrize("status", [404, 409, 500])
def test_claim_errors_other_than_auth_and_rate_limit_are_network_errors(monkeypatch, status):
    with pytest.raises(slax.NetworkError):
        client_answering(monkeypatch, status).claim()


@pytest.mark.parametrize("body", [b"[]", b'{"id": "7"}', b"{}", b"nope"])
def test_malformed_claim_payload_is_a_network_error(monkeypatch, body):
    with pytest.raises(slax.NetworkError):
        client_answering(monkeypatch, 200, body).claim()


def test_reply_404_is_gone(monkeypatch):
    with pytest.raises(slax.Gone):
        client_answering(monkeypatch, 404).reply(1, "x")


def test_every_request_sends_the_generic_user_agent(monkeypatch):
    seen = []

    class Response(io.BytesIO):
        status = 204

        def __enter__(self):
            return self

        def __exit__(self, *args):
            return False

    def urlopen(request, timeout):
        seen.append(request.get_header("User-agent"))
        return Response()

    monkeypatch.setattr(slax.urllib.request, "urlopen", urlopen)
    client = slax.Client("https://x.example", "t")
    client.claim()
    assert seen == ["slax-agent-worker/1"]
