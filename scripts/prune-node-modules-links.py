#!/usr/bin/env python3
"""Drop node_modules links in a worktree that loop or leave it.

init-worktree.sh clones node_modules from the primary checkout, so a broken link
there is copied into every new worktree. A self-referencing link such as
node_modules/acorn/acorn -> acorn makes the pre-commit hook refuse every commit,
and a link that leaves the worktree points at another checkout's files. The only
links allowed to leave are those into the sibling packages that
node_modules/@capell-app links to (re-pointed by repoint-linked-siblings.sh), and
links that resolve through them, such as node_modules/.bin shims.

Usage: prune-node-modules-links.py <worktree root>. Prints each link it drops and
never fails provisioning.
"""

import errno
import os
import sys


def sanctioned_targets(node_modules):
    scope = os.path.join(node_modules, '@capell-app')
    targets = []
    if os.path.isdir(scope):
        for name in os.listdir(scope):
            path = os.path.join(scope, name)
            if os.path.islink(path) and os.path.exists(path):
                targets.append(os.path.realpath(path))
    return targets


def inside(path, directory):
    return path == directory or path.startswith(directory + os.sep)


def main(root):
    root = os.path.realpath(root)
    node_modules = os.path.join(root, 'node_modules')
    if not os.path.isdir(node_modules) or os.path.islink(node_modules):
        return 0
    allowed = sanctioned_targets(node_modules)
    dropped = []
    for directory, subdirectories, files in os.walk(node_modules):
        for name in subdirectories + files:
            path = os.path.join(directory, name)
            if not os.path.islink(path):
                continue
            try:
                os.stat(path)
            except OSError as error:
                if error.errno == errno.ELOOP:
                    dropped.append((path, 'loops back on itself'))
                # A dangling link is npm's business (repoint-linked-siblings.sh reports @capell-app ones).
                continue
            target = os.path.realpath(path)
            if inside(target, root) or any(inside(target, sibling) for sibling in allowed):
                continue
            dropped.append((path, 'points outside this worktree at ' + target))
    for path, reason in dropped:
        os.unlink(path)
        print('Dropped node_modules link ' + os.path.relpath(path, root) + ': it ' + reason + '. Run npm ci here if a package needs it.')
    return 0


if __name__ == '__main__':
    main(sys.argv[1] if len(sys.argv) > 1 else os.getcwd())
