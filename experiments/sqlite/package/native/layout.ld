ENTRY(entry)
SECTIONS {
  . = 0x20000000;
  .rx : { KEEP(*(.entry)) *(.text*) *(.rodata*) }
  . = ALIGN(4096);
  .rw : { *(.data*) }
  .bss (NOLOAD) : { *(.bss*) *(COMMON) }
  ASSERT(. < 0x24000000, "SQLite image too large")
  /DISCARD/ : { *(.comment) *(.note*) *(.eh_frame*) }
}
