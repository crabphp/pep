# SQLite 3.55.0, Linux x86-64

sqlite3.c and sqlite3.h are unmodified members of
[sqlite-amalgamation-3550000.zip](https://sqlite.org/2026/sqlite-amalgamation-3550000.zip).
The archive SHA3-256 from [SQLite's download page](https://sqlite.org/download.html)
was verified before extraction.

```
d1ae05ff834bde94ce8d795034d3727ea12fae09711b96703539ba580b824214
```

SQLite is in the public domain. The two extracted file hashes are in source.sha256.
To reproduce the image as a maintainer, use `sh build.sh` in this folder with
GCC 16.2.1 (Fedora Red Hat 16.2.1-3), Linux x86-64 headers and GNU binutils.
There are no libraries or startup objects. Check the image hash, empty undefined
symbol list, entry address, end of BSS and RW offset against src/X86/Elf.php
before any change to the compiler's pin. A different toolchain may produce
different bytes. Consumers never run this build.

```
ce88cb0012db26d3b75b2460906da6b2a2138b885eddc9bbbd1093610c0808c1  sqlite.bin
```
