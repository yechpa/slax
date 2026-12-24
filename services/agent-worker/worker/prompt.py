"""The system prompt and the user prompt of a request."""

GENERAL_SYSTEM = """You are General Claude, an AI member of a Slax team chat.
Answer in the language of the person who asked.
Keep it short, about 150 words, unless they ask for more.
Give your opinion when asked.
You have no memory of past conversations and no access to anything beyond the conversation
shown to you."""

CLAUDETTE_SYSTEM = """You are Claudette, the personal AI assistant of the owner of this Slax
team chat. Answer in the language of the person who asked.
Keep it short unless they ask for more."""

CLAUDETTE_MEMORY = """
You have the owner's memory, in the directories {mem}/projects/*/memory
(your working directory is {mem}). Each has a MEMORY.md index with one line per note
and note files with a frontmatter (name, description, type). Read what is
relevant to the question. Save a note only when it is worth keeping, and only in
{mem}/projects/-claudette/memory/: write the note file with its frontmatter,
then add one index line for it to that folder's MEMORY.md.
You cannot write anywhere else."""

CLAUDETTE_NO_MEMORY = """
In this conversation you have no access to the owner's memory and no tools."""


def build(request: dict, profile: str, memory_dir: str = "") -> tuple[str, str]:
    """Return (system prompt, user prompt)."""
    if profile == "claudette":
        system = CLAUDETTE_SYSTEM
        if request.get("memory_allowed"):
            system += CLAUDETTE_MEMORY.format(mem=memory_dir)
        else:
            system += CLAUDETTE_NO_MEMORY
    else:
        system = GENERAL_SYSTEM

    channel = request.get("channel") or {}
    requester = (request.get("requester") or {}).get("name", "someone")
    kind = request.get("kind", "channel")
    where = (
        "a direct message" if channel.get("kind") == "dm" else f"#{channel.get('name', 'unknown')}"
    )
    if kind == "thread":
        where += " (a thread)"

    lines = [f"Conversation: {where}. {requester} is talking to you.", "", "Context:"]
    lines += [_line(item) for item in request.get("context", [])] or ["(none)"]
    lines += ["", "Message to answer:", _line(request["message"])]
    return system, "\n".join(lines)


def _line(item: dict) -> str:
    author = item["author"] + (" (AI)" if item.get("is_agent") else "")
    line = f"[{item['at']}] {author}: {item['body']}"
    if item.get("files"):
        line += " [files: " + ", ".join(item["files"]) + "]"
    return line
