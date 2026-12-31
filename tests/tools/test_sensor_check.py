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
            image.write_bytes(bytes(range(256)) * 8192)
            with image.open('ab') as stream:
                stream.truncate(64 * 1024 * 1024)
            original = hashlib.sha256(image.read_bytes()).digest()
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
    assert(!strcmp(sample_ranges(fd, READ_MIB * MIB + 512), "failed"));
    assert(!strcmp(sample_ranges(fd, SAMPLE), "skipped"));
    assert(!strcmp(sample_ranges(fd, UINT64_MAX), "skipped"));
    uint64_t us = 0;
    assert(!strcmp(read_speed(fd, SAMPLE, &us), "skipped"));
    assert(us == 0);
    const char *result = read_speed(fd, READ_MIB * MIB, &us);
    if (!strcmp(result, "passed")) {
        assert(us > 0 && (fcntl(fd, F_GETFL) & O_DIRECT));
        assert((fcntl(fd, F_GETFL) & O_ACCMODE) == O_RDONLY);
    } else assert(!strcmp(result, "unavailable") && !us);
    close(fd);
    assert(ram_mib(31 * MIB) == 0 && ram_mib(32 * MIB) == 8);
    assert(ram_mib(256 * MIB) == 64 && ram_mib(UINT64_MAX) == 128);
    unsigned tested = 0;
    const char *ram = check_ram(&tested);
    assert(!strcmp(ram, "passed") || !strcmp(ram, "skipped"));
    assert(!strcmp(ram, "skipped") || (tested >= 8 && tested <= 128));
    return 0;
}
''')
            subprocess.run(["cc", "-Wall", "-Wextra", "-Werror", "-std=c11", "-O2",
                            "-I", str(SOURCE.parent), str(program), "-o", "test"], cwd=path, check=True)
            subprocess.run(["./test"], cwd=path, timeout=10, check=True)
            self.assertEqual(original, hashlib.sha256(image.read_bytes()).digest())
