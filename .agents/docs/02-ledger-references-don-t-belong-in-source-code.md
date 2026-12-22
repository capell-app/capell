## Ledger References Don't Belong In Source Code

Do not put internal ledger task IDs (`CAP-XXXX`) in code comments, docblocks,
or class/file names. A ticket reference explains nothing to a future reader
without ledger access, and it rots the moment the ticket is archived or
renumbered — unlike the comment, which lives in the codebase indefinitely.
State the underlying reason directly (the bug, the constraint, the trap being
guarded against); that survives on its own. This repository is public, so ticket
IDs stay out of commit messages, PR titles and PR descriptions too. Link the
work to its ticket outside the repository's text, and describe the change in
plain words.

If removing a `CAP-XXXX:` prefix from an existing comment would leave nothing
of substance behind, the comment was doing no real work either — delete it
rather than just de-prefixing it.

`python3 -B scripts/check-ticket-references.py` checks every tracked file and path. It
runs before each commit and push and on every pull request.
