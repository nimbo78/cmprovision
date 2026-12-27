/* Bounded samples for the diagnostic ramdisk. There is deliberately no path
 * argument, device write, network access, mount or persistent state here. */
#define _FILE_OFFSET_BITS 64
#define _POSIX_C_SOURCE 200809L
#include <fcntl.h>
#include <linux/fs.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/ioctl.h>
#include <sys/stat.h>
#include <sys/sysinfo.h>
#include <unistd.h>

enum { SAMPLE = 64 * 1024, RAM = 8 * 1024 * 1024 };

static const char *check_ram(void)
{
    struct sysinfo info;
    if (sysinfo(&info) != 0 ||
        (uint64_t)info.freeram * info.mem_unit < 4 * RAM)
        return "skipped";

    uint32_t *buffer = malloc(RAM);
    if (!buffer) return "skipped";
    volatile uint32_t *words = buffer;
    const char *result = "passed";
    /* Different values at each word expose aliases. Invert all bits on pass two. */
    for (unsigned pass = 0; pass < 2; ++pass) {
        uint32_t pattern = pass ? 0x55555555u : 0xaaaaaaaau;
        for (size_t i = 0; i < RAM / sizeof(*words); ++i)
            words[i] = pattern ^ (uint32_t)i;
        for (size_t i = 0; i < RAM / sizeof(*words); ++i)
            if (words[i] != (pattern ^ (uint32_t)i)) {
                result = "failed";
                goto done;
            }
    }
done:
    free(buffer);
    return result;
}

static const char *sample_ranges(int fd, uint64_t bytes)
{
    if (bytes < 3 * SAMPLE || bytes > INT64_MAX) return "skipped";
    unsigned char data[SAMPLE];
    const off_t offsets[] = {0, (off_t)((bytes - SAMPLE) / 2 / 512 * 512),
                             (off_t)(bytes - SAMPLE)};
    for (size_t i = 0; i < 3; ++i)
        if (pread(fd, data, sizeof data, offsets[i]) != SAMPLE)
            return "failed";
    return "passed";
}

static const char *check_emmc(void)
{
    int fd = open("/dev/mmcblk0", O_RDONLY | O_CLOEXEC | O_NOFOLLOW);
    if (fd < 0) return "unavailable";
    struct stat st;
    uint64_t bytes;
    const char *result = "unavailable";
    if (!fstat(fd, &st) && S_ISBLK(st.st_mode) && !ioctl(fd, BLKGETSIZE64, &bytes))
        result = sample_ranges(fd, bytes);
    close(fd);
    return result;
}

int main(int argc, char **argv)
{
    if (argc != 2) return 2;
    alarm(8);
    if (!strcmp(argv[1], "emmc")) puts(check_emmc());
    else if (!strcmp(argv[1], "ram")) puts(check_ram());
    else return 2;
    return 0;
}
