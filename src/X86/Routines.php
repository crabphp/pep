<?php

declare(strict_types=1);

namespace Ceb\X86;

/** The few routines that are written as machine code by hand: printing, stopping, and copying bytes. */
final class Routines
{
    public static function write(Assembler $a): void
    {
        self::stop($a);
        self::print($a);
        self::flush($a);
        self::copy($a);
        self::equal($a);
        self::findByte($a);
    }

    /** Ends the program with the message at rbx, of r14 bytes. What was printed before the mistake comes out first. */
    private static function stop(Assembler $a): void
    {
        $a->label('stop');
        $a->jump('E8', 'flush');                            // call flush
        $a->emit('48 89 DE');                               // mov rsi, rbx
        $a->emit('4C 89 F2');                               // mov rdx, r14
        $a->emit('BF 02 00 00 00');                         // mov edi, 2
        $a->jump('E8', 'write');                            // call write
        $a->jump('E9', 'fail');                             // jmp fail

        // The same, and then the text at rcx and a new line.
        $a->label('stop.with');
        $a->emit('51');                                     // push rcx
        $a->jump('E8', 'flush');                            // call flush
        $a->emit('48 89 DE');                               // mov rsi, rbx
        $a->emit('4C 89 F2');                               // mov rdx, r14
        $a->emit('BF 02 00 00 00');                         // mov edi, 2
        $a->jump('E8', 'write');                            // call write
        $a->emit('5E');                                     // pop rsi
        $a->emit('48 8B 56 08');                            // mov rdx, [rsi + 8]
        $a->emit('48 83 C6 10');                            // add rsi, 16
        $a->emit('BF 02 00 00 00');                         // mov edi, 2
        $a->jump('E8', 'write');                            // call write
        $a->text('48 8D 35', "\n");                         // lea rsi, new line
        $a->emit('BA 01 00 00 00');                         // mov edx, 1
        $a->emit('BF 02 00 00 00');                         // mov edi, 2
        $a->jump('E8', 'write');                            // call write
        $a->label('fail');
        $a->emit('BF 01 00 00 00');                         // mov edi, 1
        $a->label('exit');
        $a->emit('B8 E7 00 00 00');                         // mov eax, 231 (exit_group)
        $a->emit('0F 05');                                  // syscall
    }

    /** Prints the number in rax, or the rdx bytes at rsi, and a new line. */
    private static function print(Assembler $a): void
    {
        $a->label('print');
        $a->emit('49 89 C0');                               // mov r8, rax
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 89', 'print.positive');                // jns
        $a->emit('48 F7 D8');                               // neg rax: right for the smallest int too, read unsigned
        $a->label('print.positive');
        $a->emit('BE');                                     // mov esi, end
        $a->int32(Layout::DIGITS_END);
        $a->emit('B9 0A 00 00 00');                         // mov ecx, 10
        $a->label('print.digit');
        $a->emit('31 D2');                                  // xor edx, edx
        $a->emit('48 F7 F1');                               // div rcx
        $a->emit('80 C2 30');                               // add dl, '0'
        $a->emit('48 FF CE');                               // dec rsi
        $a->emit('88 16');                                  // mov [rsi], dl
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 85', 'print.digit');                   // jnz
        $a->emit('4D 85 C0');                               // test r8, r8
        $a->jump('0F 89', 'print.number');                  // jns
        $a->emit('48 FF CE');                               // dec rsi
        $a->emit('C6 06 2D');                               // mov byte [rsi], '-'
        $a->label('print.number');
        $a->emit('BA');                                     // mov edx, end
        $a->int32(Layout::DIGITS_END);
        $a->emit('48 29 F2');                               // sub rdx, rsi, and on into print.text

        $a->label('print.text');
        $a->absolute('8B', Registers::RAX, Layout::BUFFERED); // mov rax, [buffered]
        $a->emit('48 8D 0C 10');                            // lea rcx, [rax + rdx]
        $a->emit('48 81 F9');                               // cmp rcx, last safe end
        $a->int32(Layout::BUFFER_SIZE - 1);
        $a->jump('0F 86', 'print.room');                    // jbe
        $a->emit('56 52');                                  // push rsi, push rdx
        $a->jump('E8', 'flush');                            // call flush
        $a->emit('5A 5E');                                  // pop rdx, pop rsi
        $a->emit('31 C0');                                  // xor eax, eax
        $a->emit('48 81 FA');                               // cmp rdx, last safe end
        $a->int32(Layout::BUFFER_SIZE - 1);
        $a->jump('0F 86', 'print.room');                    // jbe
        // Too long for the buffer, so it is written at once and only the new line is left.
        $a->emit('BF 01 00 00 00');                         // mov edi, 1
        $a->jump('E8', 'write');                            // call write
        $a->emit('31 C0');                                  // xor eax, eax
        $a->emit('31 D2');                                  // xor edx, edx
        $a->label('print.room');
        $a->emit('48 8D B8');                               // lea rdi, [rax + buffer]
        $a->int32(Layout::BUFFER);
        $a->emit('48 8D 44 10 01');                         // lea rax, [rax + rdx + 1]
        $a->absolute('89', Registers::RAX, Layout::BUFFERED); // mov [buffered], rax
        $a->emit('C6 04 17 0A');                            // mov byte [rdi + rdx], newline
        $a->emit('48 89 D1');                               // mov rcx, rdx
        $a->jump('E9', '@copy');                            // jmp @copy
    }

