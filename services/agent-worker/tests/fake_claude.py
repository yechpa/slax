#!/usr/bin/env python3
"""Stand-in for the claude CLI (the worker passes it a minimal environment, so it is configured
by a fake.json next to it): {"mode": ok | timeout | usage_limit | empty | error | garbage,
"record": file where argv, env and the stdin prompt are written as JSON}."""

import json
import os
import pathlib
import sys
import time

config = json.loads((pathlib.Path(__file__).with_name("fake.json")).read_text())
prompt = sys.stdin.read()
record = config.get("record")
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
                    "all_keys": sorted(os.environ),
                    "CLAUDE_CODE_DISABLE_AUTO_MEMORY": os.environ.get(
                        "CLAUDE_CODE_DISABLE_AUTO_MEMORY"
                    ),
                    "TZ": os.environ.get("TZ"),
                    "has_api_key": "ANTHROPIC_API_KEY" in os.environ,
                },
            },
            handle,
        )

mode = config.get("mode", "ok")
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
