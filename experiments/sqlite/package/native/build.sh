#!/bin/sh
# Maintainer only, GCC and binutils on x86-64 Linux. No libraries.
set -eu
cd "$(dirname "$0")"
sha256sum -c source.sha256
flags="-Os -std=gnu11 -ffreestanding -fno-pie -fno-stack-protector -fno-asynchronous-unwind-tables -fno-unwind-tables -fno-strict-aliasing -fwrapv -ffunction-sections -fdata-sections -fno-ident -U_FORTIFY_SOURCE"
gcc $flags -DNDEBUG -DSQLITE_THREADSAFE=0 -DSQLITE_OMIT_LOAD_EXTENSION \
    -DSQLITE_OMIT_LOCALTIME -DSQLITE_OMIT_DEPRECATED -DSQLITE_OMIT_SHARED_CACHE \
    -DSQLITE_OMIT_AUTOINIT -DSQLITE_TEMP_STORE=3 -DSQLITE_ENABLE_MEMSYS5 -DSQLITE_ZERO_MALLOC \
    -DSQLITE_MAX_MMAP_SIZE=0 -DSQLITE_DQS=0 \
    -DHAVE_PREAD=1 -DHAVE_PWRITE=1 -DHAVE_USLEEP=1 \
    -DSQLITE_MAX_LENGTH=16777216 -DSQLITE_MAX_SQL_LENGTH=1048576 \
    -DSQLITE_MAX_COLUMN=512 -DSQLITE_MAX_VARIABLE_NUMBER=2048 \
    -c sqlite3.c -o engine.o
gcc $flags -Wall -c linux.c entry.c
ld -nostdlib --gc-sections -T layout.ld engine.o linux.o entry.o -o image
objcopy -O binary -j .rx -j .rw image sqlite.bin
nm -u image
objdump -h image
sha256sum sqlite.bin
chmod 644 sqlite.bin
