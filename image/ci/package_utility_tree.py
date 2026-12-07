#!/usr/bin/env python3
"""Rehearse release packaging on the read-only monthly build, using its local Buildroot output."""
import argparse
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parent))
from update_release import prepare_utility


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    for argument in ('boot', 'legal', 'directory'):
        parser.add_argument('--'+argument, required=True, type=Path)
    for argument in ('version', 'kernel'):
        parser.add_argument('--'+argument, required=True)
    args = parser.parse_args()
    prepare_utility(args.directory, args.boot, args.legal, args.version, args.kernel)
