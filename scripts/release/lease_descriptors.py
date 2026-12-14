"""The worktree-lease token descriptors this process holds, for subprocess pass_fds.

A lease is held while any process keeps a descriptor of its token file with a shared flock
(scripts/lib/detach-lease-holder.py). Python's subprocess closes every inherited descriptor by
default (close_fds=True), so a launcher that starts long-lived work passes these on:

    subprocess.Popen(command, pass_fds=lease_descriptors())

CAPELL_WORKTREE_LEASE_FDS lists <fd>:<device>:<inode> entries (worktree-lease-runner.sh and
heavy-slot.sh write it); only descriptors still open on that very file are returned, so a stale
entry never passes an unrelated descriptor.
"""

from __future__ import annotations

import os


def lease_descriptors(environment: dict[str, str] | None = None) -> tuple[int, ...]:
    active = os.environ if environment is None else environment
    # The release lifecycle lease must survive the same supervisor boundaries.
    value = ','.join(active.get(name, '') for name in
                     ('CAPELL_WORKTREE_LEASE_FDS', 'CAPELL_RELEASE_LIFECYCLE_FD'))
    found: list[int] = []
    for entry in value.split(','):
        parts = entry.split(':')
        if len(parts) != 3 or not all(part.isdigit() for part in parts):
            continue
        descriptor, device, inode = (int(part) for part in parts)
        try:
            details = os.fstat(descriptor)
        except OSError:
            continue
        if (details.st_dev, details.st_ino) == (device, inode) and descriptor not in found:
            found.append(descriptor)
    return tuple(found)
