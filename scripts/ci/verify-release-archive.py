#!/usr/bin/env python3
"""Compare a GitHub source distribution with the checked-out Git archive."""

import sys
from hashlib import sha256
from pathlib import PurePosixPath
from zipfile import ZipFile


def inventory(filename):
    entries = {}
    with ZipFile(filename) as archive:
        for entry in archive.infolist():
            if entry.is_dir():
                continue
            _, separator, path = entry.filename.partition("/")
            if not separator or not path or PurePosixPath(path).is_absolute() or ".." in PurePosixPath(path).parts:
                raise ValueError(f"Invalid archive entry in {filename}: {entry.filename}")
            if path in entries:
                raise ValueError(f"Duplicate archive entry in {filename}: {path}")
            entries[path] = (entry.external_attr >> 16, sha256(archive.read(entry)).hexdigest())
    return entries


reference = inventory(sys.argv[1])
candidate = inventory(sys.argv[2])
if not reference or reference != candidate:
    sys.exit("The candidate distribution does not match the checked-out Git archive.")
