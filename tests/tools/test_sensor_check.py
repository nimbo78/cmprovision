"""Use a disposable regular file, never a real block device."""
import hashlib
import pathlib
import shutil
import subprocess
import tempfile
import unittest


SOURCE = pathlib.Path(__file__).resolve().parents[2] / "utility-os/board/cmprovision/sensor-check.c"


@unittest.skipUnless(shutil.which("cc") and pathlib.Path("/usr/include/linux/fs.h").exists(), "Linux C compiler")
class SensorCheck(unittest.TestCase):
    def test_fixed_memory_and_emmc_samples_are_bounded_and_do_not_change_the_source(self):
        with tempfile.TemporaryDirectory() as work:
            path = pathlib.Path(work)
            image = path / "sample"
            data = bytes(range(256)) * 8192
            image.write_bytes(data)
            program = path / "test.c"
            program.write_text(r'''
#define main sensor_main
#include "sensor-check.c"
#undef main
#include <assert.h>
int main(void)
{
    int fd = open("sample", O_RDONLY);
    assert(fd >= 0);
    assert(!strcmp(sample_ranges(fd, 2 * 1024 * 1024), "passed"));
    assert(!strcmp(sample_ranges(fd, 2 * 1024 * 1024 + 512), "failed"));
    assert(!strcmp(sample_ranges(fd, SAMPLE), "skipped"));
    assert(!strcmp(sample_ranges(fd, UINT64_MAX), "skipped"));
    close(fd);
    const char *ram = check_ram();
    assert(!strcmp(ram, "passed") || !strcmp(ram, "skipped"));
    return 0;
}
''')
            subprocess.run(["cc", "-Wall", "-Wextra", "-Werror", "-std=c11", "-O2",
                            "-I", str(SOURCE.parent), str(program), "-o", "test"], cwd=path, check=True)
            subprocess.run(["./test"], cwd=path, timeout=10, check=True)
            self.assertEqual(hashlib.sha256(data).digest(), hashlib.sha256(image.read_bytes()).digest())
