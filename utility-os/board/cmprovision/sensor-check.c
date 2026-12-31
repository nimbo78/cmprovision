/* Bounded samples for the diagnostic ramdisk. There is deliberately no path
 * argument, device write, network access, mount or persistent state here. */
#define _GNU_SOURCE
#define _FILE_OFFSET_BITS 64
#define _POSIX_C_SOURCE 200809L
#include <errno.h>
#include <fcntl.h>
#include <linux/fs.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/ioctl.h>
#include <sys/stat.h>
#include <sys/sysinfo.h>
#include <time.h>
#include <unistd.h>

enum { SAMPLE = 64 * 1024, MIB = 1024 * 1024, READ_MIB = 64 };

static unsigned ram_mib(uint64_t available_bytes)
{
    for (unsigned mib = 128; mib >= 8; mib /= 2)
        if (available_bytes >= 4u * mib * MIB) return mib;
    return 0;
}

/* The preceding SHA-256 pass can fill otherwise available RAM with clean
 * page cache. Do not drop caches or mistake that for memory pressure. */
static uint64_t available_memory(void)
{
    FILE *mem = fopen("/proc/meminfo", "r");
    if (mem) {
        char line[128];
        unsigned long long kb;
        while (fgets(line, sizeof line, mem)) {
            if (sscanf(line, "MemAvailable: %llu", &kb) == 1) {
                fclose(mem);
                return kb * 1024;
            }
        }
        fclose(mem);
    }
    struct sysinfo info;
    return sysinfo(&info) == 0 ? (uint64_t)info.freeram * info.mem_unit : 0;
}

static const char *check_ram(unsigned *tested)
{
    unsigned mib = ram_mib(available_memory());
    if (!mib) return "skipped";

    uint32_t *buffer = malloc(mib * MIB);
    if (!buffer) return "skipped";
    *tested = mib;
    const size_t count = mib * MIB / sizeof(*buffer);
    volatile uint32_t *words = buffer;
    const char *result = "passed";
    /* Two address-dependent patterns, then all zeroes and all ones. */
    const uint32_t patterns[] = {0xaaaaaaaau, 0x55555555u, 0, UINT32_MAX};
    for (unsigned pass = 0; pass < 4; ++pass) {
        uint32_t mask = pass < 2 ? UINT32_MAX : 0;
        for (size_t i = 0; i < count; ++i)
            words[i] = patterns[pass] ^ ((uint32_t)i & mask);
        for (size_t i = 0; i < count; ++i)
            if (words[i] != (patterns[pass] ^ ((uint32_t)i & mask))) {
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

/* Only time complete direct reads. The full audit may just have populated the
 * page cache. Never flush the device or fall back to a cached speed reading. */
static const char *read_speed(int fd, uint64_t bytes, uint64_t *elapsed_us)
{
    struct timespec start, end;
    if (bytes < READ_MIB * MIB) return "skipped";
    int flags = fcntl(fd, F_GETFL);
    if (flags < 0 || fcntl(fd, F_SETFL, flags | O_DIRECT)) return "unavailable";
    void *buffer;
    if (posix_memalign(&buffer, SAMPLE, MIB)) return "unavailable";
    const char *result = "unavailable";
    if (clock_gettime(CLOCK_MONOTONIC, &start)) goto done;
    for (off_t pos = 0; pos < READ_MIB * MIB; pos += MIB) {
        ssize_t n = pread(fd, buffer, MIB, pos);
        if (n != MIB) {
            if (n >= 0 || (errno != EINVAL && errno != EOPNOTSUPP)) result = "failed";
            goto done;
        }
    }
    if (clock_gettime(CLOCK_MONOTONIC, &end)) goto done;
    int64_t ns = (end.tv_sec - start.tv_sec) * 1000000000LL + end.tv_nsec - start.tv_nsec;
    if (ns >= 1000) {
        *elapsed_us = ns / 1000;
        result = "passed";
    }
done:
    free(buffer);
    return result;
}

static const char *check_emmc(const char **rate, uint64_t *us)
{
    int fd = open("/dev/mmcblk0", O_RDONLY | O_CLOEXEC | O_NOFOLLOW);
    if (fd < 0) return "unavailable";
    struct stat st;
    uint64_t bytes;
    const char *result = "unavailable";
    if (!fstat(fd, &st) && S_ISBLK(st.st_mode) && !ioctl(fd, BLKGETSIZE64, &bytes)) {
        result = sample_ranges(fd, bytes);
        if (!strcmp(result, "passed")) *rate = read_speed(fd, bytes, us);
    }
    close(fd);
    return result;
}

int main(int argc, char **argv)
{
    if (argc != 2) return 2;
    alarm(30);
    if (!strcmp(argv[1], "emmc")) {
        uint64_t us = 0;
        const char *rate = "skipped";
        const char *sample = check_emmc(&rate, &us);
        printf("%s %s %llu\n", sample, rate, (unsigned long long)us);
    } else if (!strcmp(argv[1], "ram")) {
        unsigned mib = 0;
        const char *result = check_ram(&mib);
        printf("%s %u\n", result, mib);
    } else return 2;
    return 0;
}
