"""Client of the Slax agent API."""

import json
import urllib.error
import urllib.request

TIMEOUT_SECONDS = 10
USER_AGENT = "slax-agent-worker/1"


class AuthError(Exception):
    """401 or 403: the token is wrong or the agent is banned."""


class RateLimited(Exception):
    """429."""


class NetworkError(Exception):
    """The server could not be reached, or answered 5xx or something unexpected."""


class Gone(Exception):
    """404 or 409: the request is finished for this worker. Never retry, never fail it."""


class Client:
    def __init__(self, base_url: str, token: str):
        self.base_url = base_url.rstrip("/")
        self._token = token

    def claim(self) -> dict | None:
        status, body = self._post("/api/v1/agent/requests/claim")
        if status == 204:
            return None
        if status == 200:
            try:
                data = json.loads(body)
            except ValueError as error:
                raise NetworkError("claim answered 200 with invalid JSON") from error
            if not isinstance(data, dict) or not isinstance(data.get("id"), int):
                raise NetworkError("claim answered 200 with a malformed request")
            return data
        error = self._error(status)
        # 404 and 409 only mean "finished" for a reply or a fail, never for a claim.
        raise NetworkError(f"HTTP {status}") if isinstance(error, Gone) else error

    def reply(self, request_id: int, body: str) -> None:
        status, _ = self._post(f"/api/v1/agent/requests/{request_id}/reply", {"body": body})
        if status != 201:
            raise self._error(status)

    def fail(self, request_id: int, code: str) -> None:
        status, _ = self._post(f"/api/v1/agent/requests/{request_id}/fail", {"code": code})
        if status != 204:
            raise self._error(status)

    @staticmethod
    def _error(status: int) -> Exception:
        if status in (401, 403):
            return AuthError(f"HTTP {status}")
        if status == 429:
            return RateLimited("HTTP 429")
        if status in (404, 409):
            return Gone(f"HTTP {status}")
        return NetworkError(f"HTTP {status}")

    def _post(self, path: str, payload: dict | None = None) -> tuple[int, bytes]:
        data = json.dumps(payload).encode() if payload is not None else b""
        request = urllib.request.Request(
            self.base_url + path,
            data=data,
            method="POST",
            headers={
                "Authorization": f"Bearer {self._token}",
                "User-Agent": USER_AGENT,
                "Accept": "application/json",
                "Content-Type": "application/json",
            },
        )
        try:
            with urllib.request.urlopen(request, timeout=TIMEOUT_SECONDS) as response:
                return response.status, response.read()
        except urllib.error.HTTPError as error:
            return error.code, b""
        except (urllib.error.URLError, OSError) as error:
            raise NetworkError(type(error).__name__) from error
