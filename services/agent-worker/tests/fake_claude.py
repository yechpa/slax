#!/usr/bin/env python3
"""Stand-in for the claude CLI. FAKE_MODE: ok | timeout | usage_limit | empty | garbage.
FAKE_RECORD: file where argv, relevant env and the stdin prompt are written as JSON."""

import json
import os
import sys
import time

prompt = sys.stdin.read()
record = os.environ.get("FAKE_RECORD")
if record:
    with open(record, "w") as handle:
        json.dump(
            {
                "argv": sys.argv[1:],
                "stdin": prompt,
                "cwd": os.getcwd(),
                "env": {
                    "CLAUDE_CONFIG_DIR": os.environ.get("CLAUDE_CONFIG_DIR"),
                    "CLAUDE_CODE_OAUTH_TOKEN": os.environ.get("CLAUDE_CODE_OAUTH_TOKEN"),
                    "has_api_key": "ANTHROPIC_API_KEY" in os.environ,
                },
            },
            handle,
        )

mode = os.environ.get("FAKE_MODE", "ok")
if mode == "ok":
    print(json.dumps({"type": "result", "is_error": False, "result": "fake reply\n"}))
elif mode == "timeout":
    time.sleep(30)
elif mode == "usage_limit":
    print(json.dumps({"type": "result", "is_error": True, "result": "Claude usage limit reached."}))
    sys.exit(1)
elif mode == "empty":
    print(json.dumps({"type": "result", "is_error": False, "result": "   "}))
elif mode == "error":
    print(json.dumps({"type": "result", "is_error": True, "result": "API Error: boom"}))
    sys.exit(1)
else:
    print("this is not json")
