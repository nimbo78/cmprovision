"""Public station origin shared by HDMI and both FPMS first-login screens."""
from pathlib import Path
import re


def setup_url(path=Path('/etc/cmprovision/management-origin')):
    try:
        with path.open(encoding='ascii') as stream:
            origin = stream.read(513).rstrip('\n')
        if len(origin) <= 512 and re.fullmatch(r'https://[a-z0-9.-]+(?::[0-9]{1,5})?', origin):
            return origin+'/setup'
    except (OSError, UnicodeError):
        pass
    return None
