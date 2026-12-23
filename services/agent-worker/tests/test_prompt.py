from worker import prompt


def request(memory_allowed=False):
    return {
        "id": 7,
        "kind": "channel",
        "channel": {"id": 1, "name": "general", "kind": "channel"},
        "requester": {"id": 2, "name": "Dana"},
        "memory_allowed": memory_allowed,
        "context": [
            {"author": "Dana", "is_agent": False, "at": "10:00", "body": "hello", "files": []},
            {"author": "General Claude", "is_agent": True, "at": "10:01", "body": "hi"},
        ],
        "message": {"author": "Dana", "at": "10:02", "body": "what now?", "files": ["a.png"]},
    }


def test_context_lines_mark_agents_with_ai():
    _, user = prompt.build(request(), "general")
    assert "[10:00] Dana: hello" in user
    assert "[10:01] General Claude (AI): hi" in user
    assert user.rstrip().endswith("[10:02] Dana: what now? [files: a.png]")


def test_memory_section_only_when_memory_allowed():
    with_memory, _ = prompt.build(request(memory_allowed=True), "claudette")
    without, _ = prompt.build(request(memory_allowed=False), "claudette")
    general, _ = prompt.build(request(memory_allowed=True), "general")
    assert "projects/-claudette/memory/" in with_memory
    assert "MEMORY.md" in with_memory
    assert "projects/-claudette" not in without
    assert "projects/-claudette" not in general
    assert "General Claude" in general and "Claudette" in with_memory
