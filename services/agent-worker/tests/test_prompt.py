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
    with_memory, _ = prompt.build(request(memory_allowed=True), "claudette", "/h/claude-home")
    without, _ = prompt.build(request(memory_allowed=False), "claudette", "/h/claude-home")
    general, _ = prompt.build(request(memory_allowed=True), "general", "/h/claude-home")
    assert "projects/-claudette/memory/" in with_memory
    assert "MEMORY.md" in with_memory
    assert "projects/-claudette" not in without
    assert "projects/-claudette" not in general
    assert "General Claude" in general and "Claudette" in with_memory


def test_memory_prompt_names_the_real_absolute_path():
    system, _ = prompt.build(request(memory_allowed=True), "claudette", "/h/claude-home")
    assert "/h/claude-home/projects/*/memory" in system
    assert "/h/claude-home/projects/-claudette/memory/" in system
    assert "$CLAUDE_CONFIG_DIR" not in system


def test_general_prompt_asks_for_an_opinion_when_requested():
    assert "give your opinion when asked" in prompt.GENERAL_SYSTEM.lower()


def test_memory_prompt_lists_the_index_files_that_exist(tmp_path):
    # Glob and Grep cannot list the memory folders (only Read rules open them), so the
    # prompt names every index file to read.
    mem = tmp_path / "claude-home"
    (mem / "projects" / "-home-x-slax" / "memory").mkdir(parents=True)
    (mem / "projects" / "-home-x-slax" / "memory" / "MEMORY.md").write_text("- a")
    (mem / "projects" / "no-index" / "memory").mkdir(parents=True)
    (mem / "CLAUDE.md").write_text("rules")
    system, _ = prompt.build(request(memory_allowed=True), "claudette", str(mem))
    assert f"{mem}/projects/-home-x-slax/memory/MEMORY.md" in system
    assert f"{mem}/CLAUDE.md" in system
    assert "no-index" not in system


def test_memory_prompt_says_when_there_is_no_memory_yet(tmp_path):
    system, _ = prompt.build(request(memory_allowed=True), "claudette", str(tmp_path / "none"))
    assert "no memory index yet" in system.lower()
