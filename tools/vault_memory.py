"""Check where transient switch credentials can be paged on this Linux host."""
import ctypes
from pathlib import Path
import re
import resource


def ram_only_swap(proc=Path("/proc"), sys=Path("/sys")):
    try:
        rows = (proc/"swaps").read_text().splitlines()
        if not rows or "Filename" not in rows[0]:
            return False
        for row in rows[1:]:
            dev = row.split()[0]
            if not re.fullmatch(r"/dev/zram[0-9]+", dev):
                return False
            backing = sys/"block"/Path(dev).name/"backing_dev"
            if not backing.parent.is_dir() or (backing.exists() and backing.read_text().strip() != "none"):
                return False
        return True
    except (OSError, IndexError):
        return False


def swap_disabled_for_process():
    root = Path("/sys/fs/cgroup")
    try:
        path, = [line[3:] for line in Path("/proc/self/cgroup").read_text().splitlines() if line.startswith("0::")]
        if ".." in Path(path).parts:
            return False
        current = root/path.lstrip("/")
        while current != root:
            limit = current/"memory.swap.max"
            if limit.exists() and limit.read_text().strip() == "0":
                return True
            current = current.parent
    except (OSError, ValueError):
        pass
    return False


def protect_process():
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
    libc = ctypes.CDLL(None)
    if libc.prctl(4, 0, 0, 0, 0) != 0:
        raise ValueError("Cannot exclude process memory from dumps.")
    # MCL_ONFAULT avoids touching every reserved page in thread stacks.
    if not ram_only_swap() and not swap_disabled_for_process() and libc.mlockall(1 | 2 | 4) != 0:
        raise ValueError("Device credentials require RAM-only swap or a service with swap disabled.")