    private static function flush(Assembler $a): void
    {
        $a->label('flush');
        $a->emit('BE');                                     // mov esi, buffer
        $a->int32(Layout::BUFFER);
        $a->absolute('8B', Registers::RDX, Layout::BUFFERED); // mov rdx, [buffered]
        $a->absolute('C7', 0, Layout::BUFFERED);            // mov qword [buffered], 0
        $a->int32(0);
        $a->emit('BF 01 00 00 00');                         // mov edi, 1, and on into write

        // Writes rdx bytes from rsi to edi, however many calls that takes.
        $a->label('write');
        $a->emit('48 85 D2');                               // test rdx, rdx
        $a->jump('0F 84', 'write.done');                    // jz
        $a->emit('B8 01 00 00 00');                         // mov eax, 1 (write)
        $a->emit('0F 05');                                  // syscall
        $a->emit('48 83 F8 FC');                            // cmp rax, -4 (interrupted)
        $a->jump('0F 84', 'write');                         // je
        $a->emit('48 85 C0');                               // test rax, rax
        $a->jump('0F 8E', 'fail');                          // jle
        $a->emit('48 01 C6');                               // add rsi, rax
        $a->emit('48 29 C2');                               // sub rdx, rax
        $a->jump('E9', 'write');                            // jmp
        $a->label('write.done');
        $a->emit('C3');                                     // ret
    }

    /** Copies rcx bytes from rsi to rdi. Front to back, so moving something down over itself works. */
    private static function copy(Assembler $a): void
    {
        // Most texts are short, and rep movsb takes long to get going.
        $a->label('@copy');
        $a->emit('48 83 F9 08');                            // cmp rcx, 8
        $a->jump('0F 82', 'copy.short');                    // jb
        $a->emit('48 83 F9 40');                            // cmp rcx, 64
        $a->jump('0F 87', 'copy.long');                     // ja
        $a->label('copy.word');
        $a->emit('48 8B 06');                               // mov rax, [rsi]
        $a->emit('48 89 07');                               // mov [rdi], rax
        $a->emit('48 83 C6 08');                            // add rsi, 8
        $a->emit('48 83 C7 08');                            // add rdi, 8
        $a->emit('48 83 E9 08');                            // sub rcx, 8
        $a->emit('48 83 F9 08');                            // cmp rcx, 8
        $a->jump('0F 83', 'copy.word');                     // jae
        $a->emit('48 85 C9');                               // test rcx, rcx
        $a->jump('0F 84', 'copy.done');                     // jz
        // The last 8 bytes, some of them again. What moves over itself is always a whole number of words.
        $a->emit('48 8B 44 0E F8');                         // mov rax, [rsi + rcx - 8]
        $a->emit('48 89 44 0F F8');                         // mov [rdi + rcx - 8], rax
        $a->emit('C3');                                     // ret
        $a->label('copy.short');
        $a->emit('48 85 C9');                               // test rcx, rcx
        $a->jump('0F 84', 'copy.done');                     // jz
        $a->label('copy.byte');
        $a->emit('8A 06');                                  // mov al, [rsi]
        $a->emit('88 07');                                  // mov [rdi], al
        $a->emit('48 FF C6');                               // inc rsi
        $a->emit('48 FF C7');                               // inc rdi
        $a->emit('48 FF C9');                               // dec rcx
        $a->jump('0F 85', 'copy.byte');                     // jnz
        $a->label('copy.done');
        $a->emit('C3');                                     // ret
        $a->label('copy.long');
        $a->emit('F3 A4');                                  // rep movsb
        $a->emit('C3');                                     // ret
    }

    /** Whether rcx bytes at rsi and rdi are the same: rax is 1 or 0. */
    private static function equal(Assembler $a): void
    {
        $a->label('@equal');
        $a->emit('48 83 F9 08');                            // cmp rcx, 8
        $a->jump('0F 82', 'equal.rest');                    // jb
        $a->emit('48 8B 06');                               // mov rax, [rsi]
        $a->emit('48 3B 07');                               // cmp rax, [rdi]
        $a->jump('0F 85', 'equal.no');                      // jne
        $a->emit('48 83 C6 08');                            // add rsi, 8
        $a->emit('48 83 C7 08');                            // add rdi, 8
        $a->emit('48 83 E9 08');                            // sub rcx, 8
        $a->jump('E9', '@equal');                           // jmp
        $a->label('equal.rest');
        $a->emit('48 85 C9');                               // test rcx, rcx
        $a->jump('0F 84', 'equal.yes');                     // jz
        $a->emit('8A 06');                                  // mov al, [rsi]
        $a->emit('3A 07');                                  // cmp al, [rdi]
        $a->jump('0F 85', 'equal.no');                      // jne
        $a->emit('48 FF C6');                               // inc rsi
        $a->emit('48 FF C7');                               // inc rdi
        $a->emit('48 FF C9');                               // dec rcx
        $a->jump('E9', 'equal.rest');                       // jmp
        $a->label('equal.yes');
        $a->emit('B8 01 00 00 00');                         // mov eax, 1
        $a->emit('C3');                                     // ret
        $a->label('equal.no');
        $a->emit('31 C0');                                  // xor eax, eax
        $a->emit('C3');                                     // ret
    }

    /** How far the byte al is from rdi, or rcx if it is not in those rcx bytes. */
    private static function findByte(Assembler $a): void
    {
        $a->label('@find_byte');
        $a->emit('31 D2');                                  // xor edx, edx
        $a->label('find.next');
        $a->emit('48 39 CA');                               // cmp rdx, rcx
        $a->jump('0F 83', 'find.done');                     // jae
        $a->emit('38 04 17');                               // cmp [rdi + rdx], al
        $a->jump('0F 84', 'find.done');                     // je
        $a->emit('48 FF C2');                               // inc rdx
        $a->jump('E9', 'find.next');                        // jmp
        $a->label('find.done');
        $a->emit('48 89 D0');                               // mov rax, rdx
        $a->emit('C3');                                     // ret
    }
}
