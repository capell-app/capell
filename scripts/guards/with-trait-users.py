#!/usr/bin/env python3
"""Print the given PHP files, then the files of the classes that use a trait one of them declares.

PHPStan reads a trait inside the classes that use it, and only when such a class is in the analysed paths too: given
the trait's file alone it finds nothing. A trait used through another trait counts, and the files in between are
printed as well, because PHPStan leaves out a trait whose own file is not analysed.

Usage: scripts/guards/with-trait-users.py <file>...   (from the repository root)
"""
from pathlib import Path
import re
import subprocess
import sys

NOT_CODE = re.compile(
    r"""/\*.*?\*/|//[^\n]*|\#(?!\[)[^\n]*|'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"|<<<\s*['"]?(\w+)['"]?\n.*?\n\s*\1\b""", re.S)
NAMESPACE = re.compile(r'\bnamespace\s+([\w\\]+)\s*;')
TRAIT = re.compile(r'^\s*trait\s+(\w+)', re.M)
# A group import, then any other `use`: an import outside the braces of a class, the use of a trait inside them.
USE_OR_BRACE = re.compile(r'\buse\s+([\w\\]+)\\\{([^}]*)\}|\buse\s+([\w\\,\s]+)(?=[;{])|[{}]')


def names(text):
    """(full name, name in this file) of each comma-separated entry."""
    for entry in filter(None, (part.strip() for part in text.split(','))):
        name, _, alias = re.sub(r'\s+', ' ', entry).partition(' as ')
        yield name.lstrip('\\'), alias or name.rpartition('\\')[2]


def read(path):
    """The traits a file declares and the traits its classes use, by full name."""
    code = NOT_CODE.sub(' ', Path(path).read_text(errors='replace'))
    found = NAMESPACE.search(code)
    prefix = found[1] + '\\' if found else ''
    imports, used, depth = {}, set(), 0
    for match in USE_OR_BRACE.finditer(code):
        if match[0] in '{}':
            depth += 1 if match[0] == '{' else -1
        elif match[1]:
            imports.update((alias, f"{match[1].lstrip(chr(92))}\\{name}") for name, alias in names(match[2]))
        elif depth == 0:
            imports.update((alias, name) for name, alias in names(match[3]))
        else:
            for name in filter(None, (part.strip() for part in match[3].split(','))):
                first, _, rest = name.partition('\\')
                if name.startswith('\\'):
                    used.add(name[1:])
                elif first in imports:
                    used.add(imports[first] + ('\\' + rest if rest else ''))
                else:
                    used.add(prefix + name)
    return {prefix + name for name in TRAIT.findall(code)}, used


def mentions(traits):
    """Tracked PHP files that contain the short name of one of the traits."""
    patterns = [part for trait in sorted(traits) for part in ('-e', trait.rpartition('\\')[2])]
    result = subprocess.run(['git', 'grep', '-lzwF', *patterns, '--', 'packages/*.php', 'tests/*.php'], capture_output=True)
    if result.returncode > 1:
        raise SystemExit('with-trait-users: ' + result.stderr.decode(errors='replace').strip())
    return [path for path in result.stdout.decode().split('\0') if path]


def with_trait_users(files):
    selected = dict.fromkeys(files)
    traits = set().union(*(read(path)[0] for path in files if path.endswith('.php')))
    seen = set(traits)
    while traits:
        following = set()
        for path in mentions(traits):
            declared, used = read(path)
            if used & traits:
                selected.setdefault(path)
                following |= declared
        traits = following - seen
        seen |= traits
    return list(selected)


if __name__ == '__main__':
    print('\n'.join(with_trait_users(sys.argv[1:])))
