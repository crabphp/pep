// Linux x86-64 only. Supply exactly the interfaces used by this unix VFS build.
// Single-threaded. Negative kernel results become -1 and a positive errno.
#include <stddef.h>
#include <sys/syscall.h>
#include <unistd.h>

static int error;
int *__errno_location(void) { return &error; }
static long kernel(long n, long a, long b, long c, long d, long e, long f) {
    register long r10 asm("r10") = d;
    register long r8 asm("r8") = e;
    register long r9 asm("r9") = f;
    asm volatile("syscall" : "+a"(n) : "D"(a), "S"(b), "d"(c),
                 "r"(r10), "r"(r8), "r"(r9) : "rcx","r11","memory","cc");
    if ((unsigned long)n >= (unsigned long)-4095) {
        error = -n;
        return -1;
    }
    return n;
}

// x86-64 Linux uses the same layouts for the large-file variants. These
// entry points forward register arguments as-is. Linux takes int arguments
// from the low 32 bits, including the fd and cmd of fcntl.
#define FORWARD(name,number) \
    asm(".text\n.global " #name "\n" #name ":\n" \
        "mov %rcx,%r10\nmov $" STRING(number) ",%eax\nsyscall\n" \
        "cmp $-4095,%rax\njb 1f\nneg %eax\nmov %eax,error(%rip)\n" \
        "mov $-1,%rax\n1: ret\n");
#define STR(n) #n
#define STRING(n) STR(n)
FORWARD(access,SYS_access)
FORWARD(close,SYS_close)
FORWARD(fchmod,SYS_fchmod)
FORWARD(fchown,SYS_fchown)
FORWARD(fcntl64,SYS_fcntl)
FORWARD(fstat64,SYS_fstat)
FORWARD(fsync,SYS_fsync)
FORWARD(ftruncate64,SYS_ftruncate)
FORWARD(geteuid,SYS_geteuid)
FORWARD(getpid,SYS_getpid)
FORWARD(gettimeofday,SYS_gettimeofday)
FORWARD(lstat64,SYS_lstat)
FORWARD(mkdir,SYS_mkdir)
FORWARD(mmap64,SYS_mmap)
FORWARD(mremap,SYS_mremap)
FORWARD(munmap,SYS_munmap)
FORWARD(nanosleep,SYS_nanosleep)
FORWARD(open64,SYS_open)
FORWARD(pread64,SYS_pread64)
FORWARD(pwrite64,SYS_pwrite64)
FORWARD(read,SYS_read)
FORWARD(readlink,SYS_readlink)
FORWARD(rmdir,SYS_rmdir)
FORWARD(stat64,SYS_stat)
FORWARD(time,SYS_time)
FORWARD(unlink,SYS_unlink)
FORWARD(utimes,SYS_utimes)
FORWARD(write,SYS_write)

char *getcwd(char *p, size_t n) {
    return kernel(SYS_getcwd,(long)p,n,0,0,0,0) < 0 ? NULL : p;
}
long sysconf(int what) { return what == _SC_PAGESIZE ? 4096 : -1; }
char *getenv(const char *name) { return NULL; }
char *strerror(int n) { return "Linux I/O error"; }
double fabs(double x) { return __builtin_fabs(x); }

void *memmove(void *p, const void *q, size_t n) {
    unsigned char *a=p;
    const unsigned char *b=q;
    if ((size_t)a > (size_t)b) {
        while (n) { n--; a[n]=b[n]; }
    } else {
        for (size_t i=0; i<n; i++) a[i]=b[i];
    }
    return p;
}
void *memcpy(void *p, const void *q, size_t n) {
    void *start=p;
    asm volatile("rep movsb" : "+D"(p), "+S"(q), "+c"(n) :: "memory");
    return start;
}
void *memset(void *p, int c, size_t n) {
    void *start=p;
    asm volatile("rep stosb" : "+D"(p), "+c"(n) : "a"(c) : "memory");
    return start;
}
void *memchr(const void *p, int c, size_t n) {
    const unsigned char *s=p;
    for (size_t i=0; i<n; i++) if (s[i]==(unsigned char)c) return (void *)(s+i);
    return NULL;
}
int memcmp(const void *p, const void *q, size_t n) {
    const unsigned char *a=p,*b=q;
    for (size_t i=0; i<n; i++) if (a[i]!=b[i]) return a[i]-b[i];
    return 0;
}
size_t strlen(const char *p) {
    size_t i=0;
    while (p[i]) i++;
    return i;
}
int strncmp(const char *a, const char *b, size_t n) {
    while (n && *a && *a==*b) { a++; b++; n--; }
    return n ? (unsigned char)*a-(unsigned char)*b : 0;
}
int strcmp(const char *a, const char *b) { return strncmp(a,b,(size_t)-1); }
char *strchr(const char *p, int c) {
    do { if (*p==(char)c) return (char *)p; } while (*p++);
    return NULL;
}
char *strrchr(const char *p, int c) {
    char *last=NULL;
    do { if (*p==(char)c) last=(char *)p; } while (*p++);
    return last;
}
size_t strspn(const char *p, const char *set) {
    size_t i=0;
    while (p[i] && strchr(set,p[i])) i++;
    return i;
}
size_t strcspn(const char *p, const char *set) {
    size_t i=0;
    while (p[i] && !strchr(set,p[i])) i++;
    return i;
}
